<?php
declare(strict_types=1);

require __DIR__ . '/_boot.php';
$admin = kay_admin($db);

$id = (string) ($_GET['id'] ?? '');
$b  = preg_match('/^[a-f0-9-]{36}$/', $id) ? kay_booking_get($db, $id) : null;
if ($b === null) {
    http_response_code(404);
    kay_page_start(kay_t('Introuvable'), 'bookings.php', $admin);
    echo '<section class="card"><h1>' . kay_th('Réservation introuvable') . '</h1><p><a href="bookings.php">'
        . kay_th('← Réservations') . '</a></p></section>';
    kay_page_end();
    exit;
}

$self  = kay_url('booking.php', ['id' => $b['id']]);
$error = null;

if (kay_posted($admin)) {
    $do = (string) ($_POST['do'] ?? '');
    switch ($do) {
        case 'status':
            $error = kay_booking_act($db, $b, (string) ($_POST['action'] ?? ''), $admin['id']);
            $ok = 'moved';
            break;
        case 'pay':
            $error = kay_payment_add($db, $b, (string) ($_POST['kind'] ?? ''), (int) ($_POST['amount'] ?? 0),
                (string) ($_POST['method'] ?? ''), $admin['id']);
            $ok = 'paid';
            break;
        case 'edit':
            $error = kay_booking_edit($db, $b, $_POST, $admin['id']);
            $ok = 'saved';
            break;
        case 'gear':
            if ($b['email'] === '') {
                $error = kay_t('Cette réservation n’a pas d’adresse e-mail : envoyez le lien par WhatsApp.');
                break;
            }
            $sent = kay_send_email(kay_gear_email($b), ['booking' => (string) $b['id'], 'kind' => 'gear']);
            kay_note_add($db, $b['customer_id'] !== null ? (int) $b['customer_id'] : null, (string) $b['id'],
                $admin['id'], 'log', $sent
                    ? kay_t('Questionnaire des tailles envoyé à {email}.', ['{email}' => $b['email']])
                    : kay_t('Échec de l’envoi du questionnaire.'));
            kay_redirect($self . '&m=' . ($sent ? 'gearsent' : 'notsent'));
        case 'resend':
            if ($b['email'] === '' || !in_array($b['status'], KAY_ACTIVE, true)) {
                $error = kay_t('Seule une réservation confirmée, avec une adresse e-mail, reçoit une confirmation.');
                break;
            }
            $sent = kay_send_email(kay_booking_emails(kay_booking_email_row($b))['diver'],
                ['booking' => (string) $b['id'], 'kind' => 'diver']);
            kay_note_add($db, $b['customer_id'] !== null ? (int) $b['customer_id'] : null, (string) $b['id'],
                $admin['id'], 'log', $sent
                    ? kay_t('Confirmation renvoyée à {email}.', ['{email}' => $b['email']])
                    : kay_t('Échec de l’envoi de la confirmation.'));
            kay_redirect($self . '&m=' . ($sent ? 'sent' : 'notsent'));
        default:
            $error = kay_t('Action inconnue.');
    }
    if ($error === null) {
        kay_redirect($self . '&m=' . $ok);
    }
    $b = kay_booking_get($db, $id) ?? $b;
}

$m        = kay_booking_money($b);
$payments = kay_payments_for($db, $b['id']);
$notes    = kay_notes_for($db, null, $b['id']);
// What was actually sent to this diver, and what the provider said about it.
$mails    = kay_mail_log($db, 8, (string) $b['id']);
$phone    = (string) ($b['customer_phone'] ?? '');
$wa       = kay_whatsapp_url($phone);
$online   = $b['paid_at'] !== null && $b['status'] !== 'refunded' ? (int) round($b['deposit_mxn_cents'] / 100) : 0;
$isClosed = kay_date_closed($db, (string) $b['dive_date']);
$gear     = kay_gear_for($db, (string) $b['id']);
$gearUrl  = kay_gear_url($b);
$gearKind = kay_gear_kind($b);

