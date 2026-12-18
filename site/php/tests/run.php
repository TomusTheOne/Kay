<?php
declare(strict_types=1);

/**
 * Covers the things that can lose money, let someone dive free, or leave a
 * paying diver with nothing in their inbox: server-side pricing, webhook
 * idempotency, and what the confirmation email actually says. No framework —
 * the whole backend is a handful of files, a test runner would outweigh it.
 *
 *   php php/tests/run.php
 */

$passed = 0;
$failed = 0;

function check(string $what, $actual, $expected): void
{
    global $passed, $failed;
    if ($actual === $expected) {
        $passed++;
        echo "  ok   $what\n";
    } else {
        $failed++;
        printf("  FAIL %s — expected %s, got %s\n", $what,
            var_export($expected, true), var_export($actual, true));
    }
}

require __DIR__ . '/../lib/config.php';
require __DIR__ . '/../lib/pricing.php';
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/mercadopago.php';
require __DIR__ . '/../lib/mail.php';
require __DIR__ . '/../lib/notify.php';
require __DIR__ . '/../lib/migrate.php';
require __DIR__ . '/../lib/i18n.php';
require __DIR__ . '/../lib/auth.php';
require __DIR__ . '/../lib/availability.php';
require __DIR__ . '/../lib/gear.php';
require __DIR__ . '/../lib/bookings.php';
require __DIR__ . '/../lib/crm.php';
require __DIR__ . '/../lib/traffic.php';
require __DIR__ . '/../lib/view.php';
require __DIR__ . '/i18n-scan.php';

echo "\nPricing is recomputed from the menu, never taken from the client\n";

$base = ['product' => 'cenote-diving', 'option' => 3, 'date' => '2099-12-01',
         'cert' => 'Advanced', 'divers' => 3, 'pickup' => 'meeting-point',
         'name' => 'T', 'email' => 't@e.com', 'locale' => 'en'];

$q = kay_quote($base);
check('cenote diving, 3 dives, 3 divers', $q['total_usd'], 660);
check('deposit is 30%',                   $q['deposit_usd'], 198);

echo "\nPesos are carried in the catalogue, at Kay's rate of 18\n";
// Both currencies are carried and the peso one is what gets charged, so a
// rate set anywhere else can never move what the card is debited.
check('3 x 3 cenote dives in pesos', kay_quote($base)['total_mxn'], 11880);
check('the deposit in pesos',        kay_quote($base)['deposit_mxn'], 3564);

// The slate in the browser computes the deposit from DEPOSIT_RATE in
// content/products.ts, which reads the same key. If the rate ever moves back
// into kay-config.php the two drift, and the diver is quoted one figure while
// Mercado Pago charges another.
check('the rate comes from the catalogue, not the host config',
      kay_deposit_rate(), 0.3);
check('and the quote uses that rate, not a literal',
      kay_quote($base)['deposit_mxn'],
      (int) round(kay_quote($base)['total_mxn'] * kay_deposit_rate()));
check('products.json is where it lives',
      isset(kay_catalogue()['depositRate']), true);
$ds1 = kay_quote(['product' => 'discover-scuba', 'option' => 1, 'divers' => 1] + $base);
check('discover scuba, one dive, in dollars', $ds1['total_usd'], 140);
check('...and 2520 pesos, at 18 to the dollar', $ds1['total_mxn'], 2520);

echo "\nA diver may settle the whole thing now, and cannot be charged more\n";
// 3 cenote dives x 3 divers: 11,880 MXN, deposit 3,564.
check('a deposit is the default',        kay_quote($base)['charge_mxn'], 3564);
check('and says so',                     kay_quote($base)['pay'], 'deposit');
check('paying in full charges the total', kay_quote(['pay' => 'full'] + $base)['charge_mxn'], 11880);
check('in dollars too',                  kay_quote(['pay' => 'full'] + $base)['charge_usd'], 660);
check('and says so',                     kay_quote(['pay' => 'full'] + $base)['pay'], 'full');
check('asking for a deposit explicitly is a deposit',
      kay_quote(['pay' => 'deposit'] + $base)['charge_mxn'], 3564);
// The browser picks which of two figures to charge, never what they are.
check('the full price cannot be sent from the browser',
      kay_quote(['pay' => 'full', 'total_mxn' => 1, 'priceMxn' => 1] + $base)['charge_mxn'], 11880);
// Every other value falls through to the deposit, so a stale page or a
// tampered payload can only ever charge less than the diver agreed to.
foreach (['FULL', 'full ', 'todo', '1', 'true', ''] as $odd) {
    check("'" . $odd . "' is not full", kay_quote(['pay' => $odd] + $base)['charge_mxn'], 3564);
}
echo "\nPickup is charged per booking, not per diver\n";
check('meeting point is free',      kay_quote(['pickup' => 'meeting-point'] + $base)['total_usd'], 660);
check('town pickup is free',          kay_quote(['pickup' => 'tulum-town'] + $base)['total_usd'], 660);
check('return-only adds 20 once',   kay_quote(['pickup' => 'outside-town'] + $base)['total_usd'], 680);
check('pickup does not scale with divers',
      kay_quote(['pickup' => 'outside-town', 'divers' => 6] + $base)['total_usd'], 220 * 6 + 20);
check('and not in pesos either',
      kay_quote(['pickup' => 'outside-town', 'divers' => 6] + $base)['total_mxn'], 3960 * 6 + 360);
check('an unknown pickup is refused', kay_quote(['pickup' => 'helicopter'] + $base), null);
check('a missing pickup is refused',  kay_quote(['product' => 'snorkel', 'option' => 0,
                                                 'divers' => 1, 'date' => '2099-12-01',
                                                 'name' => 'T', 'email' => 't@e.com']), null);

echo "\nMenu prices, with the free meeting point\n";

// Every price on the menu, exactly as printed.
// Kay's 2026 list, both currencies, exactly as he wrote them.
$menu = [
    ['discover-scuba', 1, 140, 2520], ['discover-scuba', 2, 170, 3060],
    ['reef-cenote',    2, 170, 3060],
    ['cenote-diving',  2, 170, 3060], ['cenote-diving',  3, 220, 3960],
    ['advanced-ow',    5, 550, 9900],
    ['open-water',     5, 600, 10800],
    ['snorkel',        0, 125, 2250],
    ['bull-sharks',    2, 250, 4500],
];
foreach ($menu as [$slug, $dives, $usd, $mxn]) {
    $r = kay_quote(['product' => $slug, 'option' => $dives, 'divers' => 1] + $base);
    check("menu price $slug ($dives) in USD", $r['total_usd'], $usd);
    check("menu price $slug ($dives) in MXN", $r['total_mxn'], $mxn);
}

echo "\nThe bull sharks are cheaper per person from two divers\n";
$shark = ['product' => 'bull-sharks', 'option' => 2] + $base;
check('alone: $250',              kay_quote(['divers' => 1] + $shark)['total_usd'], 250);
check('alone, in pesos',          kay_quote(['divers' => 1] + $shark)['total_mxn'], 4500);
check('two divers: $220 each',    kay_quote(['divers' => 2] + $shark)['total_usd'], 440);
check('two divers, in pesos',     kay_quote(['divers' => 2] + $shark)['total_mxn'], 3960 * 2);
check('four divers: $220 each',   kay_quote(['divers' => 4] + $shark)['total_usd'], 880);
check('the group rate is only the sharks\'',
      kay_quote(['divers' => 2] + $base)['total_usd'], 440);

echo "\nThree dives in three different cenotes have their own price\n";
$three = ['product' => 'cenote-diving', 'option' => 3, 'divers' => 1, 'pickup' => 'meeting-point'] + $base;
check('Dos Ojos twice and one more: $220', kay_quote(['sites' => ['dos-ojos', 'dos-ojos', 'angelita']] + $three)['total_usd'], 220);
check('three different cenotes: $270',     kay_quote(['sites' => ['car-wash', 'el-pit', 'angelita']] + $three)['total_usd'], 270);
check('in pesos, at 18',                   kay_quote(['sites' => ['car-wash', 'el-pit', 'angelita']] + $three)['total_mxn'], 4860);
check('read the same from the database',   kay_quote(['sites' => 'car-wash,el-pit,angelita'] + $three)['total_usd'], 270);
check('no cenotes yet: the usual price',   kay_quote($three)['total_usd'], 220);
check('a cenote it does not dive is not the option',
      kay_quote(['sites' => ['gran-cenote', 'el-pit', 'angelita']] + $three)['total_usd'], 220);
check('two dives in two cenotes stay $170',
      kay_quote(['option' => 2, 'sites' => ['car-wash', 'el-pit']] + $three)['total_usd'], 170);

echo "\nTwo days of diving or more: $20 (360 MXN) less per person each dive day\n";
check('two dive days are multi-day',        kay_is_multi_day(['cenote-diving', 'reef-cenote']), true);
check('one is not',                          kay_is_multi_day(['cenote-diving']), false);
check('a course does not count as a dive day', kay_is_multi_day(['cenote-diving', 'open-water']), false);
check('the same dive twice counts',          kay_is_multi_day(['cenote-diving', 'cenote-diving']), true);
$md = ['divers' => 1, 'pickup' => 'meeting-point', 'multiDay' => true] + $base;
check('2 cenote dives: $150',      kay_quote(['product' => 'cenote-diving', 'option' => 2] + $md)['total_usd'], 150);
check('...2,700 pesos',            kay_quote(['product' => 'cenote-diving', 'option' => 2] + $md)['total_mxn'], 2700);
check('3 cenote dives: $200',      kay_quote(['product' => 'cenote-diving', 'option' => 3] + $md)['total_usd'], 200);
check('...3,600 pesos',            kay_quote(['product' => 'cenote-diving', 'option' => 3] + $md)['total_mxn'], 3600);
check('3 different cenotes: $250', kay_quote(['product' => 'cenote-diving', 'option' => 3,
                                              'sites' => ['car-wash', 'el-pit', 'angelita']] + $md)['total_usd'], 250);
check('...4,500 pesos',            kay_quote(['product' => 'cenote-diving', 'option' => 3,
                                              'sites' => ['car-wash', 'el-pit', 'angelita']] + $md)['total_mxn'], 4500);
check('every dive: reef & cenote $150', kay_quote(['product' => 'reef-cenote', 'option' => 2] + $md)['total_usd'], 150);
check('discover scuba, one dive $120',  kay_quote(['product' => 'discover-scuba', 'option' => 1] + $md)['total_usd'], 120);
check('bull sharks alone $230',         kay_quote(['product' => 'bull-sharks', 'option' => 2] + $md)['total_usd'], 230);
check('bull sharks in a group $200 each',
      kay_quote(['product' => 'bull-sharks', 'option' => 2, 'divers' => 2] + $md)['total_usd'], 400);
check('per person: two divers save $40', kay_quote(['product' => 'cenote-diving', 'option' => 2, 'divers' => 2] + $md)['total_usd'], 300);
check('pickup is not discounted',        kay_quote(['product' => 'cenote-diving', 'option' => 2, 'pickup' => 'outside-town'] + $md)['total_usd'], 170);
check('nor a course',                    kay_quote(['product' => 'open-water', 'option' => 5] + $md)['total_usd'], 600);
check('nor the snorkel tour',            kay_quote(['product' => 'snorkel', 'option' => 0] + $md)['total_usd'], 125);
check('without it, the usual price',     kay_quote(['product' => 'cenote-diving', 'option' => 2, 'multiDay' => false] + $md)['total_usd'], 170);

// A hostile payload carrying its own total changes nothing.
$tampered = kay_quote($base + ['total_usd' => 1, 'price' => 1, 'priceMxn' => 1, 'deposit_usd' => 0]);
check('a client-supplied total is ignored',      $tampered['total_usd'], 660);
check('nor can the peso price be sent from the browser', $tampered['total_mxn'], 11880);

