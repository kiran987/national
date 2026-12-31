<?php
/**
 * National Smash Open 2027 entry rules and storage. Include-only.
 * Events, fees and caps live in smash-open-events.json (shared with the form page).
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/smash-open-email.php';

const SMASH_EVENT_DAY = '2027-02-27';
const SMASH_CATEGORY_DAY = '2026-12-31';
const SMASH_YOUNGEST_DOB = '2017-12-31'; // must be at least 9 on the category day
const SMASH_CLOSES = '2027-02-15 23:59:59';

class SmashDuplicate extends RuntimeException
{
}

function smash_config(): array
{
    static $config = null;
    return $config ??= json_decode(file_get_contents(__DIR__ . '/smash-open-events.json'), true);
}

function smash_age_on(string $dob, string $date): int
{
    return (new DateTimeImmutable($dob))->diff(new DateTimeImmutable($date))->y;
}

/** Under 18 on tournament day: a parent or legal guardian accepts the waiver. */
function smash_is_minor(string $dob): bool
{
    return smash_age_on($dob, SMASH_EVENT_DAY) < 18;
}

/** Groups the player may enter: their own and any above it. */
function smash_eligible_groups(string $dob): array
{
    if ($dob > SMASH_YOUNGEST_DOB) {
        return [];
    }
    $age = smash_age_on($dob, SMASH_CATEGORY_DAY);
    $own = $age < 11 ? 0 : ($age < 19 ? intdiv($age - 9, 2) : 5);
    return array_slice(['U11', 'U13', 'U15', 'U17', 'U19', 'Open'], $own);
}

function smash_valid_dob(string $dob): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
    return $d && $d->format('Y-m-d') === $dob && $dob >= '1930-01-01' && $dob < '2024-01-01';
}

function smash_valid_name(string $name): bool
{
    // Names are repeated in emails to other people, so anything that reads as a web address is refused.
    return preg_match('/^\p{L}[\p{L}\p{M} .\'’-]{0,59}$/u', $name) === 1
        && preg_match('/\.(com|ca|net|org|io|co|info|xyz|ru|me|app|link|top)\b/iu', $name) === 0;
}

/** Digits and the usual separators only: 10 digits, or 11 starting with 1. */
function smash_valid_phone(string $phone): bool
{
    $digits = preg_replace('/\D/', '', $phone);
    return strlen($phone) <= 20 && preg_match('/^\+?[0-9() .-]+$/', $phone) === 1
        && (strlen($digits) === 10 || (strlen($digits) === 11 && $digits[0] === '1'));
}

/** Returns ['errors' => string[], 'clean' => array]. Never trusts what the browser already checked. */
function smash_validate(array $in): array
{
    $get = static fn(string $k): string => is_string($in[$k] ?? null)
        ? trim(preg_replace('/\s+/u', ' ', strip_tags($in[$k])))
        : '';
    $errors = [];
    $c = [];
    foreach (['first_name', 'last_name', 'dob', 'sex', 'club', 'email', 'phone', 'payment'] as $k) {
        $c[$k] = $get($k);
    }
    $c['club'] = mb_substr($c['club'], 0, 80);

    if (!smash_valid_name($c['first_name']) || !smash_valid_name($c['last_name'])) {
        $errors[] = 'Enter the player\'s first and last name.';
    }
    if (!smash_valid_dob($c['dob'])) {
        return ['errors' => array_merge($errors, ['Enter a valid date of birth.']), 'clean' => $c];
    }
    if ($c['dob'] > SMASH_YOUNGEST_DOB) {
        return ['errors' => array_merge($errors, ['Players must be at least 9 years old on December 31, 2026.']), 'clean' => $c];
    }
    if (!in_array($c['sex'], ['M', 'F'], true)) {
        $errors[] = 'Select male or female for the player.';
    }
    $c['minor'] = smash_is_minor($c['dob']);
    if ($c['minor']) {
        $c['email'] = $c['phone'] = ''; // contact goes through the parent or guardian
    }
    if ($c['email'] !== '' && !filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid player email address.';
    }
    if (!$c['minor'] && $c['phone'] !== '' && !smash_valid_phone($c['phone'])) {
        $errors[] = 'Enter a 10-digit phone number.';
    }
    if (!$c['minor'] && ($c['email'] === '' || $c['phone'] === '')) {
        $errors[] = 'Player email and phone are required.';
    }
    if (!in_array($c['payment'], ['card', 'etransfer'], true)) {
        $errors[] = 'Choose how you will pay.';
    }

    $groups = smash_eligible_groups($c['dob']);
    $all = smash_config()['events'];
    $c['events'] = [];
    $doubles = '';
    foreach (['singles', 'doubles'] as $type) {
        $id = $get($type);
        if ($id === '') {
            continue;
        }
        $ev = $all[$id] ?? null;
        $sexOk = $ev && in_array($ev['sex'], [$c['sex'], 'any', 'mixed'], true);
        if (!$ev || $ev['type'] !== $type || !in_array($ev['group'], $groups, true) || !$sexOk) {
            $errors[] = "That $type event is not open to this player.";
            continue;
        }
        $c['events'][$id] = $ev;
        $doubles = $type === 'doubles' ? $id : $doubles;
    }
    if (!$c['events'] && !$errors) {
        $errors[] = 'Choose at least one event.';
    }

    $c['partner_name'] = $c['partner_email'] = $c['partner_phone'] = '';
    $c['partner_needed'] = false;
    if ($doubles !== '') {
        $c['partner_needed'] = $get('partner_needed') === '1';
        if (!$c['partner_needed']) {
            // The partner's age and sex are checked when they register themselves.
            $c['partner_name'] = $get('partner_name');
            if (!smash_valid_name($c['partner_name']) || !str_contains($c['partner_name'], ' ')) {
                $errors[] = 'Enter your partner\'s first and last name, or ask us to match you.';
            }
            $c['partner_email'] = mb_substr($get('partner_email'), 0, 120);
            $c['partner_phone'] = mb_substr($get('partner_phone'), 0, 30);
            if (!filter_var($c['partner_email'], FILTER_VALIDATE_EMAIL) || !smash_valid_phone($c['partner_phone'])) {
                $errors[] = smash_is_minor($c['dob'])
                    ? 'Enter the email and mobile number of your partner\'s parent.'
                    : 'Enter your partner\'s email and mobile number.';
            }
        }
    }

    $c['guardian_name'] = $c['guardian_relationship'] = $c['guardian_email'] = $c['guardian_phone'] = $c['waiver_signature'] = '';
    if ($c['minor']) {
        foreach (['guardian_name', 'guardian_relationship', 'guardian_email', 'guardian_phone', 'waiver_signature'] as $k) {
            $c[$k] = mb_substr($get($k), 0, 120);
        }
        if (!smash_valid_name($c['guardian_name']) || !in_array($c['guardian_relationship'], ['Parent', 'Legal Guardian'], true)
            || !filter_var($c['guardian_email'], FILTER_VALIDATE_EMAIL) || !smash_valid_phone($c['guardian_phone'])) {
            $errors[] = 'Parent or legal guardian name, relationship, email and phone are required.';
        }
        if (!smash_valid_name($c['waiver_signature'])) {
            $errors[] = 'A parent or guardian must type their full name to sign.';
        }
    }
    if ($get('notice') !== '1') {
        $errors[] = 'Accept the waiver and tournament terms.';
    }
    if ($get('privacy') !== '1') {
        $errors[] = 'Accept the privacy policy.';
    }
    $c['photo_optout'] = $get('photo_optout') === '1';

    return ['errors' => $errors, 'clean' => $c];
}