kay_page_start($b['name'], 'bookings.php', $admin);
?>
<p class="crumbs"><a href="bookings.php"><?= kay_th('← Réservations') ?></a></p>
<header class="head">
  <div>
    <h1><?= kay_h($b['name']) ?> <?= kay_status_badge($b['status']) ?></h1>
    <p class="muted"><?= kay_h(kay_product_name($b['product'])) ?> · <?= kay_h(kay_dives_text((int) $b['dives'])) ?> ·
      <?= kay_h(kay_ucfirst(kay_date_long($b['dive_date']))) ?> · <?= kay_h(kay_slot_text($b['start_slot'], (string) $b['start_note'])) ?></p>
  </div>
  <div class="head__actions">
<?php foreach (KAY_ACTIONS[$b['status']] ?? [] as $action):
    $risky = in_array($action, ['cancel', 'refund', 'no_show'], true); ?>
    <form method="post" class="inline">
      <?= kay_csrf_field($admin) ?>
      <input type="hidden" name="do" value="status"><input type="hidden" name="action" value="<?= kay_h($action) ?>">
      <button class="btn <?= $risky ? 'btn--danger' : ($action === 'complete' || $action === 'confirm' ? 'btn--primary' : 'btn--ghost') ?>"
        <?= $risky ? 'data-confirm="' . kay_th('{action} ?', ['{action}' => kay_t(KAY_ACTION_LABELS[$action])]) . '"' : '' ?>><?= kay_th(KAY_ACTION_LABELS[$action]) ?></button>
    </form>
<?php endforeach; ?>
  </div>
</header>
<?= kay_error_box($error) ?>
<?php if (in_array('refund', KAY_ACTIONS[$b['status']] ?? [], true)): ?>
<p class="note small"><?= kay_th('« Marquer remboursée » enregistre le remboursement ici ; l’argent se rend depuis le tableau de bord Mercado Pago.') ?></p>
<?php endif; ?>
<?php if ($isClosed && in_array($b['status'], ['paid', 'confirmed', 'pending'], true)): ?>
<p class="note small"><?= kay_th('Ce jour est fermé aux réservations en ligne. Cette réservation reste valable.') ?></p>
<?php endif; ?>

<div class="cols">
  <div class="cols__main">
    <section class="card">
      <header class="card__head"><h2><?= kay_th('Détails') ?></h2></header>
      <dl class="facts">
        <div><dt><?= kay_th('Plongée') ?></dt><dd><?= kay_h(kay_ucfirst(kay_date_long($b['dive_date']))) ?></dd></div>
        <div><dt><?= kay_th('Départ') ?></dt><dd><?= kay_h(kay_slot_text($b['start_slot'], (string) $b['start_note'])) ?></dd></div>
        <div><dt><?= kay_th('Sortie') ?></dt><dd><?= kay_h(kay_product_name($b['product'])) ?> · <?= kay_h(kay_dives_text((int) $b['dives'])) ?></dd></div>
<?php if (($b['sites'] ?? '') !== ''): ?>
        <div><dt><?= kay_th('Sites') ?></dt><dd><?= kay_h(kay_sites_label((string) $b['sites'])) ?></dd></div>
<?php endif; ?>
        <div><dt><?= kay_th('Plongeurs') ?></dt><dd><?= (int) $b['divers'] ?></dd></div>
        <div><dt><?= kay_th('Niveau') ?></dt><dd><?= kay_h($b['certification'] !== '' ? $b['certification'] : '—') ?></dd></div>
        <div><dt><?= kay_th('Transport') ?></dt><dd><?= kay_h(kay_pickup_name($b['pickup'])) ?></dd></div>
<?php if (($b['trip'] ?? '') !== ''):
    // The other days booked and paid with this one.
    $tripDays = kay_trip_rows($db, (string) $b['id']); ?>
        <div><dt><?= kay_th('Plusieurs jours') ?></dt><dd>
<?php foreach ($tripDays as $n => $d): ?>
          <?= $n > 0 ? '<br>' : '' ?><?= $d['id'] === $b['id']
              ? '<b>' . kay_h(kay_date_short((string) $d['dive_date']) . ' · ' . kay_product_name((string) $d['product'])) . '</b>'
              : '<a href="booking.php?id=' . kay_h((string) $d['id']) . '">' . kay_h(kay_date_short((string) $d['dive_date']) . ' · ' . kay_product_name((string) $d['product'])) . '</a>' ?>
