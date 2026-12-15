<?php
declare(strict_types=1);

/**
 * The two emails that go out the moment a deposit clears: a confirmation to
 * the diver, and a day-sheet line to Kay.
 *
 * Every string comes from messages/<locale>.json — the same file the website
 * renders from — so a confirmation can never name a product differently from
 * the page that sold it, and translating the site translates the emails too.
 * Prices come from the booking row, which was written from the server-side
 * quote, never from anything the browser sent.
 */

/** The site's own copy, in the language the diver booked in. */
function kay_messages(string $locale): array
{
    static $cache = [];
    if (isset($cache[$locale])) {
        return $cache[$locale];
    }
    $path = __DIR__ . '/../messages/' . $locale . '.json';
    $raw  = is_readable($path) ? file_get_contents($path) : false;
    if ($raw === false) {
        // A missing translation must not cost someone their confirmation.
        return $cache[$locale] = ($locale === 'en' ? [] : kay_messages('en'));
    }
    return $cache[$locale] = json_decode($raw, true) ?? [];
}

/**
 * What Mercado Pago prints on its own payment page, in the language the diver
 * booked in. It used to print the slug: someone about to type a card number
 * was shown "discover-scuba". Same source as the page and the confirmation
 * email, so the dive is named identically in all three.
 *
 * @return array{0:string,1:string} title, description
 */
function kay_checkout_item(array $quote, string $locale): array
{
    $m    = kay_messages($locale);
    $slug = (string) $quote['product']['slug'];

    $name = (string) ($m['products']['items'][$slug]['name'] ?? $slug);
    $word = (string) ((int) $quote['divers'] === 1
        ? ($m['emails']['common']['diver']  ?? 'diver')
        : ($m['emails']['common']['divers'] ?? 'divers'));

    // The line under the price on Mercado Pago's own page. Telling someone
    // paying the whole thing that a balance is due on the day would be the
    // last thing they read before entering a card.
    $description = ($quote['pay'] ?? 'deposit') === 'full'
        ? (string) ($m['book']['mpDescriptionFull'] ?? 'Paid in full — nothing to settle on the day.')
        : strtr(
            (string) ($m['book']['mpDescription']
                      ?? 'Deposit of {percent}% — the balance is settled on the day.'),
            ['{percent}' => (string) (int) round(kay_deposit_rate() * 100)]
        );

    return [sprintf('%s · %d %s', $name, (int) $quote['divers'], $word), $description];
}

/**
 * "Saturday 4 October 2026". Uses intl when the host has it — OVH's shared
 * PHP usually does — and falls back to English month names when it does not,
 * which is no worse than today, since es and fr are still English copies.
 */
function kay_format_date(string $ymd, string $locale): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
    if ($date === false) {
        return $ymd;
    }
    if (class_exists(IntlDateFormatter::class)) {
        $fmt = new IntlDateFormatter($locale, IntlDateFormatter::FULL, IntlDateFormatter::NONE);
        $fmt->setPattern('EEEE d MMMM y');
        $out = $fmt->format($date);
        if (is_string($out) && $out !== '') {
            return $out;
        }
    }
    return $date->format('l j F Y');
}

function kay_e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** "2 dives", "1 dive", or the snorkel tour's "Half day". */
function kay_dives_label(int $dives, array $c): string
{
    if ($dives <= 0) {
        return $c['halfDay'];
    }
    return $dives . ' ' . ($dives === 1 ? $c['dive'] : $c['dives']);
}

/** The chosen departure, or the diver's own suggestion when they asked for one. */
function kay_slot_label(string $slot, string $note, array $m): string
{
    foreach (kay_catalogue()['schedules'] as $schedule) {
        if ($schedule['slug'] === $slot && $schedule['start'] !== null) {
            return $schedule['start'] . ' – ' . $schedule['end'];
        }
    }
    $other = $m['emails']['common']['slotOther'];
    return $note === '' ? $other : $other . ' (' . $note . ')';
}

/* ------------------------------------------------------------------ shell --
   Tables and inline styles, because Outlook still discards a stylesheet.
   The palette is the site's: cream paper, deep ink, cenote turquoise.       */