function smash_db(string $dsn): PDO
{
    $db = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('CREATE TABLE IF NOT EXISTS registrations (
        reference TEXT PRIMARY KEY, created_at TEXT, first_name TEXT, last_name TEXT, dob TEXT, sex TEXT, club TEXT,
        email TEXT, phone TEXT, guardian_name TEXT, guardian_relationship TEXT, guardian_email TEXT, guardian_phone TEXT,
        waiver_version TEXT, waiver_signature TEXT, photo_optout INTEGER, payment TEXT, amount INTEGER,
        paid_at TEXT, cancelled_at TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS entries (
        reference TEXT, event TEXT, type TEXT, player_key TEXT, slot_key TEXT, status TEXT,
        needs_approval INTEGER, partner_name TEXT, partner_key TEXT, partner_email TEXT, partner_phone TEXT)');
    // Consent record columns, added to databases created before they existed.
    $have = array_column($db->query('PRAGMA table_info(registrations)')->fetchAll(), 'name');
    foreach (['consent_type', 'accepted_at', 'accepted_ip', 'invite_token', 'pay_token', 'failed_mail_at', 'reminded_at'] as $column) {
        if (!in_array($column, $have, true)) {
            $db->exec("ALTER TABLE registrations ADD COLUMN $column TEXT");
        }
    }
    if (!in_array('entry_no', $have, true)) {
        $db->exec('ALTER TABLE registrations ADD COLUMN entry_no INTEGER');
    }
    // Entries saved before numbering existed are numbered in the order they came in.
    if ($db->query('SELECT 1 FROM registrations WHERE entry_no IS NULL LIMIT 1')->fetch()) {
        smash_locked($db, static function () use ($db) {
            foreach ($db->query('SELECT reference FROM registrations WHERE entry_no IS NULL ORDER BY created_at, rowid')->fetchAll() as $row) {
                smash_query($db, 'UPDATE registrations SET entry_no = ? WHERE reference = ?', [smash_next_no($db), $row['reference']]);
            }
        });
    }
    return $db;
}

function smash_next_no(PDO $db): int
{
    return (int)$db->query('SELECT COALESCE(MAX(entry_no), 1500) + 1 FROM registrations')->fetchColumn();
}

/** The Entry ID people see, e.g. NSO-1501. The random reference stays internal. @param array $row a registrations row */
function smash_id_of(array $row): string
{
    return 'NSO-' . $row['entry_no'];
}

function smash_entry_id(PDO $db, string $ref): string
{
    $row = smash_query($db, 'SELECT entry_no FROM registrations WHERE reference = ?', [$ref])->fetch();
    return $row ? smash_id_of($row) : $ref;
}

/** Accepts an Entry ID or an old reference, in any case, and returns the internal reference. */
function smash_find_ref(PDO $db, string $typed): string
{
    $typed = strtoupper(trim($typed));
    if (preg_match('/^NSO-?(\d+)$/', $typed, $m)) {
        $ref = smash_query($db, 'SELECT reference FROM registrations WHERE entry_no = ?', [(int)$m[1]])->fetchColumn();
        return $ref === false ? $typed : $ref;
    }
    return $typed;
}

function smash_name_key(string $fullName): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $fullName)));
}

function smash_person_key(string $first, string $last, string $dob): string
{
    return smash_name_key("$first $last") . "|$dob";
}

/**
 * Doubles places taken: only pairs where both players have registered and paid.
 * An unfinished pair holds no place.
 */
function smash_complete_pairs(PDO $db, string $event): int
{
    return (int)smash_query($db, "SELECT COUNT(*) FROM (SELECT e.slot_key FROM entries e JOIN registrations r USING (reference)
        WHERE e.event = ? AND e.type = 'doubles' AND e.status = 'entered' AND r.paid_at IS NOT NULL AND r.cancelled_at IS NULL
        GROUP BY e.slot_key HAVING COUNT(DISTINCT e.player_key) >= 2)", [$event])->fetchColumn();
}

/** Run $work holding SQLite's write lock, so two people cannot take the last place. */
function smash_locked(PDO $db, callable $work)
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function smash_query(PDO $db, string $sql, array $args = []): PDOStatement
{
    $st = $db->prepare($sql);
    $st->execute($args);
    return $st;
}

