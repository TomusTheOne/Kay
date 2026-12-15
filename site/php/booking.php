<?php
declare(strict_types=1);

require __DIR__ . '/lib/config.php';
require __DIR__ . '/lib/pricing.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/mercadopago.php';
// For the product name and the deposit line on Mercado Pago's own page: the
// diver reads that screen while deciding whether to hand over a card.
require __DIR__ . '/lib/notify.php';
require __DIR__ . '/lib/availability.php';
require __DIR__ . '/lib/referrals.php';
// Only for a database the admin has not migrated yet: see the sites below.
require __DIR__ . '/lib/migrate.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    kay_fail(405, 'method not allowed');
}

$raw = file_get_contents('php://input');
if ($raw === false || strlen($raw) > 8192) {
    kay_fail(400, 'bad request');
}

try {
    $input = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    kay_fail(400, 'bad json');
}
if (!is_array($input)) {
    kay_fail(400, 'bad json');
}

/* Several days in one booking. A multi-day form sends `days`, each with its
   own outing, cenotes, date and start; who is coming, how many, the pickup
   and how to pay are shared. A single day may still come as before, with
   those fields at the top level. Each day becomes a row of its own. */
$dayKeys = ['product', 'option', 'sites', 'date', 'slot', 'slotNote'];
$rawDays = isset($input['days']) && is_array($input['days'])
    ? array_values($input['days'])
    : [array_intersect_key($input, array_flip($dayKeys))];
if ($rawDays === [] || count($rawDays) > 7) {
    kay_fail(422, 'days');
}
$shared = array_diff_key($input, array_flip(array_merge($dayKeys, ['days'])));
$days   = [];
foreach ($rawDays as $day) {
    if (!is_array($day)) {
        kay_fail(422, 'days');
    }
    $days[] = array_intersect_key($day, array_flip($dayKeys)) + $shared;
}
// One outing a day: two on one date is two bookings, not a discount.
$dates = array_map(static fn(array $d): string => (string) ($d['date'] ?? ''), $days);
if (count(array_unique($dates)) !== count($dates)) {
    kay_fail(422, 'date-twice');
}
$multiDay = kay_is_multi_day(array_map(static fn(array $d): string => (string) ($d['product'] ?? ''), $days));

$db     = kay_db();
$quotes = [];
foreach ($days as $day) {
    if (($reason = kay_validate($day)) !== null) {
        kay_fail(422, $reason);
    }
    $quote = kay_quote($day + ['multiDay' => $multiDay]);
    if ($quote === null) {
        kay_fail(422, 'unknown product or option');
    }
    // A day Kay closed in the admin. The form already says so before anyone
    // gets this far; this is for whoever posts without the form.
    if (kay_date_closed($db, (string) $day['date'])) {
        kay_fail(422, 'date-unavailable');
    }
    $quotes[] = $quote;
}

$config = kay_config();
$locale = in_array($input['locale'] ?? 'en', ['en', 'es', 'fr'], true) ? $input['locale'] : 'en';
$newId  = static fn(): string => sprintf(
    '%04x%04x-%04x-4%03x-%04x-%04x%04x%04x',
    random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff),
    random_int(0, 0x0fff), random_int(0, 0x3fff) | 0x8000,
    random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff)
);

// Who sent them. Optional, always: a required referral field is a field
// people answer at random, and an invented answer is worse than a blank one.
$referral = kay_referral_clean($db, $input['ref'] ?? null, $input['refText'] ?? null);

$slots = array_column(kay_catalogue()['schedules'], 'slug');

/* A column added after schema.sql (referral, sites, trip) is written apart
   from the INSERT, which keeps to the columns schema.sql has always had. If
   the column is not there yet, this is the moment to add it — and if even
   that fails, $required says whether the booking can stand without it. */
$saveLater = static function (callable $save, string $what, string $id, bool $required) use ($db): void {
    try {
        $save();
    } catch (Throwable) {
        try {
            kay_migrate($db);
            $save();
        } catch (Throwable $e) {
            error_log("kay: $what not saved for $id: " . $e->getMessage());
            if ($required) {
                throw $e;
            }
        }
    }
};

