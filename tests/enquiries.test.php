<?php
// Run: php tests/enquiries.test.php   (all data below is made up)
require __DIR__ . '/../public/enquiry-lib.php';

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

$file = tempnam(sys_get_temp_dir(), 'enq');
check('an enquiry is saved', true, naa_record_enquiry('Contact', 'Sam Parent', 'Sam@Example.com', '306-555-0100', "Message:\nIs there a class?", $file));
naa_record_enquiry('Early access', 'Pat <b>Lee</b>', 'pat@example.com', 'N/A', '=HYPERLINK("http://evil.example")', $file);
naa_record_enquiry('Contact', 'Sam Parent', 'sam@example.com', '', 'Second message', $file);
$db = naa_enquiry_db($file);
$rows = naa_enquiries($db);
check('all are kept, newest first', ['Second message', '=HYPERLINK("http://evil.example")', "Message:\nIs there a class?"], array_column($rows, 'details'));
check('the email is stored in lower case', 'sam@example.com', $rows[2]['email']);
check('when it arrived is noted', true, strtotime($rows[0]['created_at']) !== false);

// Enquiries imported from a mailbox know the day only, and sit in date order among the rest
$db->prepare('INSERT INTO enquiries (created_at, form, name, email, phone, details) VALUES (?,?,?,?,?,?)')->execute(['2020-01-05', 'Contact', 'Old Enquirer', 'old@example.com', '', 'Imported']);
check('an older imported enquiry stays at the bottom', 'old@example.com', naa_enquiries($db)[3]['email']);
check('and shows the day without a time', true, str_contains(naa_enquiries_html(naa_enquiries($db), [], 'p', '/x', '', false), 'Jan 5, 2020<'));
$db->exec("DELETE FROM enquiries WHERE email = 'old@example.com'");

// A problem saving must never stop the email going out
ini_set('error_log', $file . '.log');
check('a save that fails reports false instead of breaking', false, naa_record_enquiry('Contact', 'A B', 'a@example.com', '', 'x', __DIR__ . '/no-such-folder/e.sqlite'));

// Unsubscribing covers every enquiry from that address
naa_set_unsubscribed($db, 'SAM@example.com', true);
check('both of Sam\'s are marked', [1, 0, 1], array_map(static fn(array $r) => (int)$r['unsubscribed'], naa_enquiries($db)));
naa_set_unsubscribed($db, 'sam@example.com', false);
check('and can be undone', [0, 0, 0], array_map(static fn(array $r) => (int)$r['unsubscribed'], naa_enquiries($db)));
naa_set_unsubscribed($db, 'pat@example.com', true);
$rows = naa_enquiries($db);

// Who has registered for the tournament
$smash = new PDO('sqlite::memory:');
$smash->exec('CREATE TABLE registrations (email TEXT, guardian_email TEXT, cancelled_at TEXT)');
$smash->exec("INSERT INTO registrations VALUES ('', 'SAM@example.com', NULL), ('pat@example.com', '', '2026-12-01')");
$registered = naa_registered_emails($smash);
check('a parent who registered a child counts; a cancelled entry does not', ['sam@example.com'], array_keys($registered));

// Filters
check('only the not registered', ['pat@example.com'], array_column(naa_filter_enquiries($rows, $registered, '', true), 'email'));
check('search by name, email or message', 1, count(naa_filter_enquiries($rows, $registered, 'class', false)));

// Spreadsheet export: nothing a visitor typed may run as a formula
$csv = naa_enquiry_csv($rows, $registered);
check('has a header row', true, str_starts_with($csv, 'Received,Form,Name,Email,Phone,Registered,Unsubscribed,Details'));
check('a formula is made harmless', true, str_contains($csv, '"\'=HYPERLINK(""http://evil.example"")"'));
check('registered and unsubscribed are shown', true, str_contains($csv, 'sam@example.com,,yes,no') && str_contains($csv, 'no,yes'));

// The admin page
$html = naa_enquiries_html($rows, $registered, 'proof123', '/smash-open-dashboard.php', '', false);
check('visitor text is escaped', true, str_contains($html, 'Pat &lt;b&gt;Lee&lt;/b&gt;') && !str_contains($html, '<b>Lee</b>'));
check('shows who registered', true, str_contains($html, 'Registered') && str_contains($html, 'Not registered'));
check('each change carries the form proof', true, substr_count($html, 'value="proof123"') === 3);
check('offers the export', true, str_contains($html, 'view=enquiries&amp;export=csv'));

// Every public form keeps a copy
foreach (['contact.php', 'program-enquiry.php', 'registration.php', 'sponsor-enquiry.php', 'send-mail.php', 'tournament-enquiry.php', 'coach-apply.php'] as $handler) {
    $source = (string)file_get_contents(__DIR__ . "/../public/$handler");
    $saved = strpos($source, 'naa_record_enquiry(');
    check("$handler saves before it sends", true, $saved !== false && $saved > strpos($source, 'naa_require_captcha(') && $saved < strpos($source, 'naa_send_mail('));
}
// No form handler may be left out, including ones added later
foreach (glob(__DIR__ . '/../public/*.php') as $path) {
    $source = (string)file_get_contents($path);
    if (str_contains($source, 'naa_require_captcha(') && !str_contains($source, 'function naa_require_captcha') && basename($path) !== 'smash-open-register.php') {
        check(basename($path) . ' keeps a copy', true, str_contains($source, 'naa_record_enquiry('));
    }
}
// And only the administrator can see them
$dash = (string)file_get_contents(__DIR__ . '/../public/smash-open-dashboard.php');
check('the list and export are behind the admin check', true, str_contains($dash, "\$enquiryView = \$isAdmin &&"));

@unlink($file);
@unlink($file . '.log');
echo $fails ? "$fails of $count checks FAILED\n" : "All $count checks passed\n";
exit($fails ? 1 : 0);