// Unknown product, or a size that product is not sold in, is refused.
check('unknown product refused',  kay_quote(['product' => 'free-dive', 'option' => 2] + $base), null);
check('unsold size refused',      kay_quote(['product' => 'reef-cenote', 'option' => 1] + $base), null);
check('snorkel with dives refused', kay_quote(['product' => 'snorkel', 'option' => 4] + $base), null);

// Diver count is clamped, so 0 or 9999 cannot distort the charge.
check('divers clamp low',  kay_quote(['divers' => 0] + $base)['total_usd'],
                           kay_quote(['divers' => 1] + $base)['total_usd']);
check('divers clamp high', kay_quote(['divers' => 9999] + $base)['total_usd'],
                           kay_quote(['divers' => 8] + $base)['total_usd']);

echo "\nDepths match what Kay confirmed\n";
check('discover scuba is 7 m, not 9',  kay_find_product('discover-scuba')['maxDepthM'], 7);
// 30, not 38. Angelita bottoms out around 57 m and El Pit at 119, but Kay
// plans both dives to 30: the deeper water is shown to a diver in person,
// not sold on a page. These two said 38 because the catalogue did.
check('the deep cenotes are dived to 30 m', kay_find_product('cenote-diving')['maxDepthM'], 30);
check('and nothing we sell goes deeper',    kay_catalogue()['maxDepthM'], 30);
// Dos Ojos takes snorkellers — with a life jacket, since the park changed
// its rules. The catalogue said it did not.
$dosOjos = array_values(array_filter(kay_cenotes(), static fn($c) => $c['slug'] === 'dos-ojos'))[0];
check('Dos Ojos is open to snorkellers', $dosOjos['snorkel'], true);

echo "\nValidation refuses a past date and a malformed email\n";
$ok = ['product' => 'reef-cenote', 'option' => 2, 'date' => '2099-01-01', 'cert' => 'OW',
       'divers' => 2, 'pickup' => 'meeting-point', 'name' => 'Ana', 'email' => 'a@b.co', 'locale' => 'en'];
check('a good payload passes', kay_validate($ok), null);
check('malformed email',       kay_validate(['email' => 'nope'] + $ok), 'email');
check('empty name',            kay_validate(['name' => ''] + $ok), 'name');
check('nonsense date',         kay_validate(['date' => '2099-13-45'] + $ok), 'date');
check('past date',             kay_validate(['date' => '2000-01-01'] + $ok), 'date-past');
// The payment choice, validated rather than silently absorbed.
check('an unknown way to pay is refused', kay_validate(['pay' => 'todo'] + $ok), 'pay');
check('deposit is accepted',              kay_validate(['pay' => 'deposit'] + $ok), null);
check('full is accepted',                 kay_validate(['pay' => 'full'] + $ok), null);
check('and absent means deposit',         kay_validate($ok), null);

echo "\nA seasonal dive cannot be booked out of season\n";
// The bull sharks are off Playa del Carmen from November to March. The window
// wraps the year end, so it is a union of months, not a range — a July date
// must be refused and a January one accepted.
$shark = ['product' => 'bull-sharks', 'option' => 2, 'cert' => 'Advanced', 'divers' => 2,
          'pickup' => 'meeting-point', 'name' => 'Ana', 'email' => 'a@b.co', 'locale' => 'en'];
check('July is refused',      kay_validate(['date' => '2099-07-15'] + $shark), 'out-of-season');
check('October is refused',   kay_validate(['date' => '2099-10-31'] + $shark), 'out-of-season');
check('November is fine',     kay_validate(['date' => '2099-11-01'] + $shark), null);
check('December is fine',     kay_validate(['date' => '2099-12-20'] + $shark), null);
check('January is fine',      kay_validate(['date' => '2099-01-10'] + $shark), null);
check('March is fine',        kay_validate(['date' => '2099-03-31'] + $shark), null);
check('April is refused',     kay_validate(['date' => '2099-04-01'] + $shark), 'out-of-season');
// Everything else is sold all year and must not pick up the restriction.
check('a cenote dive in July is fine',
      kay_validate(['date' => '2099-07-15', 'product' => 'cenote-diving', 'option' => 2,
                    'sites' => ['car-wash', 'dreamgate']] + $shark), null);

echo "\nEach dive has its cenote, by Kay's rule\n";
$cd = kay_find_product('cenote-diving');
$cdChoices = array_keys(kay_site_choices($cd));
check('cenote diving picks from the guide',   in_array('dos-ojos', $cdChoices, true) && in_array('angelita', $cdChoices, true), true);
// Casa Cenote was excluded here until Kay asked for it to be an option on
// the cenote trips as well as the courses. One line in content/cenotes.json
// drives both this list and the server's validation of what was picked.
check('and from Casa Cenote too',             in_array('casa-cenote', $cdChoices, true), true);
check('Discover Scuba has nothing to pick',   kay_site_choices(kay_find_product('discover-scuba')), []);
check('nor the sharks, out at sea',           kay_site_choices(kay_find_product('bull-sharks')), []);
$sitesFor = static fn(int $dives, $sites): ?string =>
    kay_validate(['product' => 'cenote-diving', 'option' => $dives, 'sites' => $sites] + $shark + ['date' => '2099-07-15']);
check('two dives, two cenotes',               $sitesFor(2, ['car-wash', 'angelita']), null);
check('or the same one twice',                $sitesFor(2, ['angelita', 'angelita']), null);
check('two dives with one cenote is refused', $sitesFor(2, ['angelita']), 'sites');
check('none at all is refused',               $sitesFor(2, null), 'sites');
// Every cenote in the guide is now a cenote-diving site, so the one that
// must still be refused is a cenote the site knows of but Kay does not dive:
// Gran Cenote is in the visitor list, never in the guide.
check('a cenote it does not dive is refused', $sitesFor(2, ['gran-cenote', 'angelita']), 'sites');
check('three dives: Dos Ojos twice, then one more', $sitesFor(3, ['dos-ojos', 'dos-ojos', 'angelita']), null);
check('or three different cenotes, its own option', $sitesFor(3, ['car-wash', 'el-pit', 'angelita']), null);
check('but not a cenote twice outside the rule', $sitesFor(3, ['car-wash', 'car-wash', 'angelita']), 'sites');
check('nor Dos Ojos three times',             $sitesFor(3, ['dos-ojos', 'dos-ojos', 'dos-ojos']), 'sites');
check('nor Dos Ojos last',                    $sitesFor(3, ['angelita', 'dos-ojos', 'dos-ojos']), 'sites');
check('one dive at Casa Cenote needs no pick',
      kay_validate(['product' => 'discover-scuba', 'option' => 1] + $shark + ['date' => '2099-07-15']), null);
check('the sites read in dive order',         kay_sites_label('dos-ojos,dos-ojos,angelita'), 'Dos Ojos ×2 · Angelita');
check('no sites, no label',                   kay_sites_label(''), '');

echo "\nMercado Pago's own page names the dive, never the slug\n";
// It showed "discover-scuba" to someone about to enter a card.
$item = kay_checkout_item(kay_quote($base), 'en');
check('the product is named',      str_contains($item[0], 'Cenote Diving'), true);
check('the slug does not leak',    str_contains($item[0], 'cenote-diving'), false);
check('the party size is there',   str_contains($item[0], '3 divers'), true);
$solo = kay_checkout_item(kay_quote(['divers' => 1] + $base), 'en');
check('one diver reads as one',    str_contains($solo[0], '1 diver'), true);
// Whoever booked in Spanish pays on a Spanish page.
$es = kay_checkout_item(kay_quote($base), 'es');
check('es names it in Spanish',    str_contains($es[0], 'Buceo en Cenotes'), true);
check('es counts in Spanish',      str_contains($es[0], 'buzos'), true);
$fr = kay_checkout_item(kay_quote($base), 'fr');
check('fr names it in French',     str_contains($fr[0], 'Plongée'), true);
// The deposit line carries the real rate, not a number typed twice.
check('the description states the rate',
      str_contains($item[1], (string) (int) round(kay_deposit_rate() * 100) . '%'), true);

echo "\nThe schema follows the code, and applying it twice changes nothing\n";
$db = kay_db();
kay_migrate($db);
check('the database is at the latest version', kay_schema_version($db), max(array_keys(kay_migrations())));
check('a second run has nothing to do',        kay_migrate($db), []);
$columns = array_column($db->query('SHOW COLUMNS FROM bookings')->fetchAll(), 'Type', 'Field');
check('bookings know about manual confirmation', str_contains($columns['status'], "'confirmed'"), true);
check('bookings can point at a customer',        isset($columns['customer_id']), true);
check('schema.sql still splits into one statement', count(kay_sql_statements((string) file_get_contents(__DIR__ . '/../schema.sql'))), 1);

echo "\nA booking settles exactly once, however often the webhook fires\n";
$id = '11111111-2222-4333-8444-555555555555';
$seed = static function (string $status = 'pending') use ($db, $id): void {
    $db->prepare('DELETE FROM bookings WHERE id = ?')->execute([$id]);
    $db->prepare(
        'INSERT INTO bookings (id, product, dives, dive_date, divers, pickup, start_slot,
                               name, email, total_usd_cents, total_mxn_cents,
                               deposit_usd_cents, deposit_mxn_cents, status)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([$id, 'cenote-diving', 3, '2099-12-01', 3, 'tulum-town', '0830',
                'Test', 't@example.com', 77000, 1232000, 23100, 369600, $status]);
};
// The webhook's own statement, not a copy of it: an earlier version of this
// test re-typed the SQL, and would have kept passing whatever the webhook did.
$settle = static fn(string $status, string $payment = 'PAY-1'): int => kay_settle_payment($db, $id, $status, $payment);

$seed();
check('first notification settles it', $settle('paid'), 1);
check('a retry is a no-op',            $settle('paid'), 0);
check('and stays a no-op',             $settle('paid'), 0);
check('a replayed rejection cannot un-pay it', $settle('cancelled'), 0);

$row = $db->query("SELECT status, payment_id FROM bookings WHERE id = '$id'")->fetch();
check('status is paid',       $row['status'], 'paid');
check('payment id recorded',  $row['payment_id'], 'PAY-1');

echo "\nSeveral days are paid together, by the first day's reference\n";
$tripIds = ['aaaaaaaa-0000-4000-8000-000000000001', 'aaaaaaaa-0000-4000-8000-000000000002', 'aaaaaaaa-0000-4000-8000-000000000003'];
$db->prepare('DELETE FROM bookings WHERE id IN (?,?,?)')->execute($tripIds);
foreach ($tripIds as $n => $tid) {
    $db->prepare(
        "INSERT INTO bookings (id, product, dives, dive_date, divers, pickup, start_slot, name, email,
                               total_usd_cents, total_mxn_cents, deposit_usd_cents, deposit_mxn_cents, status, trip)
         VALUES (?, 'cenote-diving', 2, ?, 2, 'meeting-point', '0800', 'Trip', 'trip@example.com',
                 30000, 540000, 9000, 162000, 'pending', ?)"
    )->execute([$tid, '2099-12-0' . (3 - $n), $tripIds[0]]);
}
check('the trip column is there',          kay_trip_ready($db), true);
check('every day of the booking is found, in date order',
      array_column(kay_trip_rows($db, $tripIds[0]), 'id'), array_reverse($tripIds));
check('from any of its days',              count(kay_trip_rows($db, $tripIds[2])), 3);
check('one payment settles every day',     kay_settle_payment($db, $tripIds[0], 'paid', 'PAY-TRIP'), 3);
check('and only once',                     kay_settle_payment($db, $tripIds[0], 'paid', 'PAY-TRIP'), 0);
check('a single day is its own booking',   count(kay_trip_rows($db, $id)), 1);
$tripMail = kay_booking_emails(['trip_day' => 2, 'trip_days' => 3, 'locale' => 'es'] + kay_trip_rows($db, $tripIds[0])[1]);
check('each email says which day it is',   str_contains($tripMail['diver']['html'], 'Día 2 de 3'), true);
check('and that the discount is in it',    str_contains($tripMail['diver']['text'], 'descuento por varios días incluido'), true);
check('the shop sees it too',              str_contains($tripMail['shop']['html'], 'Día 2 de 3'), true);
check('a single day says nothing of it',
      str_contains(kay_booking_emails(kay_trip_rows($db, $id)[0])['diver']['html'], 'Day 1 of'), false);
