<?php
// Run: php tests/smash-open.test.php   (all data below is made up)
require __DIR__ . '/../public/smash-open-lib.php';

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

function entry(array $over = []): array
{
    return array_merge([
        'partner_email' => 'partner@example.com', 'partner_phone' => '3065550199',
        'first_name' => 'Testa', 'last_name' => 'Player', 'dob' => '1995-05-05', 'sex' => 'F',
        'club' => '', 'email' => 'testa@example.com', 'phone' => '3065550100',
        'singles' => 'WS', 'doubles' => '', 'privacy' => '1', 'notice' => '1', 'payment' => 'etransfer',
    ], $over);
}
function junior(array $over = []): array
{
    return entry(array_merge([
        'dob' => '2013-03-01', 'sex' => 'M', 'singles' => 'U15BS',
        'guardian_name' => 'Parent Person', 'guardian_relationship' => 'Parent',
        'guardian_email' => 'parent@example.com', 'guardian_phone' => '3065550101',
        'waiver_agree' => '1', 'waiver_signature' => 'Parent Person',
    ], $over));
}
function errorsFor(array $in): array
{
    return smash_validate($in)['errors'];
}
function save(PDO $db, array $in): array
{
    $v = smash_validate($in);
    if ($v['errors']) {
        throw new RuntimeException(implode(' ', $v['errors']));
    }
    return smash_register($db, $v['clean']);
}

// Ages and categories
check('age counts completed years', 18, smash_age_on('2008-02-28', '2027-02-27'));
check('17 on event day needs a parent', true, smash_is_minor('2009-02-28'));
check('18 on event day signs for themselves', false, smash_is_minor('2009-02-27'));
// Categories count age on Dec 31, 2026
// Players may enter their own group or any higher one, with no approval
$u11 = ['U11', 'U13', 'U15', 'U17', 'U19', 'Open'];
check('age 9 is U11 and may play anything above', $u11, smash_eligible_groups('2017-12-31'));
check('age 10 is U11', $u11, smash_eligible_groups('2016-01-01'));
check('age 11 cannot play down to U11', ['U13', 'U15', 'U17', 'U19', 'Open'], smash_eligible_groups('2015-12-31'));
check('age 8 cannot enter', [], smash_eligible_groups('2018-01-01'));
check('born 2026 cannot enter', [], smash_eligible_groups('2026-01-01'));
check('age 17 is U19 or Open', ['U19', 'Open'], smash_eligible_groups('2009-06-01'));
check('age 19 is Open only', ['Open'], smash_eligible_groups('2007-12-31'));
check('too young gets a clear reason', true, str_contains(implode(' ', smash_validate(['first_name' => 'Tiny', 'last_name' => 'Child', 'dob' => '2020-05-05'])['errors']), 'at least 9'));

// Validation
check('adult entry is valid', [], errorsFor(entry()));
check('junior entry is valid', [], errorsFor(junior()));
check('junior without accepting the waiver is refused', true, errorsFor(junior(['notice' => ''])) !== []);
check('relationship must be parent or legal guardian', true, errorsFor(junior(['guardian_relationship' => 'Coach'])) !== []);
check('an 18 year old needs no guardian', [], errorsFor(entry(['dob' => '2009-02-27', 'singles' => 'WS'])));
check('junior without guardian is refused', true, errorsFor(junior(['guardian_name' => ''])) !== []);
check('choosing Open does not skip the waiver', true, errorsFor(junior(['dob' => '2009-06-01', 'singles' => 'MS', 'waiver_signature' => ''])) !== []);
check('junior needs no player email or phone', [], errorsFor(junior(['email' => '', 'phone' => ''])));
check('adult needs email', true, errorsFor(entry(['email' => ''])) !== []);
check('wrong sex for event is refused', true, errorsFor(entry(['singles' => 'MS'])) !== []);
check('two groups above is allowed', [], errorsFor(junior(['singles' => 'U19BS'])));
check('playing down is refused', true, errorsFor(junior(['singles' => 'U13BS'])) !== []);
check('junior may enter adult open', [], errorsFor(junior(['singles' => 'MS'])));
check('no event chosen is refused', true, errorsFor(entry(['singles' => ''])) !== []);
check('doubles event in singles slot is refused', true, errorsFor(entry(['singles' => 'WD'])) !== []);
check('privacy box required', true, errorsFor(entry(['privacy' => ''])) !== []);
check('notice box required', true, errorsFor(entry(['notice' => ''])) !== []);
check('impossible date refused', true, errorsFor(entry(['dob' => '1995-02-30'])) !== []);
check('formula-like name refused', true, errorsFor(entry(['first_name' => '=SUM(A1)'])) !== []);
$partner = ['doubles' => 'XD', 'partner_name' => 'Pat Ner'];
check('named partner is valid', [], errorsFor(entry($partner)));
check('match-me needs no partner name', [], errorsFor(entry(['doubles' => 'XD', 'partner_needed' => '1'])));
check('doubles needs a name or match-me', true, errorsFor(entry(['doubles' => 'WD'])) !== []);
check('partner needs first and last name', true, errorsFor(entry(['doubles' => 'WD', 'partner_name' => 'Pat'])) !== []);
check('fee is per player per event', 60, smash_validate(entry($partner))['clean']['events']['WS']['fee'] + smash_validate(entry($partner))['clean']['events']['XD']['fee']);

