<?php
/**
 * National Smash Open 2027 entry rules and storage. Include-only.
 * Events, fees and caps live in smash-open-events.json (shared with the form page).
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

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

function smash_needs_waiver(string $dob): bool
{
    return smash_age_on($dob, SMASH_EVENT_DAY) < 19;
}

/** Groups the player may enter (own group and any above), as group => needs approval (two or more up). */
function smash_eligible_groups(string $dob): array
{
    $ladder = ['U11', 'U13', 'U15', 'U17', 'U19', 'Open'];
    if ($dob > SMASH_YOUNGEST_DOB) {
        return [];
    }
    $age = smash_age_on($dob, SMASH_CATEGORY_DAY);
    $own = $age < 11 ? 0 : ($age < 19 ? intdiv($age - 9, 2) : 5);
    $groups = [];
    foreach (array_slice($ladder, $own) as $up => $group) {
        $groups[$group] = $up >= 2;
    }
    return $groups;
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
    $c['minor'] = smash_needs_waiver($c['dob']);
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
        if (!$ev || $ev['type'] !== $type || !isset($groups[$ev['group']]) || !$sexOk) {
            $errors[] = "That $type event is not open to this player.";
            continue;
        }
        $c['events'][$id] = $ev + ['needs_approval' => $groups[$ev['group']]];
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
                $errors[] = smash_needs_waiver($c['dob'])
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
        if (!smash_valid_name($c['guardian_name']) || $c['guardian_relationship'] === ''
            || !filter_var($c['guardian_email'], FILTER_VALIDATE_EMAIL) || $c['guardian_phone'] === '') {
            $errors[] = 'Parent or guardian name, relationship, email and phone are required.';
        }
        if ($get('waiver_agree') !== '1' || !smash_valid_name($c['waiver_signature'])) {
            $errors[] = 'A parent or guardian must agree to the waiver and type their name.';
        }
    }
    if ($get('notice') !== '1') {
        $errors[] = 'Accept the injury, liability and refund terms.';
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
            smash_query($db, 'INSERT INTO entries VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$ref, $id, $ev['type'], $me, $slot, $status, (int)$ev['needs_approval'], $partnerName, $partnerKey, ...$contact]);
            $amount += $status === 'entered' ? $ev['fee'] : 0;
            $out[] = ['event' => $ev['name'], 'status' => $status, 'fee' => $ev['fee'], 'needs_approval' => (bool)$ev['needs_approval'], 'needs_partner' => $needsPartner];
        }
        smash_query($db, 'INSERT INTO registrations VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NULL,NULL)', [
            $ref, date('c'), $c['first_name'], $c['last_name'], $c['dob'], $c['sex'], $c['club'], $c['email'], $c['phone'],
            $c['guardian_name'], $c['guardian_relationship'], $c['guardian_email'], $c['guardian_phone'],
            $c['minor'] ? smash_config()['waiverVersion'] : '', $c['waiver_signature'], (int)$c['photo_optout'], $c['payment'], $amount,
        ]);
        return ['reference' => $ref, 'amount' => $amount, 'entries' => $out];
    });
}

function smash_mark_paid(PDO $db, string $ref): bool
{
    return smash_query($db, 'UPDATE registrations SET paid_at = COALESCE(paid_at, ?) WHERE reference = ? AND cancelled_at IS NULL', [date('c'), $ref])->rowCount() > 0;
}

function smash_approve(PDO $db, string $ref): bool
{
    return smash_query($db, 'UPDATE entries SET needs_approval = 0 WHERE reference = ?', [$ref])->rowCount() > 0;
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
 * Only paid, approved entries; a doubles pair appears once, when both partners are ready.
 */
function smash_export(PDO $db): array
{
    $all = smash_query($db, "SELECT e.*, r.first_name, r.last_name, r.sex, r.club, r.paid_at
        FROM entries e JOIN registrations r USING (reference) WHERE e.status = 'entered' ORDER BY e.rowid")->fetchAll();
    $ready = [];
    foreach ($all as $e) {
        if ($e['paid_at'] && !$e['needs_approval']) {
            $ready[$e['event'] . '|' . smash_name_key("{$e['first_name']} {$e['last_name']}")] = $e;
        }
    }
    $rows = $problems = $done = [];
    foreach ($all as $e) {
        $name = "{$e['first_name']} {$e['last_name']}";
        $ev = smash_config()['events'][$e['event']];
        $myKey = smash_name_key($name);
        if (!isset($ready[$e['event'] . '|' . $myKey])) {
            $problems[] = "{$e['reference']} $name, {$ev['name']}: " . (!$e['paid_at'] ? 'not paid' : 'play-up not approved');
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
        'Club: ' . ($c['club'] ?: 'None'), 'Email: ' . ($c['email'] ?: 'None'), 'Phone: ' . ($c['phone'] ?: 'None'), '', 'EVENTS'];
    foreach ($saved['entries'] as $e) {
        $lines[] = "Event: {$e['event']} ({$e['status']}" . ($e['needs_approval'] ? ', play-up needs approval' : '')
            . ($e['needs_partner'] ? ', NEEDS A PARTNER' : '') . ')';
    }
    if ($c['partner_name'] !== '') {
        $whose = $c['minor'] ? 'Partner parent' : 'Partner';
        array_push($lines, "Partner: {$c['partner_name']}", "$whose email: {$c['partner_email']}", "$whose mobile: {$c['partner_phone']}");
    }
    if ($c['minor']) {
        array_push($lines, '', 'PARENT OR GUARDIAN', "Guardian: {$c['guardian_name']} ({$c['guardian_relationship']})",
            "Guardian email: {$c['guardian_email']}", "Guardian phone: {$c['guardian_phone']}",
            "Waiver signed by: {$c['waiver_signature']}", 'Waiver version: ' . smash_config()['waiverVersion']);
    }
    array_push($lines, '', 'PAYMENT AND CONSENT', "Amount due: \${$saved['amount']} CAD", "Payment: {$c['payment']}",
        'Photos: ' . ($c['photo_optout'] ? 'OPTED OUT' : 'allowed'));
    return implode("\n", $lines) . "\n";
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