function kay_mail_shell(string $preheader, string $inner): string
{
    return '<!doctype html><html><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '</head><body style="margin:0;padding:0;background:#EDE5D8;">'
        . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . kay_e($preheader) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#EDE5D8;">'
        . '<tr><td align="center" style="padding:32px 16px;">'
        . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" '
        . 'style="width:100%;max-width:600px;background:#F7EFE3;border-radius:14px;overflow:hidden;">'
        . $inner
        . '</table></td></tr></table></body></html>';
}

/** The dark band at the top, so the email opens like the site does. */
function kay_mail_header(string $kicker, string $title): string
{
    return '<tr><td style="background:#03090E;padding:28px 32px;">'
        . '<div style="font:600 11px/1 Helvetica,Arial,sans-serif;letter-spacing:.18em;'
        . 'text-transform:uppercase;color:#4FE0D2;">' . kay_e($kicker) . '</div>'
        . '<div style="font:400 30px/1.15 Georgia,\'Times New Roman\',serif;color:#E6FBF6;'
        . 'margin-top:10px;">' . kay_e($title) . '</div>'
        . '</td></tr>';
}

function kay_mail_text(string $html): string
{
    return '<tr><td style="padding:22px 32px 0;font:400 15px/1.6 Helvetica,Arial,sans-serif;'
        . 'color:#06161F;">' . $html . '</td></tr>';
}

/** A labelled block of facts. $rows is [label => already-escaped value]. */
function kay_mail_facts(string $tag, array $rows): string
{
    $out = '<tr><td style="padding:24px 32px 0;">'
        . '<div style="font:600 10px/1 Helvetica,Arial,sans-serif;letter-spacing:.18em;'
        . 'text-transform:uppercase;color:#1FA8AE;padding-bottom:10px;">' . kay_e($tag) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
    foreach ($rows as $label => $value) {
        $out .= '<tr>'
            . '<td style="padding:7px 12px 7px 0;font:400 13px/1.4 Helvetica,Arial,sans-serif;'
            . 'color:#5C6B72;border-top:1px solid #E0D5C4;white-space:nowrap;vertical-align:top;">'
            . kay_e((string) $label) . '</td>'
            . '<td style="padding:7px 0;font:600 14px/1.4 Helvetica,Arial,sans-serif;color:#06161F;'
            . 'border-top:1px solid #E0D5C4;text-align:right;">' . $value . '</td>'
            . '</tr>';
    }
    return $out . '</table></td></tr>';
}

/** A real button: a table cell, because Outlook ignores padding on links. */
function kay_mail_button(string $url, string $label): string
{
    return '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>'
        . '<td style="background:#03090E;border-radius:8px;">'
        . '<a href="' . kay_e($url) . '" style="display:inline-block;padding:12px 22px;'
        . 'font:700 14px/1 Helvetica,Arial,sans-serif;color:#E6FBF6;text-decoration:none;">' . kay_e($label) . '</a>'
        . '</td></tr></table>';
}

function kay_mail_footer(string $line): string
{
    return '<tr><td style="padding:26px 32px 30px;font:400 12px/1.6 Helvetica,Arial,sans-serif;'
        . 'color:#7A8A91;border-top:1px solid #E0D5C4;margin-top:20px;">' . kay_e($line) . '</td></tr>';
}

/* ------------------------------------------------------------- the emails --

   @param array $row a bookings row, as stored
   @return array{diver:array,shop:array} two kay_send_email() payloads        */