check('named partner needs an email', true, errorsFor(entry($partner + ['x' => 1] ) ) === [] && errorsFor(entry(array_merge($partner, ['partner_email' => '']))) !== []);
check('named partner needs a mobile number', true, errorsFor(entry(array_merge($partner, ['partner_phone' => '123']))) !== []);
check('match-me needs no partner contact', [], errorsFor(entry(['doubles' => 'XD', 'partner_needed' => '1', 'partner_email' => '', 'partner_phone' => ''])));

// Storage, caps, waitlist, duplicates
$db = smash_db('sqlite::memory:');
$first = save($db, entry());
check('reference format', 1, preg_match('/^SO-[A-Z2-9]{6}$/', $first['reference']));
check('amount due', 35, $first['amount']);
check('entry confirmed', 'entered', $first['entries'][0]['status']);
$dupe = null;
try {
    save($db, entry());
} catch (SmashDuplicate $e) {
    $dupe = true;
}
check('same player cannot take a second singles', true, $dupe);
for ($i = 0; $i < 7; $i++) {
    save($db, entry(['first_name' => 'Filler' . chr(65 + $i)]));
}
$ninth = save($db, entry(['first_name' => 'Late']));
check('ninth WS entry is waitlisted', 'waitlist', $ninth['entries'][0]['status']);
check('waitlist is not charged', 0, $ninth['amount']);
smash_cancel($db, $first['reference']);
check('cancelling frees a place', 'entered', save($db, entry(['first_name' => 'Next']))['entries'][0]['status']);

// Doubles pairs share one place, and export only complete paid entries
$db = smash_db('sqlite::memory:');
$a = save($db, entry(['singles' => '', 'doubles' => 'XD', 'partner_name' => 'pat  NER']));
check('unpaid is not exported', [], smash_export($db)['rows']);
smash_mark_paid($db, $a['reference']);
check('pair waits for the partner', [], smash_export($db)['rows']);
check('missing partner is reported', 1, count(smash_export($db)['problems']));
$pat = ['first_name' => 'Pat', 'last_name' => 'Ner', 'dob' => '1990-01-01', 'sex' => 'M', 'singles' => '', 'doubles' => 'XD'];
$b = save($db, entry($pat + ['partner_name' => 'Testa Player']));
smash_mark_paid($db, $b['reference']);
check('pair exports as one row', [['Testa Player', 'Mixed Doubles', 'F', 'Open', '', 'Pat Ner']], smash_export($db)['rows']);

// Partners who still have to register, with how to reach them
$db2 = smash_db('sqlite::memory:');
$mine = save($db2, entry(['singles' => '', 'doubles' => 'XD', 'partner_name' => 'Pat Ner']));
check('unregistered partner is listed with contact', [[
    'reference' => $mine['reference'], 'player' => 'Testa Player', 'event' => 'Mixed Doubles',
    'partner' => 'Pat Ner', 'email' => 'partner@example.com', 'phone' => '3065550199',
]], smash_missing_partners($db2));
save($db2, entry(['first_name' => 'Pat', 'last_name' => 'Ner', 'sex' => 'M', 'singles' => '', 'doubles' => 'XD', 'partner_name' => 'Testa Player']));
check('registered partner is no longer listed', [], smash_missing_partners($db2));