<?php endforeach; ?>
          <br><span class="small muted"><?= kay_th('Payés ensemble, avec la remise de plusieurs jours.') ?></span></dd></div>
<?php endif; ?>
        <div><dt><?= kay_th('Langue') ?></dt><dd><?= kay_h(strtoupper($b['locale'])) ?></dd></div>
<?php
/* Who sent them, when anyone did. Hidden rather than shown as a dash: most
   bookings name nobody, and a row of empty dashes buries the ones that do. */
$refName = kay_referral_name($db, (string) ($b['referral_slug'] ?? ''), (string) ($b['referral_text'] ?? ''));
if ($refName !== ''): ?>
        <div><dt><?= kay_th('Recommandé par') ?></dt><dd><?= kay_h($refName) ?></dd></div>
<?php endif; ?>
        <div><dt><?= kay_th('Origine') ?></dt><dd><?= $b['source'] === 'manual' ? kay_th('Saisie dans l’admin') : kay_th('Site web') ?></dd></div>
        <div><dt><?= kay_th('Reçue') ?></dt><dd><?= kay_h(kay_when($b['created_at'])) ?></dd></div>
        <div><dt><?= kay_th('Référence') ?></dt><dd><code><?= kay_h($b['id']) ?></code></dd></div>
<?php if ($b['payment_id'] !== null): ?>
        <div><dt><?= kay_th('Paiement MP') ?></dt><dd><code><?= kay_h($b['payment_id']) ?></code></dd></div>
<?php endif; ?>
      </dl>
      <details class="edit">
        <summary class="btn btn--ghost"><?= kay_th('Modifier la réservation') ?></summary>
        <form method="post" class="stack">
          <?= kay_csrf_field($admin) ?>
          <input type="hidden" name="do" value="edit">
          <?= kay_booking_fields([
              'product' => $b['product'], 'option' => (int) $b['dives'], 'date' => $b['dive_date'],
              'slot' => $b['start_slot'], 'slotNote' => $b['start_note'], 'divers' => (int) $b['divers'],
              'pickup' => $b['pickup'], 'cert' => $b['certification'], 'name' => $b['name'], 'email' => $b['email'],
              'sites' => (string) ($b['sites'] ?? ''),
          ], false) ?>
          <p class="small muted"><?= kay_th('Changer la sortie, le nombre de plongeurs ou le transport recalcule le prix depuis le catalogue. Les paiements déjà reçus ne changent pas.') ?></p>
          <button class="btn btn--primary"><?= kay_th('Enregistrer') ?></button>
        </form>
      </details>
    </section>

<?php
/* What the diver told us before the day. Above the sizes on purpose: a size
   is a fact to look up, this is something to have read before meeting them. */
$brief = kay_brief_for($db, (string) $b['id']);
$flags = $brief === null ? [] : kay_brief_flags($brief, (string) $b['dive_date']);
$wants = $brief === null || $brief['wants'] === '' ? [] : explode(',', (string) $brief['wants']);
if ($brief !== null && kay_brief_filled($brief)): ?>
    <section class="card">
      <header class="card__head"><h2><?= kay_th('Avant la plongée') ?></h2></header>
<?php foreach ($flags as $flag): ?>
      <p class="alert" role="note"><?= kay_h($flag) ?></p>
<?php endforeach; ?>
      <dl class="srow">
<?php if ($brief['last_dive'] !== ''): ?>
        <div><dt><?= kay_th('Dernière plongée') ?></dt>
          <dd><?= kay_th(KAY_BRIEF_LAST_TEXT[$brief['last_dive']] ?? $brief['last_dive']) ?></dd></div>
<?php endif; ?>
<?php if ($brief['dives_total'] !== ''): ?>
        <div><dt><?= kay_th('Plongées au total') ?></dt><dd><?= kay_h($brief['dives_total']) ?></dd></div>
<?php endif; ?>
<?php if ($brief['cenote_before'] !== null): ?>
        <div><dt><?= kay_th('A déjà plongé un cenote') ?></dt>
          <dd><?= (int) $brief['cenote_before'] ? kay_th('Oui') : kay_th('Non') ?></dd></div>