$db->prepare('DELETE FROM bookings WHERE id IN (?,?,?)')->execute($tripIds);

echo "\nA payment that arrives after the booking left 'pending' is never lost\n";
// A card refused, then a second card on the same checkout: the refusal moves
// the booking to cancelled first, and the approval used to find nothing.
$seed();
check('the refusal cancels it',            $settle('cancelled', 'PAY-A'), 1);
check('the retry that succeeds lands',     $settle('paid', 'PAY-B'), 1);
$row = $db->query("SELECT status, payment_id, paid_at FROM bookings WHERE id = '$id'")->fetch();
check('it is paid, with the second payment', [$row['status'], $row['payment_id']], ['paid', 'PAY-B']);
check('and has a paid date', $row['paid_at'] !== null, true);
// Kay confirmed it by hand while an OXXO payment was still pending.
$seed('confirmed');
check('a manual confirmation still takes the payment', $settle('paid'), 1);
// Refunded is final.
$seed('refunded');
check('a refunded booking is not paid again', $settle('paid'), 0);
// Completed means paid already, by one route or another.
$seed('completed');
check('nor is a completed one',               $settle('paid'), 0);
$db->prepare('DELETE FROM bookings WHERE id = ?')->execute([$id]);

echo "\nWebhook signatures reject anything not signed with our secret\n";
$sign = static function (string $id, string $rid, string $ts, string $key = 'test-secret'): string {
    return hash_hmac('sha256', "id:$id;request-id:$rid;ts:$ts;", $key);
};
// Mercado Pago timestamps notifications in MILLISECONDS. The earlier version
// of this test signed with seconds on both sides, so it confirmed my own
// arithmetic rather than Mercado Pago's — and passed while every real
// notification would have been refused as fifty-five thousand years old.
$nowMs  = (string) (time() * 1000);
$nowSec = (string) time();
$_SERVER['HTTP_X_REQUEST_ID'] = 'REQ-1';

$_SERVER['HTTP_X_SIGNATURE'] = "ts=$nowMs,v1=" . $sign('PAY-1', 'REQ-1', $nowMs);
check('a notification timestamped in ms passes', kay_mp_signature_valid('PAY-1'), true);

$_SERVER['HTTP_X_SIGNATURE'] = "ts=$nowSec,v1=" . $sign('PAY-1', 'REQ-1', $nowSec);
check('...and one in seconds still does',        kay_mp_signature_valid('PAY-1'), true);

$oldMs = (string) ((time() - 3600) * 1000);
$_SERVER['HTTP_X_SIGNATURE'] = "ts=$oldMs,v1=" . $sign('PAY-1', 'REQ-1', $oldMs);
check('an hour-old one in ms is still refused',  kay_mp_signature_valid('PAY-1'), false);

$now = $nowMs;
$_SERVER['HTTP_X_SIGNATURE'] = "ts=$now,v1=" . $sign('PAY-1', 'REQ-1', $now);
check('a correctly signed notification passes', kay_mp_signature_valid('PAY-1'), true);
check('a different payment id fails',           kay_mp_signature_valid('PAY-2'), false);

$_SERVER['HTTP_X_SIGNATURE'] = "ts=$now,v1=" . $sign('PAY-1', 'REQ-1', $now, 'guessed');
check('a wrong secret fails',                   kay_mp_signature_valid('PAY-1'), false);

$old = (string) (time() - 3600);
$_SERVER['HTTP_X_SIGNATURE'] = "ts=$old,v1=" . $sign('PAY-1', 'REQ-1', $old);
check('an hour-old notification is refused',    kay_mp_signature_valid('PAY-1'), false);

$_SERVER['HTTP_X_SIGNATURE'] = '';
check('an unsigned notification is refused',    kay_mp_signature_valid('PAY-1'), false);

// Mercado Pago signs over the fields it actually sent, and its own
// documentation says to leave out a part that is absent. A notification with
// no x-request-id used to be refused, which would strand a paid booking at
// pending for ever while Mercado Pago retried into a 401.
$_SERVER['HTTP_X_REQUEST_ID'] = '';
$bare = static fn(string $id, string $ts, string $key = 'test-secret'): string
    => hash_hmac('sha256', "id:$id;ts:$ts;", $key);
$_SERVER['HTTP_X_SIGNATURE'] = "ts=$nowMs,v1=" . $bare('PAY-1', $nowMs);
check('one signed without a request id passes', kay_mp_signature_valid('PAY-1'), true);
$_SERVER['HTTP_X_SIGNATURE'] = "ts=$nowMs,v1=" . $bare('PAY-1', $nowMs, 'guessed');
check('...but still not with a wrong secret',   kay_mp_signature_valid('PAY-1'), false);
// The empty request id must not become a wildcard: the manifest with the
// header in it is still the one that has to match when the header is there.
$_SERVER['HTTP_X_REQUEST_ID'] = 'REQ-1';
check('a bare signature fails once a request id is sent', kay_mp_signature_valid('PAY-1'), false);

$why = null;
$_SERVER['HTTP_X_SIGNATURE'] = '';
kay_mp_signature_valid('PAY-1', $why);
check('a refusal says it was unsigned', str_contains((string) $why, 'no x-signature'), true);
$_SERVER['HTTP_X_SIGNATURE'] = "ts=$nowMs,v1=" . $sign('PAY-1', 'REQ-1', $nowMs, 'guessed');
kay_mp_signature_valid('PAY-1', $why);
check('and a wrong secret says so',     str_contains((string) $why, 'secret'), true);
$_SERVER['HTTP_X_SIGNATURE'] = "ts=$nowMs,v1=" . $sign('PAY-1', 'REQ-1', $nowMs);
kay_mp_signature_valid('PAY-1', $why);
check('a notification that passes has no reason', $why, null);

echo "\nA notification is read whatever shape Mercado Pago sends it in\n";
// PHP rewrites dots in parameter NAMES to underscores, so ?data.id=1 can only
// ever be read as $_GET['data_id'] — the obvious lookup is always empty, and
// with it the webhook refused every notification that carried the id only in
// the query string.
$_GET = [];
check('from the body',              kay_mp_notification_id(['data' => ['id' => '77']]), '77');
$_GET = ['data_id' => '88'];
check('from the query, as PHP mangles it', kay_mp_notification_id([]), '88');
$_GET = ['topic' => 'payment', 'id' => '99'];
check('from a legacy IPN call',     kay_mp_notification_id([]), '99');
check('and its topic reads as the type', kay_mp_notification_type([]), 'payment');
$_GET = [];
check('a webhook v2 type',          kay_mp_notification_type(['type' => 'payment']), 'payment');
check('merchant_order is not a payment', kay_mp_notification_type(['type' => 'merchant_order']), 'merchant_order');
check('nothing at all reads as nothing', kay_mp_notification_id([]), '');
check('and as no type',             kay_mp_notification_type([]), '');

echo "\nEvery call Mercado Pago makes is on the record, refusals included\n";
$db->exec('DELETE FROM webhook_log');
$_SERVER['HTTP_X_SIGNATURE'] = 'ts=1,v1=nope';
kay_mp_log_call('PAY-9', null, 'bad-signature', 'v1 does not match');
kay_mp_log_call('PAY-9', $id, 'settled', 'paid');
// Anyone can post at a public URL. Only Mercado Pago can sign.
$_SERVER['HTTP_X_SIGNATURE'] = '';
kay_mp_log_call('1', null, 'bad-signature', 'no x-signature header');
$calls = kay_webhook_log($db, 10);
check('the newest call comes first',   $calls[0]['outcome'], 'bad-signature');
check('and is marked unsigned',        (int) $calls[0]['signed'], 0);
check('the settlement carries its booking', $calls[1]['booking_id'], $id);
check('a signed refusal is kept too',  $calls[2]['outcome'], 'bad-signature');
check('and says it was signed',        (int) $calls[2]['signed'], 1);
$hook = kay_webhook_health($db);
check('every call counted',            $hook['calls_30d'], 3);
check('two of them from Mercado Pago', $hook['from_mp_30d'], 2);
check('the stranger counted apart',    $hook['unsigned_30d'], 1);
// The one that matters: an unsigned call from anyone must never be read as
// Mercado Pago calling with a secret that does not match, or whoever reads
// the page goes and changes a key that was never wrong.
check('and never as a wrong secret',   $hook['wrong_secret_30d'], 1);
check('one booking settled',           $hook['settled_30d'], 1);
check('the last settlement is found',  $hook['last_settled']['payment_id'], 'PAY-9');

echo "\nThe confirmation says what was actually booked\n";

// A settled booking exactly as the webhook reads it back out of MySQL.
$row = [
    'id'                => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
    'product'           => 'cenote-diving',
    'dives'             => 3,
    'dive_date'         => '2099-12-01',
    'divers'            => 3,
    'certification'     => 'Advanced Open Water',
    'pickup'            => 'tulum-town',
    'start_slot'        => '0830',
    'start_note'        => '',
    'name'              => 'Ana Ruiz',
    'email'             => 'ana@example.com',
    'locale'            => 'en',
    // Catalogue figures as they stood when the row was written: 3 cenote dives x 3 divers (4,000 MXN / $250
    // each) plus the Tulum-town pickup, deposit at 30%.
    'total_usd_cents'   => 77000,
    'total_mxn_cents'   => 1232000,
    'deposit_usd_cents' => 23100,
    'deposit_mxn_cents' => 369600,
];
$mail  = kay_booking_emails($row);
$diver = $mail['diver'];
$shop  = $mail['shop'];

check('it goes to the diver',            $diver['to'], 'ana@example.com');
check('a reply reaches the shop',        $diver['replyTo'], 'contact@kaydiving.com');
check('the shop copy goes to the shop',  $shop['to'], 'contact@kaydiving.com');
check('Kay replies straight to the diver', $shop['replyTo'], 'ana@example.com');

// The subject carries a date a human can read, not 2099-12-01.
check('the subject names the day', str_contains($diver['subject'], 'Tuesday 1 December 2099'), true);
check('the shop subject sorts by date', str_starts_with($shop['subject'], 'PAID · 2099-12-01'), true);

// The product is named from messages/, never left as a slug.
check('it names the product, not the slug', str_contains($diver['html'], 'Cenote Diving'), true);
check('no slug leaks into the email',       str_contains($diver['html'], 'cenote-diving'), false);
check('it counts the dives',                str_contains($diver['html'], '3 dives'), true);

// Money comes from the stored row, and the figures agree in both currencies.
check('the total is shown in pesos',   str_contains($diver['html'], '$12,320 MXN'), true);
check('and in dollars beside it',      str_contains($diver['html'], '$770 USD'), true);
// The card was debited in pesos, so that is the only figure called "paid" —
// quoting a dollar deposit nobody was charged is how a diver disputes a charge.
check('the deposit is shown as charged', str_contains($diver['html'], '$3,696 MXN'), true);
check('no dollar deposit is claimed',    str_contains($diver['html'], '$231 USD'), false);
check('the balance is total minus deposit', str_contains($diver['html'], '$8,624 MXN'), true);
check('the balance is also in dollars',     str_contains($diver['html'], '$539 USD'), true);

// Kay's day sheet carries the same two figures, so the till matches the email.
check('the shop sees what was charged', str_contains($shop['html'], '$3,696 MXN'), true);
check('and what is still owed',         str_contains($shop['html'], '$8,624 MXN'), true);

