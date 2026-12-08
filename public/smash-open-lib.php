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
    return (bool)preg_match('/^\p{L}[\p{L}\p{M} .\'’-]{0,59}$/u', $name);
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
            if (!filter_var($c['partner_email'], FILTER_VALIDATE_EMAIL) || strlen(preg_replace('/\D/', '', $c['partner_phone'])) < 10) {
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
            || !filter_var($c['guardian_email'], FILTER_VALIDATE_EMAIL) || $c['guardian_phone'] === '') {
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
    foreach (['consent_type', 'accepted_at', 'accepted_ip', 'invite_token'] as $column) {
        if (!in_array($column, $have, true)) {
            $db->exec("ALTER TABLE registrations ADD COLUMN $column TEXT");
        }
    }
    return $db;
}

function smash_name_key(string $fullName): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $fullName)));
}

function smash_person_key(string $first, string $last, string $dob): string
{
    return smash_name_key("$first $last") . "|$dob";
}

/** Places used in an event: a named pair is one place, and two players awaiting a match share one. */
function smash_places(PDO $db, string $event, string $addSlot = '', bool $addSolo = false): int
{
    $rows = smash_query($db, "SELECT slot_key, partner_key, type FROM entries WHERE event = ? AND status = 'entered'", [$event])->fetchAll();
    $slots = [];
    $solo = $addSolo ? 1 : 0;
    foreach ($rows as $row) {
        if ($row['type'] === 'doubles' && $row['partner_key'] === '') {
            $solo++;
        } else {
            $slots[$row['slot_key']] = true;
        }
    }
    if ($addSlot !== '') {
        $slots[$addSlot] = true;
    }
    return count($slots) + intdiv($solo + 1, 2);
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
                throw new SmashDuplicate("This player already has a {$ev['type']} entry. Email info@naacanada.org to change it.");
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
                $after = smash_places($db, $id, $needsPartner ? '' : $slot, $needsPartner);
                $status = $ev['cap'] !== null && $after > $ev['cap'] ? 'waitlist' : 'entered';
            }
            $contact = $partnerKey === '' ? ['', ''] : [$c['partner_email'], $c['partner_phone']];
            smash_query($db, 'INSERT INTO entries VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$ref, $id, $ev['type'], $me, $slot, $status, 0, $partnerName, $partnerKey, ...$contact]);
            $amount += $status === 'entered' ? $ev['fee'] : 0;
            $out[] = ['event' => $ev['name'], 'status' => $status, 'fee' => $ev['fee'], 'needs_partner' => $needsPartner];
        }
        smash_query($db, 'INSERT INTO registrations VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL,NULL,?,?,?,?)', [
            $ref, date('c'), $c['first_name'], $c['last_name'], $c['dob'], $c['sex'], $c['club'], $c['email'], $c['phone'],
            $c['guardian_name'], $c['guardian_relationship'], $c['guardian_email'], $c['guardian_phone'],
            smash_config()['waiverVersion'], $c['waiver_signature'], (int)$c['photo_optout'], $c['payment'], $amount,
            $c['minor'] ? 'PARENT_GUARDIAN' : 'ADULT_SELF', date('c'), $c['ip'] ?? '', bin2hex(random_bytes(16)),
        ]);
        return ['reference' => $ref, 'amount' => $amount, 'entries' => $out];
    });
}

function smash_mark_paid(PDO $db, string $ref): bool
{
    return smash_query($db, 'UPDATE registrations SET paid_at = COALESCE(paid_at, ?) WHERE reference = ? AND cancelled_at IS NULL', [date('c'), $ref])->rowCount() > 0;
}