/** Save a validated registration. Returns reference, amount due (CAD) and the status of each event. */
function smash_register(PDO $db, array $c): array
{
    return smash_locked($db, static function () use ($db, $c) {
        $me = smash_person_key($c['first_name'], $c['last_name'], $c['dob']);
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $ref = 'SO-';
        for ($i = 0; $i < 6; $i++) {
            $ref .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $amount = 0;
        $out = [];
        foreach ($c['events'] as $id => $ev) {
            if (smash_query($db, "SELECT 1 FROM entries WHERE player_key = ? AND type = ? AND status <> 'cancelled'", [$me, $ev['type']])->fetch()) {
                throw new SmashDuplicate("This player already has a {$ev['type']} entry. If a card payment did not finish, we email a retry link within about 30 minutes. To change the entry, email info@naacanada.org.");
            }
            $partnerName = $partnerKey = '';
            $slot = $me;
            $needsPartner = $ev['type'] === 'doubles' && $c['partner_needed'];
            if ($ev['type'] === 'doubles' && !$needsPartner) {
                $partnerName = $c['partner_name'];
                $partnerKey = smash_name_key($partnerName);
                $pair = [smash_name_key("{$c['first_name']} {$c['last_name']}"), $partnerKey];
                sort($pair);
                $slot = implode('+', $pair);
            }
            // A pair shares one place: the second partner takes the first partner's status.
            $status = smash_query($db, "SELECT status FROM entries WHERE event = ? AND slot_key = ? AND status <> 'cancelled'", [$id, $slot])->fetchColumn();
            if (!$status) {
                // Singles hold a place on registering; doubles only once a pair is complete and paid.
                $taken = $ev['type'] === 'doubles' ? smash_complete_pairs($db, $id)
                    : (int)smash_query($db, "SELECT COUNT(*) FROM entries WHERE event = ? AND status = 'entered'", [$id])->fetchColumn();
                $status = $ev['cap'] !== null && $taken >= $ev['cap'] ? 'waitlist' : 'entered';
            }
            $contact = $partnerKey === '' ? ['', ''] : [$c['partner_email'], $c['partner_phone']];
            smash_query($db, 'INSERT INTO entries VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$ref, $id, $ev['type'], $me, $slot, $status, 0, $partnerName, $partnerKey, ...$contact]);
            $amount += $status === 'entered' ? $ev['fee'] : 0;
            $out[] = ['event' => $ev['name'], 'status' => $status, 'fee' => $ev['fee'], 'needs_partner' => $needsPartner];
        }
        smash_query($db, 'INSERT INTO registrations VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL,NULL,?,?,?,?,NULL,NULL,NULL,?)', [
            $ref, date('c'), $c['first_name'], $c['last_name'], $c['dob'], $c['sex'], $c['club'], $c['email'], $c['phone'],
            $c['guardian_name'], $c['guardian_relationship'], $c['guardian_email'], $c['guardian_phone'],
            smash_config()['waiverVersion'], $c['waiver_signature'], (int)$c['photo_optout'], $c['payment'], $amount,
            $c['minor'] ? 'PARENT_GUARDIAN' : 'ADULT_SELF', date('c'), $c['ip'] ?? '', bin2hex(random_bytes(16)), $no = smash_next_no($db),
        ]);
        return ['reference' => $ref, 'entry_id' => "NSO-$no", 'amount' => $amount, 'entries' => $out];
    });
}

function smash_mark_paid(PDO $db, string $ref): bool
{
    return smash_query($db, 'UPDATE registrations SET paid_at = COALESCE(paid_at, ?) WHERE reference = ? AND cancelled_at IS NULL', [date('c'), $ref])->rowCount() > 0;
}

/** Named doubles partners who have not registered yet, so the organizer can contact them. */
function smash_missing_partners(PDO $db): array
{
    $rows = smash_query($db, "SELECT e.reference, e.event, e.partner_name, e.partner_key, e.partner_email, e.partner_phone, r.first_name, r.last_name, r.entry_no
        FROM entries e JOIN registrations r USING (reference)
        WHERE e.type = 'doubles' AND e.partner_key <> '' AND e.status <> 'cancelled' ORDER BY e.rowid")->fetchAll();
    $registered = [];
    foreach ($rows as $row) {
        $registered[$row['event'] . '|' . smash_name_key("{$row['first_name']} {$row['last_name']}")] = true;
    }
    $missing = [];
    foreach ($rows as $row) {
        if (!isset($registered[$row['event'] . '|' . $row['partner_key']])) {
            $missing[] = [
                'reference' => $row['reference'], 'entry_id' => smash_id_of($row), 'player' => "{$row['first_name']} {$row['last_name']}",
                'event' => smash_config()['events'][$row['event']]['name'],
                'partner' => $row['partner_name'], 'email' => $row['partner_email'], 'phone' => $row['partner_phone'],
            ];
        }
    }
    return $missing;
}

/** Pair two players who asked to be matched in the same doubles event. */
function smash_match(PDO $db, string $refA, string $refB): bool
{
    return smash_locked($db, static function () use ($db, $refA, $refB) {
        $find = static fn(string $ref) => smash_query($db, "SELECT e.event, e.status, r.first_name, r.last_name, r.sex
            FROM entries e JOIN registrations r USING (reference)
            WHERE e.reference = ? AND e.type = 'doubles' AND e.partner_key = '' AND e.status <> 'cancelled'", [$ref])->fetch();
        $a = $find($refA);
        $b = $find($refB);
        if (!$a || !$b || $refA === $refB || $a['event'] !== $b['event']) {
            return false;
        }
        if (smash_config()['events'][$a['event']]['sex'] === 'mixed' && $a['sex'] === $b['sex']) {
            return false;
        }
        $names = ["{$a['first_name']} {$a['last_name']}", "{$b['first_name']} {$b['last_name']}"];
        $keys = array_map('smash_name_key', $names);
        $pair = $keys;
        sort($pair);
        $status = $a['status'] === 'entered' || $b['status'] === 'entered' ? 'entered' : 'waitlist';
        foreach ([[$refA, 1], [$refB, 0]] as [$ref, $other]) {
            smash_query($db, "UPDATE entries SET partner_name = ?, partner_key = ?, slot_key = ?, status = ?
                WHERE reference = ? AND type = 'doubles'", [$names[$other], $keys[$other], implode('+', $pair), $status, $ref]);
        }
        return true;
    });
}

function smash_cancel(PDO $db, string $ref): bool
{
    smash_query($db, "UPDATE entries SET status = 'cancelled' WHERE reference = ?", [$ref]);
    return smash_query($db, 'UPDATE registrations SET cancelled_at = ? WHERE reference = ?', [date('c'), $ref])->rowCount() > 0;
}

/**
 * Rows for the Medaldesk import: Player Name, Event, Sex, Age Category, Club, Partner.
 * Only paid entries; a doubles pair appears once, when both partners are ready.
 */
function smash_export(PDO $db): array
{
    $all = smash_query($db, "SELECT e.*, r.first_name, r.last_name, r.sex, r.club, r.paid_at, r.entry_no
        FROM entries e JOIN registrations r USING (reference) WHERE e.status = 'entered' ORDER BY e.rowid")->fetchAll();
    $ready = [];
    foreach ($all as $e) {
        if ($e['paid_at']) {
            $ready[$e['event'] . '|' . smash_name_key("{$e['first_name']} {$e['last_name']}")] = $e;
        }
    }
    $rows = $problems = $done = [];
    foreach ($all as $e) {
        $name = "{$e['first_name']} {$e['last_name']}";
        $ev = smash_config()['events'][$e['event']];
        $myKey = smash_name_key($name);
        if (!isset($ready[$e['event'] . '|' . $myKey])) {
            $problems[] = smash_id_of($e) . " $name, {$ev['name']}: not paid";
            continue;
        }
        if ($e['type'] === 'doubles') {
            if ($e['partner_key'] === '') {
                $problems[] = smash_id_of($e) . " $name, {$ev['name']}: needs a partner match";
                continue;
            }
            $other = $ready[$e['event'] . '|' . $e['partner_key']] ?? null;
            if ($other && $ev['sex'] === 'mixed' && $other['sex'] === $e['sex']) {
                $problems[] = smash_id_of($e) . " $name, {$ev['name']}: partner is not a mixed pairing";
                continue;
            }
            if (!$other || $other['partner_key'] !== $myKey) {
                $problems[] = smash_id_of($e) . " $name, {$ev['name']}: waiting for partner {$e['partner_name']} to register and pay";
                continue;
            }
            if (isset($done[$e['event'] . '|' . $e['slot_key']])) {
                continue;
            }
            $done[$e['event'] . '|' . $e['slot_key']] = true;
        }
        // Use the name the partner registered with, not the way it was typed.
        $partner = $e['type'] === 'doubles' ? "{$other['first_name']} {$other['last_name']}" : '';
        $rows[] = [$name, $ev['name'], $e['sex'], $ev['group'], $e['club'], $partner];
    }
    return ['rows' => $rows, 'problems' => $problems];
}

/** Plain-text registration details for the admin mailbox (layout understood by naa_html_email). */
function smash_notice_body(array $c, array $saved): string
{
    $lines = ['New National Smash Open 2027 entry', '', "Entry ID: {$saved['entry_id']}", '', 'PLAYER',
        "Name: {$c['first_name']} {$c['last_name']}", "Date of birth: {$c['dob']}", 'Sex: ' . ($c['sex'] === 'M' ? 'Male' : 'Female'),
        'Club: ' . ($c['club'] ?: 'None')];
    if (!$c['minor']) {
        array_push($lines, "Email: {$c['email']}", "Phone: {$c['phone']}");
    }
    array_push($lines, '', 'EVENTS');
    foreach ($saved['entries'] as $e) {
        $lines[] = "Event: {$e['event']} ({$e['status']}"
            . ($e['needs_partner'] ? ', NEEDS A PARTNER' : '') . ')';
    }
    if ($c['partner_name'] !== '') {
        $whose = $c['minor'] ? 'Partner parent' : 'Partner';
        array_push($lines, "Partner: {$c['partner_name']}", "$whose email: {$c['partner_email']}", "$whose mobile: {$c['partner_phone']}");
    }
    if ($c['minor']) {
        array_push($lines, '', 'PARENT OR GUARDIAN', "Guardian: {$c['guardian_name']} ({$c['guardian_relationship']})",
            "Guardian email: {$c['guardian_email']}", "Guardian phone: {$c['guardian_phone']}",
            "Waiver signed by: {$c['waiver_signature']}");
    }
    array_push($lines, '', 'PAYMENT AND CONSENT', 'Waiver accepted by: ' . ($c['minor'] ? 'parent or legal guardian' : 'the player (18 or older)'),
        'Waiver version: ' . smash_config()['waiverVersion'], "Amount due: \${$saved['amount']} CAD", "Payment: {$c['payment']}",
        'Photos: ' . ($c['photo_optout'] ? 'OPTED OUT' : 'allowed'));
    return implode("\n", $lines) . "\n";
}

/**
 * Confirmation email for the person who pays (the parent for a minor), built from the saved entry
 * so it is right both before and after payment. Null if there is nothing to confirm.
 */
function smash_confirmation(PDO $db, string $ref, bool $partnerInvited = true, bool $failed = false): ?array
{
    $r = smash_query($db, 'SELECT * FROM registrations WHERE reference = ? AND cancelled_at IS NULL', [$ref])->fetch();
    if (!$r) {
        return null;
    }
    $paid = (bool)$r['paid_at'];
    $id = smash_id_of($r);
    $lines = [$failed ? 'Your card payment for National Smash Open 2027 was not completed. Your entry is saved, and you can try again below.'
        : ($paid ? 'Your National Smash Open 2027 entry is paid.' : 'We have your National Smash Open 2027 entry.'), '',
        "Entry ID: $id", "Player: {$r['first_name']} {$r['last_name']}", '', 'EVENTS'];
    $partner = false;
    $unmatched = false;
    $designed = [];
    $splitNote = '';
    $invited = $partnerInvited && $r['invite_token'] && smash_waiting_pair($db, 'reference', $ref);
    $payLink = smash_pay_link($db, $ref);
    foreach (smash_query($db, 'SELECT event, type, status, partner_name FROM entries WHERE reference = ? ORDER BY rowid', [$ref]) as $e) {
        $designed[] = [
            'name' => smash_config()['events'][$e['event']]['name'], 'fee' => smash_config()['events'][$e['event']]['fee'],
            'waitlist' => $e['status'] === 'waitlist', 'partner' => $e['type'] === 'doubles' ? $e['partner_name'] : null,
        ];
        $lines[] = 'Event: ' . smash_config()['events'][$e['event']]['name'] . ($e['status'] === 'waitlist' ? ' (full, you are on the waitlist)' : '');
        if ($e['type'] === 'doubles') {
            $partner = true;
            $unmatched = $unmatched || $e['partner_name'] === '';
            $share = (int)smash_config()['events'][$e['event']]['fee'];
            $splitNote = 'The doubles fee is $' . (2 * $share) . ' CAD per pair, split equally: $' . $share . ' for each player.';
            if ($invited) {
                $splitNote .= $r['consent_type'] === 'PARENT_GUARDIAN'
                    ? " We have emailed your partner's parent to pay their \$$share share and sign the waiver."
                    : " We have sent a separate email to your partner to complete their registration and pay their \$$share share.";
            }
            $lines[] = $e['partner_name'] !== '' ? "Partner: {$e['partner_name']}"
                : 'Partner: we will try to match you, but a match is not guaranteed';
        }
    }
    array_push($lines, '', 'PAYMENT');
    if ($paid) {
        $lines[] = "Payment received: \${$r['amount']} CAD";
    } elseif ($r['amount'] > 0) {
        array_push($lines, "Amount due: \${$r['amount']} CAD",
            "Try your card again here: $payLink",
            "Or send it by Interac e-Transfer to payments@naacanada.org and put $id in the message.",
            'Pay only once. Your place is confirmed once paid.');
        if ($r['payment'] === 'etransfer' && !$failed) {
            array_push($lines, 'Send your e-Transfer within 2 hours of registering, or your entry becomes invalid.', 'We email your confirmation after we receive your payment, within 6 to 12 hours for e-Transfers.');
        }
    } else {
        $lines[] = 'Nothing to pay now. We will contact you if a place opens.';
    }
    array_push($lines, '', 'TOURNAMENT DAY', 'Date: Saturday, February 27, 2027', 'Tournament Location: Green and Gold Gym, University of Regina',
        'Address: 3737 Wascana Parkway, Regina, SK', 'Check-in: from 7:30 AM', 'Draws: published February 20, 2027', '', 'GOOD TO KNOW');
    if ($partner) {
        $lines[] = 'A doubles spot is held only once both partners have registered and paid. If the division fills first, incomplete pairs move to the waitlist.';
    }
    if ($splitNote !== '') {
        $lines[] = $splitNote;
    }
    if ($unmatched) {
        $lines[] = 'If we cannot match you with a partner, your doubles fee is refunded in full.';
    }
    $lines[] = 'Full refund minus a $5 fee if you cancel in writing before February 15, 2027. No refunds after the draws are published.';
    array_push($lines, '', SMASH_SPONSOR_LINE);

    return [
        'to' => $r['consent_type'] === 'PARENT_GUARDIAN' ? $r['guardian_email'] : $r['email'],
        'subject' => 'National Smash Open 2027 ' . ($failed ? 'payment not completed' : ($paid ? 'entry confirmed' : 'entry received')) . " ($id)",
        'body' => implode("\n", $lines) . "\n",
        'html' => smash_confirmation_html([
            'reference' => $id, 'player' => "{$r['first_name']} {$r['last_name']}",
            'paid' => $paid, 'amount' => (int)$r['amount'], 'events' => $designed, 'splitNote' => $splitNote, 'payLink' => $payLink, 'failed' => $failed, 'timed' => $r['payment'] === 'etransfer' && !$failed,
        ]),
    ];
}

/** The doubles entry of a registration whose named partner has not registered yet, or null. */
function smash_waiting_pair(PDO $db, string $where, string $value): ?array
{
    $row = smash_query($db, "SELECT r.*, e.event, e.partner_name, e.partner_key, e.partner_email, e.partner_phone
        FROM registrations r JOIN entries e USING (reference)
        WHERE r.$where = ? AND r.cancelled_at IS NULL AND e.type = 'doubles' AND e.partner_key <> '' AND e.status <> 'cancelled'", [$value])->fetch();
    if (!$row) {
        return null;
    }
    $waiting = array_filter(smash_missing_partners($db), static fn(array $m) => $m['reference'] === $row['reference']);
    return $waiting ? $row : null;
}

/** Contact the partner should use: the parent's for a junior, the player's own for an adult. */
function smash_contact(array $r): array
{
    return $r['consent_type'] === 'PARENT_GUARDIAN'
        ? [$r['guardian_email'], $r['guardian_phone']]
        : [$r['email'], $r['phone']];
}

/** Email asking a named doubles partner (or their parent) to complete their own entry and waiver. */
function smash_partner_invite(PDO $db, string $ref): ?array
{
    $r = smash_waiting_pair($db, 'reference', $ref);
    if (!$r || !$r['invite_token']) {
        return null;
    }
    $minor = $r['consent_type'] === 'PARENT_GUARDIAN';
    [$email, $phone] = smash_contact($r);
    $event = smash_config()['events'][$r['event']];
    $player = "{$r['first_name']} {$r['last_name']}";
    $page = 'https://naacanada.org/programs/tournaments/badminton/national-smash-open-2027/';
    $link = "{$page}register/?invite={$r['invite_token']}";

    $lines = ["$player has entered National Smash Open 2027 and named {$r['partner_name']} as their doubles partner.", '',
        "Event: {$event['name']}", 'Doubles fee: $' . (2 * $event['fee']) . ' CAD per pair, split equally between the two players',
        "Your share: \${$event['fee']} CAD", '', 'WHO INVITED YOU', "Player: $player"];
    if ($minor) {
        $lines[] = "Parent or guardian: {$r['guardian_name']}";
    }
    array_push($lines, "Phone: $phone", "Email: $email", '', 'TO JOIN', $minor ? 'Complete your own entry, sign the waiver (a parent or guardian signs for a player under 18) and pay your share here:'
            : 'Complete your own registration and pay your share here:', $link,
        'You can also add a singles event on the same form.',
        'Spots are limited. A pair is confirmed only once both players have registered and paid, and incomplete pairs cannot be guaranteed a place. Please register as soon as possible.');
    if ($minor) {
        $lines[] = "Participant waiver: {$page}waiver/";
    }
    array_push($lines, '', 'TOURNAMENT DAY', 'Date: Saturday, February 27, 2027',
        'Tournament Location: Green and Gold Gym, University of Regina', '',
        'If you do not know this player or do not want to take part, ignore this email. Nothing is entered for you.', '', SMASH_SPONSOR_LINE);

    return [
        'to' => $r['partner_email'],
        'subject' => "Doubles partner invitation: National Smash Open 2027 ({$event['name']})",
        'body' => implode("\n", $lines) . "\n",
        'html' => smash_invite_html([
            'player' => $player, 'partner' => $r['partner_name'], 'event' => $event['name'], 'fee' => (int)$event['fee'],
            'guardian' => $minor ? $r['guardian_name'] : '', 'phone' => $phone, 'email' => $email, 'link' => $link,
        ]),
    ];
}

/** What the invitation link may fill in on the partner's form. Stops working once they register. */
function smash_invite_lookup(PDO $db, string $token): ?array
{
    $r = preg_match('/^[0-9a-f]{32}$/', $token) ? smash_waiting_pair($db, 'invite_token', $token) : null;
    if (!$r) {
        return null;
    }
    [$email, $phone] = smash_contact($r);
    return [
        'event' => $r['event'], 'eventName' => smash_config()['events'][$r['event']]['name'], 'you' => $r['partner_name'],
        'partnerName' => "{$r['first_name']} {$r['last_name']}", 'partnerEmail' => $email, 'partnerPhone' => $phone,
    ];
}

/** Once an invited partner has registered, their name; otherwise null. */
function smash_invite_done(PDO $db, string $token): ?string
{
    if (!preg_match('/^[0-9a-f]{32}$/', $token) || smash_waiting_pair($db, 'invite_token', $token)) {
        return null;
    }
    $name = smash_query($db, "SELECT e.partner_name FROM registrations r JOIN entries e USING (reference)
        WHERE r.invite_token = ? AND r.cancelled_at IS NULL AND e.type = 'doubles' AND e.partner_key <> '' AND e.status <> 'cancelled'", [$token])->fetchColumn();
    return $name === false ? null : $name;
}

const SMASH_REGISTER_PAGE = 'https://naacanada.org/programs/tournaments/badminton/national-smash-open-2027/register/';

/** Private card-payment link for an entry that still owes money, or null. Kept apart from the invitation code. */
function smash_pay_link(PDO $db, string $ref): ?string
{
    $r = smash_query($db, 'SELECT pay_token FROM registrations WHERE reference = ? AND cancelled_at IS NULL AND paid_at IS NULL AND amount > 0', [$ref])->fetch();
    if (!$r) {
        return null;
    }
    if (!$r['pay_token']) {
        // Made on first use, so entries saved before this existed get one too.
        smash_query($db, 'UPDATE registrations SET pay_token = ? WHERE reference = ? AND pay_token IS NULL', [bin2hex(random_bytes(16)), $ref]);
        $r['pay_token'] = smash_query($db, 'SELECT pay_token FROM registrations WHERE reference = ?', [$ref])->fetchColumn();
    }
    return SMASH_REGISTER_PAGE . '?pay=' . $r['pay_token'];
}

/** The entry behind a pay link. 'email' is for Stripe's receipt and is not sent to the browser. */
function smash_pay_lookup(PDO $db, string $token): ?array
{
    if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
        return null;
    }
    $r = smash_query($db, 'SELECT * FROM registrations WHERE pay_token = ? AND cancelled_at IS NULL', [$token])->fetch();
    if (!$r) {
        return null;
    }
    $events = smash_query($db, "SELECT event FROM entries WHERE reference = ? AND status = 'entered' ORDER BY rowid", [$r['reference']])->fetchAll(PDO::FETCH_COLUMN);
    return [
        'reference' => $r['reference'], 'entry_id' => smash_id_of($r), 'player' => "{$r['first_name']} {$r['last_name']}",
        'events' => array_map(static fn(string $id) => smash_config()['events'][$id]['name'], $events),
        'amount' => (int)$r['amount'], 'paid' => (bool)$r['paid_at'], 'email' => smash_contact($r)[0],
    ];
}

/** Fields for a Stripe Checkout session; leaving checkout comes back to the pay link. */
function smash_checkout_fields(string $ref, int $amount, string $email, string $token, string $entryId): array
{
    return [
        'mode' => 'payment',
        // Stripe's shortest window is 30 minutes; when it passes unpaid, the webhook sends the retry email.
        'expires_at' => time() + 1860,
        'client_reference_id' => $ref,
        'customer_email' => $email,
        'success_url' => SMASH_REGISTER_PAGE . '?paid=' . $entryId,
        'cancel_url' => SMASH_REGISTER_PAGE . '?pay=' . $token,
        'line_items' => [[
            'quantity' => 1,
            'price_data' => [
                'currency' => 'cad',
                'unit_amount' => $amount * 100,
                'product_data' => ['name' => "National Smash Open 2027 entry $entryId"],
            ],
        ]],
    ];
}

/** Open a Stripe Checkout session and return its address, or null if Stripe refused. */
function smash_checkout_url(array $fields, string $key): ?string
{
    $ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
    curl_setopt_array($ch, [
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_USERPWD => $key . ':',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $session = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    return empty($session['url']) ? null : $session['url'];
}

/** The "payment not completed" email, once per entry. Null if it is paid, cancelled or already told. */
function smash_payment_failed(PDO $db, string $ref): ?array
{
    $first = smash_query($db, 'UPDATE registrations SET failed_mail_at = ?
        WHERE reference = ? AND failed_mail_at IS NULL AND paid_at IS NULL AND cancelled_at IS NULL AND amount > 0', [date('c'), $ref])->rowCount() > 0;
    return $first ? smash_confirmation($db, $ref, false, true) : null;
}

/**
 * "You are both registered" emails for each doubles event of this entry where the two partners
 * have registered naming each other and both have paid. One to each family.
 */
function smash_pair_mails(PDO $db, string $ref): array
{
    $paid = "SELECT e.event, e.partner_key, r.* FROM entries e JOIN registrations r USING (reference)
        WHERE e.type = 'doubles' AND e.status = 'entered' AND e.partner_key <> '' AND r.paid_at IS NOT NULL AND r.cancelled_at IS NULL";
    $mails = [];
    foreach (smash_query($db, "$paid AND r.reference = ?", [$ref])->fetchAll() as $mine) {
        $myKey = smash_name_key("{$mine['first_name']} {$mine['last_name']}");
        foreach (smash_query($db, "$paid AND e.event = ? AND e.partner_key = ?", [$mine['event'], $myKey])->fetchAll() as $other) {
            if (smash_name_key("{$other['first_name']} {$other['last_name']}") !== $mine['partner_key']) {
                continue;
            }
            $event = smash_config()['events'][$mine['event']]['name'];
            foreach ([[$mine, $other], [$other, $mine]] as [$to, $with]) {
                $player = "{$to['first_name']} {$to['last_name']}";
                $partner = "{$with['first_name']} {$with['last_name']}";
                $mails[] = [
                    'to' => smash_contact($to)[0],
                    'pair' => ['event' => $event, 'entry_id' => smash_id_of($to), 'player' => $player],
                    'subject' => "Doubles pair confirmed: $event (" . smash_id_of($to) . ')',
                    'body' => implode("\n", ["$player and $partner are successfully registered for $event at National Smash Open 2027.", '',
                        'Entry ID: ' . smash_id_of($to), "Event: $event", "Player: $player", "Partner: $partner", 'Payment: received from both players', '',
                        'TOURNAMENT DAY', 'Date: Saturday, February 27, 2027', 'Tournament Location: Green and Gold Gym, University of Regina',
                        'Address: 3737 Wascana Parkway, Regina, SK', 'Check-in: from 7:30 AM', 'Draws: published February 20, 2027', '', SMASH_SPONSOR_LINE]) . "\n",
                    'html' => smash_pair_html(['reference' => smash_id_of($to), 'player' => $player, 'partner' => $partner, 'event' => $event]),
                ];
            }
            break;
        }
    }
    return $mails;
}

const SMASH_REMIND_AFTER_DAYS = 5;

/**
 * Entries whose named partner was invited at least 5 days ago and still has not registered.
 * Each comes with two emails: one to the player who entered, one to the partner.
 */
function smash_due_reminders(PDO $db, int $now): array
{
    if ($now > (new DateTimeImmutable(SMASH_CLOSES, new DateTimeZone('America/Regina')))->getTimestamp()) {
        return [];
    }
    $due = [];
    foreach (array_unique(array_column(smash_missing_partners($db), 'reference')) as $ref) {
        $r = smash_waiting_pair($db, 'reference', $ref);
        if (!$r || $r['reminded_at'] || !$r['invite_token']) {
            continue;
        }
        if (smash_query($db, "SELECT 1 FROM entries WHERE reference = ? AND type = 'doubles' AND status = 'waitlist'", [$ref])->fetch()) {
            continue;
        }
        // A card payer's partner is only invited once the payment goes through.
        $invitedAt = $r['payment'] === 'card' ? $r['paid_at'] : $r['created_at'];
        if (!$invitedAt || $now - strtotime($invitedAt) < SMASH_REMIND_AFTER_DAYS * 86400) {
            continue;
        }
        // Someone in this event already names this player back, perhaps under a fuller spelling.
        $named = smash_query($db, "SELECT 1 FROM entries WHERE event = ? AND partner_key = ? AND reference <> ? AND status <> 'cancelled'",
            [$r['event'], smash_name_key("{$r['first_name']} {$r['last_name']}"), $ref])->fetch();
        if (!$named) {
            $due[] = ['reference' => $ref, 'mails' => smash_reminder_mails($r)];
        }
    }
    return $due;
}

/**
 * @param array $r a row from smash_waiting_pair
 * Text marked **like this** is bold in the designed email and plain in the text one.
 */
function smash_reminder_mails(array $r): array
{
    $minor = $r['consent_type'] === 'PARENT_GUARDIAN';
    $event = smash_config()['events'][$r['event']];
    $name = $event['name'];
    $player = "{$r['first_name']} {$r['last_name']}";
    $partner = $r['partner_name'];
    $theirs = strtok($partner, ' ');
    $subject = "Friendly reminder: $name partner registration";
    $bullets = [
        'Doubles spots are limited, and your team is confirmed once **both** players have registered and paid.',
        'Your spot isn’t held until both partners finish—if the division fills up first, incomplete pairs move to the waitlist.',
    ];
    $questions = 'Questions about the tournament? Reply to this email or contact the organizer at info@naacanada.org.';

    $mail = static function (string $to, string $headline, string $greeting, string $intro, string $closing, string $link = '', string $button = '') use ($subject, $bullets): array {
        $lines = [$headline, '', $greeting, '', $intro, ''];
        foreach ($bullets as $bullet) {
            $lines[] = "- $bullet";
        }
        $lines[] = '';
        if ($link !== '') {
            array_push($lines, "$button: $link", '');
        }
        array_push($lines, 'Event Date: Saturday, February 27, 2027', 'Tournament Location: Green and Gold Gym, University of Regina', '', $closing, '', SMASH_SPONSOR_LINE);
        return [
            'to' => $to, 'subject' => $subject, 'body' => str_replace('**', '', implode("\n", $lines)) . "\n",
            'html' => smash_reminder_html(compact('headline', 'greeting', 'intro', 'bullets', 'closing', 'link', 'button')),
        ];
    };

    // A junior's mail is read by the parent, so it speaks about the player rather than to them.
    return [
        $mail(smash_contact($r)[0], "Your $name partner has not registered yet", $minor ? 'Hello,' : "Hi {$r['first_name']},",
            "We are still waiting for **$partner** to complete their **$name** registration for the **National Smash Open 2027**."
                . "\n\nInvitation sent to:\n**{$r['partner_email']}**"
                . "\n\nA quick message from you usually helps\u{2014}and please ask them to check their junk or spam folder too. (Typed the wrong email? Reply to this message and we\u{2019}ll update and resend it.)",
            "$questions Plans changed? Just reply and let us know."),
        $mail($r['partner_email'], ($minor ? "Complete $theirs's" : 'Complete your') . " $name entry with $player", $minor ? 'Hello,' : "Hi $theirs,",
            "**$player** entered **$name** for the **National Smash Open 2027** and listed " . ($minor
                ? "$theirs as their partner. To lock in the team's spot, a parent or guardian needs to complete $theirs's registration, sign the waiver and pay the **\${$event['fee']} CAD** entry share."
                : "you as their partner. To lock in your team's spot, please complete your registration and **\${$event['fee']} CAD** entry share\u{2014}it takes about two minutes."),
            "$questions Not playing? You can safely ignore this message.",
            SMASH_REGISTER_PAGE . "?invite={$r['invite_token']}", "Complete Registration (\${$event['fee']} CAD)"),
    ];
}

/** Correct a mistyped partner address, so the invitation can be sent again. */
function smash_change_partner_email(PDO $db, string $ref, string $email): bool
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    return smash_query($db, "UPDATE entries SET partner_email = ? WHERE reference = ? AND type = 'doubles' AND partner_key <> '' AND status <> 'cancelled'", [$email, $ref])->rowCount() > 0;
}

function smash_mark_reminded(PDO $db, string $ref): void
{
    smash_query($db, 'UPDATE registrations SET reminded_at = ? WHERE reference = ?', [date('c'), $ref]);
}

/** What an unpaid entry owes now: the events it still has a place in. */
function smash_reprice(PDO $db, string $ref): void
{
    $events = smash_query($db, "SELECT event FROM entries WHERE reference = ? AND status = 'entered'", [$ref])->fetchAll(PDO::FETCH_COLUMN);
    $amount = array_sum(array_map(static fn(string $id) => smash_config()['events'][$id]['fee'], $events));
    // A paid entry keeps the amount received, so a refund can be worked out.
    smash_query($db, 'UPDATE registrations SET amount = ? WHERE reference = ? AND paid_at IS NULL', [$amount, $ref]);
}

/**
 * Where complete pairs now fill a doubles division, move the unfinished ones to the waitlist.
 * Returns the entries moved this time: reference, event, paid (bool), fee.
 */
function smash_settle_doubles(PDO $db): array
{
    return smash_locked($db, static function () use ($db) {
        $moved = [];
        foreach (smash_config()['events'] as $id => $ev) {
            if ($ev['type'] !== 'doubles' || $ev['cap'] === null || smash_complete_pairs($db, $id) < $ev['cap']) {
                continue;
            }
            $unfinished = smash_query($db, "SELECT e.reference, r.paid_at FROM entries e JOIN registrations r USING (reference)
                WHERE e.event = ? AND e.status = 'entered' AND e.slot_key NOT IN (
                    SELECT x.slot_key FROM entries x JOIN registrations y USING (reference)
                    WHERE x.event = ? AND x.status = 'entered' AND y.paid_at IS NOT NULL AND y.cancelled_at IS NULL
                    GROUP BY x.slot_key HAVING COUNT(DISTINCT x.player_key) >= 2)
                ORDER BY e.rowid", [$id, $id])->fetchAll();
            foreach ($unfinished as $row) {
                smash_query($db, "UPDATE entries SET status = 'waitlist' WHERE reference = ? AND event = ?", [$row['reference'], $id]);
                smash_reprice($db, $row['reference']);
                $moved[] = ['reference' => $row['reference'], 'event' => $id, 'paid' => (bool)$row['paid_at'], 'fee' => (int)$ev['fee']];
            }
        }
        return $moved;
    });
}

/** Notice to a player whose unfinished doubles entry was just moved. @param array $moved one item from smash_settle_doubles */
function smash_waitlist_mail(PDO $db, array $moved): array
{
    $r = smash_query($db, 'SELECT * FROM registrations WHERE reference = ?', [$moved['reference']])->fetch();
    $name = smash_config()['events'][$moved['event']]['name'];
    $player = "{$r['first_name']} {$r['last_name']}";
    $minor = $r['consent_type'] === 'PARENT_GUARDIAN';
    $headline = ($minor ? "{$r['first_name']}'s" : 'Your') . " $name entry is on the waitlist";
    $greeting = $minor ? 'Hello,' : "Hi {$r['first_name']},";
    $intro = "The **$name** division filled up with completed pairs before this team was complete, so " . ($minor ? "**$player**'s" : 'your') . " **$name** entry has moved to the waitlist."
        . "\n\n" . ($moved['paid']
            ? "You paid **\${$moved['fee']} CAD** for this event. If a spot does not open, that fee is refunded in full."
            : "You do not need to pay the **\${$moved['fee']} CAD** doubles fee, so please do not send it.")
        . "\n\nOther events entered are not affected.";
    $closing = 'Questions about the tournament? Reply to this email or contact the organizer at info@naacanada.org.';
    $body = implode("\n", [$headline, '', $greeting, '', $intro, '', 'Entry ID: ' . smash_id_of($r),
        'Event Date: Saturday, February 27, 2027', 'Tournament Location: Green and Gold Gym, University of Regina', '', $closing, '', SMASH_SPONSOR_LINE]);
    return [
        'to' => smash_contact($r)[0],
        'subject' => "National Smash Open 2027: $name moved to the waitlist (" . smash_id_of($r) . ')',
        'body' => str_replace('**', '', $body) . "\n",
        'html' => smash_reminder_html(['badge' => 'Moved to waitlist', 'headline' => $headline, 'greeting' => $greeting, 'intro' => $intro,
            'bullets' => [], 'closing' => $closing, 'link' => '', 'button' => '']),
    ];
}

/** Settle the divisions, tell anyone moved, and tell the organizer who may need a refund. */
function smash_send_waitlist_mail(PDO $db): void
{
    $moved = smash_settle_doubles($db);
    if (!$moved) {
        return;
    }
    $lines = ['Doubles entries moved to the waitlist', ''];
    foreach ($moved as $m) {
        $mail = smash_waitlist_mail($db, $m);
        if (!naa_send_mail($mail['subject'], $mail['body'], NAA_MAIL_TO, 0.0, $mail['to'], false, $mail['html'])) {
            error_log("Smash Open: waitlist email failed for {$m['reference']}");
        }
        $lines[] = smash_entry_id($db, $m['reference']) . ': ' . smash_config()['events'][$m['event']]['name']
            . ($m['paid'] ? " - PAID \${$m['fee']}, refund it if no spot opens" : ' - not paid');
    }
    naa_send_mail('[Smash Open] Doubles entries moved to the waitlist', implode("\n", $lines) . "\n", NAA_MAIL_TO, 0.0, SMASH_OFFICE_EMAIL);
}

/** Dollars received above what the entry owes (it paid on a page opened before a move to the waitlist). */
function smash_overpaid(PDO $db, string $ref, int $cents): int
{
    $due = (int)smash_query($db, 'SELECT amount FROM registrations WHERE reference = ?', [$ref])->fetchColumn();
    return max(0, intdiv($cents, 100) - $due);
}

/** Organizer moves a waitlisted doubles entry (and its partner) back in. */
function smash_promote(PDO $db, string $ref): bool
{
    return smash_locked($db, static function () use ($db, $ref) {
        $rows = smash_query($db, "SELECT x.reference, x.event FROM entries e JOIN entries x ON x.event = e.event AND x.slot_key = e.slot_key
            WHERE e.reference = ? AND e.type = 'doubles' AND e.status = 'waitlist' AND x.status = 'waitlist'", [$ref])->fetchAll();
        foreach ($rows as $row) {
            smash_query($db, "UPDATE entries SET status = 'entered' WHERE reference = ? AND event = ?", [$row['reference'], $row['event']]);
            smash_reprice($db, $row['reference']);
        }
        return $rows !== [];
    });
}

/** The one mailbox that receives every tournament notice, enquiry and copy. */
const SMASH_OFFICE_EMAIL = 'tournaments@naacanada.org';

/** A copy of an email sent to a family, for the office to keep. @param array $mail to, subject, body, html */
function smash_office_copy(array $mail): array
{
    $note = "Sent to: {$mail['to']}";
    $banner = '<div style="margin:0 0 10px;padding:9px 12px;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;font:13px/1.5 Arial,sans-serif;color:#7c2d12;">Copy for the office. '
        . htmlspecialchars($note, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
    $html = preg_replace('/<body[^>]*>/i', '$0' . $banner, (string)$mail['html'], 1, $replaced);
    return [
        'to' => SMASH_OFFICE_EMAIL,
        'subject' => '[Copy] ' . $mail['subject'],
        'body' => "$note\n\n{$mail['body']}",
        'html' => $replaced ? $html : $banner . $mail['html'],
    ];
}

/**
 * The office's notice of a completed pair: one email per doubles event, however many families were written to.
 * @param array $mails family emails from smash_pair_mails
 */
function smash_pair_office_mails(array $mails): array
{
    $pairs = [];
    foreach ($mails as $mail) {
        $pairs[$mail['pair']['event']][] = $mail;
    }
    $office = [];
    foreach ($pairs as $event => $families) {
        usort($families, static fn(array $a, array $b) => strnatcmp($a['pair']['entry_id'], $b['pair']['entry_id']));
        $ids = array_column(array_column($families, 'pair'), 'entry_id');
        $players = array_column(array_column($families, 'pair'), 'player');
        $lines = array_map(static fn(array $m) => "{$m['pair']['player']} - {$m['pair']['entry_id']} - {$m['to']}", $families);
        $office[] = smash_office_copy([
            'to' => implode(', ', array_column($families, 'to')),
            'subject' => "Doubles pair confirmed: $event (" . implode(', ', $ids) . ')',
            'body' => implode("\n", array_merge(["A doubles pair is complete for $event at National Smash Open 2027.", ''], $lines, ['', 'Payment: received from both players'])) . "\n",
            'html' => smash_pair_html(['reference' => implode(' and ', $ids), 'player' => $players[0], 'partner' => $players[1] ?? '', 'event' => $event]),
        ]);
    }
    return $office;
}

/** Send the pair confirmations for an entry, then one notice to the office. Returns how many families were written to. */
function smash_send_pair_mails(PDO $db, string $ref): int
{
    $sent = [];
    foreach (smash_pair_mails($db, $ref) as $mail) {
        if (!naa_send_mail($mail['subject'], $mail['body'], NAA_MAIL_TO, 0.0, $mail['to'], false, $mail['html'])) {
            error_log("Smash Open: pair email failed for $ref");
            continue;
        }
        $sent[] = $mail;
    }
    foreach (smash_pair_office_mails($sent) as $copy) {
        naa_send_mail($copy['subject'], $copy['body'], NAA_MAIL_TO, 0.0, $copy['to'], false, $copy['html']);
    }
    return count($sent);
}

/** What the tournament page's enquiry form may be about. */
function smash_enquiry_topics(): array
{
    return ['Registration', 'Divisions and age groups', 'Doubles partners', 'Payment', 'Schedule and venue', 'Waiver and photos', 'Other'];
}

/** @return array{errors: string[], clean: array} The enquiry form, checked. Clean values never carry line breaks except in the message. */
function smash_enquiry_validate(array $in): array
{
    $get = static fn(string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';
    $line = static fn(string $s): string => trim(preg_replace('/[\x00-\x1f\x7f\s]+/u', ' ', $s));
    $c = [
        'name' => mb_substr($line($get('name')), 0, 80),
        'email' => mb_substr($line($get('email')), 0, 120),
        'phone' => mb_substr($line($get('phone')), 0, 30),
        'topic' => $line($get('topic')),
        'message' => trim(preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', str_replace("\r\n", "\n", $get('message')))),
    ];
    $errors = [];
    if (!smash_valid_name($c['name'])) {
        $errors[] = 'Enter your name.';
    }
    if (!filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    }
    if ($c['phone'] !== '' && !smash_valid_phone($c['phone'])) {
        $errors[] = 'Enter a 10-digit phone number, or leave it empty.';
    }
    if (!in_array($c['topic'], smash_enquiry_topics(), true)) {
        $errors[] = 'Choose a topic.';
    }
    if (mb_strlen($c['message']) < 10 || mb_strlen($c['message']) > 2000) {
        $errors[] = 'Write your question (10 to 2000 characters).';
    }
    if (preg_match_all('~https?://|www\.~i', $c['message']) > 2) {
        $errors[] = 'Please leave out the links.';
    }
    return ['errors' => $errors, 'clean' => $c];
}

/** The office's email about an enquiry; replying goes to the person who asked. */
function smash_enquiry_mail(array $c): array
{
    return [
        'to' => SMASH_OFFICE_EMAIL,
        'reply' => $c['email'],
        'subject' => "[Smash Open enquiry] {$c['topic']} - {$c['name']}",
        'body' => implode("\n", ['New question from the National Smash Open 2027 page', '', 'FROM',
            "Name: {$c['name']}", "Email: {$c['email']}", 'Phone: ' . ($c['phone'] === '' ? 'Not given' : $c['phone']), '',
            'ABOUT', "Topic: {$c['topic']}", '', 'Message:', $c['message']]) . "\n",
    ];
}

/** Everything that goes out when an entry turns paid. */
function smash_send_paid_mail(PDO $db, string $ref, bool $invite = true): void
{
    // First, so the confirmation shows each event's current place.
    smash_send_waitlist_mail($db);
    smash_send_entry_mail($db, $ref, $invite);
    smash_send_pair_mails($db, $ref);
}

/** Confirmation to the payer, plus (unless held back) the invitation to a named partner who has not registered. */
function smash_send_entry_mail(PDO $db, string $ref, bool $invite = true): void
{
    $mails = ['confirmation' => smash_confirmation($db, $ref, $invite), 'partner invitation' => $invite ? smash_partner_invite($db, $ref) : null];
    foreach ($mails as $what => $mail) {
        if ($mail && !naa_send_mail($mail['subject'], $mail['body'], NAA_MAIL_TO, 0.0, $mail['to'], false, $mail['html'])) {
            error_log("Smash Open: $what email failed for $ref");
        }
    }
}

function smash_is_open(bool $switchedOn, ?DateTimeImmutable $now = null): bool
{
    $tz = new DateTimeZone('America/Regina');
    return $switchedOn && ($now ?? new DateTimeImmutable('now', $tz)) <= new DateTimeImmutable(SMASH_CLOSES, $tz);
}

function smash_stripe_signature_ok(string $payload, string $header, string $secret, int $now): bool
{
    if ($secret === '' || !preg_match('/(?:^|,)t=(\d+)/', $header, $t) || abs($now - (int)$t[1]) > 300) {
        return false;
    }
    $expected = hash_hmac('sha256', "{$t[1]}.$payload", $secret);
    preg_match_all('/(?:^|,)v1=([0-9a-f]+)/', $header, $sent);
    foreach ($sent[1] as $signature) {
        if (hash_equals($expected, $signature)) {
            return true;
        }
    }
    return false;
}