// A row written before the peso column existed must still produce an email.
$legacy = kay_booking_emails(['total_mxn_cents' => 0] + $row);
check('an old row falls back to dollars', str_contains($legacy['diver']['html'], '$770 USD'), true);

// The pickup the diver paid for is the pickup the email names.
check('the pickup is named',     str_contains($diver['html'], 'Anywhere in Tulum town'), true);
check('and that it costs nothing', str_contains($diver['html'], 'Included'), true);
check('the departure is shown',  str_contains($diver['html'], '08:30 – 13:30'), true);
check('the reference travels',   str_contains($diver['html'], $row['id']), true);
check('the plain-text part is not empty', strlen($diver['text']) > 200, true);

// A diver who asked for another time gets told it is not confirmed yet.
$other = kay_booking_emails(['start_slot' => 'other', 'start_note' => 'around 11am'] + $row);
check('an unfixed time is flagged', str_contains($other['diver']['html'], 'Time to be confirmed'), true);
check('their own words are kept',   str_contains($other['diver']['html'], 'around 11am'), true);

// The snorkel tour has no dives to count.
$snorkel = kay_booking_emails(['product' => 'snorkel', 'dives' => 0] + $row);
check('a half day is not "0 dives"', str_contains($snorkel['diver']['html'], 'Half day'), true);
check('and it names the tour',       str_contains($snorkel['diver']['html'], 'Snorkel tour'), true);

// One diver reads as one diver.
$solo = kay_booking_emails(['divers' => 1] + $row);
check('singular for one diver', str_contains($solo['diver']['html'], '1 diver<'), true);

// Nothing a stranger typed into the booking form reaches the inbox as markup.
$hostile = kay_booking_emails([
    'name' => '<script>alert(1)</script>',
    'certification' => '"><img src=x onerror=alert(1)>',
] + $row);
check('a script tag in the name is escaped',
      str_contains($hostile['diver']['html'], '<script>'), false);
check('it survives as text',
      str_contains($hostile['diver']['html'], '&lt;script&gt;'), true);
check('and in the shop copy too',
      str_contains($hostile['shop']['html'], '<script>'), false);
// The handler name survives as visible text, which is harmless; what must
// not survive is the tag and the quote that would have opened an attribute.
check('the injected tag is escaped',
      str_contains($hostile['diver']['html'], '<img'), false);
check('the quote that would break out is escaped',
      str_contains($hostile['diver']['html'], '&quot;&gt;&lt;img'), true);

// A locale we never shipped must not cost someone their confirmation.
$odd = kay_booking_emails(['locale' => 'de'] + $row);
check('an unknown locale falls back to English',
      str_contains($odd['diver']['subject'], 'Your dive is booked'), true);

// Every locale renders, so a Spanish booking is not a fatal error.
foreach (['en', 'es', 'fr'] as $locale) {
    $one = kay_booking_emails(['locale' => $locale] + $row);
    check("$locale renders", strlen($one['diver']['html']) > 1000, true);
}

echo "\nEach provider gets the request shape it actually expects\n";

$fake = ['mail_api_key' => 'KEY', 'mail_from' => 'contact@kaydiving.com',
         'mail_from_name' => 'Kay Diving Tulum'];

[$headers, $body] = kay_mail_payload('resend', $diver, $fake);
check('resend authorises with a bearer token', $headers[0], 'Authorization: Bearer KEY');
check('resend takes the sender as one string', $body['from'], 'Kay Diving Tulum <contact@kaydiving.com>');
check('resend takes recipients as a list',     $body['to'], ['ana@example.com']);
check('resend spells it reply_to',             $body['reply_to'], 'contact@kaydiving.com');
check('resend spells the body html',           isset($body['html'], $body['text']), true);

// What a key pasted out of a dashboard actually looks like by the time it
// reaches a config file.
[$headers] = kay_mail_payload('resend', $diver, ['mail_api_key' => "  KEY\n"] + $fake);
check('a pasted key loses its whitespace',    $headers[0], 'Authorization: Bearer KEY');

[$headers, $body] = kay_mail_payload('brevo', $diver, $fake);
check('brevo authorises with its own header',  $headers[0], 'api-key: KEY');
check('brevo takes the sender as a pair',      $body['sender'],
      ['name' => 'Kay Diving Tulum', 'email' => 'contact@kaydiving.com']);
check('brevo names the recipient',             $body['to'][0]['name'], 'Ana Ruiz');
check('brevo spells it htmlContent',           isset($body['htmlContent'], $body['textContent']), true);

echo "\nMail is off until it is configured, and says so rather than failing\n";
$db->exec('DELETE FROM mail_log');
check('nothing is sent while unconfigured', kay_send_email($diver), false);

// The whole point of the log: a diver saying "nothing arrived" used to be
// answerable only from the hosting's error log, which nobody running a dive
// shop is going to read.
$logged = kay_mail_log($db, 5);
check('the attempt is on the record',  count($logged), 1);
check('it is marked as not sent',      (int) $logged[0]['ok'], 0);
check('and says why, in one line',     str_contains((string) $logged[0]['error'], 'mail_provider'), true);
check('the recipient is kept',         $logged[0]['recipient'], 'ana@example.com');
check('with no booking of its own',    $logged[0]['booking_id'], null);

kay_send_email($diver, ['booking' => $id, 'kind' => 'diver']);
$mine = kay_mail_log($db, 5, $id);
check('a send ties to its booking',    count($mine), 1);
check('and knows what it was',         $mine[0]['kind'], 'diver');
check('a different booking has none',  kay_mail_log($db, 5, 'no-such-booking'), []);

$health = kay_mail_health($db);
check('email is reported as not ready', $health['ready'], false);
check('the provider is named',          $health['provider'], 'off');
check('and the failures counted',       $health['failed_30d'], 2);
check('with nothing sent',              $health['sent_30d'], 0);
check('the last refusal is to hand',    $health['last_fail']['recipient'], 'ana@example.com');
check('and there is no last success',   $health['last_ok'], null);
check('so it reads as failing',         $health['failing'], true);
// Enough to tell a wrong paste from a file that was never saved, and no more.
check('no key, no fingerprint',         $health['key_mark'], '');
check('and nothing odd to report',      $health['key_odd'], false);

echo "\nWhat the provider answered is kept in the words it used\n";
check('resend hands back a message id', kay_mail_ref('{"id":"re_12345"}'), 're_12345');
check('brevo spells it messageId',      kay_mail_ref('{"messageId":"<a@b>"}'), '<a@b>');
check('nothing usable is nothing',      kay_mail_ref('not json at all'), '');
// The one a half-configured domain actually produces.
check('a refusal keeps its reason',
      kay_mail_reason('{"statusCode":403,"message":"The kaydiving.com domain is not verified"}'),
      'The kaydiving.com domain is not verified');
check('a validation error too',  kay_mail_reason('{"name":"validation_error"}'), 'validation_error');
check('and plain text survives', kay_mail_reason('Service Unavailable'), 'Service Unavailable');


echo "\nThe admin lets in the right password, and nobody who keeps guessing\n";
// A TEST-NET address, so the throttle never counts anyone real.
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$adminEmail = 'test-admin-' . bin2hex(random_bytes(3)) . '@example.test';
$cleanAuth = static function () use ($db, $adminEmail): void {
    $db->prepare('DELETE FROM admin_login_attempts WHERE ip_hash = ? OR email = ?')->execute([kay_ip_hash(), $adminEmail]);
};
$cleanAuth();
$adminId = kay_admin_create($db, strtoupper($adminEmail), 'Test Admin', 'correct horse battery');
check('the email is stored lower-case',   $db->query("SELECT email FROM admin_users WHERE id = $adminId")->fetchColumn(), $adminEmail);
check('the password is never stored',     str_contains((string) $db->query("SELECT password_hash FROM admin_users WHERE id = $adminId")->fetchColumn(), 'horse'), false);
check('the right password signs in',      kay_login_check($db, $adminEmail, 'correct horse battery')['ok'], true);
check('whatever the case of the email',   kay_login_check($db, strtoupper($adminEmail), 'correct horse battery')['ok'], true);
check('a wrong password does not',        kay_login_check($db, $adminEmail, 'wrong')['error'] ?? null, 'invalid');
check('an unknown account says the same', kay_login_check($db, 'nobody@example.test', 'wrong')['error'] ?? null, 'invalid');
for ($i = 0; $i < 4; $i++) {
    kay_login_check($db, $adminEmail, 'wrong');
}
check('five misses lock the account for a while',
      kay_login_check($db, $adminEmail, 'correct horse battery')['error'] ?? null, 'throttled');
$cleanAuth();
check('a short password is refused', kay_password_problem('short') !== null, true);
check('the email as password is refused', kay_password_problem($adminEmail . 'x', $adminEmail . 'x') !== null, true);
check('a long one is fine',          kay_password_problem('a perfectly long one'), null);
check('the setup phrase needs 20 characters to exist', mb_strlen((string) kay_setup_token()) === 0 || mb_strlen((string) kay_setup_token()) >= 20, true);

echo "\nThe setup phrase is read from a text file an FTP client can upload\n";
$phraseFile = tempnam(sys_get_temp_dir(), 'kay');
// What Windows Notepad writes: a byte order mark, the phrase, a line break.
file_put_contents($phraseFile, "\xEF\xBB\xBFle mérou de Casa Cenote nage à 8 m\r\n\r\n");
check('the phrase is exactly what was typed', kay_setup_token_from_file($phraseFile), 'le mérou de Casa Cenote nage à 8 m');
unlink($phraseFile);
check('no file, no phrase',                   kay_setup_token_from_file($phraseFile), '');
check('it lives beside kay-config.php, above the web root',
      realpath(dirname(kay_setup_token_path())), realpath(__DIR__ . '/../../..'));
check('under the name it was given',
      basename(kay_setup_token_path()), is_file(__DIR__ . '/../../../kay-admin-token.txt.txt') ? 'kay-admin-token.txt.txt' : 'kay-admin-token.txt');

echo "\nA session is a random cookie whose hash alone is stored\n";
$token = kay_session_open($db, $adminId);
check('the token is 32 random bytes', (bool) preg_match('/^[a-f0-9]{64}$/', $token), true);
check('the database holds only its hash',
      (int) $db->query("SELECT COUNT(*) FROM admin_sessions WHERE token_hash = '" . hash('sha256', $token) . "'")->fetchColumn(), 1);
check('nor the token itself',
      (int) $db->query("SELECT COUNT(*) FROM admin_sessions WHERE token_hash = '$token'")->fetchColumn(), 0);
$_COOKIE[KAY_ADMIN_COOKIE] = $token;
$me = kay_current_admin($db);
check('the cookie signs the admin in', $me['id'] ?? null, $adminId);
$_COOKIE[KAY_ADMIN_COOKIE] = str_repeat('a', 64);
check('a made-up cookie does not', kay_current_admin($db), null);
$_COOKIE[KAY_ADMIN_COOKIE] = "' OR 1=1 --";
check('nor does SQL in the cookie', kay_current_admin($db), null);
$db->prepare('UPDATE admin_sessions SET expires_at = NOW() - INTERVAL 1 SECOND WHERE token_hash = ?')->execute([hash('sha256', $token)]);
$_COOKIE[KAY_ADMIN_COOKIE] = $token;
check('an expired session is refused', kay_current_admin($db), null);
$other = kay_session_open($db, $adminId);
$keep  = kay_session_open($db, $adminId);
kay_admin_set_password($db, $adminId, 'another long password', hash('sha256', $keep));
$_COOKIE[KAY_ADMIN_COOKIE] = $other;
check('a new password signs out the other devices', kay_current_admin($db), null);
$_COOKIE[KAY_ADMIN_COOKIE] = $keep;
check('but not the one that changed it', kay_current_admin($db)['id'] ?? null, $adminId);