// The rows go in FIRST. If checkout creation then fails we are left with
// abandoned pending bookings, which is harmless; the reverse — a payment
// with nothing to attach it to — is not.
$ids   = [];
$items = [];
try {
foreach ($days as $i => $day) {
    $quote = $quotes[$i];
    $id    = $newId();
    $ids[] = $id;
    $slot  = in_array($day['slot'] ?? '', $slots, true) ? (string) $day['slot'] : '0800';

    $db->prepare(
        'INSERT INTO bookings
           (id, product, dives, dive_date, divers, certification, pickup, start_slot,
            start_note, name, email, locale,
            total_usd_cents, total_mxn_cents, deposit_usd_cents, deposit_mxn_cents)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $id,
        $quote['product']['slug'],
        $quote['option']['dives'],
        $day['date'],
        $quote['divers'],
        mb_substr(trim((string) ($input['cert'] ?? '')), 0, 64),
        $quote['pickup']['slug'],
        $slot,
        mb_substr(trim((string) ($day['slotNote'] ?? '')), 0, 120),
        mb_substr(trim((string) $input['name']), 0, 160),
        mb_strtolower(trim((string) $input['email'])),
        $locale,
        $quote['total_usd'] * 100,
        $quote['total_mxn'] * 100,
        // What Mercado Pago is asked for on this day: the deposit, or the
        // whole thing when the diver chose to settle now. The deposit columns
        // hold whatever was taken online, so a day paid in full simply has
        // nothing left outstanding.
        $quote['charge_usd'] * 100,
        $quote['charge_mxn'] * 100,
    ]);

    if (count($days) > 1) {
        // Every day carries the first day's id: the reference that is paid.
        $saveLater(static fn() => $db->prepare('UPDATE bookings SET trip = ? WHERE id = ?')
            ->execute([$ids[0], $id]), 'trip', $id, true);
    }
    if ($referral['slug'] !== '' || $referral['text'] !== '') {
        $saveLater(static fn() => $db
            ->prepare('UPDATE bookings SET referral_slug = ?, referral_text = ? WHERE id = ?')
            ->execute([$referral['slug'], $referral['text'], $id]), 'referral', $id, false);
    }
    [$sites] = kay_sites_check($quote['product'], (int) $quote['option']['dives'], $day['sites'] ?? null, true);
    if ($sites !== []) {
        $saveLater(static fn() => $db->prepare('UPDATE bookings SET sites = ? WHERE id = ?')
            ->execute([implode(',', $sites), $id]), 'sites', $id, false);
    }

    [$mpTitle, $mpDescription] = kay_checkout_item($quote, $locale);
    $items[] = [
        'id'          => $quote['product']['slug'],
        // Mercado Pago's page showed "discover-scuba", the slug, to someone
        // about to enter a card. It reads from the same messages/<locale>.json
        // the site and the confirmation email do, so all three name the dive
        // the same way, in the language the diver booked in. With several
        // days, each line says which.
        'title'       => count($days) > 1
            ? $mpTitle . ' · ' . kay_format_date((string) $day['date'], $locale)
            : $mpTitle,
        'description' => $mpDescription,
        'quantity'    => 1,
        'unit_price'  => $quote['charge_mxn'],
        'currency_id' => 'MXN',
    ];
}
} catch (Throwable $e) {
    // A day that cannot be tied to the others must not be paid alone.
    if ($ids !== []) {
        $db->prepare('UPDATE bookings SET status = \'cancelled\' WHERE id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')')->execute($ids);
    }
    error_log('kay: booking not recorded: ' . $e->getMessage());
    kay_fail(503, 'booking unavailable');
}
$bookingId = $ids[0];

$site = rtrim((string) $config['site_url'], '/');

$response = kay_mp_request('POST', '/checkout/preferences', [
    'items' => $items,
    'payer' => [
        'name'  => mb_substr(trim((string) $input['name']), 0, 160),
        'email' => mb_strtolower(trim((string) $input['email'])),
    ],
    // Our own id travels with the payment and comes back on the webhook. For
    // several days it is the first day's, which every day carries in `trip`.
    'external_reference'   => $bookingId,
    'back_urls' => [
        'success' => "$site/$locale/booking/thanks/",
        'pending' => "$site/$locale/booking/pending/",
        'failure' => "$site/$locale/booking/failed/",
    ],
    'auto_return'          => 'approved',
    'statement_descriptor' => 'KAY DIVING',
    'notification_url'     => "$site/api/webhook.php",
]);

$marks = implode(',', array_fill(0, count($ids), '?'));
if (!$response['ok'] || empty($response['data']['init_point'])) {
    $db->prepare("UPDATE bookings SET status = 'cancelled' WHERE id IN ($marks)")->execute($ids);
    kay_fail(502, 'checkout unavailable');
}

$db->prepare("UPDATE bookings SET preference_id = ? WHERE id IN ($marks)")
   ->execute(array_merge([(string) $response['data']['id']], $ids));

kay_ok([
    'checkoutUrl' => $response['data']['init_point'],
    'bookingId'   => $bookingId,
]);
