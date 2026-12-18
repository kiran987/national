<?php
/**
 * A private copy of every website enquiry, and the administrator's list of them. Include-only.
 * The database sits in the private folder beside the tournament database, never inside the website.
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

function naa_enquiry_path(): string
{
    $folder = defined('SMASH_DB_PATH') ? dirname(SMASH_DB_PATH) : dirname(__DIR__) . '/private';
    return "$folder/enquiries.sqlite";
}

function naa_enquiry_db(?string $file = null): PDO
{
    $db = new PDO('sqlite:' . ($file ?? naa_enquiry_path()), null, null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('CREATE TABLE IF NOT EXISTS enquiries (id INTEGER PRIMARY KEY, created_at TEXT, form TEXT, name TEXT, email TEXT, phone TEXT, details TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS unsubscribed (email TEXT PRIMARY KEY, at TEXT)');
    return $db;
}

/** Keep a copy of a form submission. Never throws: failing to save must not stop the email. */
function naa_record_enquiry(string $form, string $name, string $email, string $phone, string $details, ?string $file = null): bool
{
    try {
        $now = (new DateTimeImmutable('now', new DateTimeZone('America/Regina')))->format('c');
        naa_enquiry_db($file)->prepare('INSERT INTO enquiries (created_at, form, name, email, phone, details) VALUES (?,?,?,?,?,?)')
            ->execute([$now, $form, $name, strtolower(trim($email)), $phone === 'N/A' ? '' : $phone, trim($details)]);
        return true;
    } catch (Throwable $e) {
        error_log('NAA forms: could not save a copy of an enquiry: ' . $e->getMessage());
        return false;
    }
}

/** Newest first, each marked if the address has unsubscribed. */
function naa_enquiries(PDO $db): array
{
    return $db->query('SELECT e.*, u.email IS NOT NULL AS unsubscribed FROM enquiries e LEFT JOIN unsubscribed u USING (email) ORDER BY e.created_at DESC, e.id DESC')->fetchAll();
}

function naa_set_unsubscribed(PDO $db, string $email, bool $off): void
{
    $email = strtolower(trim($email));
    if ($off) {
        $db->prepare('INSERT OR REPLACE INTO unsubscribed VALUES (?, ?)')->execute([$email, date('c')]);
    } else {
        $db->prepare('DELETE FROM unsubscribed WHERE email = ?')->execute([$email]);
    }
}

/** Addresses on a live tournament registration, as keys. @return array<string, true> */
function naa_registered_emails(PDO $smash): array
{
    $out = [];
    foreach ($smash->query('SELECT email, guardian_email FROM registrations WHERE cancelled_at IS NULL')->fetchAll(PDO::FETCH_NUM) as $row) {
        foreach ($row as $email) {
            if ((string)$email !== '') {
                $out[strtolower(trim($email))] = true;
            }
        }
    }
    return $out;
}

function naa_filter_enquiries(array $rows, array $registered, string $search, bool $notRegistered): array
{
    $search = mb_strtolower(trim($search));
    return array_values(array_filter($rows, static function (array $r) use ($registered, $search, $notRegistered) {
        if ($notRegistered && isset($registered[$r['email']])) {
            return false;
        }
        return $search === '' || str_contains(mb_strtolower("{$r['form']} {$r['name']} {$r['email']} {$r['phone']} {$r['details']}"), $search);
    }));
}

function naa_enquiry_csv(array $rows, array $registered): string
{
    // A spreadsheet runs a cell that starts like a formula, so those are turned into plain text.
    $safe = static fn(string $s): string => preg_match('/^[=+\-@\t\r]/', $s) ? "'$s" : $s;
    $out = fopen('php://temp', 'w+');
    fputcsv($out, ['Received', 'Form', 'Name', 'Email', 'Phone', 'Registered', 'Unsubscribed', 'Details'], ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($out, array_map($safe, [$r['created_at'], $r['form'], $r['name'], $r['email'], $r['phone'],
            isset($registered[$r['email']]) ? 'yes' : 'no', $r['unsubscribed'] ? 'yes' : 'no', $r['details']]), ',', '"', '');
    }
    rewind($out);
    return (string)stream_get_contents($out);
}

/** The administrator's list. Everything a visitor typed is escaped. */
function naa_enquiries_html(array $rows, array $registered, string $proof, string $self, string $search, bool $notRegistered): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $shown = naa_filter_enquiries($rows, $registered, $search, $notRegistered);
    $query = http_build_query(['view' => 'enquiries'] + ($search !== '' ? ['q' => $search] : []) + ($notRegistered ? ['missing' => 1] : []));

    $html = '<form class="card panel tools" method="get" action="' . $e($self) . '">'
        . '<input type="hidden" name="view" value="enquiries">'
        . '<input class="search" name="q" type="search" value="' . $e($search) . '" placeholder="Search name, email or message" aria-label="Search enquiries">'
        . '<label class="check"><input type="checkbox" name="missing" value="1"' . ($notRegistered ? ' checked' : '') . '> Not registered for the tournament</label>'
        . '<button class="btn">Apply</button>'
        . '<a class="btn primary" href="' . $e("$self?$query&export=csv") . '">Export CSV</a></form>'
        . '<section class="card list"><h2><span>Enquiries</span><span>' . count($shown) . '</span></h2>';
    foreach ($shown as $r) {
        // Imported enquiries know the day only.
        $when = (new DateTimeImmutable($r['created_at']))->format(strlen($r['created_at']) === 10 ? 'M j, Y' : 'M j, Y g:i A');
        $contact = '<a href="mailto:' . $e($r['email']) . '">' . $e($r['email']) . '</a>' . ($r['phone'] !== '' ? ' &middot; ' . $e($r['phone']) : '');
        $html .= '<div class="row"><div><div class="who">' . $e($r['name']) . '</div><div class="meta">' . $contact . '</div></div>'
            . '<div><div>' . $e($r['form']) . '</div><div class="meta">' . $e($when) . '</div></div>'
            . '<div class="tags">'
            . (isset($registered[$r['email']]) ? '<span class="pill completed">Registered for Smash Open</span>' : '<span class="pill pending">Not registered for Smash Open</span>')
            . ($r['unsubscribed'] ? '<span class="pill optout">Unsubscribed</span>' : '')
            . '<form method="post" action="' . $e($self) . '"><input type="hidden" name="proof" value="' . $e($proof) . '">'
            . '<input type="hidden" name="off" value="' . ($r['unsubscribed'] ? '0' : '1') . '">'
            . '<button class="btn small" name="unsubscribe" value="' . $e($r['email']) . '">' . ($r['unsubscribed'] ? 'Allow emails again' : 'Mark unsubscribed') . '</button></form></div>'
            . '<details class="said"><summary>What they sent</summary><pre>' . $e($r['details']) . '</pre></details></div>';
    }
    return $html . ($shown ? '' : '<div class="none">No enquiries to show.</div>') . '</section>';
}