echo "\nA form is only accepted from the admin's own pages\n";
$me = kay_current_admin($db);
unset($_SERVER['HTTP_ORIGIN']);
$_SERVER['HTTP_HOST'] = 'kaydiving.com';
check('the session token is accepted',  kay_csrf_valid($me, $me['csrf']), true);
check('a wrong token is not',           kay_csrf_valid($me, str_repeat('0', 64)), false);
check('no token is not',                kay_csrf_valid($me, ''), false);
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
check('another origin is not, even with the token', kay_csrf_valid($me, $me['csrf']), false);
$_SERVER['HTTP_ORIGIN'] = 'https://kaydiving.com';
check('our own origin is',              kay_csrf_valid($me, $me['csrf']), true);
$_SERVER['HTTP_HOST'] = 'kaydiving.com:8443';
$_SERVER['HTTP_ORIGIN'] = 'https://kaydiving.com:8443';
check('so is our own origin on another port', kay_csrf_valid($me, $me['csrf']), true);
$_SERVER['HTTP_ORIGIN'] = 'https://kaydiving.com:9999';
check('but not a different port',             kay_csrf_valid($me, $me['csrf']), false);
$_SERVER['HTTP_HOST'] = 'kaydiving.com';
unset($_SERVER['HTTP_ORIGIN'], $_COOKIE[KAY_ADMIN_COOKIE]);
check('the ?next= after login stays in the admin', kay_safe_next('https://evil.example/admin/x.php'), 'index.php');
check('and accepts an admin page',                 kay_safe_next('/admin/booking.php?id=abc'), '/admin/booking.php?id=abc');

echo "\nBookings Kay takes himself are priced from the same catalogue\n";
$testEmail = 'crm-' . bin2hex(random_bytes(3)) . '@example.test';
$made = kay_booking_create($db, [
    'item' => 'cenote-diving:3', 'date' => '2099-12-02', 'slot' => '0900', 'divers' => 2,
    'pickup' => 'tulum-town', 'cert' => 'Advanced Open Water', 'name' => 'Walk In',
    'email' => strtoupper($testEmail), 'phone' => '+1 416 555 0100', 'locale' => 'fr',
    'deposit' => 2000, 'method' => 'cash',
    // Whatever a form might add, the price is the catalogue's.
    'total_mxn' => 1, 'price' => 1,
], $adminId);
check('the booking is created', $made['ok'], true);
$manual = kay_booking_get($db, $made['id']);
check('it is confirmed from the start',   $manual['status'], 'confirmed');
check('and marked as entered by hand',    $manual['source'], 'manual');
check('priced from the catalogue',        (int) $manual['total_mxn_cents'], (3960 * 2) * 100);
check('in dollars too',                   (int) $manual['total_usd_cents'], (220 * 2) * 100);
check('with no online deposit',           (int) $manual['deposit_mxn_cents'], 0);
$money = kay_booking_money($manual);
check('the cash deposit counts as received', $money['received'], 2000);
check('and the rest is due',              $money['due'], 7920 - 2000);
check('it has a customer',                $manual['customer_id'] !== null, true);
check('a missing name is refused',        kay_booking_create($db, ['item' => 'snorkel:0', 'date' => '2099-01-01', 'pickup' => 'meeting-point', 'name' => ''], null)['ok'], false);
check('an unsold size is refused',        kay_booking_create($db, ['item' => 'snorkel:4', 'date' => '2099-01-01', 'pickup' => 'meeting-point', 'name' => 'Ana'], null)['ok'], false);
check('a deposit above the price is refused',
      kay_booking_create($db, ['item' => 'snorkel:0', 'date' => '2099-01-01', 'pickup' => 'meeting-point', 'name' => 'Ana', 'deposit' => 99999], null)['ok'], false);
// Kay knows when the sharks arrive; the form does not second-guess him.
check('Kay may book the sharks out of season',
      ($shark = kay_booking_create($db, ['item' => 'bull-sharks:2', 'date' => '2099-07-01', 'pickup' => 'meeting-point',
                                         'name' => 'Early Shark', 'email' => $testEmail], null))['ok'], true);

echo "\nThe balance is collected, and the ledger adds up\n";
check('a zero payment is refused',   kay_payment_add($db, $manual, 'balance', 0, 'cash', $adminId) !== null, true);
check('an unknown method is refused', kay_payment_add($db, $manual, 'balance', 100, 'bitcoin', $adminId) !== null, true);
check('the balance is recorded',     kay_payment_add($db, $manual, 'balance', 6320, 'card', $adminId), null);
$manual = kay_booking_get($db, $made['id']);
check('nothing is due any more',     kay_booking_money($manual)['due'], 0);
check('everything was received',     kay_booking_money($manual)['received'], 8320);
kay_payment_add($db, $manual, 'refund', 320, 'cash', $adminId);
$manual = kay_booking_get($db, $made['id']);
check('a refund is taken off what was received', kay_booking_money($manual)['received'], 8000);
check('the confirmation email says what was paid, not zero',
      (int) kay_booking_email_row($manual)['deposit_mxn_cents'], 800000);

echo "\nA booking only moves the way the rules allow\n";
check('a confirmed booking can be completed', kay_booking_act($db, $manual, 'complete', $adminId), null);
check('a stale page cannot move it again',   kay_booking_act($db, $manual, 'cancel', $adminId) !== null, true);
$manual = kay_booking_get($db, $made['id']);
check('it is completed',                     $manual['status'], 'completed');
check('a completed dive cannot be refunded', kay_booking_act($db, $manual, 'refund', $adminId) !== null, true);
check('it can be reopened',                  kay_booking_act($db, $manual, 'reopen', $adminId), null);
check('and goes back to confirmed, having never been paid online',
      kay_booking_get($db, $made['id'])['status'], 'confirmed');
$web = kay_uuid();
$db->prepare(
    "INSERT INTO bookings (id, product, dives, dive_date, divers, pickup, name, email, total_usd_cents, total_mxn_cents,
                           deposit_usd_cents, deposit_mxn_cents, status, paid_at, payment_id)
     VALUES (?, 'reef-cenote', 2, '2099-12-03', 1, 'meeting-point', 'Web Diver', ?, 20000, 320000, 6000, 96000, 'paid', NOW(), 'PAY-W')"
)->execute([$web, $testEmail]);
$webRow = kay_booking_get($db, $web);
check('an online deposit counts as received', kay_booking_money($webRow)['received'], 960);
kay_booking_act($db, $webRow, 'no_show', $adminId);
kay_booking_act($db, kay_booking_get($db, $web), 'reopen', $adminId);
check('reopening a paid booking puts it back to paid', kay_booking_get($db, $web)['status'], 'paid');
kay_booking_act($db, kay_booking_get($db, $web), 'refund', $adminId);
check('a refunded deposit no longer counts', kay_booking_money(kay_booking_get($db, $web))['received'], 0);

echo "\nEditing re-quotes only what sets the price\n";
$db->prepare("UPDATE bookings SET total_mxn_cents = 111100 WHERE id = ?")->execute([$made['id']]);
$row = kay_booking_get($db, $made['id']);
$form = ['item' => 'cenote-diving:3', 'date' => '2099-12-05', 'slot' => '0900', 'slotNote' => '', 'divers' => 2,
         'pickup' => 'tulum-town', 'cert' => 'Advanced Open Water', 'name' => 'Walk In Renamed', 'email' => $testEmail];
check('a new date and name are saved', kay_booking_edit($db, $row, $form, $adminId), null);
$row = kay_booking_get($db, $made['id']);
check('the date moved',               $row['dive_date'], '2099-12-05');
check('and the old price was kept',   (int) $row['total_mxn_cents'], 111100);
kay_booking_edit($db, $row, ['divers' => 3] + $form, $adminId);
$row = kay_booking_get($db, $made['id']);
check('one more diver re-quotes it',  (int) $row['total_mxn_cents'], (3960 * 3) * 100);
check('and the change is in the history',
      str_contains((string) kay_notes_for($db, null, $made['id'])[0]['body'], 'buzos 2 → 3'), true);
check('Kay may leave the cenotes blank',      $row['sites'], '');
check('or set them by the same rule',
      kay_booking_edit($db, $row, ['divers' => 3, 'sites' => ['dos-ojos', 'dos-ojos', 'angelita']] + $form, $adminId), null);
$row = kay_booking_get($db, $made['id']);
check('the cenotes are saved in order',       $row['sites'], 'dos-ojos,dos-ojos,angelita');
check('and named in the history',
      str_contains((string) kay_notes_for($db, null, $made['id'])[0]['body'], 'Dos Ojos ×2 · Angelita'), true);
check('three different cenotes are accepted here too',
      kay_booking_edit($db, $row, ['divers' => 3, 'sites' => ['car-wash', 'el-pit', 'angelita']] + $form, $adminId), null);
check('and re-priced at that option',
      (int) kay_booking_get($db, $made['id'])['total_mxn_cents'], 4860 * 3 * 100);
check('a cenote twice outside the rule is still refused',
      kay_booking_edit($db, $row, ['divers' => 3, 'sites' => ['car-wash', 'car-wash', 'angelita']] + $form, $adminId) !== null, true);
check('a new booking keeps its cenotes',
      kay_booking_get($db, kay_booking_create($db, ['item' => 'cenote-diving:2', 'date' => '2099-12-03', 'pickup' => 'meeting-point',
          'name' => 'Two Sites', 'email' => 'sites-' . bin2hex(random_bytes(3)) . '@example.test',
          'sites' => ['car-wash', 'el-pit']], null)['id'])['sites'], 'car-wash,el-pit');

echo "\nA day of a multi-day booking keeps its discount when Kay edits it\n";
$trip = ['bbbbbbbb-0000-4000-8000-000000000001', 'bbbbbbbb-0000-4000-8000-000000000002'];
foreach ($trip as $n => $tid) {
    $db->prepare(
        "INSERT INTO bookings (id, product, dives, dive_date, divers, pickup, start_slot, name, email,
                               total_usd_cents, total_mxn_cents, deposit_usd_cents, deposit_mxn_cents, status, trip)
         VALUES (?, 'cenote-diving', 2, ?, 1, 'meeting-point', '0800', 'Two Days', 'twodays@example.test',
                 15000, 270000, 4500, 81000, 'paid', ?)"
    )->execute([$tid, '2099-12-1' . $n, $trip[0]]);
}
$tripForm = ['item' => 'cenote-diving:2', 'date' => '2099-12-10', 'slot' => '0800', 'slotNote' => '', 'divers' => 2,
             'pickup' => 'meeting-point', 'cert' => 'Open Water', 'name' => 'Two Days', 'email' => 'twodays@example.test'];
check('a second diver is added', kay_booking_edit($db, kay_booking_get($db, $trip[0]), $tripForm, $adminId), null);
check('re-quoted at $150 each, not $170',
      (int) kay_booking_get($db, $trip[0])['total_usd_cents'], 150 * 2 * 100);
check('and 2,700 pesos each',
      (int) kay_booking_get($db, $trip[0])['total_mxn_cents'], 2700 * 2 * 100);
$db->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?")->execute([$trip[1]]);
check('with the other day cancelled, it is one day again',
      kay_booking_edit($db, kay_booking_get($db, $trip[0]), ['divers' => 3] + $tripForm, $adminId), null);
check('and priced as one',
      (int) kay_booking_get($db, $trip[0])['total_usd_cents'], 170 * 3 * 100);
$db->prepare('DELETE FROM crm_notes WHERE booking_id IN (?,?)')->execute($trip);
$db->prepare('DELETE FROM bookings WHERE id IN (?,?)')->execute($trip);

