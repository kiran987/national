<?php
// Run: php tests/smash-open-security.test.php   (all data below is made up)
require __DIR__ . '/../public/mail-common.php';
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

// Text that reaches other people's inboxes cannot carry links or messages
$adult = static fn(array $over = []) => smash_validate(array_merge([
    'first_name' => 'Ann', 'last_name' => 'Lee', 'dob' => '1995-05-05', 'sex' => 'F', 'email' => 'a@example.com', 'phone' => '(306) 555-0100',
    'singles' => '', 'doubles' => 'WD', 'partner_name' => 'Bea Ray', 'partner_email' => 'b@example.com', 'partner_phone' => '+1 306.555.0199',
    'payment' => 'etransfer', 'notice' => '1', 'privacy' => '1',
], $over))['errors'];
check('ordinary phone styles are accepted', [], $adult());
foreach (['phone' => '3065550100 pay at evil.example', 'partner_phone' => 'http://x.io 3065550199'] as $field => $bad) {
    check("$field refuses text and links", false, $adult([$field => $bad]) === []);
}
check('an over-long phone is refused', false, $adult(['phone' => str_repeat('3', 40)]) === []);
check('a web address is not a name', false, $adult(['first_name' => 'evil.com']) === []);
check('nor a partner name', false, $adult(['partner_name' => 'Visit evil.ca']) === []);
check('initials are still a name', [], $adult(['first_name' => 'J.R.']));
$kid = smash_validate([
    'first_name' => 'Kid', 'last_name' => 'Lee', 'dob' => '2013-03-01', 'sex' => 'F', 'singles' => 'U15GS', 'payment' => 'etransfer', 'notice' => '1', 'privacy' => '1',
    'guardian_name' => 'Pat Lee', 'guardian_relationship' => 'Parent', 'guardian_email' => 'p@example.com', 'guardian_phone' => 'call 1-900 now please', 'waiver_signature' => 'Pat Lee',
])['errors'];
check('guardian phone refuses text', false, $kid === []);

// Sign-in and the PIN helper both ask for six digits
$page = file_get_contents(__DIR__ . '/../public/smash-open-dashboard.php');
$helper = file_get_contents(__DIR__ . '/../infra/oracle/set-dashboard-pins.sh');
check('sign-in asks for a 6-digit PIN', true, str_contains($page, '6-digit PIN') && str_contains($page, 'pattern="\d{6}"'));
check('the helper takes digits only, and exactly six', true, str_contains($helper, '[0-9]) PIN=') && str_contains($helper, '"${#PIN}" != 6'));

// Dashboard login cannot be used to fill the database or lock the organizer out
$db = smash_db('sqlite::memory:');
$users = ['3065550111' => password_hash('24680', PASSWORD_DEFAULT)];
$rows = static fn() => (int)$db->query('SELECT COUNT(*) FROM dashboard_fails')->fetchColumn();
smash_dash_login($db, $users, str_repeat('9', 5000), '11111', 1000);
check('a stranger\'s number stores nothing', [0, 'wrong'], [$rows(), smash_dash_login($db, $users, '3065559999', '11111', 1000)]);
for ($i = 0; $i < 6; $i++) {
    smash_dash_login($db, $users, '3065550111', '11111', 1000);
}
check('strangers can lock the number', 'locked', smash_dash_login($db, $users, '3065550111', '24680', 1001));
check('but not a device that signed in before', 'ok', smash_dash_login($db, $users, '3065550111', '24680', 1001, true));
for ($i = 0; $i < 5; $i++) {
    smash_dash_login($db, $users, '3065550111', '11111', 1002, true);
}
check('a known device is limited too', 'locked', smash_dash_login($db, $users, '3065550111', '24680', 1003, true));
$device = smash_dash_device('3065550111', $users['3065550111'], 'secret');
check('device marker is signed and tied to the PIN', [true, false], [
    hash_equals($device, smash_dash_device('3065550111', $users['3065550111'], 'secret')),
    hash_equals($device, smash_dash_device('3065550111', password_hash('13579', PASSWORD_DEFAULT), 'secret')),
]);