<?php endif; ?>
<?php if ($wants !== []): ?>
        <div><dt><?= kay_th('Vient pour') ?></dt>
          <dd><?= kay_h(implode(' · ', array_map(
                static fn(string $w): string => kay_t(KAY_BRIEF_WANTS_TEXT[$w] ?? $w), $wants))) ?></dd></div>
<?php endif; ?>
<?php if ($brief['own_gear'] !== ''): ?>
        <div><dt><?= kay_th('Matériel personnel') ?></dt><dd><?= kay_h($brief['own_gear']) ?></dd></div>
<?php endif; ?>
<?php if ($brief['diet'] !== ''): ?>
        <div><dt><?= kay_th('Allergies / régime') ?></dt><dd><?= kay_h($brief['diet']) ?></dd></div>
<?php endif; ?>
<?php if (($brief['flight_date'] ?? null) !== null): ?>
        <div><dt><?= kay_th('Vol') ?></dt><dd><?= kay_h(kay_date_short((string) $brief['flight_date'])) ?></dd></div>
<?php endif; ?>
<?php if ($brief['guide_lang'] !== ''): ?>
        <div><dt><?= kay_th('Langue souhaitée') ?></dt><dd><?= kay_h(strtoupper($brief['guide_lang'])) ?></dd></div>
<?php endif; ?>
<?php if ($brief['occasion'] !== ''): ?>
        <div><dt><?= kay_th('Occasion') ?></dt><dd><?= kay_h($brief['occasion']) ?></dd></div>
<?php endif; ?>
      </dl>
    </section>
<?php endif; ?>

    <section class="card">
      <header class="card__head"><h2><?= kay_th('Tailles de l’équipement') ?></h2>
        <?php if ($gear !== []): ?><span class="muted small"><?= kay_h(kay_tn(count($gear), '{n} fiche', '{n} fiches')) ?></span><?php endif; ?></header>
<?php if ($gear === []): ?>
      <p class="empty"><?= kay_th('Le client n’a pas encore envoyé ses tailles.') ?></p>
<?php else: ?>
      <div class="table-wrap"><table class="table table--stack table--compact table--gear">
        <thead><tr><th scope="col"><?= kay_th('Nom') ?></th>
<?php if ($gearKind === 'dive'): ?>
          <th scope="col"><?= kay_th('Taille') ?></th><th scope="col"><?= kay_th('Poids') ?></th>
<?php endif; ?>
          <th scope="col"><?= kay_th('Pointure') ?></th>
<?php if ($gearKind === 'dive'): ?>
          <th scope="col"><?= kay_th('Combinaison') ?></th><th scope="col">BCD</th><th scope="col"><?= kay_th('Palmes') ?></th>
<?php endif; ?></tr></thead>
        <tbody>
<?php foreach ($gear as $n => $g):
    $size = static fn(string $v): string => $v === '?' ? kay_th('à voir') : kay_h($v); ?>
          <tr>
            <td data-label="<?= kay_th('Nom') ?>"><?= kay_h($g['name'] !== '' ? $g['name'] : '#' . $n) ?></td>
<?php if ($gearKind === 'dive'): ?>
            <td data-label="<?= kay_th('Taille') ?>"><?= $g['height_cm'] !== null ? kay_num((int) $g['height_cm'] / 100, 2) . ' m' : '—' ?></td>
            <td data-label="<?= kay_th('Poids') ?>"><?= $g['weight_kg'] !== null ? (int) $g['weight_kg'] . ' kg' : '—' ?></td>
<?php endif; ?>
            <td data-label="<?= kay_th('Pointure') ?>"><?= kay_h($g['shoe']) ?></td>
<?php if ($gearKind === 'dive'): ?>
            <td data-label="<?= kay_th('Combinaison') ?>"><?= $size($g['wetsuit']) ?></td>
            <td data-label="BCD"><?= $size($g['bcd']) ?></td>
            <td data-label="<?= kay_th('Palmes') ?>"><?= $size($g['fins']) ?></td>
<?php endif; ?>
          </tr>
<?php endforeach; ?>
        </tbody>
      </table></div>
