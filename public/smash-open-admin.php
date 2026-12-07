<?php
/**
 * Smash Open desk tool. Command line only (the web gets a 404).
 *   php smash-open-admin.php list               entries and waiver status
 *   php smash-open-admin.php paid SO-XXXXXX     record an e-transfer
 *   php smash-open-admin.php approve SO-XXXXXX  approve playing up
 *   php smash-open-admin.php match SO-AAAAAA SO-BBBBBB  pair two players without partners
 *   php smash-open-admin.php partners           named partners who have not registered yet
 *   php smash-open-admin.php cancel SO-XXXXXX   cancel a registration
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
[$command, $ref] = [$argv[1] ?? '', strtoupper($argv[2] ?? '')];
$actions = ['paid' => 'smash_mark_paid', 'approve' => 'smash_approve', 'cancel' => 'smash_cancel'];

if ($command === 'match') {
    $other = strtoupper($argv[3] ?? '');
    $ok = smash_match($db, $ref, $other);
    echo $ok ? "Matched $ref and $other\n" : "No match: both need to be unpartnered in the same doubles event\n";
    exit($ok ? 0 : 1);
}
if (isset($actions[$command])) {
    $ok = $actions[$command]($db, $ref);
    echo $ok ? "Done: $command $ref\n" : "No change: check the reference $ref\n";
    exit($ok ? 0 : 1);
}
if ($command === 'list') {
    $rows = smash_query($db, 'SELECT r.reference, r.first_name, r.last_name, r.dob, r.paid_at, r.waiver_signature, r.photo_optout, r.sex, e.event, e.status, e.type, e.partner_name
        FROM entries e JOIN registrations r USING (reference) ORDER BY r.last_name, r.first_name')->fetchAll();
    foreach ($rows as $r) {
        $waiver = !smash_needs_waiver($r['dob']) ? 'adult' : ($r['waiver_signature'] !== '' ? 'waiver on file' : 'NO WAIVER');
        echo implode(' | ', [$r['reference'], "{$r['first_name']} {$r['last_name']}", smash_config()['events'][$r['event']]['name'], $r['status'], $r['paid_at'] ? 'paid' : 'unpaid', $waiver, $r['photo_optout'] ? 'NO PHOTOS' : '', $r['type'] !== 'doubles' ? '' : ($r['partner_name'] !== '' ? "with {$r['partner_name']}" : "NEEDS PARTNER ({$r['sex']})")]) . "\n";
    }
    exit;
}
if ($command === 'partners') {
    foreach (smash_missing_partners($db) as $m) {
        echo "{$m['partner']} | {$m['email']} | {$m['phone']} | {$m['event']} with {$m['player']} ({$m['reference']})\n";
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
fwrite(STDERR, "Use: list | paid REF | approve REF | match REF REF | partners | cancel REF | export\n");
exit(1);
