<?php
// Run: php tests/smash-open-enquiry.test.php   (all data below is made up)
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

// All tournament notices go to one office mailbox, and nothing else is still pointed at admin@
check('the office mailbox', 'tournaments@naacanada.org', SMASH_OFFICE_EMAIL);
foreach (['smash-open-lib.php', 'smash-open-register.php', 'smash-open-stripe.php', 'smash-open-dashboard.php', 'smash-open-admin.php', 'tournament-enquiry.php'] as $file) {
    $source = (string)@file_get_contents(__DIR__ . "/../public/$file");
    check("$file no longer mails admin@", false, str_contains($source, 'admin@naacanada.org'));
}

// A copy of a player's email for the office
$mail = ['to' => 'family@example.com', 'subject' => 'Doubles pair confirmed: Men\'s Doubles (NSO-1501)', 'body' => "Body\n", 'html' => '<p>Body</p>'];
$copy = smash_office_copy($mail);
check('the copy goes to the office', SMASH_OFFICE_EMAIL, $copy['to']);
check('it is marked as a copy', '[Copy] Doubles pair confirmed: Men\'s Doubles (NSO-1501)', $copy['subject']);
check('and says who it went to', true, str_contains($copy['body'], 'Sent to: family@example.com') && str_contains(strip_tags($copy['html']), 'Sent to: family@example.com'));
check('the original text is kept', true, str_contains($copy['body'], 'Body') && str_contains($copy['html'], 'Body'));

// The tournament enquiry form
$good = ['name' => 'Sam Parent', 'email' => 'sam@example.com', 'phone' => '(306) 555-0100', 'topic' => 'Doubles partners', 'message' => 'Can my daughter play up an age group in doubles?'];
$check = static fn(array $over = []) => smash_enquiry_validate(array_merge($good, $over));
check('a good enquiry has no problems', [], $check()['errors']);
check('the phone is optional', [], $check(['phone' => ''])['errors']);
foreach ([
    'no name' => ['name' => ''],
    'a web address as the name' => ['name' => 'evil.com'],
    'a bad email' => ['email' => 'nope'],
    'text in the phone box' => ['phone' => 'call evil.example'],
    'an unknown topic' => ['topic' => 'Win a prize'],
    'a very short message' => ['message' => 'hi'],
    'an over-long message' => ['message' => str_repeat('a', 2001)],
    'a pile of links' => ['message' => 'See http://a.example http://b.example http://c.example for details please'],
] as $what => $over) {
    check("refused: $what", false, $check($over)['errors'] === []);
}
$clean = $check(['name' => "Sam\r\nBcc: x@example.com", 'topic' => 'Payment'])['clean'];
check('line breaks cannot be slipped into a name', false, str_contains($clean['name'], "\n") || str_contains($clean['name'], "\r"));

$mail = smash_enquiry_mail($check()['clean']);
check('it goes to the office', SMASH_OFFICE_EMAIL, $mail['to']);
check('with the topic and name in the subject', '[Smash Open enquiry] Doubles partners - Sam Parent', $mail['subject']);
foreach (['Sam Parent', 'sam@example.com', '(306) 555-0100', 'Doubles partners', 'Can my daughter play up an age group'] as $expected) {
    check("the office email shows $expected", true, str_contains($mail['body'], $expected));
}
check('replying goes to the person who asked', 'sam@example.com', $mail['reply']);

echo $fails ? "$fails of $count checks FAILED\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