// Mixed doubles needs one of each, checked once both have registered
$db = smash_db('sqlite::memory:');
$x = save($db, entry(['singles' => '', 'doubles' => 'XD', 'partner_name' => 'Same Sex']));
$y = save($db, entry(['first_name' => 'Same', 'last_name' => 'Sex', 'singles' => '', 'doubles' => 'XD', 'partner_name' => 'Testa Player']));
smash_mark_paid($db, $x['reference']);
smash_mark_paid($db, $y['reference']);
check('two women are not a mixed pair', [], smash_export($db)['rows']);

// Players without a partner, matched by the organizer
$db = smash_db('sqlite::memory:');
$solo = static fn(string $first) => entry(['first_name' => $first, 'singles' => '', 'doubles' => 'WD', 'partner_needed' => '1']);
$one = save($db, $solo('Ana'));
check('solo entry is flagged', true, $one['entries'][0]['needs_partner']);
$two = save($db, $solo('Bea'));
smash_mark_paid($db, $one['reference']);
smash_mark_paid($db, $two['reference']);
check('unmatched players are not exported', [], smash_export($db)['rows']);
check('organizer can match two players', true, smash_match($db, $one['reference'], $two['reference']));
check('matched pair exports once', [['Ana Player', "Women's Doubles", 'F', 'Open', '', 'Bea Player']], smash_export($db)['rows']);
check('already matched cannot be matched again', false, smash_match($db, $one['reference'], $two['reference']));

// Two solo players fill one place (Women's Doubles cap is 6 pairs)
$db = smash_db('sqlite::memory:');
foreach (range('A', 'L') as $letter) {
    $last = save($db, $solo('Solo' . $letter));
}
check('twelve solo players fill six places', 'entered', $last['entries'][0]['status']);
check('thirteenth is waitlisted', 'waitlist', save($db, $solo('SoloM'))['entries'][0]['status']);

// Playing up needs only payment, like any other entry
$db = smash_db('sqlite::memory:');
$up = save($db, junior(['singles' => 'U19BS']));
smash_mark_paid($db, $up['reference']);
check('playing up exports once paid', [['Testa Player', 'U19 Boys Singles', 'M', 'U19', '', '']], smash_export($db)['rows']);
check('unknown reference is reported', false, smash_mark_paid($db, 'SO-NOPE00'));

// The notice emailed to admin carries the registration details
$db = smash_db('sqlite::memory:');
$in = junior(['doubles' => 'U15OD', 'partner_name' => 'Pat Ner', 'club' => 'Test Club', 'photo_optout' => '1']);
$clean = smash_validate($in)['clean'];
$body = smash_notice_body($clean, smash_register($db, $clean));
foreach (['Reference: SO-', 'Name: Testa Player', 'Date of birth: 2013-03-01', 'Club: Test Club', 'Event: U15 Boys Singles', 'Event: U15 Open Doubles',
    'Partner: Pat Ner', 'Partner parent email: partner@example.com', 'Guardian: Parent Person (Parent)', 'Guardian email: parent@example.com',
    'Waiver signed by: Parent Person', 'Photos: OPTED OUT', 'Amount due: $50 CAD', 'Payment: etransfer'] as $expected) {
    check("notice includes $expected", true, str_contains($body, $expected));
}
$adult = smash_validate(entry(['first_name' => 'Adult']))['clean'];
check('adult notice has no guardian section', false, str_contains(smash_notice_body($adult, smash_register($db, $adult)), 'Guardian'));

// A minor's own email and phone are not collected; the parent's are
$minorClean = smash_validate(junior(['first_name' => 'Kid']))['clean'];
check('minor email is not kept', '', $minorClean['email']);
check('minor phone is not kept', '', $minorClean['phone']);
$kidBody = smash_notice_body($minorClean, smash_register(smash_db('sqlite::memory:'), $minorClean));
check('minor notice has no player email line', false, str_contains($kidBody, "\nEmail:") || str_contains($kidBody, "\nPhone:"));
check('adult email is kept', 'testa@example.com', smash_validate(entry())['clean']['email']);

