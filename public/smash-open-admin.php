<?php
/**
 * Smash Open desk tool. Command line only (the web gets a 404).
 *   php smash-open-admin.php list               entries and waiver status
 *   php smash-open-admin.php paid SO-XXXXXX     record an e-transfer and email the confirmation(s)
 *   php smash-open-admin.php pair SO-XXXXXX     email both partners their doubles confirmation again
 *   php smash-open-admin.php match SO-AAAAAA SO-BBBBBB  pair two players without partners
 *   php smash-open-admin.php partners           named partners who have not registered yet
 *   php smash-open-admin.php remind             email the 5-day partner reminders that are due
 *   php smash-open-admin.php confirm SO-XXXXXX  email the confirmation again
 *   php smash-open-admin.php invite SO-XXXXXX   email the partner invitation again
 *   php smash-open-admin.php partner-email SO-XXXXXX new@address   fix a mistyped partner email and resend
 *   php smash-open-admin.php cancel SO-XXXXXX   cancel a registration
 *   php smash-open-admin.php promote SO-XXXXXX  move a waitlisted doubles pair back in
 *   php smash-open-admin.php unblock            lift dashboard blocks after wrong sign-ins
 *   php smash-open-admin.php export > medaldesk.csv
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/smash-open-lib.php';
if (is_file($config = dirname(__DIR__) . '/private/naa_config.php')) {
    require_once $config;
}
$path = defined('SMASH_DB_PATH') ? SMASH_DB_PATH : dirname(__DIR__) . '/private/smash-open.sqlite';
if (!is_file($path)) {
    fwrite(STDERR, "No entries database yet.\n");
    exit(1);
}
$db = smash_db('sqlite:' . $path);
// REF can be the Entry ID (NSO-1501) or an old reference.
[$command, $ref] = [$argv[1] ?? '', smash_find_ref($db, $argv[2] ?? '')];
$actions = ['cancel' => 'smash_cancel', 'promote' => 'smash_promote'];

if ($command === 'paid') {
    require __DIR__ . '/mail-common.php';
    $r = smash_query($db, 'SELECT paid_at, payment FROM registrations WHERE reference = ? AND cancelled_at IS NULL', [$ref])->fetch();
    if (!$r || $r['paid_at'] || !smash_mark_paid($db, $ref)) {
        echo "No change: check the reference $ref (it may already be paid)\n";
        exit(1);
    }
    // A card entry paid by e-Transfer instead never had its partner invited.
    smash_send_paid_mail($db, $ref, $r['payment'] === 'card');
    echo "Done: paid $ref, confirmation emailed\n";
    exit;
}
if ($command === 'pair') {
    require __DIR__ . '/mail-common.php';
    $mails = smash_pair_mails($db, $ref);
    foreach ($mails as $mail) {
        if (!naa_send_mail($mail['subject'], $mail['body'], NAA_MAIL_TO, 0.0, $mail['to'], false, $mail['html'])) {
            echo "Not sent: {$mail['subject']}\n";
            exit(1);
        }
    }
    echo $mails ? count($mails) . " pair confirmations sent for $ref\n" : "Nothing to send: both partners need to be registered and paid\n";
    exit($mails ? 0 : 1);
}

if ($command === 'confirm') {
    require __DIR__ . '/mail-common.php';
    $mail = smash_confirmation($db, $ref);
    $ok = $mail && naa_send_mail($mail['subject'], $mail['body'], NAA_MAIL_TO, 0.0, $mail['to'], false, $mail['html']);
    echo $ok ? "Confirmation sent for $ref\n" : "Not sent: check the reference $ref\n";
    exit($ok ? 0 : 1);
}
if ($command === 'partner-email') {
    if (!smash_change_partner_email($db, $ref, $argv[3] ?? '')) {
        echo "No change: check the reference $ref and the email address\n";
        exit(1);
    }
    echo "Partner email updated for $ref\n";
    $command = 'invite';
}
if ($command === 'invite') {
    require __DIR__ . '/mail-common.php';
    $mail = smash_partner_invite($db, $ref);
    $ok = $mail && naa_send_mail($mail['subject'], $mail['body'], NAA_MAIL_TO, 0.0, $mail['to'], false, $mail['html']);
    echo $ok ? "Invitation sent for $ref\n" : "Not sent: no partner is waiting to register for $ref\n";
    exit($ok ? 0 : 1);
}
if ($command === 'unblock') {
    require __DIR__ . '/smash-open-dash-lib.php';
    echo 'Unblocked. Wrong tries forgotten: ', smash_dash_unblock($db), "\n";
    // The per-number pause is lifted too, so the right PIN works straight away.
    $db->exec('CREATE TABLE IF NOT EXISTS dashboard_fails (phone TEXT, at INTEGER)');
    $db->exec('DELETE FROM dashboard_fails');
    exit;
}
if ($command === 'remind') {
    require __DIR__ . '/mail-common.php';
    $failed = 0;
    foreach (smash_due_reminders($db, time()) as $due) {
        // Marked first: a mail fault must never turn into the same reminder every day.
        smash_mark_reminded($db, $due['reference']);
        foreach ($due['mails'] as $mail) {
            $failed += naa_send_mail($mail['subject'], $mail['body'], NAA_MAIL_TO, 0.0, $mail['to'], false, $mail['html']) ? 0 : 1;
        }
        echo date('c'), " reminder sent for {$due['reference']}\n";
    }
    if ($failed) {
        echo date('c'), " $failed reminder email(s) failed\n";
    }
    exit($failed ? 1 : 0);
}
if ($command === 'match') {
    $other = smash_find_ref($db, $argv[3] ?? '');
    $ok = smash_match($db, $ref, $other);
    echo $ok ? "Matched $ref and $other\n" : "No match: both need to be unpartnered in the same doubles event\n";
    if ($ok) {
        require __DIR__ . '/mail-common.php';
        smash_send_waitlist_mail($db);
    }
    if ($ok && smash_pair_mails($db, $ref)) {
        echo "Both are paid. To email them the confirmation: pair $ref\n";
    }
    exit($ok ? 0 : 1);
}
if (isset($actions[$command])) {
    $ok = $actions[$command]($db, $ref);
    echo $ok ? "Done: $command $ref\n" : "No change: check the reference $ref\n";
    exit($ok ? 0 : 1);
}
if ($command === 'list') {
    $rows = smash_query($db, 'SELECT r.reference, r.first_name, r.last_name, r.dob, r.paid_at, r.waiver_signature, r.photo_optout, r.sex, r.consent_type, r.entry_no, e.event, e.status, e.type, e.partner_name
        FROM entries e JOIN registrations r USING (reference) ORDER BY r.last_name, r.first_name')->fetchAll();
    foreach ($rows as $r) {
        $waiver = $r['consent_type'] === 'ADULT_SELF' ? 'waiver: self'
            : ($r['waiver_signature'] !== '' ? "waiver: {$r['waiver_signature']}" : 'NO WAIVER');
        echo implode(' | ', [smash_id_of($r), "{$r['first_name']} {$r['last_name']}", smash_config()['events'][$r['event']]['name'], $r['status'], $r['paid_at'] ? 'paid' : 'unpaid', $waiver, $r['photo_optout'] ? 'NO PHOTOS' : '', $r['type'] !== 'doubles' ? '' : ($r['partner_name'] !== '' ? "with {$r['partner_name']}" : "NEEDS PARTNER ({$r['sex']})")]) . "\n";
    }
    exit;
}
if ($command === 'partners') {
    foreach (smash_missing_partners($db) as $m) {
        echo "{$m['partner']} | {$m['email']} | {$m['phone']} | {$m['event']} with {$m['player']} ({$m['entry_id']})\n";
    }
    exit;
}
if ($command === 'export') {
    $result = smash_export($db);
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Player Name', 'Event', 'Sex', 'Age Category', 'Club', 'Partner'], ',', '"', '');
    foreach ($result['rows'] as $row) {
        // Stop spreadsheet programs treating typed text as a formula.
        fputcsv($out, array_map(static fn($v) => preg_match('/^[=+\-@]/', $v) ? "'$v" : $v, $row), ',', '"', '');
    }
    foreach ($result['problems'] as $problem) {
        fwrite(STDERR, "Left out: $problem\n");
    }
    exit;
}
fwrite(STDERR, "Use: list | paid REF | match REF REF | pair REF | partners | remind | confirm REF | invite REF | partner-email REF EMAIL | cancel REF | promote REF | unblock | export\n");
exit(1);