/** Named doubles partners who have not registered yet, so the organizer can contact them. */
function smash_missing_partners(PDO $db): array
{
    $rows = smash_query($db, "SELECT e.reference, e.event, e.partner_name, e.partner_key, e.partner_email, e.partner_phone, r.first_name, r.last_name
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
                'reference' => $row['reference'], 'player' => "{$row['first_name']} {$row['last_name']}",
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
    $all = smash_query($db, "SELECT e.*, r.first_name, r.last_name, r.sex, r.club, r.paid_at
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
            $problems[] = "{$e['reference']} $name, {$ev['name']}: not paid";
            continue;
        }
        if ($e['type'] === 'doubles') {
            if ($e['partner_key'] === '') {
                $problems[] = "{$e['reference']} $name, {$ev['name']}: needs a partner match";
                continue;
            }
            $other = $ready[$e['event'] . '|' . $e['partner_key']] ?? null;
            if ($other && $ev['sex'] === 'mixed' && $other['sex'] === $e['sex']) {
                $problems[] = "{$e['reference']} $name, {$ev['name']}: partner is not a mixed pairing";
                continue;
            }
            if (!$other || $other['partner_key'] !== $myKey) {
                $problems[] = "{$e['reference']} $name, {$ev['name']}: waiting for partner {$e['partner_name']} to register and pay";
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
    $lines = ['New National Smash Open 2027 entry', '', "Reference: {$saved['reference']}", '', 'PLAYER',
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
function smash_confirmation(PDO $db, string $ref): ?array
{
    $r = smash_query($db, 'SELECT * FROM registrations WHERE reference = ? AND cancelled_at IS NULL', [$ref])->fetch();
    if (!$r) {
        return null;
    }
    $paid = (bool)$r['paid_at'];
    $lines = [($paid ? 'Your National Smash Open 2027 entry is paid.' : 'We have your National Smash Open 2027 entry.'), '',
        "Reference: $ref", "Player: {$r['first_name']} {$r['last_name']}", '', 'EVENTS'];
    $partner = false;
    $unmatched = false;
    $designed = [];
    $splitNote = '';
    $invited = $r['invite_token'] && smash_waiting_pair($db, 'reference', $ref);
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
            "Please send it by Interac e-Transfer to payments@naacanada.org and put $ref in the message. Your place is confirmed once paid.");
    } else {
        $lines[] = 'Nothing to pay now. We will contact you if a place opens.';
    }
    array_push($lines, '', 'TOURNAMENT DAY', 'Date: Saturday, February 27, 2027', 'Venue: Green and Gold Gym, University of Regina',
        'Address: 3737 Wascana Parkway, Regina, SK', 'Check-in: from 7:30 AM', 'Draws: published February 20, 2027', '', 'GOOD TO KNOW');
    if ($partner) {
        $lines[] = 'A doubles pair is entered once both partners have registered and paid.';
    }
    if ($splitNote !== '') {
        $lines[] = $splitNote;
    }
    if ($unmatched) {
        $lines[] = 'If we cannot match you with a partner, your doubles fee is refunded in full.';
    }
    $lines[] = 'Full refund minus a $5 fee if you cancel in writing before February 15, 2027. No refunds after the draws are published.';

    return [
        'to' => $r['consent_type'] === 'PARENT_GUARDIAN' ? $r['guardian_email'] : $r['email'],
        'subject' => 'National Smash Open 2027 ' . ($paid ? 'entry confirmed' : 'entry received') . " ($ref)",
        'body' => implode("\n", $lines) . "\n",
        'html' => smash_confirmation_html([
            'reference' => $ref, 'player' => "{$r['first_name']} {$r['last_name']}",
            'paid' => $paid, 'amount' => (int)$r['amount'], 'events' => $designed, 'splitNote' => $splitNote,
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
        'Register by February 15, 2027. The pair is entered once both players have registered and paid.');
    if ($minor) {
        $lines[] = "Participant waiver: {$page}waiver/";
    }
    array_push($lines, '', 'TOURNAMENT DAY', 'Date: Saturday, February 27, 2027',
        'Venue: Green and Gold Gym, University of Regina', '',
        'If you do not know this player or do not want to take part, ignore this email. Nothing is entered for you.');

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

/** Confirmation to the payer, plus the invitation to a named partner who has not registered. */
function smash_send_entry_mail(PDO $db, string $ref): void
{
    foreach (['confirmation' => smash_confirmation($db, $ref), 'partner invitation' => smash_partner_invite($db, $ref)] as $what => $mail) {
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
