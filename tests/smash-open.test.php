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
    'reference' => $mine['reference'], 'entry_id' => $mine['entry_id'], 'player' => 'Testa Player', 'event' => 'Mixed Doubles',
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

// Doubles places are held only by complete, paid pairs (Women's Doubles cap is 6 pairs)
$db = smash_db('sqlite::memory:');
foreach (range('A', 'L') as $letter) {
    $last = save($db, $solo('Solo' . $letter));
}
check('unpartnered players do not close the event', 'entered', save($db, $solo('SoloM'))['entries'][0]['status']);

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
foreach (['Entry ID: NSO-', 'Name: Testa Player', 'Date of birth: 2013-03-01', 'Club: Test Club', 'Event: U15 Boys Singles', 'Event: U15 Open Doubles',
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
check('subject carries the reference', true, str_contains($mail['subject'], $kid['entry_id']));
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
foreach (['Payment needed', $irish['entry_id'], 'O&#039;Brien', 'Women&#039;s Singles', 'Mixed Doubles', 'Sam Lee', '$60', 'payments@naacanada.org', 'naa-logo-opt.png', 'University of Regina', '/waiver/'] as $expected) {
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
check('unfinished pairs do not close the event', 'entered', save($db, $pairOf('PairI'))['entries'][0]['status']);

// Invitation to a named doubles partner
$db = smash_db('sqlite::memory:');
$kid = save($db, junior(['first_name' => 'Asha', 'last_name' => 'Rao', 'doubles' => 'U15OD', 'partner_name' => 'Pat Ner']));
$inv = smash_partner_invite($db, $kid['reference']);
check('invitation goes to the partner contact', 'partner@example.com', $inv['to']);
foreach (['Asha Rao', 'Pat Ner', 'Parent Person', '3065550101', 'parent@example.com', 'U15 Open Doubles', '$20', 'February 27, 2027', 'University of Regina', 'Spots are limited', '/register/?invite=', '/waiver/'] as $expected) {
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

// Pay-by-card link for a saved entry that has not been paid
$db = smash_db('sqlite::memory:');
$late = save($db, junior(['first_name' => 'Later', 'doubles' => 'U15OD', 'partner_name' => 'Pat Ner', 'payment' => 'card']));
$link = smash_pay_link($db, $late['reference']);
check('an unpaid entry has a pay link', 1, preg_match('~/register/\?pay=([0-9a-f]{32})$~', (string)$link, $p));
$token = $p[1] ?? '';
check('the link stays the same', $link, smash_pay_link($db, $late['reference']));
$invite = smash_query($db, 'SELECT invite_token FROM registrations WHERE reference = ?', [$late['reference']])->fetchColumn();
check('the pay code is not the partner invitation code', false, $token === $invite);
check('the partner invitation code cannot pay', null, smash_pay_lookup($db, $invite));
check('the pay code shows what is owed', [
    'reference' => $late['reference'], 'entry_id' => $late['entry_id'], 'player' => 'Later Player', 'events' => ['U15 Boys Singles', 'U15 Open Doubles'],
    'amount' => 50, 'paid' => false, 'email' => 'parent@example.com',
], smash_pay_lookup($db, $token));
check('a made-up pay code gives nothing', null, smash_pay_lookup($db, str_repeat('0', 32)));
check('a malformed pay code gives nothing', null, smash_pay_lookup($db, "' OR 1=1 --"));

$fields = smash_checkout_fields($late['reference'], 50, 'parent@example.com', $token, $late['entry_id']);
check('checkout charges the amount owed', 5000, $fields['line_items'][0]['price_data']['unit_amount']);
check('checkout is tied to the entry', $late['reference'], $fields['client_reference_id']);
check('leaving checkout returns to the pay page', $link, $fields['cancel_url']);

$mail = smash_confirmation($db, $late['reference'], false);
check('unpaid email carries the pay link', true, str_contains($mail['body'], $link) && str_contains($mail['html'], $link));
check('unpaid email still offers e-Transfer', true, str_contains($mail['body'], 'payments@naacanada.org'));
check('partner is not said to be emailed before the invitation goes', false, str_contains($mail['body'], 'We have emailed') || str_contains($mail['html'], 'We have emailed'));

check('an invitee who has not registered is not "done"', null, smash_invite_done($db, $invite));
save($db, junior(['first_name' => 'Pat', 'last_name' => 'Ner', 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => 'Later Player']));
check('a used invitation says who is already registered', 'Pat Ner', smash_invite_done($db, $invite));

smash_mark_paid($db, $late['reference']);
check('no pay link once paid', null, smash_pay_link($db, $late['reference']));
check('an old pay link says paid', true, smash_pay_lookup($db, $token)['paid'] ?? null);
check('paid email has no pay link', false, str_contains(smash_confirmation($db, $late['reference'])['html'], '?pay='));
smash_cancel($db, $late['reference']);
check('a cancelled entry cannot be paid', null, smash_pay_lookup($db, $token));
check('checkout closes itself, so an unfinished payment is noticed', true, abs($fields['expires_at'] - (time() + 1860)) < 60);

// Payment unsuccessful
$db = smash_db('sqlite::memory:');
$miss = save($db, entry(['first_name' => 'Missed', 'payment' => 'card']));
$mail = smash_payment_failed($db, $miss['reference']);
check('failed payment mail goes to the payer', 'testa@example.com', $mail['to'] ?? null);
check('its subject says the payment was not completed', true, str_contains($mail['subject'] ?? '', 'payment not completed'));
foreach (['not completed', '?pay=', 'payments@naacanada.org', $miss['entry_id']] as $expected) {
    check("failed payment mail includes $expected", true, str_contains($mail['body'] ?? '', $expected) && str_contains($mail['html'] ?? '', $expected));
}
check('it is only sent once', null, smash_payment_failed($db, $miss['reference']));
$ok = save($db, entry(['first_name' => 'Paidup', 'payment' => 'card']));
smash_mark_paid($db, $ok['reference']);
check('no failure mail for a paid entry', null, smash_payment_failed($db, $ok['reference']));
check('no failure mail for an unknown entry', null, smash_payment_failed($db, 'SO-NOPE00'));

// Both partners confirmed for their doubles event
$db = smash_db('sqlite::memory:');
$one = save($db, junior(['first_name' => 'Asha', 'last_name' => 'Rao', 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => 'Ben Lee']));
smash_mark_paid($db, $one['reference']);
check('no pair mail while the partner is missing', [], smash_pair_mails($db, $one['reference']));
$two = save($db, entry(['first_name' => 'Ben', 'last_name' => 'Lee', 'dob' => '2012-06-01', 'sex' => 'M', 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => 'Asha Rao',
    'guardian_name' => 'Other Parent', 'guardian_relationship' => 'Parent', 'guardian_email' => 'other@example.com', 'guardian_phone' => '3065550111', 'waiver_signature' => 'Other Parent']));
check('no pair mail until the partner has paid', [], smash_pair_mails($db, $two['reference']));
smash_mark_paid($db, $two['reference']);
$mails = smash_pair_mails($db, $two['reference']);
check('both families get the pair confirmation', ['other@example.com', 'parent@example.com'], array_column($mails, 'to'));
foreach ($mails as $i => $mail) {
    foreach (['U15 Open Doubles', 'Asha Rao', 'Ben Lee', 'February 27, 2027'] as $expected) {
        check("pair mail $i includes $expected", true, str_contains($mail['body'], $expected) && str_contains($mail['html'], $expected));
    }
}
check('each pair mail carries that family\'s own reference', [true, true], [str_contains($mails[0]['body'] ?? '', $two['entry_id']), str_contains($mails[1]['body'] ?? '', $one['entry_id'])]);
check('and not the other\'s', false, str_contains($mails[0]['body'] ?? '', $one['entry_id']));
$office = smash_pair_office_mails($mails);
check('the office gets one mail for the pair, not two', 1, count($office));
check('sent to the office mailbox', SMASH_OFFICE_EMAIL, $office[0]['to']);
foreach (['Asha Rao', 'Ben Lee', 'U15 Open Doubles', $one['entry_id'], $two['entry_id'], 'other@example.com', 'parent@example.com'] as $expected) {
    check("the one office mail shows $expected", true, str_contains($office[0]['body'], $expected) && str_contains(strip_tags($office[0]['html']), $expected));
}
check('no office mail when no family mail went out', [], smash_pair_office_mails([]));
smash_cancel($db, $one['reference']);
check('no pair mail once a partner cancels', [], smash_pair_mails($db, $two['reference']));

// A player with singles and doubles: one confirmation lists both, the pair mail is separate
$db = smash_db('sqlite::memory:');
$both = save($db, junior(['first_name' => 'Asha', 'last_name' => 'Rao', 'doubles' => 'U15OD', 'partner_name' => 'Ben Lee']));
smash_mark_paid($db, $both['reference']);
$mail = smash_confirmation($db, $both['reference']);
check('one confirmation lists singles and doubles', true, str_contains($mail['body'], 'U15 Boys Singles') && str_contains($mail['body'], 'U15 Open Doubles'));

// Friendly reminder when the named partner has not registered after 5 days
$later = static fn(int $days) => time() + $days * 86400;
check('no reminder before 5 days', [], smash_due_reminders($db, $later(4)));
$due = smash_due_reminders($db, $later(6));
check('a reminder is due after 5 days', [$both['reference']], array_column($due, 'reference'));
$mails = $due[0]['mails'] ?? [];
check('it goes to the player\'s family and the partner\'s', ['parent@example.com', 'partner@example.com'], array_column($mails, 'to'));
check('the partner gets the registration link', true, str_contains($mails[1]['body'] ?? '', '?invite=') && str_contains($mails[1]['html'] ?? '', '?invite='));
check('the first player does not', false, str_contains(($mails[0]['body'] ?? '') . ($mails[0]['html'] ?? ''), '?invite='));
check('reminders no longer quote the closing date', false, str_contains(implode('', array_column($mails, 'body')) . implode('', array_column($mails, 'html')), 'February 15'));
foreach ($mails as $i => $mail) {
    foreach (['U15 Open Doubles', 'National Smash Open 2027', 'Doubles spots are limited', 'incomplete pairs move to the waitlist.', 'Your spot isn’t held until both partners finish', 'Event Date: Saturday, February 27, 2027', 'info@naacanada.org'] as $expected) {
        check("reminder $i includes $expected", true, str_contains($mail['body'], $expected) && str_contains(strip_tags($mail['html']), $expected));
    }
    check("reminder $i uses the pending badge", true, str_contains($mail['html'], 'Partner registration pending'));
    check("reminder $i leaves no bold markers behind", false, str_contains($mail['body'] . $mail['html'], '**'));
    preg_match_all('/[\w.]+@naacanada\.org|[\w.]+@syncturf\.ca/', $mail['body'] . $mail['html'], $found);
    check("reminder $i gives only the info address", ['info@naacanada.org'], array_values(array_unique($found[0])));
}
check('partner headline', true, str_contains($mails[1]['body'], "Complete Ben's U15 Open Doubles entry with Asha Rao"));
check('partner button shows the share', true, str_contains(strip_tags($mails[1]['html']), 'Complete Registration ($20 CAD)'));
check('a junior\'s partner mail asks the parent to sign', true, str_contains($mails[1]['body'], 'sign the waiver'));
check('the first family is told who is missing', true, str_contains($mails[0]['body'], 'Ben Lee'));
check('the partner\'s email sits on its own line', [true, true], [str_contains($mails[0]['body'], "Invitation sent to:\npartner@example.com\n"), (bool)preg_match('~Invitation sent to:<br />\s*<strong>partner@example\.com</strong><br />~', $mails[0]['html'])]);
$grown = smash_db('sqlite::memory:');
save($grown, entry(['first_name' => 'Alex', 'last_name' => 'Sample', 'sex' => 'M', 'singles' => '', 'doubles' => 'MD', 'partner_name' => 'Jordan Example']));
$adult = smash_due_reminders($grown, $later(6))[0]['mails'];
foreach (['Complete your Men\'s Doubles entry with Alex Sample', 'Hi Jordan,', 'listed you as their partner', 'it takes about two minutes', '$25 CAD'] as $expected) {
    check("adult partner reminder includes $expected", true, str_contains($adult[1]['body'], $expected));
}
foreach (['We are still waiting for Jordan Example to complete their Men\'s Doubles registration for the National Smash Open 2027.', 'A quick message from you usually helps', 'Typed the wrong email? Reply to this message'] as $expected) {
    check("first player's reminder says $expected", true, str_contains($adult[0]['body'], $expected));
}
$ref = smash_query($grown, 'SELECT reference FROM registrations')->fetchColumn();
check('a mistyped partner email can be corrected', true, smash_change_partner_email($grown, $ref, 'right@example.com'));
check('the invitation then goes to the new address', 'right@example.com', smash_partner_invite($grown, $ref)['to'] ?? null);
check('a bad address is refused', false, smash_change_partner_email($grown, $ref, 'not-an-email'));
check('an unknown entry is refused', false, smash_change_partner_email($grown, 'SO-NOPE00', 'right@example.com'));
check('adult reminders mention no waiver or parent', false, (bool)preg_match('/waiver|parent|guardian/i', $adult[0]['body'] . $adult[1]['body']));
check('no reminder after registration closes', [], smash_due_reminders($db, strtotime('2027-02-16 12:00 America/Regina')));
smash_mark_reminded($db, $both['reference']);
check('only one reminder', [], smash_due_reminders($db, $later(20)));

$db = smash_db('sqlite::memory:');
$card = save($db, junior(['first_name' => 'Asha', 'last_name' => 'Rao', 'doubles' => 'U15OD', 'partner_name' => 'Ben Lee', 'payment' => 'card']));
check('no reminder if the partner was never invited (card not paid)', [], smash_due_reminders($db, $later(6)));
smash_mark_paid($db, $card['reference']);
check('reminded once a card payer has paid', 1, count(smash_due_reminders($db, $later(6))));
save($db, junior(['first_name' => 'Benjamin', 'last_name' => 'Lee', 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => 'Asha Rao']));
check('no reminder when the partner registered under a fuller name', [], smash_due_reminders($db, $later(6)));

// No registered office address in any email; the venue is labelled "Tournament Location"
$db = smash_db('sqlite::memory:');
$x = save($db, junior(['first_name' => 'Asha', 'last_name' => 'Rao', 'doubles' => 'U15OD', 'partner_name' => 'Ben Lee']));
$all = [smash_confirmation($db, $x['reference']), smash_partner_invite($db, $x['reference']), ...smash_due_reminders($db, time() + 6 * 86400)[0]['mails']];
smash_mark_paid($db, $x['reference']);
$y = save($db, junior(['first_name' => 'Ben', 'last_name' => 'Lee', 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => 'Asha Rao']));
smash_mark_paid($db, $y['reference']);
array_push($all, ...smash_pair_mails($db, $y['reference']));
check('all kinds of email checked', 6, count($all));
foreach ($all as $i => $mail) {
    $text = $mail['body'] . $mail['html'];
    check("email $i has no office address", false, str_contains($text, 'Broad St') || str_contains($text, 'S4R'));
    check("email $i labels the venue in plain text", true, str_contains($mail['body'], 'Tournament Location: Green and Gold Gym, University of Regina'));
    check("email $i labels the venue in the design", true, str_contains($mail['html'], 'Tournament Location'));
}

// Waitlist rule: when complete, paid pairs fill a division, unfinished pairs move to the waitlist
$db = smash_db('sqlite::memory:');
$wd = static fn(string $first, string $partner, array $over = []) => entry(array_merge(['first_name' => $first, 'singles' => '', 'doubles' => 'WD', 'partner_name' => $partner, 'email' => strtolower($first) . '@example.com'], $over));
$half = save($db, $wd('Halfpaid', 'Missing Mate', ['singles' => 'WS']));
smash_mark_paid($db, $half['reference']);
$waiting = save($db, $wd('Unpaid', 'Other Mate', ['singles' => 'WS']));
check('both unfinished entries can still pay', [60, 60], [$half['amount'], $waiting['amount']]);
$pairs = [];
foreach (range('A', 'F') as $letter) {
    $a = save($db, $wd("Ann$letter", "Bee$letter Player"));
    $b = save($db, $wd("Bee$letter", "Ann$letter Player"));
    smash_mark_paid($db, $a['reference']);
    $pairs[$letter] = [$a['reference'], $b['reference']];
    if ($letter !== 'F') {
        smash_mark_paid($db, $b['reference']);
        check("nothing moves while places remain ($letter)", [], smash_settle_doubles($db));
    }
}
smash_mark_paid($db, $pairs['F'][1]);
$moved = smash_settle_doubles($db);
check('the sixth complete pair fills the division and unfinished pairs move',
    [[$half['reference'], true, 25], [$waiting['reference'], false, 25]],
    array_map(static fn(array $m) => [$m['reference'], $m['paid'], $m['fee']], $moved));
check('moving happens once', [], smash_settle_doubles($db));
$status = static fn(string $ref) => smash_query($db, 'SELECT type, status FROM entries WHERE reference = ? ORDER BY rowid', [$ref])->fetchAll(PDO::FETCH_KEY_PAIR);
check('singles are not affected', ['singles' => 'entered', 'doubles' => 'waitlist'], $status($waiting['reference']));
$due = static fn(string $ref) => (int)smash_query($db, 'SELECT amount FROM registrations WHERE reference = ?', [$ref])->fetchColumn();
check('an unpaid player no longer owes the doubles fee', 35, $due($waiting['reference']));
check('what a paid player sent is kept on record', 60, $due($half['reference']));
check('a new pair is now waitlisted and not charged', ['waitlist', 0], (static fn(array $r) => [$r['entries'][0]['status'], $r['amount']])(save($db, $wd('Toolate', 'Also Late'))));

$mail = smash_waitlist_mail($db, $moved[0]);
check('the paid player is told about the refund', true, str_contains($mail['body'], '$25') && str_contains($mail['body'], 'refunded in full') && str_contains(strip_tags($mail['html']), 'refunded in full'));
check('sent to that player', 'halfpaid@example.com', $mail['to']);
$mail = smash_waitlist_mail($db, $moved[1]);
check('the unpaid player is told not to send it', true, str_contains($mail['body'], 'do not need to pay') && !str_contains($mail['body'], 'refunded'));
check('waitlist notice shows its own badge', true, str_contains($mail['html'], 'Moved to waitlist') && !str_contains($mail['html'], 'Partner registration pending'));
check('no partner reminder for a waitlisted pair', [], smash_due_reminders($db, time() + 6 * 86400));

check('payment equal to what is owed needs no refund', 0, smash_overpaid($db, $waiting['reference'], 3500));
check('paying an old, higher total flags the difference', 25, smash_overpaid($db, $waiting['reference'], 6000));

smash_cancel($db, $pairs['A'][0]);
smash_cancel($db, $pairs['A'][1]);
check('organizer can move a waitlisted entry back in', true, smash_promote($db, $waiting['reference']));
check('and the doubles fee is owed again', [['singles' => 'entered', 'doubles' => 'entered'], 60], [$status($waiting['reference']), $due($waiting['reference'])]);
check('nothing to promote twice', false, smash_promote($db, $waiting['reference']));

// Entry IDs shown to people: NSO-1501 onwards. The random code stays internal.
$file = tempnam(sys_get_temp_dir(), 'so');
$db = smash_db("sqlite:$file");
$one = save($db, entry(['first_name' => 'First']));
$two = save($db, entry(['first_name' => 'Second']));
check('numbering starts at 1501', ['NSO-1501', 'NSO-1502'], [$one['entry_id'] ?? null, $two['entry_id'] ?? null]);
smash_cancel($db, $two['reference']);
check('a cancelled number is not reused', 'NSO-1503', save($db, entry(['first_name' => 'Third']))['entry_id'] ?? null);
check('an Entry ID can be looked up, any case', $one['reference'], smash_find_ref($db, 'nso-1501'));
check('the old code still works', $one['reference'], smash_find_ref($db, strtolower($one['reference'])));
check('an unknown ID finds nothing', 'NSO-9999', smash_find_ref($db, 'NSO-9999'));
// Entries saved before numbering existed are numbered in the order they came in.
$db->exec('UPDATE registrations SET entry_no = NULL');
$db = smash_db("sqlite:$file");
check('older entries are numbered by date', ['First' => 1501, 'Second' => 1502, 'Third' => 1503],
    array_map('intval', smash_query($db, 'SELECT first_name, entry_no FROM registrations ORDER BY entry_no')->fetchAll(PDO::FETCH_KEY_PAIR)));
$db = null;
unlink($file);

$db = smash_db('sqlite::memory:');
$x = save($db, junior(['first_name' => 'Asha', 'last_name' => 'Rao', 'doubles' => 'U15OD', 'partner_name' => 'Ben Lee', 'payment' => 'card']));
$unpaid = smash_confirmation($db, $x['reference']);
smash_mark_paid($db, $x['reference']);
$y = save($db, junior(['first_name' => 'Ben', 'last_name' => 'Lee', 'singles' => '', 'doubles' => 'U15OD', 'partner_name' => 'Asha Rao']));
smash_mark_paid($db, $y['reference']);
$all = [$unpaid, smash_confirmation($db, $x['reference']), ...smash_pair_mails($db, $y['reference']),
    smash_waitlist_mail($db, ['reference' => $x['reference'], 'event' => 'U15OD', 'paid' => true, 'fee' => 20])];
foreach (array_merge($all, [['html' => smash_invite_html(['player' => 'A B', 'partner' => 'C D', 'event' => 'E', 'fee' => 20, 'guardian' => '', 'phone' => '3065550100', 'email' => 'a@example.com', 'link' => 'https://example.com'])], ['html' => smash_reminder_html(['headline' => 'h', 'greeting' => 'g', 'intro' => 'i', 'bullets' => [], 'closing' => 'c', 'link' => '', 'button' => ''])]]) as $i => $mail) {
    check("email $i shows both logos", [true, true], [str_contains($mail['html'], 'images/naa-logo-opt.png'), str_contains($mail['html'], 'images/smash-open-2027-logo-email.png')]);
}
foreach ($all as $i => $mail) {
    $text = $mail['subject'] . $mail['body'] . strip_tags($mail['html']);
    check("email $i shows an Entry ID", true, (bool)preg_match('/NSO-150[12]/', $text) && str_contains($text, 'Entry ID'));
    check("email $i hides the internal code", false, (bool)preg_match('/\bSO-[A-Z2-9]{6}\b|Reference/', $text));
}
$fields = smash_checkout_fields($x['reference'], 50, 'parent@example.com', str_repeat('a', 32), $x['entry_id'] ?? '');
check('Stripe shows the Entry ID but is tied to the internal code', [$x['reference'], 'National Smash Open 2027 entry NSO-1501'],
    [$fields['client_reference_id'], $fields['line_items'][0]['price_data']['product_data']['name']]);

// e-Transfer entries are told the 2-hour deadline and when confirmation arrives
$db = smash_db('sqlite::memory:');
$et = save($db, entry(['first_name' => 'Timed']));
$mail = smash_confirmation($db, $et['reference']);
foreach (['within 2 hours of registering', 'your entry becomes invalid', '6 to 12 hours'] as $expected) {
    check("e-Transfer email says $expected", true, str_contains($mail['body'], $expected) && str_contains(strip_tags($mail['html']), $expected));
}
$cd = save($db, entry(['first_name' => 'Carded', 'payment' => 'card']));
$mail = smash_payment_failed($db, $cd['reference']);
check('a card entry is not given the e-Transfer deadline', false, str_contains($mail['body'] . $mail['html'], 'within 2 hours'));
smash_mark_paid($db, $et['reference']);
check('nor is a paid one', false, str_contains(smash_confirmation($db, $et['reference'])['body'], 'within 2 hours'));

echo $fails ? "$fails of $count checks FAILED\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