echo "\nEvery website booking finds its customer\n";
$lead = kay_uuid();
$db->prepare(
    "INSERT INTO bookings (id, product, dives, dive_date, divers, pickup, name, email, total_usd_cents, total_mxn_cents,
                           deposit_usd_cents, deposit_mxn_cents, status, certification, created_at)
     VALUES (?, 'snorkel', 0, '2099-12-04', 2, 'meeting-point', 'Lead Person', ?, 25000, 400000, 7500, 120000,
             'pending', 'Rescue / Divemaster', NOW() + INTERVAL 1 MINUTE)"
)->execute([$lead, $testEmail]);
kay_crm_sync($db);
$attached = $db->prepare('SELECT COUNT(DISTINCT customer_id) FROM bookings WHERE email = ?');
$attached->execute([$testEmail]);
check('all four bookings share one customer', (int) $attached->fetchColumn(), 1);
$customerId = (int) kay_booking_get($db, $lead)['customer_id'];
$customer = kay_customer_get($db, $customerId);
check('the email is the one Kay typed, lower-cased', $customer['email'], $testEmail);
check('the name typed in the admin is kept',          $customer['name'], 'Walk In');
check('the latest certification wins',                $customer['certification'], 'Rescue / Divemaster');
check('only bookings that went ahead count',          (int) $customer['bookings'], 2);
// The walk-in, re-priced at three different cenotes for 3 divers, and the
// early shark booking (one diver, 4,500 MXN).
check('and only they count as value',                 (int) $customer['value_mxn_cents'], (4860 * 3 + 4500) * 100);
check('the next dive is the earliest ahead',          $customer['next_dive'], '2099-07-01');
check('a second sync changes nothing',                kay_crm_sync($db) >= 0 && (int) $db->query("SELECT COUNT(*) FROM customers WHERE email = '$testEmail'")->fetchColumn() === 1, true);
$found = kay_customers_find($db, ['q' => substr($testEmail, 0, 10), 'segment' => 'repeat']);
check('search and segment find them', $found['total'], 1);
check('the abandoned checkout is not listed: they booked since',
      in_array($lead, array_column(kay_abandoned_checkouts($db, 14, 50), 'id'), true), false);
check('tags are tidied', kay_tags_clean(' VIP, nitrox ,vip,, Groupe  Famille '), 'vip,nitrox,groupe famille');
check('a taken email is refused on another customer',
      kay_customer_update($db, $customerId + 100000, ['name' => 'X Y', 'email' => $testEmail]) !== null, true);

echo "\nFollow-ups appear until they are done\n";
$task = kay_note_add($db, $customerId, null, $adminId, 'task', 'Send the cenote map', '2000-01-01');
check('an open task is listed', in_array($task, array_map('intval', array_column(kay_tasks_open($db, 500), 'id')), true), true);
kay_task_done($db, $task);
check('a done one is not',      in_array($task, array_map('intval', array_column(kay_tasks_open($db, 500), 'id')), true), false);
check('an unknown kind is a plain note',
      $db->query('SELECT kind FROM crm_notes WHERE id = ' . kay_note_add($db, $customerId, null, null, 'hack', 'x'))->fetchColumn(), 'note');

echo "\nForgetting a customer keeps the accounts and nothing else\n";
kay_customer_forget($db, $customerId);
$gone = kay_customer_get($db, $customerId);
check('no email',   $gone['email'], null);
check('no name',    $gone['name'], 'Cliente anonimizado');
check('no notes',   (int) $db->query("SELECT COUNT(*) FROM crm_notes WHERE customer_id = $customerId")->fetchColumn(), 0);
check('no email on the bookings either',
      (int) $db->query("SELECT COUNT(*) FROM bookings WHERE customer_id = $customerId AND email <> ''")->fetchColumn(), 0);
check('but the money is still there', (int) $gone['value_mxn_cents'] > 0, true);

// Clean up everything this section made.
$ids = $db->query("SELECT id FROM bookings WHERE customer_id = $customerId")->fetchAll(PDO::FETCH_COLUMN);
foreach ($ids as $bid) {
    $db->prepare('DELETE FROM booking_payments WHERE booking_id = ?')->execute([$bid]);
    $db->prepare('DELETE FROM crm_notes WHERE booking_id = ?')->execute([$bid]);
    $db->prepare('DELETE FROM bookings WHERE id = ?')->execute([$bid]);
}
$db->prepare('DELETE FROM crm_notes WHERE customer_id = ?')->execute([$customerId]);
$db->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);
$db->prepare('DELETE FROM admin_sessions WHERE user_id = ?')->execute([$adminId]);
$db->prepare('DELETE FROM admin_users WHERE id = ?')->execute([$adminId]);
$cleanAuth();

echo "\nTraffic counts people without keeping anything that identifies them\n";
// Every beacon here is dated in 2001, so the reports below read only these.
$day1 = new DateTimeImmutable('2001-02-03 10:00:00', kay_tz());
$day2 = $day1->modify('+1 day');
$db->exec("DELETE FROM page_views WHERE day BETWEEN '2001-01-01' AND '2001-12-31'");
$chrome = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0 Mobile/15E148 Safari/604.1';
$env = static fn(DateTimeImmutable $now, string $ip = '198.51.100.1', string $ua = ''): array =>
    ['ip' => $ip, 'ua' => $ua !== '' ? $ua : $chrome, 'host' => 'kaydiving.com', 'now' => $now];
$beacon = ['e' => 'pageview', 'p' => '/en/', 'r' => 'https://www.google.com/', 'tz' => 'America/Toronto', 'l' => 'en-CA'];

check('a page view is stored',     kay_track_event($db, $beacon, $env($day1)), 'stored');
check('a crawler is not',          kay_track_event($db, $beacon, $env($day1, '198.51.100.1', 'Googlebot/2.1')), 'ignored:bot');
check('a headless browser is not', kay_track_event($db, $beacon, $env($day1, '198.51.100.1', 'Mozilla/5.0 HeadlessChrome/120')), 'ignored:bot');
check('Kay reading his own site is not',
      kay_track_event($db, $beacon, ['notrack' => true] + $env($day1)), 'ignored:admin');
check('an invented event is not',  kay_track_event($db, ['e' => 'purchase'] + $beacon, $env($day1)), 'ignored:event');
check('the admin is never a page', kay_track_event($db, ['p' => '/admin/index.php'] + $beacon, $env($day1)), 'ignored:path');
check('nor is markup',             kay_track_event($db, ['p' => '/en/<script>'] + $beacon, $env($day1)), 'ignored:path');
check('a query string is dropped, not refused',
      kay_track_event($db, ['p' => '/en/?utm_source=x', 'r' => 'https://kaydiving.com/en/'] + $beacon, $env($day1)), 'stored');

$row = $db->query("SELECT * FROM page_views WHERE day = '2001-02-03' ORDER BY id LIMIT 1")->fetch();
check('no IP address anywhere in the row', str_contains(implode('|', $row), '198.51.100.1'), false);
check('the visitor is a 16-character hash', (bool) preg_match('/^[a-f0-9]{16}$/', $row['visitor']), true);
check('Toronto is Canada',                  $row['country'], 'CA');
check('Google is named',                    $row['source'], 'Google');
check('it is an arrival',                   (int) $row['entry'], 1);
check('the language is kept, not the region', $row['lang'], 'en');
check('an iPhone is a mobile',              [$row['device'], $row['os'], $row['browser']], ['mobile', 'iOS', 'Chrome']);
$second = $db->query("SELECT * FROM page_views WHERE day = '2001-02-03' ORDER BY id DESC LIMIT 1")->fetch();
check('the same person is the same visitor that day', $second['visitor'], $row['visitor']);
check('a click from our own page is not an arrival',  [(int) $second['entry'], $second['source']], [0, '']);
check('and its path has no query string',             $second['path'], '/en/');


check('the timezone gives the country',    [kay_country_from_tz('Europe/Paris'), kay_country_from_tz('America/Cancun')], ['FR', 'MX']);
check('UTC is no country',                 kay_country_from_tz('UTC'), '');
check('nonsense is no country',            kay_country_from_tz('Mars/Olympus'), '');
check('Instagram’s in-app link is Instagram', kay_source('l.instagram.com', ''), 'Instagram');
check('Google Maps is not Google',         kay_source('maps.google.com', ''), 'Google Maps');
check('google.com.mx is Google',           kay_source('www.google.com.mx', ''), 'Google');
check('a tag beats the referrer',          kay_source('www.google.com', 'IG'), 'Instagram');
check('an unknown site keeps its name',    kay_source('www.tulum-guide.example', ''), 'tulum-guide.example');
check('an iPad posing as a Mac is a tablet', kay_ua_parse('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15', true)['device'], 'tablet');

echo "\nThe traffic report adds up\n";
// Day 1: visitor A saw two pages and the form; B one page (a bounce); C
// opened the checkout. Day 2: the earlier visitor again.
kay_track_event($db, ['e' => 'booking-viewed'] + $beacon, $env($day1));
kay_track_event($db, ['r' => 'https://l.instagram.com/', 'tz' => 'Europe/Paris', 'l' => 'fr-FR'] + $beacon, $env($day1, '198.51.100.2'));
kay_track_event($db, ['r' => '', 'us' => 'newsletter', 'uc' => 'winter'] + $beacon, $env($day1, '198.51.100.3'));
kay_track_event($db, ['e' => 'checkout-opened', 'pr' => 'bull-sharks'] + $beacon, $env($day1, '198.51.100.3'));
kay_track_event($db, ['e' => 'checkout-opened', 'pr' => 'not-a-product'] + $beacon, $env($day1, '198.51.100.3'));

// Day 2, last: the first beacon of a new day destroys the previous salt.
kay_track_event($db, $beacon, $env($day2));
$next = $db->query("SELECT visitor FROM page_views WHERE day = '2001-02-04' LIMIT 1")->fetchColumn();
check('the next day, the same person cannot be linked', $next !== $row['visitor'], true);
check('and the first day’s salt no longer exists',
      (int) $db->query("SELECT COUNT(*) FROM traffic_salts WHERE day = '2001-02-03'")->fetchColumn(), 0);

$totals = kay_traffic_totals($db, '2001-02-03', '2001-02-04');
check('visitors are counted per day, added up', $totals['visitors'], 4);
check('page views',                            $totals['pageviews'], 5);
check('one visitor saw the booking form',      $totals['booking_views'], 1);
check('one opened the checkout',               $totals['checkouts'], 1);
// B and the day-2 visitor saw one page and never the form; C saw one page
// but opened the checkout, which is not bouncing.
check('bounces are single pages with no interaction', [$totals['visits'], $totals['bounces']], [4, 2]);
$series = kay_traffic_series($db, '2001-02-01', '2001-02-05', 'day');
check('every day is in the series, zeros too', count($series), 5);
check('the 3rd had three visitors',            $series['2001-02-03']['visitors'], 3);
check('the 1st had none',                      $series['2001-02-01']['visitors'], 0);
$sources = array_column(kay_traffic_top($db, '2001-02-03', '2001-02-04', 'source'), 'visitors', 'value');
ksort($sources);   // Instagram and Newsletter tie; their order is not the point
check('sources count arrivals',                $sources, ['Google' => 2, 'Instagram' => 1, 'Newsletter' => 1]);
check('countries',                             array_column(kay_traffic_top($db, '2001-02-03', '2001-02-04', 'country'), 'visitors', 'value'), ['CA' => 3, 'FR' => 1]);
check('the campaign is kept',                  array_column(kay_traffic_top($db, '2001-02-03', '2001-02-04', 'utm_campaign'), 'value'), ['winter']);
check('only a real product is recorded',       array_column(kay_traffic_top($db, '2001-02-03', '2001-02-04', 'product'), 'value'), ['bull-sharks']);
check('an unknown breakdown is refused',       kay_traffic_top($db, '2001-02-03', '2001-02-04', 'visitor; DROP TABLE x'), []);
check('live counts the last half hour',        kay_traffic_live($db, 30, $day1->modify('+10 minutes')), 3);
$r = kay_traffic_range('7d', new DateTimeImmutable('2001-02-10 12:00', kay_tz()));
check('seven days end today',                  [$r['from'], $r['to']], ['2001-02-04', '2001-02-10']);
check('and compare with the seven before',     [$r['prev_from'], $r['prev_to']], ['2001-01-28', '2001-02-03']);
check('an unknown range falls back to 30 days', kay_traffic_range('forever')['key'], '30d');