// Proof of consent is stored with each entry
$db = smash_db('sqlite::memory:');
$kid = smash_validate(junior(['first_name' => 'Proof']))['clean'];
$ref = smash_register($db, $kid + ['ip' => '203.0.113.7'])['reference'];
$row = smash_query($db, 'SELECT consent_type, waiver_version, accepted_at, accepted_ip FROM registrations WHERE reference = ?', [$ref])->fetch();
check('parent consent is recorded', 'PARENT_GUARDIAN', $row['consent_type']);
check('waiver version is recorded', smash_config()['waiverVersion'], $row['waiver_version']);
check('time of acceptance is recorded', 1, preg_match('/^\d{4}-\d\d-\d\dT/', $row['accepted_at']));
check('address it came from is recorded', '203.0.113.7', $row['accepted_ip']);
$ref = smash_register($db, smash_validate(entry(['first_name' => 'Self']))['clean'])['reference'];
$row = smash_query($db, 'SELECT consent_type, waiver_version FROM registrations WHERE reference = ?', [$ref])->fetch();
check('adult consent is recorded', ['consent_type' => 'ADULT_SELF', 'waiver_version' => smash_config()['waiverVersion']], $row);

// A database created before these columns existed is upgraded in place
$file = tempnam(sys_get_temp_dir(), 'so');
$old = new PDO("sqlite:$file");
$old->exec('CREATE TABLE registrations (reference TEXT PRIMARY KEY, created_at TEXT, first_name TEXT, last_name TEXT, dob TEXT, sex TEXT, club TEXT,
    email TEXT, phone TEXT, guardian_name TEXT, guardian_relationship TEXT, guardian_email TEXT, guardian_phone TEXT,
    waiver_version TEXT, waiver_signature TEXT, photo_optout INTEGER, payment TEXT, amount INTEGER, paid_at TEXT, cancelled_at TEXT)');
$old = null;
check('old database still takes entries', 'entered', save(smash_db("sqlite:$file"), entry())['entries'][0]['status']);
@unlink($file);

// Confirmation email to the person who pays
$db = smash_db('sqlite::memory:');
$kid = save($db, junior(['first_name' => 'Confirm', 'doubles' => 'U15OD', 'partner_name' => 'Pat Ner']));
$mail = smash_confirmation($db, $kid['reference']);
check('a minor\'s confirmation goes to the parent', 'parent@example.com', $mail['to']);
check('subject carries the reference', true, str_contains($mail['subject'], $kid['reference']));
foreach (['Confirm Player', 'U15 Boys Singles', 'U15 Open Doubles', 'Pat Ner', '$50 CAD', 'payments@naacanada.org', 'February 27, 2027', 'University of Regina'] as $expected) {
    check("unpaid confirmation includes $expected", true, str_contains($mail['body'], $expected));
}
check('no date of birth in the email', false, str_contains($mail['body'], '2013-03-01'));
smash_mark_paid($db, $kid['reference']);
$mail = smash_confirmation($db, $kid['reference']);
check('paid confirmation says payment received', true, str_contains($mail['body'], 'Payment received'));
check('paid confirmation asks for no money', false, str_contains($mail['body'], 'payments@naacanada.org'));
$grown = save($db, entry(['first_name' => 'Grown']));
check('an adult\'s confirmation goes to the player', 'testa@example.com', smash_confirmation($db, $grown['reference'])['to']);
check('unknown reference has no confirmation', null, smash_confirmation($db, 'SO-NOPE00'));
smash_cancel($db, $grown['reference']);
check('cancelled entry has no confirmation', null, smash_confirmation($db, $grown['reference']));

// The designed (HTML) version of the confirmation
$db = smash_db('sqlite::memory:');
$irish = save($db, entry(['first_name' => 'Pat', 'last_name' => "O'Brien", 'doubles' => 'XD', 'partner_name' => 'Sam Lee']));
$html = smash_confirmation($db, $irish['reference'])['html'];
foreach (['Payment needed', $irish['reference'], 'O&#039;Brien', 'Women&#039;s Singles', 'Mixed Doubles', 'Sam Lee', '$60', 'payments@naacanada.org', 'naa-logo-opt.png', 'University of Regina', '/waiver/'] as $expected) {
    check("unpaid design includes $expected", true, str_contains($html, $expected));
}
smash_mark_paid($db, $irish['reference']);
$html = smash_confirmation($db, $irish['reference'])['html'];
check('paid design says confirmed', true, str_contains($html, 'Entry confirmed'));
check('paid design asks for no money', false, str_contains($html, 'payments@naacanada.org') || str_contains($html, 'Payment needed'));

