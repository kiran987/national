<?php
// Run: php tests/smash-open-dashboard.test.php   (all data below is made up)
require __DIR__ . '/../public/smash-open-lib.php';
require __DIR__ . '/../public/smash-open-dash-lib.php';

$fails = 0;
$count = 0;
function check(string $what, $expected, $actual): void
{
    global $fails, $count;
    $count++;
    if ($expected !== $actual) {
        $fails++;
        echo "FAIL: $what\n  expected " . var_export($expected, true) . "\n  got      " . var_export($actual, true) . "\n";
    }
}

$db = smash_db('sqlite::memory:');
$add = static function (string $first, array $over = []) use (&$db): string {
    $v = smash_validate(array_merge([
        'first_name' => $first, 'last_name' => 'Player', 'dob' => '1995-05-05', 'sex' => 'M', 'club' => '', 'payment' => 'etransfer',
        'email' => 'p@example.com', 'phone' => '3065550100', 'singles' => '', 'doubles' => '', 'notice' => '1', 'privacy' => '1',
        'partner_email' => 'q@example.com', 'partner_phone' => '3065550199',
    ], $over));
    if ($v['errors']) {
        throw new RuntimeException(implode(' ', $v['errors']));
    }
    return smash_register($db, $v['clean'])['reference'];
};
$md = static function () use ($db): array {
    $row = array_values(array_filter(smash_dashboard($db), static fn($d) => $d['id'] === 'MD'))[0];
    return [$row['completed'], $row['waiting'], $row['pending'], $row['waitlist']];
};

check('every division is listed, even empty ones', count(smash_config()['events']), count(smash_dashboard($db)));
$a = $add('Ann', ['doubles' => 'MD', 'partner_name' => 'Bob Player', 'singles' => 'MS']);
check('an unpaid entry is payment pending', [0, 0, 1, 0], $md());
smash_mark_paid($db, $a);
check('paid with no partner yet is waiting for partner', [0, 1, 0, 0], $md());
$b = $add('Bob', ['doubles' => 'MD', 'partner_name' => 'Ann Player']);
check('partner registered but unpaid: one waiting, one pending', [0, 1, 1, 0], $md());
smash_mark_paid($db, $b);
check('both paid counts as one completed pair', [1, 0, 0, 0], $md());
$c = $add('Cal', ['doubles' => 'MD', 'partner_needed' => '1']);
smash_mark_paid($db, $c);
check('a paid player wanting a match is waiting for partner', [1, 1, 0, 0], $md());
smash_cancel($db, $c);
check('cancelled entries are not counted', [1, 0, 0, 0], $md());
$ms = array_values(array_filter(smash_dashboard($db), static fn($d) => $d['id'] === 'MS'))[0];
check('a paid singles entry is completed', [1, 0, 0, 12, 'singles'], [$ms['completed'], $ms['waiting'], $ms['pending'], $ms['cap'], $ms['type']]);
check('the counts carry no names', false, str_contains(json_encode(smash_dashboard($db)), 'Player'));

// Entry rows: first name and last initial only
$db = $db2 = smash_db('sqlite::memory:');
$one = $add('Ann', ['last_name' => 'Lee', 'doubles' => 'MD', 'partner_name' => 'Bobby Ray']);
$two = $add('Bobby', ['last_name' => 'Ray', 'doubles' => 'MD', 'partner_name' => 'Ann Lee']);
$solo = $add('Cassandra', ['last_name' => 'Ng', 'singles' => 'MS', 'doubles' => 'MD', 'partner_needed' => '1', 'photo_optout' => '1', 'payment' => 'card', 'club' => 'Hidden Club']);
$lone = $add('Deepak', ['last_name' => 'Rao', 'doubles' => 'MD', 'partner_name' => 'Evan Stone']);
foreach ([$one, $two, $solo, $lone] as $ref) {
    smash_mark_paid($db2, $ref);
}
smash_query($db2, 'UPDATE registrations SET paid_at = NULL WHERE reference = ?', [$solo]);
$rows = smash_dashboard_entries($db2);
$pick = static fn(string $section, string $event) => array_values(array_filter($rows, static fn($r) => $r['section'] === $section && $r['event'] === $event));
check('a complete pair is one row with both short names', [['Ann L.', 'Bobby R.']], array_column($pick('completed', 'MD'), 'names'));
check('and both Entry IDs', [['NSO-1501', 'NSO-1502']], array_column($pick('completed', 'MD'), 'refs'));
check('waiting row says who is awaited', [[['Deepak R.'], 'Waiting for Evan S.']], array_map(static fn($r) => [$r['names'], $r['note']], $pick('waiting', 'MD')));
check('unpaid player wanting a match', [[['Cassandra N.'], 'Needs a partner match', 'Unpaid, card', true]], array_map(static fn($r) => [$r['names'], $r['note'], $r['payment'], $r['optout']], $pick('pending', 'MD')));
check('unpaid singles is listed too', 1, count($pick('pending', 'MS')));
$json = json_encode($rows);
check('no full last names, contacts, birth dates or clubs', false, (bool)preg_match('/\bLee\b|\bRay\b|\bRao\b|\bStone\b|example\.com|306555|1995-05-05|Hidden Club/', $json));