$db->exec("DELETE FROM page_views WHERE day BETWEEN '2001-01-01' AND '2001-12-31'");
$db->exec("DELETE FROM traffic_salts WHERE day < '2002-01-01'");

echo "\nThe admin's output cannot be turned against it\n";
$chart = kay_chart_columns([['label' => '<img src=x onerror=alert(1)>', 'value' => 3]], ['unit' => 'visiteurs', 'title' => 't']);
check('a chart label is escaped',          str_contains($chart, '<img'), false);
check('a spreadsheet formula is defused',  kay_csv_cell('=HYPERLINK("http://x")'), "'=HYPERLINK(\"http://x\")");
check('a phone number is not a formula',   kay_csv_cell('+52 55 5454 7479'), "'+52 55 5454 7479");
check('a negative balance stays a number', kay_csv_cell('-500'), '-500');
check('axis maxima are round',             [kay_nice_max(7), kay_nice_max(83), kay_nice_max(1234)], [10, 100, 2000]);
check('WhatsApp links are digits only',    kay_whatsapp_url('+52 (55) 5454-7479'), 'https://wa.me/525554547479');
check('a flag and a name for a country',   str_contains(kay_country('CA'), 'Canadá'), true);

echo "\nThe admin speaks Spanish, and every string it can show has been translated\n";
check('Spanish unless someone chooses otherwise', kay_lang(), 'es');
$strings = kay_i18n_scan(array_merge(glob(__DIR__ . '/../lib/*.php'), glob(__DIR__ . '/../admin/*.php')));
$missing = array_values(array_filter($strings, static fn(string $s): bool => !isset(kay_es()[$s])));
check('the admin has hundreds of strings, and the scan finds them', count($strings) > 400, true);
check('every one of them has a Spanish translation', $missing, []);
$placeholders = static fn(string $s): array => (preg_match_all('/\{[a-z]+\}/', $s, $m) ? array_unique($m[0]) : []);
$broken = [];
foreach (kay_es() as $fr => $es) {
    $a = $placeholders($fr); $b = $placeholders($es); sort($a); sort($b);
    if ($a !== $b) {
        $broken[] = $fr;
    }
}
check('and keeps the same {placeholders}', $broken, []);
check('a status reads in Spanish',   kay_t('Acompte payé'), 'Anticipo pagado');
check('placeholders are filled',     kay_t('Bonjour {name}', ['{name}' => 'Kay']), 'Hola, Kay');
check('Spanish counts 0 as plural',  kay_tn(0, '{n} plongeur', '{n} plongeurs'), '0 buzos');
check('and 1 as singular',           kay_tn(1, '{n} plongeur', '{n} plongeurs'), '1 buzo');
check('Mexican numbers',             kay_mxn(12320), "12,320\u{00A0}MXN");
check('a Spanish long date',         kay_date_long('2026-09-23'), 'miércoles 23 de septiembre de 2026');
check('the site’s own product names', kay_product_name('cenote-diving'), 'Buceo en Cenotes');
kay_lang('fr');
check('French on request',           kay_t('Acompte payé'), 'Acompte payé');
check('French counts 0 as singular', kay_tn(0, '{n} plongeur', '{n} plongeurs'), '0 plongeur');
check('French numbers',              kay_mxn(12320), "12\u{202F}320\u{00A0}MXN");
check('a French long date',          kay_date_long('2026-09-23'), 'mercredi 23 septembre 2026');
kay_lang('es');
check('an unknown language is ignored', kay_lang('de'), 'es');
$lingo = kay_admin_create($db, 'lang-' . bin2hex(random_bytes(3)) . '@example.test', 'Lang Test', 'a long enough password', 'fr');
check('an account keeps its language',
      $db->query("SELECT locale FROM admin_users WHERE id = $lingo")->fetchColumn(), 'fr');
$db->exec("DELETE FROM admin_users WHERE id = $lingo");
$lingo = kay_admin_create($db, 'lang-' . bin2hex(random_bytes(3)) . '@example.test', 'Lang Test', 'a long enough password', 'xx');
check('and an unknown one becomes Spanish',
      $db->query("SELECT locale FROM admin_users WHERE id = $lingo")->fetchColumn(), 'es');
$db->exec("DELETE FROM admin_users WHERE id = $lingo");

echo "\nA closed day is refused, and closing one takes a tap\n";
// Far-future dates only: nothing a real diver could be booking.
$db->exec("DELETE FROM closed_days WHERE day BETWEEN '2099-06-01' AND '2099-06-30'");
check('a day starts open',                 kay_date_closed($db, '2099-06-10'), false);
check('one tap closes it',                 kay_toggle_day($db, '2099-06-10', null), true);
check('so the website refuses it',         kay_date_closed($db, '2099-06-10'), true);
check('the next tap opens it again',       kay_toggle_day($db, '2099-06-10', null), false);
check('and the website takes it again',    kay_date_closed($db, '2099-06-10'), false);
check('nonsense is not a day',             kay_toggle_day($db, '2099-02-30', null), null);
check('a holiday closes in one go',        kay_close_days($db, '2099-06-20', '2099-06-14', 'Vacaciones', null), 7);
check('whichever way round it was typed',  kay_date_closed($db, '2099-06-14') && kay_date_closed($db, '2099-06-20'), true);
check('the day after is still open',       kay_date_closed($db, '2099-06-21'), false);
kay_close_days($db, '2099-06-22', '2099-06-22', 'Lancha en reparación', null);
check('consecutive days with one reason read as one run',
      array_map(static fn(array $r): array => [$r['from'], $r['to'], $r['days']], kay_closed_runs($db, '2099-06-01', '2099-06-30')),
      [['2099-06-14', '2099-06-20', 7], ['2099-06-22', '2099-06-22', 1]]);
check('closing again changes the reason, not the count',
      kay_close_days($db, '2099-06-14', '2099-06-14', 'Lleno', null) === 1 && kay_closed_days($db, '2099-06-14', '2099-06-14')['2099-06-14'] === 'Lleno', true);
check('reopening part of a holiday',       kay_open_days($db, '2099-06-16', '2099-06-17'), 2);
check('leaves the rest closed',            [kay_date_closed($db, '2099-06-15'), kay_date_closed($db, '2099-06-16'), kay_date_closed($db, '2099-06-18')], [true, false, true]);
check('a range is capped',                 count(kay_day_range('2099-01-01', '2101-12-31')), KAY_CLOSE_MAX_DAYS);
check('dates beyond eighteen months are not sent to the form',
      in_array('2099-06-15', kay_public_closed_days($db), true), false);
check('the form gets dates, never the reason',
      array_filter(kay_public_closed_days($db), static fn($d): bool => !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d)), []);
$db->exec("DELETE FROM closed_days WHERE day BETWEEN '2099-06-01' AND '2099-06-30'");
// A database that has not been migrated yet: bookings must go on.
$unmigrated = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $e = new PDOException("SQLSTATE[42S02]: Base table or view not found: closed_days");
        (new ReflectionProperty(Exception::class, 'code'))->setValue($e, '42S02');
        throw $e;
    }
};
check('before the admin is first opened, every day is open', kay_date_closed($unmigrated, '2099-06-10'), false);
check('and the form is told nothing is closed',              kay_public_closed_days($unmigrated), []);

echo "\nThe confirmation says which certification to show, and what dollars cost\n";
$mailRow = [
    'id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'dive_date' => '2099-12-01', 'divers' => 2,
    'certification' => 'Open Water', 'pickup' => 'meeting-point', 'start_slot' => '0800', 'start_note' => '',
    'name' => 'Ana Ruiz', 'email' => 'ana@example.com', 'total_usd_cents' => 40000, 'total_mxn_cents' => 640000,
    'deposit_usd_cents' => 12000, 'deposit_mxn_cents' => 192000,
];
$mailFor = static fn(string $product, int $dives, string $locale = 'en'): string =>
    kay_booking_emails(['product' => $product, 'dives' => $dives, 'locale' => $locale] + $mailRow)['diver']['html'];
check('a cenote day states both rules',
      str_contains($mailFor('cenote-diving', 2), 'Angelita and El Pit, deeper than 20 metres, need at least Advanced Open Water'), true);
check('the reef asks for Open Water',
      str_contains($mailFor('reef-cenote', 2), 'required for every dive to 20 metres or shallower'), true);
check('the sharks ask for Advanced',
      str_contains($mailFor('bull-sharks', 2), 'needs at least Advanced Open Water'), true);
check('no card, no dive — said plainly',
      str_contains($mailFor('reef-cenote', 2), 'we cannot take you on it'), true);
check('Discover Scuba asks for nothing',  str_contains($mailFor('discover-scuba', 1), 'Your certification'), false);
check('nor the Open Water course',        str_contains($mailFor('open-water', 5), 'Your certification'), false);
check('nor the snorkel tour',             str_contains($mailFor('snorkel', 0), 'Your certification'), false);
check('in Spanish too',                   str_contains($mailFor('reef-cenote', 2, 'es'), 'no podrás hacer este tour de buceo'), true);
// Once the diver has chosen, only the rule for those cenotes is stated.
$mailSites = static fn(string $sites): string =>
    kay_booking_emails(['product' => 'cenote-diving', 'dives' => 2, 'locale' => 'en', 'sites' => $sites] + $mailRow)['diver']['html'];
check('the cenotes are in the confirmation',  str_contains($mailSites('car-wash,dreamgate'), 'Car Wash · Dreamgate'), true);
check('shallow cenotes ask for Open Water only',
      str_contains($mailSites('car-wash,dreamgate'), 'required for every dive to 20 metres or shallower'), true);
check('and do not mention Angelita',          str_contains($mailSites('car-wash,dreamgate'), 'Angelita and El Pit'), false);
check('Angelita asks for Advanced',           str_contains($mailSites('car-wash,angelita'), 'needs at least Advanced Open Water'), true);
check('the shop sees the cenotes too',
      str_contains(kay_booking_emails(['product' => 'cenote-diving', 'dives' => 2, 'locale' => 'en', 'sites' => 'car-wash,angelita'] + $mailRow)['shop']['html'],
                   'Car Wash · Angelita'), true);
check('dollars are at the day’s exchange rate',
      str_contains($mailFor('reef-cenote', 2), 'exchange rate of that day applies'), true);

echo "\nThe size questionnaire opens only with the link from the email\n";
$gid = kay_uuid();
$db->prepare(
    "INSERT INTO bookings (id, product, dives, dive_date, divers, pickup, name, email, locale,
                           total_usd_cents, total_mxn_cents, deposit_usd_cents, deposit_mxn_cents, status, paid_at)
     VALUES (?, 'cenote-diving', 2, '2099-08-01', 2, 'meeting-point', 'Gear Test', 'gear@example.test', 'en',
             40000, 640000, 12000, 192000, 'paid', NOW())"
)->execute([$gid]);
$token = kay_gear_token($gid);
check('the link carries a 32-character token', (bool) preg_match('/^[a-f0-9]{32}$/', $token), true);
check('another booking gets another token',    $token !== kay_gear_token(kay_uuid()), true);
check('the right token opens the booking',     kay_gear_booking($db, $gid, $token)['id'] ?? null, $gid);
check('a wrong one does not',                  kay_gear_booking($db, $gid, str_repeat('0', 32)), null);
check('nor a missing one',                     kay_gear_booking($db, $gid, ''), null);
check('the link is on the site, in the diver’s language',
      str_starts_with(kay_gear_url(kay_booking_get($db, $gid)), 'https://kaydiving.com/en/booking/gear/?b=' . $gid . '&t=' . $token), true);