// Players asking for a match are told about the refund
$db = smash_db('sqlite::memory:');
$lone = save($db, entry(['first_name' => 'Lone', 'singles' => '', 'doubles' => 'WD', 'partner_needed' => '1']));
$mail = smash_confirmation($db, $lone['reference']);
check('text email promises the refund', true, str_contains($mail['body'], 'doubles fee is refunded in full'));
check('designed email promises the refund', true, str_contains($mail['html'], 'doubles fee is refunded in full'));
$named = save($db, entry(['first_name' => 'Named', 'singles' => '', 'doubles' => 'WD', 'partner_name' => 'Sam Lee']));
check('no refund line when a partner is named', false, str_contains(smash_confirmation($db, $named['reference'])['html'], 'doubles fee is refunded'));

// Entry limits from the tournament plan (doubles are counted in pairs)
$caps = array_column(smash_config()['events'], 'cap', 'name');
foreach (['U11', 'U13', 'U15', 'U17', 'U19'] as $g) {
    check("$g limits", [9, 9, 8], [$caps["$g Boys Singles"], $caps["$g Girls Singles"], $caps["$g Open Doubles"]]);
}
check('adult limits', [12, 8, 8, 6, 8], [$caps["Men's Singles"], $caps["Women's Singles"], $caps["Men's Doubles"], $caps["Women's Doubles"], $caps['Mixed Doubles']]);
check('172 entries in total', 172, array_sum($caps));
$db = smash_db('sqlite::memory:');
foreach (range('A', 'I') as $letter) {
    $ninth = save($db, junior(['first_name' => 'Boy' . $letter]));
}
check('ninth boy gets a place', 'entered', $ninth['entries'][0]['status']);
$tenth = save($db, junior(['first_name' => 'BoyJ']));
check('tenth boy is waitlisted and not charged', ['waitlist', 0], [$tenth['entries'][0]['status'], $tenth['amount']]);
$db = smash_db('sqlite::memory:');
$pairOf = static fn(string $first) => junior(['first_name' => $first, 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => "$first Mate"]);
foreach (range('A', 'H') as $letter) {
    $eighth = save($db, $pairOf('Pair' . $letter));
}
check('eighth pair gets a place', 'entered', $eighth['entries'][0]['status']);
check('ninth pair is waitlisted', 'waitlist', save($db, $pairOf('PairI'))['entries'][0]['status']);

// Invitation to a named doubles partner
$db = smash_db('sqlite::memory:');
$kid = save($db, junior(['first_name' => 'Asha', 'last_name' => 'Rao', 'doubles' => 'U15OD', 'partner_name' => 'Pat Ner']));
$inv = smash_partner_invite($db, $kid['reference']);
check('invitation goes to the partner contact', 'partner@example.com', $inv['to']);
foreach (['Asha Rao', 'Pat Ner', 'Parent Person', '3065550101', 'parent@example.com', 'U15 Open Doubles', '$20', 'February 27, 2027', 'University of Regina', 'February 15, 2027', '/register/?invite=', '/waiver/'] as $expected) {
    check("invitation includes $expected", true, str_contains($inv['html'], $expected));
    check("text invitation includes $expected", true, str_contains($inv['body'], $expected));
}
check('no date of birth is shared', false, str_contains($inv['html'] . $inv['body'], '2013-03-01'));
preg_match('/invite=([0-9a-f]{32})/', $inv['body'], $m);
check('link carries a random code, not names', true, isset($m[1]));
check('the code fills in the partner form', ['event' => 'U15OD', 'eventName' => 'U15 Open Doubles', 'you' => 'Pat Ner', 'partnerName' => 'Asha Rao', 'partnerEmail' => 'parent@example.com', 'partnerPhone' => '3065550101'], smash_invite_lookup($db, $m[1]));
check('a made-up code gives nothing', null, smash_invite_lookup($db, str_repeat('0', 32)));
save($db, junior(['first_name' => 'Pat', 'last_name' => 'Ner', 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => 'Asha Rao']));
check('no invitation once the partner has registered', null, smash_partner_invite($db, $kid['reference']));
check('the code stops working once used', null, smash_invite_lookup($db, $m[1]));