function kay_booking_emails(array $row): array
{
    $locale = in_array($row['locale'] ?? 'en', ['en', 'es', 'fr'], true) ? $row['locale'] : 'en';
    $m      = kay_messages($locale);
    $d      = $m['emails']['diver'];
    $s      = $m['emails']['shop'];
    $c      = $m['emails']['common'];

    $config  = kay_config();
    $site    = rtrim((string) $config['site_url'], '/');
    $shop    = kay_catalogue()['shop'];
    $product = kay_find_product((string) $row['product']);

    $productName = $product !== null && isset($m['products']['items'][$row['product']]['name'])
        ? (string) $m['products']['items'][$row['product']]['name']
        : (string) $row['product'];

    $pickupSlug  = (string) ($row['pickup'] ?? 'meeting-point');
    $pickupName  = (string) ($m['logistics']['pickups'][$pickupSlug]['name'] ?? $pickupSlug);
    $pickupPrice = (string) ($m['logistics']['pickups'][$pickupSlug]['price'] ?? '');

    $divers  = (int) $row['divers'];
    $dives   = (int) $row['dives'];
    $date    = kay_format_date((string) $row['dive_date'], $locale);
    $slot    = kay_slot_label((string) $row['start_slot'], (string) ($row['start_note'] ?? ''), $m);
    $cert    = trim((string) ($row['certification'] ?? '')) ?: $c['noCert'];
    // The cenote of each dive, when the diver chose them on the form.
    $sites   = kay_sites_label((string) ($row['sites'] ?? ''));

    // The card was debited in PESOS — that is the figure on the diver's
    // statement, so it is the figure the email leads with. Dollars are shown
    // beside it because Kay quotes both, not because anything is converted.
    $totalUsd   = (int) round($row['total_usd_cents'] / 100);
    $totalMxn   = (int) round(($row['total_mxn_cents'] ?? 0) / 100);
    $paidUsd    = (int) round($row['deposit_usd_cents'] / 100);
    $paidMxn    = (int) round($row['deposit_mxn_cents'] / 100);
    $balanceUsd = $totalUsd - $paidUsd;
    $balanceMxn = $totalMxn - $paidMxn;

    // '$3,200 MXN · $200 USD', or just the pesos if a row predates the column.
    $both = static fn(int $mxn, int $usd): string => $mxn > 0
        ? '$' . number_format($mxn) . ' MXN · $' . number_format($usd) . ' USD'
        : '$' . number_format($usd) . ' USD';

    $totalLine   = $both($totalMxn, $totalUsd);
    $balanceLine = $both($balanceMxn, $balanceUsd);
    // Only one currency ever left the diver's account.
    $paidLine    = '$' . number_format($paidMxn) . ' MXN';

    $what = sprintf('%s · %s', $productName, kay_dives_label($dives, $c));
    // A day of a multi-day booking: one email per day, each saying which.
    $tripDays = (int) ($row['trip_days'] ?? 1);
    $tripLine = $tripDays > 1
        ? strtr((string) ($d['tripValue'] ?? 'Day {n} of {total}'),
            ['{n}' => (string) (int) ($row['trip_day'] ?? 1), '{total}' => (string) $tripDays])
        : '';
    $tripFact = $tripLine === '' ? [] : [(string) ($d['tripLabel'] ?? 'Your booking') => kay_e($tripLine)];
    $who  = $divers . ' ' . ($divers === 1 ? $c['diver'] : $c['divers']);

    $swap = static fn(string $t, array $vars): string => strtr($t, $vars);

    // What the diver must show the guide on the day, from the experience's
    // level — the same one the product card and the booking form print. A
    // cenote day whose sites are not known states both rules: Open Water to
    // 20 m, Advanced or equivalent for Angelita and El Pit. Once the diver
    // has chosen, it states the one rule that applies to those cenotes.
    // Discover Scuba, the Open Water course and the snorkel tour need none.
    $level = (string) ($product['level'] ?? 'none');
    if ($level === 'open-water-plus' && $sites !== '') {
        $levels = array_column(kay_cenotes(), 'level', 'slug');
        $deep   = array_filter(explode(',', (string) $row['sites']),
            static fn(string $slug): bool => ($levels[$slug] ?? '') === 'advanced');
        $level  = $deep !== [] ? 'advanced' : 'open-water';
    }
    $certKey = match ($level) {
        'open-water'      => 'certOpenWater',
        'open-water-plus' => 'certOpenWaterPlus',
        'advanced'        => 'certAdvanced',
        default           => null,
    };
    $certText = $certKey !== null && isset($d[$certKey])
        ? trim($d[$certKey] . ' ' . ($d['certNoShow'] ?? ''))
        : '';

    // The equipment questionnaire: a personal link, so the kit is on the
    // boat in the right sizes. Loaded wherever emails are sent from; a
    // caller that did not load lib/gear.php simply sends none.
    $gearUrl  = function_exists('kay_gear_url') ? kay_gear_url($row + ['locale' => $locale]) : '';
    $gearText = ($product['kind'] ?? '') === 'snorkel' ? ($d['gearTextSnorkel'] ?? '') : ($d['gearText'] ?? '');

    /* ----------------------------------------------------------- to the diver */

    $facts = [
        $d['whatLabel']   => kay_e($what),
        ...$tripFact,
        ...($sites === '' ? [] : [$d['sitesLabel'] => kay_e($sites)]),
        $d['dateLabel']   => kay_e($date),
        $d['timeLabel']   => kay_e($slot),
        $d['peopleLabel'] => kay_e($who),
        $d['certLabel']   => kay_e($cert),
        $d['meetLabel']   => kay_e((string) $shop['meetingPoint']),
        $d['pickupLabel'] => kay_e(trim($pickupName . ' ' . $pickupPrice)),
    ];
    // Nothing left to pay: say so, rather than printing a balance of zero and
    // a note about settling it in cash on arrival. The diver reads this at the
    // dive centre's door, and a confusing line there costs Kay a conversation.
    $settled = $balanceMxn <= 0 && $paidMxn > 0;

    $money = $settled
        ? [$d['totalLabel'] => kay_e($totalLine),
           $d['fullLabel']  => '<span style="color:#1FA8AE;">' . kay_e($paidLine) . '</span>']
        : [$d['totalLabel']   => kay_e($totalLine),
           $d['paidLabel']    => '<span style="color:#1FA8AE;">' . kay_e($paidLine) . '</span>',
           $d['balanceLabel'] => kay_e($balanceLine)];

    $moneyNote = $settled ? $d['fullNote'] : $d['balanceNote'];

    $inner = kay_mail_header($d['kicker'], $productName)
        . kay_mail_text('<p style="margin:0 0 12px;">' . kay_e($swap($d['hi'], ['{name}' => (string) $row['name']])) . '</p>'
            . '<p style="margin:0;">' . kay_e($swap($settled ? $d['ledeFull'] : $d['lede'], ['{date}' => $date])) . '</p>')
        . kay_mail_facts($d['detailsTag'], $facts)
        . kay_mail_facts($d['moneyTag'], $money)
        . kay_mail_text('<p style="margin:0;font-size:13px;color:#5C6B72;">' . kay_e($moneyNote) . '</p>')
        . ($certText === '' ? '' : kay_mail_text(
            '<div style="margin:20px 0 0;padding:12px 16px;border-left:3px solid #1FA8AE;background:#EAF6F5;border-radius:0 8px 8px 0;">'
            . '<p style="margin:0 0 6px;font-weight:700;">' . kay_e($d['certTag']) . '</p>'
            . '<p style="margin:0;">' . kay_e($certText) . '</p></div>'))
        . ($gearUrl === '' ? '' : kay_mail_text(
            '<p style="margin:22px 0 6px;font-weight:700;">' . kay_e($d['gearTag']) . '</p>'
            . '<p style="margin:0 0 14px;">' . kay_e($gearText) . '</p>'
            . kay_mail_button($gearUrl, (string) $d['gearCta'])))
        . kay_mail_text('<p style="margin:18px 0 6px;font-weight:700;">' . kay_e($d['nextTag']) . '</p>'
            . '<p style="margin:0;">' . kay_e($d['nextText']) . '</p>'
            . '<p style="margin:18px 0 6px;font-weight:700;">' . kay_e($d['bringTag']) . '</p>'
            . '<p style="margin:0;">' . kay_e($d['bringText']) . '</p>'
            . '<p style="margin:22px 0 0;">' . kay_e($d['signoff']) . '<br>'
            . '<strong>' . kay_e($d['team']) . '</strong><br>'
            . '<a href="tel:' . kay_e((string) $shop['phone']) . '" style="color:#1FA8AE;">'
            . kay_e((string) $shop['phoneDisplay']) . '</a></p>'
            . '<p style="margin:18px 0 0;font-size:12px;color:#7A8A91;">' . kay_e($d['refLabel'])
            . ': ' . kay_e((string) $row['id']) . '</p>')
        . kay_mail_footer($swap($d['footer'], ['{site}' => $site]));

    $diverText = implode("\n", [
        $swap($d['hi'], ['{name}' => (string) $row['name']]),
        '',
        $swap($settled ? $d['ledeFull'] : $d['lede'], ['{date}' => $date]),
        '',
        $d['whatLabel'] . ': ' . $what,
        ...($tripLine === '' ? [] : [($d['tripLabel'] ?? 'Your booking') . ': ' . $tripLine]),
        ...($sites === '' ? [] : [$d['sitesLabel'] . ': ' . $sites]),
        $d['dateLabel'] . ': ' . $date,
        $d['timeLabel'] . ': ' . $slot,
        $d['peopleLabel'] . ': ' . $who,
        $d['certLabel'] . ': ' . $cert,
        $d['meetLabel'] . ': ' . $shop['meetingPoint'],
        $d['pickupLabel'] . ': ' . trim($pickupName . ' ' . $pickupPrice),
        '',
        $d['totalLabel'] . ': ' . $totalLine,
        ($settled ? $d['fullLabel'] : $d['paidLabel']) . ': ' . $paidLine,
        ...($settled ? [] : [$d['balanceLabel'] . ': ' . $balanceLine]),
        $moneyNote,
        ...($certText === '' ? [] : ['', $d['certTag'] . ' — ' . $certText]),
        ...($gearUrl === '' ? [] : ['', $d['gearTag'] . ' — ' . $gearText, $gearUrl]),
        '',
        $d['nextTag'] . ' — ' . $d['nextText'],
        $d['bringTag'] . ' — ' . $d['bringText'],
        '',
        $d['signoff'],
        $d['team'] . ' · ' . $shop['phoneDisplay'],
        $d['refLabel'] . ': ' . $row['id'],
    ]);

    /* ------------------------------------------------------------- to the shop */

    $shopFacts = [
        $d['whatLabel']   => kay_e($what),
        ...$tripFact,
        ...($sites === '' ? [] : [$d['sitesLabel'] => kay_e($sites)]),
        $d['dateLabel']   => kay_e($date),
        $d['timeLabel']   => kay_e($slot),
        $d['peopleLabel'] => kay_e($who),
        $d['certLabel']   => kay_e($cert),
        $d['pickupLabel'] => kay_e(trim($pickupName . ' ' . $pickupPrice)),
        ($settled ? $d['fullLabel'] : $d['paidLabel']) => kay_e($paidLine),
        ...($settled ? [] : [$d['balanceLabel'] => kay_e($balanceLine)]),
    ];
    $contact = [
        $s['nameLabel']   => kay_e((string) $row['name']),
        $s['emailLabel']  => '<a href="mailto:' . kay_e((string) $row['email']) . '" style="color:#1FA8AE;">'
                             . kay_e((string) $row['email']) . '</a>',
        $s['localeLabel'] => kay_e(strtoupper($locale)),
    ];

    $shopInner = kay_mail_header($swap($s['title'], ['{product}' => $productName]), $date)
        . kay_mail_facts($d['detailsTag'], $shopFacts)
        . kay_mail_facts($s['contactTag'], $contact)
        . kay_mail_text('<p style="margin:0 0 20px;">' . kay_e($s['action']) . '</p>'
            . '<p style="margin:0;font-size:12px;color:#7A8A91;">' . kay_e($d['refLabel'])
            . ': ' . kay_e((string) $row['id']) . '</p>')
        . kay_mail_footer($site);

    $shopSubject = $swap($s['subject'], [
        '{date}' => (string) $row['dive_date'], '{product}' => $productName, '{divers}' => (string) $divers,
    ]);

    return [
        'diver' => [
            'to'      => (string) $row['email'],
            'toName'  => (string) $row['name'],
            'subject' => $swap($d['subject'], ['{date}' => $date]),
            'html'    => kay_mail_shell($d['preheader'], $inner),
            'text'    => $diverText,
            // A reply goes to the shop, not into a no-reply void.
            'replyTo' => (string) ($config['mail_from'] ?? $shop['email']),
        ],
        'shop' => [
            'to'      => (string) ($config['mail_to_shop'] ?? $shop['email']),
            'toName'  => (string) $d['team'],
            'subject' => $shopSubject,
            'html'    => kay_mail_shell($shopSubject, $shopInner),
            'text'    => $shopSubject . "\n\n" . $diverText,
            // Kay hits reply and is already writing to the diver.
            'replyTo' => (string) $row['email'],
        ],
    ];
}

/**
 * Called from the webhook once a booking is marked paid. Failures are logged
 * and swallowed: the money is already taken, and a 500 here would only make
 * Mercado Pago retry a notification we have correctly handled.
 */
function kay_notify_booking(array $row): void
{
    try {
        $emails = kay_booking_emails($row);
    } catch (Throwable $e) {
        error_log('kay: could not render the confirmation for ' . ($row['id'] ?? '?') . ': ' . $e->getMessage());
        return;
    }
    foreach ($emails as $who => $message) {
        if (!kay_send_email($message, ['booking' => (string) $row['id'], 'kind' => (string) $who])) {
            error_log("kay: $who confirmation not sent for " . $row['id']);
        }
    }
}