// Authenticator app codes (standard test values from RFC 6238, last six digits)
$key = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
check('code at 59 seconds', '287082', smash_totp_code($key, intdiv(59, 30)));
check('code with a leading zero', '081804', smash_totp_code($key, intdiv(1111111109, 30)));
check('a key typed with spaces and small letters is the same key', '287082', smash_totp_code('gezd gnbv gy3t qojq gezd gnbv gy3t qojq', 1));
$now = 1111111109;
$step = intdiv($now, 30);
check('the current code is accepted', $step, smash_totp_step($key, '081804', $now));
check('and one step either side, for a slow phone clock', $step, smash_totp_step($key, '081804', $now + 30));
check('not an old one', null, smash_totp_step($key, '081804', $now + 90));
check('not a blank or wrong one', [null, null], [smash_totp_step($key, '', $now), smash_totp_step($key, '000000', $now)]);

$db = smash_db('sqlite::memory:');
$step2 = static fn(string $code, int $at) => smash_dash_code($db, '3065550111', $key, $code, $at);
check('a wrong code is refused', 'wrong', $step2('000000', $now));
check('a blank code is refused', 'wrong', $step2('', $now));
check('the right code', 'ok', $step2('081804', $now));
check('the same code cannot be used twice', 'wrong', $step2('081804', $now + 5));
for ($i = 0; $i < 5; $i++) {
    $step2('000000', $now + 100);
}
check('guessing codes locks the code step', 'locked', $step2(smash_totp_code($key, intdiv($now + 100, 30)), $now + 100));
$users = ['3065550111' => password_hash('246802', PASSWORD_DEFAULT)];
check('a correct PIN does not reset the code count', ['ok', 'locked'], [smash_dash_login($db, $users, '3065550111', '246802', $now + 101), $step2('000000', $now + 102)]);

// Three wrong sign-ins block that internet address for 24 hours
$db = smash_db('sqlite::memory:');
$ip = '203.0.113.7';
check('a new address is not blocked', false, smash_dash_ip_blocked($db, $ip, 1000));
smash_dash_ip_fail($db, $ip, 1000);
smash_dash_ip_fail($db, $ip, 1001);
check('two wrong tries are still allowed', false, smash_dash_ip_blocked($db, $ip, 1002));
smash_dash_ip_fail($db, $ip, 1002);
check('the third blocks it', true, smash_dash_ip_blocked($db, $ip, 1003));
check('other addresses are not affected', false, smash_dash_ip_blocked($db, '203.0.113.8', 1003));
check('still blocked hours later', true, smash_dash_ip_blocked($db, $ip, 1002 + 86000));
check('open again after 24 hours', false, smash_dash_ip_blocked($db, $ip, 1002 + 86401));
smash_dash_ip_clear($db, $ip);
check('a successful sign-in clears the count', false, smash_dash_ip_blocked($db, $ip, 1003));
foreach (['2001:db8:1:2::a', '2001:db8:1:2::b', '2001:db8:1:2:ffff::1'] as $six) {
    smash_dash_ip_fail($db, $six, 2000);
}
check('changing the last part of an IPv6 address does not escape', true, smash_dash_ip_blocked($db, '2001:db8:1:2::999', 2001));
check('the organizer can lift every block', 3, smash_dash_unblock($db));
check('and then it is open', false, smash_dash_ip_blocked($db, '2001:db8:1:2::999', 2001));

// Form limits count per visitor address, so clearing cookies does not reset them
$file = tempnam(sys_get_temp_dir(), 'rl');
$allowed = [];
for ($i = 0; $i < 4; $i++) {
    $allowed[] = naa_hit($file, 3, 5000);
}
check('the fourth try within the hour is refused', [true, true, true, false], $allowed);
check('allowed again after an hour', true, naa_hit($file, 3, 5000 + 3601));
unlink($file);

echo $fails ? "$fails of $count checks FAILED\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