$db = smash_db('sqlite::memory:');
$solo = save($db, entry(['singles' => '', 'doubles' => 'WD', 'partner_needed' => '1']));
check('no invitation when asking to be matched', null, smash_partner_invite($db, $solo['reference']));
$single = save($db, entry(['first_name' => 'Only']));
check('no invitation for singles', null, smash_partner_invite($db, $single['reference']));
$adult = save($db, entry(['first_name' => 'Grown', 'singles' => '', 'doubles' => 'XD', 'partner_name' => 'Sam Lee']));
$inv = smash_partner_invite($db, $adult['reference']);
check('adult invitation gives the player\'s own contact', true, str_contains($inv['body'], 'testa@example.com') && str_contains($inv['body'], '3065550100') && !str_contains($inv['body'], 'Parent or guardian'));
smash_cancel($db, $adult['reference']);
check('no invitation for a cancelled entry', null, smash_partner_invite($db, $adult['reference']));

// The pair fee and equal split are spelled out
$db = smash_db('sqlite::memory:');
$first = save($db, junior(['first_name' => 'Split', 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => 'Pat Ner']));
$inv = smash_partner_invite($db, $first['reference']);
foreach (['$40 CAD per pair', 'split equally', 'Your share', '$20', 'add a singles event'] as $expected) {
    check("invitation says $expected", true, str_contains($inv['html'], $expected) && str_contains($inv['body'], $expected));
}
$mail = smash_confirmation($db, $first['reference']);
foreach (['$40 CAD per pair', 'split equally', 'pay their $20 share and sign the waiver'] as $expected) {
    check("confirmation says $expected", true, str_contains($mail['html'], $expected) && str_contains($mail['body'], $expected));
}
// The invited partner can add singles to the same entry
$second = save($db, junior(['first_name' => 'Pat', 'last_name' => 'Ner', 'singles' => 'U15BS', 'doubles' => 'U15OD', 'partner_name' => 'Split Player']));
check('partner takes singles and doubles together', 50, $second['amount']);
$mail = smash_confirmation($db, $second['reference']);
check('no one is said to be emailed once both have registered', false, str_contains($mail['body'], 'We have emailed') || str_contains($mail['html'], 'We have emailed'));
check('adult pair fee', true, str_contains(smash_confirmation($db, save($db, entry(['first_name' => 'Grown', 'singles' => '', 'doubles' => 'XD', 'partner_name' => 'Sam Lee']))['reference'])['body'], '$50 CAD per pair'));

// Adults are not told about a parent or a waiver in partner wording
$db = smash_db('sqlite::memory:');
$grown = save($db, entry(['first_name' => 'Grown', 'singles' => '', 'doubles' => 'XD', 'partner_name' => 'Sam Lee']));
$mail = smash_confirmation($db, $grown['reference']);
check('adult confirmation says partner gets a separate email', true, str_contains($mail['body'], 'separate email to your partner to complete their registration'));
check('adult confirmation mentions no waiver for the partner', false, str_contains($mail['body'], 'waiver') || str_contains($mail['body'], 'parent'));
$inv = smash_partner_invite($db, $grown['reference']);
check('adult invitation does not ask to sign a waiver', false, str_contains($inv['body'], 'sign the waiver') || str_contains($inv['html'], 'sign waiver') || str_contains($inv['html'], 'under 18'));
check('adult invitation asks to register and pay', true, str_contains($inv['html'], 'Complete entry and pay'));

// Registration window and Stripe signature
$now = new DateTimeImmutable('2027-01-10 12:00', new DateTimeZone('America/Regina'));
check('closed unless switched on', false, smash_is_open(false, $now));
check('open when switched on', true, smash_is_open(true, $now));
check('closed after Feb 15', false, smash_is_open(true, new DateTimeImmutable('2027-02-16 00:00', new DateTimeZone('America/Regina'))));
$sig = hash_hmac('sha256', '1000.{"a":1}', 'whsec_test');
check('good Stripe signature', true, smash_stripe_signature_ok('{"a":1}', "t=1000,v1=$sig", 'whsec_test', 1100));
check('changed body is refused', false, smash_stripe_signature_ok('{"a":2}', "t=1000,v1=$sig", 'whsec_test', 1100));
check('old signature is refused', false, smash_stripe_signature_ok('{"a":1}', "t=1000,v1=$sig", 'whsec_test', 9000));
check('empty secret is refused', false, smash_stripe_signature_ok('{"a":1}', "t=1000,v1=$sig", '', 1100));

echo $fails ? "$fails of $count checks FAILED\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