$db = smash_db('sqlite::memory:');
// Recording an e-Transfer (admin only)
$db = $pay = smash_db('sqlite::memory:');
$a = $add('Payer', ['singles' => 'MS']);                       // owes $35, NSO-1501
$b = $add('Splitter', ['singles' => 'MS', 'payment' => 'card']); // owes $35, NSO-1502
$rec = static fn(array $over = []) => smash_record_etransfer($pay, array_merge(
    ['entry' => 'NSO-1501', 'reference' => 'CA1abc234', 'date' => '2026-12-07', 'amount' => '35'], $over), 'Admin Person', '2026-12-08');
$paidAt = static fn(string $ref) => smash_query($pay, 'SELECT paid_at FROM registrations WHERE reference = ?', [$ref])->fetchColumn();
foreach ([['entry' => 'NSO-9999'], ['reference' => ''], ['reference' => '<script>'], ['date' => '2026-12-09'], ['date' => 'yesterday'], ['amount' => '0'], ['amount' => '-5'], ['amount' => 'abc']] as $bad) {
    check('refused: ' . json_encode($bad), false, $rec($bad)['ok']);
}
check('nothing saved by refused attempts', 0, (int)$pay->query('SELECT COUNT(*) FROM payments')->fetchColumn());
$r = $rec();
check('a full payment marks the entry paid', [true, true, $a], [$r['ok'], $r['paid'], $r['ref']]);
check('and it is stored paid', true, (bool)$paidAt($a));
check('who recorded what is kept', [['CA1ABC234', '2026-12-07', 3500, 'Admin Person']],
    array_map(static fn($p) => [$p['transfer_ref'], $p['paid_on'], (int)$p['cents'], $p['recorded_by']], smash_payments($pay)));
check('the same entry cannot be paid twice', false, $rec(['reference' => 'CA1other99'])['ok']);
check('one e-Transfer cannot pay two entries', false, $rec(['entry' => 'NSO-1502', 'reference' => 'ca1abc234'])['ok']);
$r = $rec(['entry' => 'nso-1502', 'reference' => 'CA2part', 'amount' => '20']);
check('a short payment is recorded but not confirmed', [true, false, false], [$r['ok'], $r['paid'], (bool)$paidAt($b)]);
check('it says what is still owed', true, str_contains($r['message'], '$15.00'));
$r = $rec(['entry' => 'NSO-1502', 'reference' => 'CA2rest', 'amount' => '20.00']);
check('the rest completes it and flags the extra', [true, true], [$r['paid'], str_contains($r['message'], 'refund $5.00')]);
check('a card entry paid by e-Transfer is recorded as e-Transfer', 'etransfer', smash_query($pay, 'SELECT payment FROM registrations WHERE reference = ?', [$b])->fetchColumn());

// Only listed numbers may record, and each form carries its own proof
check('admin by list only', [true, false], [smash_dash_is_admin(['3065550111'], '3065550111'), smash_dash_is_admin(['3065550111'], '3065550122')]);
check('form proof is tied to the signed-in cookie', false, smash_dash_csrf('cookie-a', 'secret') === smash_dash_csrf('cookie-b', 'secret'));

// Who is signed in
check('the saved name is shown', 'Kim', smash_dash_name(['3065550111' => 'Kim'], '3065550111'));
check('without a name, only the last four digits', 'Number ending 0111', smash_dash_name([], '3065550111'));

// Login: mobile number and 5-digit PIN
$users = ['3065550111' => password_hash('24680', PASSWORD_DEFAULT)];
$t = 1000000;
check('numbers are compared as digits', '3065550111', smash_dash_phone('+1 (306) 555-0111'));
check('right number and PIN', 'ok', smash_dash_login($db, $users, '306-555-0111', '24680', $t));
check('wrong PIN', 'wrong', smash_dash_login($db, $users, '3065550111', '11111', $t));
check('unknown number looks the same as a wrong PIN', 'wrong', smash_dash_login($db, $users, '3065559999', '24680', $t));
for ($i = 0; $i < 4; $i++) {
    smash_dash_login($db, $users, '3065550111', '11111', $t);
}
check('five wrong PINs lock the number, even for the right PIN', 'locked', smash_dash_login($db, $users, '3065550111', '24680', $t + 60));
check('unlocked after 15 minutes', 'ok', smash_dash_login($db, $users, '3065550111', '24680', $t + 901));
for ($i = 0; $i < 20; $i++) {
    smash_dash_login($db, $users, '3065550111', '11111', $t + 2000 + $i * 1000);
}
check('twenty wrong tries in a day lock it for longer', 'locked', smash_dash_login($db, $users, '3065550111', '24680', $t + 30000));

$token = smash_dash_token('3065550111', $users['3065550111'], 'secret', $t + 100);
check('a signed-in cookie is accepted', '3065550111', smash_dash_user($token, $users, 'secret', $t));
check('not after it expires', null, smash_dash_user($token, $users, 'secret', $t + 101));
check('not if altered', null, smash_dash_user(str_replace((string)($t + 100), (string)($t + 9999), $token), $users, 'secret', $t));
check('not after the PIN changes', null, smash_dash_user($token, ['3065550111' => password_hash('13579', PASSWORD_DEFAULT)], 'secret', $t));
check('nothing without a secret', null, smash_dash_user(smash_dash_token('3065550111', $users['3065550111'], '', $t + 100), $users, '', $t));

echo $fails ? "$fails of $count checks FAILED\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