<?php endif; ?>
<?php if (in_array($b['status'], KAY_GEAR_STATUSES, true)): ?>
      <div class="gear-share">
        <label class="field field--wide"><span><?= kay_th('Lien du questionnaire') ?></span>
          <input readonly value="<?= kay_h($gearUrl) ?>" data-select></label>
        <div class="actions">
<?php if ($b['email'] !== ''): ?>
          <form method="post" class="inline"><?= kay_csrf_field($admin) ?><input type="hidden" name="do" value="gear">
            <button class="btn btn--ghost" data-confirm="<?= kay_th('Envoyer le questionnaire à {email} ?', ['{email}' => $b['email']]) ?>"><?= kay_th('Envoyer par e-mail') ?></button></form>
<?php endif; ?>
          <a class="btn btn--ghost" target="_blank" rel="noopener"
             href="<?= kay_h(($wa !== null ? $wa : 'https://wa.me/') . '?text=' . rawurlencode(strtr((string) (kay_messages(in_array($b['locale'], ['en', 'es', 'fr'], true) ? $b['locale'] : 'en')['emails']['gear']['whatsapp'] ?? ''), ['{name}' => $b['name']]) . ' ' . $gearUrl)) ?>"><?= kay_th('Envoyer par WhatsApp') ?></a>
        </div>
      </div>
<?php endif; ?>
    </section>

    <section class="card">
      <header class="card__head"><h2><?= kay_th('Historique') ?></h2></header>
      <form method="post" action="note.php" class="note-form">
        <?= kay_csrf_field($admin) ?>
        <input type="hidden" name="action" value="add">
        <input type="hidden" name="booking_id" value="<?= kay_h($b['id']) ?>">
        <input type="hidden" name="customer_id" value="<?= (int) ($b['customer_id'] ?? 0) ?>">
        <input type="hidden" name="back" value="<?= kay_h($self) ?>">
        <label class="sr-only" for="note-body"><?= kay_th('Note') ?></label>
        <textarea id="note-body" name="body" rows="2" placeholder="<?= kay_th('Une note sur cette réservation…') ?>" required></textarea>
        <div class="note-form__row">
          <select name="kind" aria-label="<?= kay_th('Type') ?>">
<?php foreach (KAY_NOTE_KINDS as $k => $label): if ($k === 'log') continue; ?>
            <option value="<?= $k ?>"><?= kay_th($label) ?></option>
<?php endforeach; ?>
          </select>
          <input type="date" name="due_on" aria-label="<?= kay_th('Échéance (pour « À faire »)') ?>">
          <button class="btn btn--ghost"><?= kay_th('Ajouter') ?></button>
        </div>
      </form>
      <?= kay_timeline($notes, $admin, $self) ?>
    </section>
  </div>

  <aside class="cols__side">
    <section class="card">
      <header class="card__head"><h2><?= kay_th('Paiement') ?></h2></header>
      <dl class="money">
        <div><dt><?= kay_th('Total') ?></dt><dd><?= kay_mxn($m['total']) ?><small><?= kay_usd((int) round($b['total_usd_cents'] / 100)) ?></small></dd></div>
        <div><dt><?= kay_th('Acompte en ligne') ?></dt><dd><?= $b['paid_at'] !== null ? kay_mxn($online) : '<span class="muted">' . ($b['source'] === 'web' ? kay_th('non payé') : '—') . '</span>' ?></dd></div>
<?php foreach ($payments as $p): ?>
        <div><dt><?= kay_th(KAY_PAYMENT_KINDS[$p['kind']] ?? $p['kind']) ?> · <?= kay_th(KAY_PAYMENT_METHODS[$p['method']] ?? $p['method']) ?>
          <small><?= kay_h(kay_when($p['created_at'])) ?><?= $p['author'] ? ' · ' . kay_h($p['author']) : '' ?></small></dt>
          <dd><?= kay_mxn((int) $p['amount_mxn_cents'] / 100) ?></dd></div>
<?php endforeach; ?>
        <div class="money__total"><dt><?= $m['balance'] < 0 ? kay_th('Trop-perçu') : kay_th('Reste à payer') ?></dt>
          <dd class="<?= $m['due'] > 0 ? 'due' : '' ?>"><?= kay_mxn(abs($m['balance'])) ?></dd></div>
      </dl>