check('and it is in the confirmation email',
      str_contains(kay_booking_emails(kay_booking_get($db, $gid))['diver']['html'], htmlspecialchars('t=' . $token)), true);
check('the standalone email carries it too',
      str_contains(kay_gear_email(kay_booking_get($db, $gid))['text'], $token), true);

echo "\nSizes are checked, kept in metric, and one set per diver\n";
$diver = ['name' => 'Ana', 'heightCm' => 168, 'weightKg' => 61, 'shoeSystem' => 'us', 'shoeSize' => '8,5',
          'wetsuit' => 'M', 'bcd' => 'S', 'fins' => 'M'];
$c = kay_gear_clean($diver, 'dive');
check('a good diver passes',            $c['error'], null);
check('the shoe is kept with its system', $c['clean']['shoe'], 'US 8.5');
check('a height of 3 metres is refused', kay_gear_clean(['heightCm' => 300] + $diver, 'dive')['error'], 'height');
check('a weight of 5 kg is refused',     kay_gear_clean(['weightKg' => 5] + $diver, 'dive')['error'], 'weight');
check('a shoe size of 8.3 is refused',   kay_gear_clean(['shoeSize' => '8.3'] + $diver, 'dive')['error'], 'shoe');
check('an unknown size becomes “not sure”', kay_gear_clean(['wetsuit' => 'XXXL'] + $diver, 'dive')['clean']['wetsuit'], '?');
check('the snorkel tour needs only a shoe size',
      kay_gear_clean(['name' => 'Kid', 'shoeSystem' => 'EU', 'shoeSize' => '35'], 'snorkel')['error'], null);
$booking = kay_booking_get($db, $gid);
check('one set of sizes for two divers is refused', kay_gear_save($db, $booking, [$diver])['error'] ?? null, 'count');
check('which diver is wrong is said',
      kay_gear_save($db, $booking, [$diver, ['heightCm' => 20] + $diver])['diver'] ?? null, 2);
check('two good sets are saved',          kay_gear_save($db, $booking, [$diver, ['name' => 'Luis'] + $diver])['ok'], true);
check('one row per diver',                count(kay_gear_for($db, $gid)), 2);
kay_gear_save($db, $booking, [['heightCm' => 170] + $diver, ['name' => 'Luis'] + $diver]);
check('sending again replaces, not adds',  [count(kay_gear_for($db, $gid)), (int) kay_gear_for($db, $gid)[1]['height_cm']], [2, 170]);
check('the day sheet reads it in one line',
      kay_gear_line(kay_gear_for($db, $gid)[1]), '1.70 m · 61 kg · US 8.5 · traje M · BCD S · aletas M');
check('and the history says the sizes came in',
      str_contains((string) implode('|', array_column(kay_notes_for($db, null, $gid), 'body')), 'Tallas recibidas para 2 buzo(s).'), true);
check('a booking with sizes is not missing', in_array($gid, array_column(kay_gear_missing($db, '2099-08-01', '2099-08-01'), 'id'), true), false);
$db->exec("DELETE FROM booking_gear WHERE booking_id = '$gid'");
check('without them it is',                  in_array($gid, array_column(kay_gear_missing($db, '2099-08-01', '2099-08-01'), 'id'), true), true);
$db->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?")->execute([$gid]);
check('a cancelled booking takes no sizes', kay_gear_save($db, kay_booking_get($db, $gid), [$diver, $diver])['error'] ?? null, 'closed');
$db->prepare('DELETE FROM crm_notes WHERE booking_id = ?')->execute([$gid]);
$db->prepare('DELETE FROM bookings WHERE id = ?')->execute([$gid]);

/* ------------------------------------------------------- who sent them -- */

echo "\nA referral is only worth keeping if it can be added up\n";
require __DIR__ . '/../lib/referrals.php';

check('a hotel name becomes a slug',      kay_partner_slug('Hotel Jashita'), 'hotel-jashita');
check('accents are folded, not dropped',  kay_partner_slug('Posada Muñeca'), 'posada-muneca');
check('punctuation collapses',            kay_partner_slug('  Ana & Co. — Tulum  '), 'ana-co-tulum');
check('nothing usable gives nothing',     kay_partner_slug('!!!'), '');

kay_partner_save($db, 'hotel-jashita', 'Hotel Jashita', 'Front desk', true);
kay_partner_save($db, 'closed-shop',   'Closed Shop',   '',           false);

check('a saved partner comes back',       kay_partner($db, 'hotel-jashita')['name'] ?? null, 'Hotel Jashita');
check('saving again updates, not duplicates', (static function () use ($db): int {
    kay_partner_save($db, 'hotel-jashita', 'Hotel Jashita Tulum', 'Front desk', true);
    return count(array_filter(kay_partners($db), static fn($p) => $p['slug'] === 'hotel-jashita'));
})(), 1);
check('the form is offered only the active ones',
      in_array('closed-shop', array_column(kay_partners($db, true), 'slug'), true), false);
check('...while the full list keeps them',
      in_array('closed-shop', array_column(kay_partners($db), 'slug'), true), true);

// A link that matches a partner credits the partner.
check('a known ?ref= credits the partner',
      kay_referral_clean($db, 'hotel-jashita', '')['slug'], 'hotel-jashita');
// One that matches nobody is NOT thrown away: a concierge handing out a card
// with a typo would otherwise produce bookings that credit no one, silently.
$unknown = kay_referral_clean($db, 'hotel-jashitaa', '');
check('an unknown ?ref= credits nobody',  $unknown['slug'], '');
check('...but is kept as written',        $unknown['text'], 'hotel-jashitaa');
check('free text alone stays free text',  kay_referral_clean($db, '', 'la chica del hotel'), ['slug' => '', 'text' => 'la chica del hotel']);
check('nothing in, nothing out',          kay_referral_clean($db, '', ''), ['slug' => '', 'text' => '']);

$refId = static function (string $slug, string $text, string $status, int $divers) use ($db): string {
    $id = sprintf('ref-%s', bin2hex(random_bytes(8)));
    $db->prepare(
        'INSERT INTO bookings (id, product, dives, dive_date, divers, pickup, name, email,
                               total_usd_cents, total_mxn_cents, deposit_usd_cents, deposit_mxn_cents,
                               status, referral_slug, referral_text)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([$id, 'cenote-diving', 2, '2099-07-15', $divers, 'tulum-town', 'T', 't@example.com',
                28000, 500000, 8400, 150000, $status, $slug, $text]);
    return $id;
};
$ids = [
    $refId('hotel-jashita', '', 'paid', 2),
    $refId('hotel-jashita', '', 'paid', 3),
    $refId('hotel-jashita', '', 'pending', 4),   // never paid: never owed
    $refId('', 'mi amigo Luis', 'paid', 1),
];
$rep = kay_referral_report($db, '2099-07-01', '2099-07-31');
check('the report groups by partner',     count($rep['rows']), 1);
check('it counts the bookings',           (int) $rep['rows'][0]['bookings'], 2);
check('it counts the divers',             (int) $rep['rows'][0]['divers'], 5);
check('a pending booking is owed nothing',(int) $rep['totals']['bookings'], 2);
check('it names the partner',             $rep['rows'][0]['name'], 'Hotel Jashita Tulum');
check('outside the range it is silent',   kay_referral_report($db, '2099-08-01', '2099-08-31')['rows'], []);

$loose = kay_referral_freetext($db, '2099-07-01', '2099-07-31');
check('hand-written answers are listed apart', $loose[0]['text'] ?? null, 'mi amigo Luis');
check('and never counted as a partner',   array_column($rep['rows'], 'slug'), ['hotel-jashita']);

check('a deleted partner still reads',    kay_referral_name($db, 'gone-away', ''), 'gone-away');
check('a live one reads by name',         kay_referral_name($db, 'hotel-jashita', ''), 'Hotel Jashita Tulum');
check('free text reads as written',       kay_referral_name($db, '', 'mi amigo Luis'), 'mi amigo Luis');

foreach ($ids as $gone) {
    $db->prepare('DELETE FROM bookings WHERE id = ?')->execute([$gone]);
}
$db->exec("DELETE FROM partners WHERE slug IN ('hotel-jashita','closed-shop')");

/* -------------------------------------------------- before the dive -- */

echo "\nThe brief only asks what changes the day, and flags what cannot wait\n";
require __DIR__ . '/../lib/brief.php';

$c = kay_brief_clean([
    'lastDive' => '2y+', 'divesTotal' => '10-25', 'cenoteBefore' => false,
    'nerves' => '  la oscuridad  ', 'wants' => ['photos', 'calm', 'photos', 'nonsense'],
    'ownGear' => 'computadora', 'diet' => 'sin gluten', 'flightDate' => '2099-07-16',
    'guideLang' => 'es', 'occasion' => 'cumpleaños',
]);
check('a known answer is kept',          $c['last_dive'], '2y+');
check('"no" is not "unanswered"',        $c['cenote_before'], 0);
check('free text is trimmed',            $c['nerves'], 'la oscuridad');
check('wants keep their order',          $c['wants'], 'photos,calm');
check('an invented want is dropped',     str_contains($c['wants'], 'nonsense'), false);
check('an invented answer is dropped',   kay_brief_clean(['lastDive' => 'yesterday'])['last_dive'], '');
check('a malformed flight date is not a date', kay_brief_clean(['flightDate' => '16/07/2099'])['flight_date'], null);
check('an unanswered cenote question stays unanswered', kay_brief_clean([])['cenote_before'], null);
check('an empty brief is empty, not wrong', kay_brief_filled(kay_brief_clean([])), false);
check('...and a filled one is filled',      kay_brief_filled($c), true);

// The three things a guide must be told before the briefing, rather than read
// off a table: what worries the diver, a flight too close, years out.
$flags = kay_brief_flags($c, '2099-07-15');
check('nerves are flagged',                   (bool) preg_grep('/oscuridad/', $flags), true);
check('a next-day flight is flagged',         (bool) preg_grep('/2099-07-16/', $flags), true);
check('two years out of the water is flagged', (bool) preg_grep('/dos a/u', $flags), true);
check('a flight a week later is not', kay_brief_flags(
    kay_brief_clean(['flightDate' => '2099-07-25']), '2099-07-15'), []);
check('a dive with nothing to say says nothing', kay_brief_flags(kay_brief_clean([]), '2099-07-15'), []);

// There is no medical question, and there must not be one: the PADI statement
// is a separate signed document, and a casual field here would invite a diver
// to believe they had already declared something.
check('the brief asks nothing medical',
      array_intersect(['medical', 'health', 'conditions', 'medication'], array_keys($c)), []);

$bid = 'brief-' . bin2hex(random_bytes(8));
$db->prepare(
    "INSERT INTO bookings (id, product, dives, dive_date, divers, pickup, name, email,
       total_usd_cents, total_mxn_cents, deposit_usd_cents, deposit_mxn_cents, status)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)"
)->execute([$bid, 'cenote-diving', 2, '2099-07-15', 2, 'tulum-town', 'T', 't@example.com',
            28000, 500000, 8400, 150000, 'paid']);
check('it saves',                 kay_brief_save($db, $bid, $c), true);
check('and comes back',           kay_brief_for($db, $bid)['nerves'], 'la oscuridad');
check('saving again replaces it', (static function () use ($db, $bid): ?string {
    kay_brief_save($db, $bid, kay_brief_clean(['nerves' => 'ya no']));
    return kay_brief_for($db, $bid)['nerves'];
})(), 'ya no');
check('a booking with no brief has none', kay_brief_for($db, 'nobody-at-all'), null);
$db->prepare('DELETE FROM booking_brief WHERE booking_id = ?')->execute([$bid]);
$db->prepare('DELETE FROM bookings WHERE id = ?')->execute([$bid]);

printf("\n%d passed, %d failed\n\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
