<?php
declare(strict_types=1);

/**
 * What the diver tells us before the day.
 *
 * It rides along with the equipment questionnaire, which already goes out in
 * every confirmation email — that is the whole point. Asking people what
 * worries them is a lovely idea that happens twice and then stops, unless the
 * system asks for you. This way it is not a habit anyone has to keep.
 *
 * The discipline, in every field below: an answer has to change something Kay
 * does that morning. A form that asks in order to seem attentive reads worse
 * than one that never asked.
 *
 * There is no medical question here, on purpose. The PADI medical statement
 * is a separate signed document; a casual health question on this page would
 * invite a diver to think they had already declared something.
 */

/** When they last dived — decides whether the day starts with a refresher. */
const KAY_BRIEF_LAST = ['6m', '6m-2y', '2y+', 'never'];

/** Roughly how many dives — decides who is paired with whom, and the pace. */
const KAY_BRIEF_TOTAL = ['<10', '10-25', '25-100', '100+'];

/** What they came for — decides where the guide stops and how much is said. */
const KAY_BRIEF_WANTS = ['photos', 'light', 'wildlife', 'calm', 'learn', 'thrill'];

/** The stored codes, as something a person reads. Translated at the point of use. */
const KAY_BRIEF_LAST_TEXT = [
    '6m'    => 'Il y a moins de 6 mois',
    '6m-2y' => 'Entre 6 mois et 2 ans',
    '2y+'   => 'Il y a plus de 2 ans',
    'never' => 'N’a jamais plongé',
];

const KAY_BRIEF_WANTS_TEXT = [
    'photos'   => 'Les photos',
    'light'    => 'Les rayons de lumière',
    'wildlife' => 'Voir la faune',
    'calm'     => 'Du calme, sans précipitation',
    'learn'    => 'Apprendre',
    'thrill'   => 'Des sensations',
];

/**
 * One answer set, cleaned. Nothing here is required: a half-filled brief is
 * worth more than a form someone abandoned, so every field falls back to
 * empty rather than refusing the lot.
 *
 * @return array<string, mixed>
 */
function kay_brief_clean(array $in, array $locales = ['es', 'en', 'fr']): array
{
    $text = static fn(mixed $v, int $max): string
        => mb_substr(trim(is_string($v) ? $v : ''), 0, $max);

    $pick = static fn(mixed $v, array $allowed): string
        => in_array($v, $allowed, true) ? (string) $v : '';

    $wants = [];
    foreach (is_array($in['wants'] ?? null) ? $in['wants'] : [] as $w) {
        if (in_array($w, KAY_BRIEF_WANTS, true) && !in_array($w, $wants, true)) {
            $wants[] = (string) $w;
        }
    }

    // A flight date only means anything as a real date; a typo becomes nothing
    // rather than a false reassurance.
    $flight = $text($in['flightDate'] ?? '', 10);
    if ($flight !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $flight)) {
        $flight = '';
    }

    return [
        'last_dive'     => $pick($in['lastDive'] ?? '', KAY_BRIEF_LAST),
        'dives_total'   => $pick($in['divesTotal'] ?? '', KAY_BRIEF_TOTAL),
        'cenote_before' => isset($in['cenoteBefore']) && is_bool($in['cenoteBefore'])
                             ? (int) $in['cenoteBefore'] : null,
        'nerves'        => $text($in['nerves'] ?? '', 400),
        'wants'         => implode(',', $wants),
        'own_gear'      => $text($in['ownGear'] ?? '', 200),
        'diet'          => $text($in['diet'] ?? '', 200),
        'flight_date'   => $flight === '' ? null : $flight,
        'guide_lang'    => $pick($in['guideLang'] ?? '', $locales),
        'occasion'      => $text($in['occasion'] ?? '', 200),
    ];
}

/** True when the diver actually told us something. */
function kay_brief_filled(array $b): bool
{
    foreach ($b as $k => $v) {
        if ($k === 'booking_id' || $k === 'updated_at') {
            continue;
        }
        if ($v !== '' && $v !== null) {
            return true;
        }
    }
    return false;
}

/** @return array<string, mixed>|null */
function kay_brief_for(PDO $db, string $bookingId): ?array
{
    try {
        $q = $db->prepare('SELECT * FROM booking_brief WHERE booking_id = ?');
        $q->execute([$bookingId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    } catch (Throwable) {
        return null;   // before the migration has run
    }
}

/**
 * Store it. Returns false only when the write itself failed — an empty brief
 * is stored as empty, because "they opened it and told us nothing" and "they
 * never opened it" are different facts and the day sheet should not confuse
 * them.
 */
function kay_brief_save(PDO $db, string $bookingId, array $clean): bool
{
    try {
        $db->prepare(
            'INSERT INTO booking_brief
               (booking_id, last_dive, dives_total, cenote_before, nerves, wants,
                own_gear, diet, flight_date, guide_lang, occasion)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               last_dive = VALUES(last_dive), dives_total = VALUES(dives_total),
               cenote_before = VALUES(cenote_before), nerves = VALUES(nerves),
               wants = VALUES(wants), own_gear = VALUES(own_gear), diet = VALUES(diet),
               flight_date = VALUES(flight_date), guide_lang = VALUES(guide_lang),
               occasion = VALUES(occasion)'
        )->execute([
            $bookingId, $clean['last_dive'], $clean['dives_total'], $clean['cenote_before'],
            $clean['nerves'], $clean['wants'], $clean['own_gear'], $clean['diet'],
            $clean['flight_date'], $clean['guide_lang'], $clean['occasion'],
        ]);
        return true;
    } catch (Throwable $e) {
        error_log("kay: brief not saved for $bookingId: " . $e->getMessage());
        return false;
    }
}

/**
 * The answers a guide should be told about before the briefing, rather than
 * read off a table. Three things qualify: something that worries the diver, a
 * flight too close to the dive, and years out of the water.
 *
 * @return list<string> already-translated lines, in the admin's language
 */
function kay_brief_flags(array $brief, string $diveDate): array
{
    $out = [];

    if (($brief['nerves'] ?? '') !== '') {
        $out[] = kay_t('Dit être inquiet : « {what} »', ['{what}' => (string) $brief['nerves']]);
    }

    // No flying within a day of diving. The form asks for the date precisely
    // so this is known before the booking, not in the car park.
    $flight = $brief['flight_date'] ?? null;
    if (is_string($flight) && $flight !== '' && $flight <= $diveDate) {
        $out[] = kay_t('Vol le {date} — le jour de la plongée ou avant.', ['{date}' => $flight]);
    } elseif (is_string($flight) && $flight !== '' && strtotime($flight) !== false
              && strtotime($flight) - strtotime($diveDate) <= 86400) {
        $out[] = kay_t('Vol le lendemain de la plongée ({date}).', ['{date}' => $flight]);
    }

    if (($brief['last_dive'] ?? '') === '2y+') {
        $out[] = kay_t('N’a pas plongé depuis plus de deux ans.');
    }

    return $out;
}