<?php if (in_array($b['status'], ['paid', 'confirmed', 'completed', 'no_show', 'pending'], true)): ?>
      <form method="post" class="stack">
        <?= kay_csrf_field($admin) ?>
        <input type="hidden" name="do" value="pay">
        <div class="grid grid--2">
          <label class="field"><span><?= kay_th('Type') ?></span><select name="kind">
<?php foreach (KAY_PAYMENT_KINDS as $k => $label): ?>
            <option value="<?= $k ?>"<?= ($m['due'] > 0 && $k === 'balance') ? ' selected' : '' ?>><?= kay_th($label) ?></option>
<?php endforeach; ?>
          </select></label>
          <label class="field"><span><?= kay_th('Montant (MXN)') ?></span>
            <input type="number" name="amount" min="1" step="1" value="<?= $m['due'] > 0 ? $m['due'] : '' ?>" required></label>
        </div>
        <label class="field"><span><?= kay_th('Moyen') ?></span><select name="method">
<?php foreach (KAY_PAYMENT_METHODS as $k => $label): ?>
          <option value="<?= $k ?>"><?= kay_th($label) ?></option>
<?php endforeach; ?>
        </select></label>
        <button class="btn btn--primary btn--block"><?= kay_th('Enregistrer le paiement') ?></button>
      </form>
<?php endif; ?>
    </section>

    <section class="card">
      <header class="card__head"><h2><?= kay_th('Contact') ?></h2></header>
      <ul class="contact">
<?php if ($b['email'] !== ''): ?>
        <li><a href="mailto:<?= kay_h($b['email']) ?>"><?= kay_h($b['email']) ?></a></li>
<?php endif; ?>
<?php if ($phone !== ''): ?>
        <li><a href="tel:<?= kay_h(preg_replace('/[^\d+]/', '', $phone)) ?>"><?= kay_h($phone) ?></a>
          <?= $wa !== null ? ' · <a href="' . kay_h($wa) . '" target="_blank" rel="noopener">WhatsApp</a>' : '' ?></li>
<?php endif; ?>
<?php if ($b['customer_id'] !== null): ?>
        <li><a href="<?= kay_h(kay_url('customer.php', ['id' => $b['customer_id']])) ?>"><?= kay_th('Fiche client →') ?></a></li>
<?php endif; ?>
      </ul>
<?php if ($b['email'] !== '' && in_array($b['status'], KAY_ACTIVE, true)): ?>
      <form method="post">
        <?= kay_csrf_field($admin) ?>
        <input type="hidden" name="do" value="resend">
        <button class="btn btn--ghost btn--block" data-confirm="<?= kay_th('Renvoyer la confirmation à {email} ?', ['{email}' => $b['email']]) ?>"><?= kay_th('Renvoyer la confirmation') ?></button>
      </form>
<?php endif; ?>
    </section>

    <section class="card">
      <header class="card__head"><h2><?= kay_th('E-mails') ?></h2></header>
<?php if ($mails === []): ?>
      <p class="empty"><?= kay_th('Aucun e-mail envoyé pour cette réservation.') ?>
        <a href="system.php"><?= kay_th('Système →') ?></a></p>
<?php else: ?>
      <ul class="rows rows--tight">
<?php foreach ($mails as $mail): ?>
        <li class="row">
          <div class="row__main"><?= kay_h(kay_mail_kind((string) $mail['kind'])) ?>
            <span class="muted block small"><?= kay_h(kay_when($mail['sent_at'])) ?> · <?= kay_h((string) $mail['recipient']) ?></span>
<?php if ((int) $mail['ok'] !== 1 && (string) $mail['error'] !== ''): ?>
            <span class="late block small"><?= kay_h((string) $mail['error']) ?></span>
<?php endif; ?></div>
          <div class="row__end"><?= (int) $mail['ok'] === 1
                ? '<span class="ok">' . kay_th('parti') . '</span>'
                : '<span class="late">' . kay_th('refusé') . '</span>' ?></div>
        </li>
<?php endforeach; ?>
      </ul>
<?php endif; ?>
    </section>
  </aside>
</div>
<?php kay_page_end();
