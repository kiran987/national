<?php
/**
 * Organizer dashboard: counts and short-name rows per division, and the mobile + PIN login. Include-only,
 * and needs smash-open-lib.php loaded first.
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

/**
 * One row per division, numbers only. Every live entry falls in exactly one of:
 * completed (paid; for doubles, a pair where both paid, counted once),
 * waiting (paid doubles player without a paid partner), pending (not paid), or waitlist.
 */
function smash_dashboard(PDO $db): array
{
    $out = [];
    foreach (smash_config()['events'] as $id => $ev) {
        $rows = smash_query($db, "SELECT e.slot_key, e.status, r.paid_at FROM entries e JOIN registrations r USING (reference)
            WHERE e.event = ? AND e.status <> 'cancelled' AND r.cancelled_at IS NULL", [$id])->fetchAll();
        $paidIn = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'entered' && $row['paid_at']) {
                $paidIn[$row['slot_key']] = ($paidIn[$row['slot_key']] ?? 0) + 1;
            }
        }
        $d = ['id' => $id, 'name' => $ev['name'], 'group' => $ev['group'], 'type' => $ev['type'], 'cap' => $ev['cap'],
            'completed' => 0, 'waiting' => 0, 'pending' => 0, 'waitlist' => 0];
        if ($ev['type'] === 'doubles') {
            $d['completed'] = count(array_filter($paidIn, static fn(int $n) => $n >= 2));
        }
        foreach ($rows as $row) {
            if ($row['status'] === 'waitlist') {
                $d['waitlist']++;
            } elseif (!$row['paid_at']) {
                $d['pending']++;
            } elseif ($ev['type'] === 'singles') {
                $d['completed']++;
            } elseif ($paidIn[$row['slot_key']] < 2) {
                $d['waiting']++;
            }
        }
        $out[] = $d;
    }
    return $out;
}

/** First name and last initial, e.g. "Dhruv K.". */
function smash_short_name(string $first, string $last): string
{
    $initial = mb_substr(trim($last), 0, 1);
    return trim($first) . ($initial === '' ? '' : ' ' . mb_strtoupper($initial) . '.');
}

/**
 * The rows behind the counts: section (completed, waiting, pending, waitlist), event, short names,
 * references, payment, note and photo opt-out. Nothing else about a player leaves the database.
 */
function smash_dashboard_entries(PDO $db): array
{
    $typed = static function (string $full): string {
        $words = preg_split('/\s+/u', trim($full));
        $last = count($words) > 1 ? (string)array_pop($words) : '';
        return smash_short_name(implode(' ', $words), $last);
    };
    $out = [];
    foreach (smash_config()['events'] as $id => $ev) {
        $rows = smash_query($db, "SELECT e.reference, e.slot_key, e.status, e.partner_name, r.first_name, r.last_name, r.paid_at, r.payment, r.photo_optout, r.entry_no
            FROM entries e JOIN registrations r USING (reference)
            WHERE e.event = ? AND e.status <> 'cancelled' AND r.cancelled_at IS NULL ORDER BY e.rowid", [$id])->fetchAll();
        $paidIn = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'entered' && $row['paid_at']) {
                $paidIn[$row['slot_key']][] = $row;
            }
        }
        $listed = [];
        foreach ($rows as $row) {
            $method = $row['payment'] === 'card' ? 'card' : 'e-Transfer';
            $pair = [$row];
            $note = '';
            if ($row['status'] === 'waitlist') {
                $section = 'waitlist';
            } elseif (!$row['paid_at']) {
                $section = 'pending';
            } elseif ($ev['type'] === 'singles') {
                $section = 'completed';
            } elseif (count($paidIn[$row['slot_key']]) >= 2) {
                if (isset($listed[$row['slot_key']])) {
                    continue;
                }
                $listed[$row['slot_key']] = true;
                $section = 'completed';
                $pair = $paidIn[$row['slot_key']];
            } else {
                $section = 'waiting';
            }
            if ($ev['type'] === 'doubles' && $section !== 'completed') {
                $note = $row['partner_name'] === '' ? 'Needs a partner match'
                    : ($section === 'waiting' ? 'Waiting for ' : 'Partner: ') . $typed($row['partner_name']);
            }
            $out[] = [
                'section' => $section, 'event' => $id,
                'names' => array_map(static fn(array $p) => smash_short_name($p['first_name'], $p['last_name']), $pair),
                'refs' => array_map('smash_id_of', $pair),
                'payment' => $row['paid_at'] ? 'Paid' : "Unpaid, $method",
                'note' => $note,
                'optout' => (bool)array_filter(array_column($pair, 'photo_optout')),
            ];
        }
    }
    return $out;
}

function smash_payments_table(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS payments (reference TEXT, transfer_ref TEXT UNIQUE, paid_on TEXT, cents INTEGER, recorded_by TEXT, recorded_at TEXT)');
}

/** Recorded e-Transfers, newest first, with the Entry ID. */
function smash_payments(PDO $db): array
{
    return smash_query($db, 'SELECT p.*, r.entry_no, r.first_name, r.last_name FROM payments p JOIN registrations r USING (reference) ORDER BY p.rowid DESC')->fetchAll();
}

/**
 * Record an e-Transfer against an Entry ID. The entry is marked paid once what has been recorded
 * covers what it owes. Returns ok, message, and when ok: ref, paid (bool, true only the moment it becomes paid).
 * @param array $in entry, reference (the bank's), date (Y-m-d), amount (dollars)
 */
function smash_record_etransfer(PDO $db, array $in, string $by, string $today): array
{
    smash_payments_table($db);
    $get = static fn(string $k) => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
    $no = static fn(string $message) => ['ok' => false, 'message' => $message];
    $transfer = strtoupper($get('reference'));
    $date = $get('date');
    $amount = $get('amount');
    if (!preg_match('/^[A-Z0-9][A-Z0-9 -]{3,39}$/', $transfer)) {
        return $no('Enter the e-Transfer reference number (letters and numbers).');
    }
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > $today || $date < '2026-12-01') {
        return $no('Enter the date the payment was received (not in the future).');
    }
    if (!preg_match('/^\d{1,4}(\.\d{1,2})?$/', $amount) || (float)$amount <= 0) {
        return $no('Enter the amount received, for example 30 or 55.00.');
    }
    $cents = (int)round((float)$amount * 100);
    $ref = smash_find_ref($db, $get('entry'));

    return smash_locked($db, static function () use ($db, $ref, $transfer, $date, $cents, $by, $no) {
        $r = smash_query($db, 'SELECT * FROM registrations WHERE reference = ? AND cancelled_at IS NULL', [$ref])->fetch();
        if (!$r) {
            return $no('That Entry ID was not found.');
        }
        $id = smash_id_of($r);
        if ($r['paid_at']) {
            return $no("$id is already paid. Nothing was changed.");
        }
        if ((int)$r['amount'] <= 0) {
            return $no("$id has nothing to pay (waitlisted).");
        }
        if (smash_query($db, 'SELECT 1 FROM payments WHERE transfer_ref = ?', [$transfer])->fetch()) {
            return $no('That e-Transfer reference has already been recorded.');
        }
        smash_query($db, 'INSERT INTO payments VALUES (?,?,?,?,?,?)', [$ref, $transfer, $date, $cents, $by, date('c')]);
        $received = (int)smash_query($db, 'SELECT SUM(cents) FROM payments WHERE reference = ?', [$ref])->fetchColumn();
        $due = (int)$r['amount'] * 100;
        $money = static fn(int $c) => '$' . number_format($c / 100, 2);
        if ($received < $due) {
            return ['ok' => true, 'ref' => $ref, 'paid' => false,
                'message' => "$id: " . $money($received) . ' recorded, ' . $money($due - $received) . ' still owed. No confirmation sent yet.'];
        }
        smash_query($db, "UPDATE registrations SET paid_at = ?, payment = 'etransfer' WHERE reference = ?", [date('c'), $ref]);
        return ['ok' => true, 'ref' => $ref, 'paid' => true, 'was' => $r['payment'],
            'message' => "$id is paid and the confirmation email is on its way."
                . ($received > $due ? ' Received more than owed: refund ' . $money($received - $due) . '.' : '')];
    });
}

function smash_dash_is_admin(array $admins, string $phone): bool
{
    return in_array($phone, array_map('strval', $admins), true);
}

/** Proof that a form was served to this signed-in browser. */
function smash_dash_csrf(string $session, string $secret): string
{
    return hash_hmac('sha256', "form.$session", $secret);
}

/** Name to greet the signed-in person with. @param array $names mobile digits => name */
function smash_dash_name(array $names, string $phone): string
{
    return is_string($names[$phone] ?? null) && $names[$phone] !== '' ? $names[$phone] : 'Number ending ' . substr($phone, -4);
}

function smash_dash_phone(string $phone): string
{
    $digits = preg_replace('/\D/', '', $phone);
    return strlen($digits) === 11 && $digits[0] === '1' ? substr($digits, 1) : $digits;
}

/**
 * 'ok', 'wrong' or 'locked'. A 6-digit PIN is short, so wrong tries are limited per number:
 * 5 in 15 minutes, 20 in a day. @param array $users mobile digits => password_hash of the PIN
 */
function smash_dash_login(PDO $db, array $users, string $phone, string $pin, int $now, bool $knownDevice = false): string
{
    $db->exec('CREATE TABLE IF NOT EXISTS dashboard_fails (phone TEXT, at INTEGER)');
    $phone = smash_dash_phone($phone);
    // A stranger's number is turned away without writing anything, after the same work as a wrong PIN.
    if (!isset($users[$phone])) {
        password_verify($pin, (string)reset($users));
        return 'wrong';
    }
    // A device that signed in before has its own count, so strangers cannot lock the organizer out.
    $bucket = ($knownDevice ? 'device:' : '') . $phone;
    return smash_dash_attempt($db, $bucket, $now, static fn() => password_verify($pin, $users[$phone]));
}

/**
 * The authenticator step, after the PIN. It has its own count, so knowing the PIN does not give
 * endless guesses at the code. Each code works once, so one that was seen cannot be replayed.
 */
function smash_dash_code(PDO $db, string $phone, string $totpKey, string $code, int $now): string
{
    $db->exec('CREATE TABLE IF NOT EXISTS dashboard_codes (phone TEXT PRIMARY KEY, step INTEGER)');
    return smash_dash_attempt($db, "code:$phone", $now, static function () use ($db, $phone, $totpKey, $code, $now) {
        $step = smash_totp_step($totpKey, $code, $now);
        if ($step === null || $step <= (int)smash_query($db, 'SELECT step FROM dashboard_codes WHERE phone = ?', [$phone])->fetchColumn()) {
            return false;
        }
        smash_query($db, 'REPLACE INTO dashboard_codes VALUES (?, ?)', [$phone, $step]);
        return true;
    });
}

/** Run one limited attempt: 'ok', 'wrong' or 'locked' (5 wrong in 15 minutes, 20 in a day). */
function smash_dash_attempt(PDO $db, string $bucket, int $now, callable $right): string
{
    $db->exec('CREATE TABLE IF NOT EXISTS dashboard_fails (phone TEXT, at INTEGER)');
    return smash_locked($db, static function () use ($db, $bucket, $now, $right) {
        $since = static fn(int $seconds) => (int)smash_query($db, 'SELECT COUNT(*) FROM dashboard_fails WHERE phone = ? AND at > ?', [$bucket, $now - $seconds])->fetchColumn();
        if ($since(900) >= 5 || $since(86400) >= 20) {
            return 'locked';
        }
        if ($right()) {
            smash_query($db, 'DELETE FROM dashboard_fails WHERE phone = ?', [$bucket]);
            return 'ok';
        }
        smash_query($db, 'DELETE FROM dashboard_fails WHERE at <= ?', [$now - 86400]);
        smash_query($db, 'INSERT INTO dashboard_fails VALUES (?, ?)', [$bucket, $now]);
        return 'wrong';
    });
}

/** The six digits an authenticator app shows for one 30-second step (RFC 6238, SHA-1). */
function smash_totp_code(string $base32, int $step): string
{
    $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $base32))) as $char) {
        $bits .= str_pad(decbin(strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char)), 5, '0', STR_PAD_LEFT);
    }
    $key = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $key .= chr(bindec($byte));
        }
    }
    $hash = hash_hmac('sha1', pack('J', $step), $key, true);
    $number = unpack('N', substr($hash, ord($hash[19]) & 0x0f, 4))[1] & 0x7fffffff;
    return str_pad((string)($number % 1000000), 6, '0', STR_PAD_LEFT);
}

/** The step a typed code belongs to, allowing one step either side for the phone's clock; null if none. */
function smash_totp_step(string $base32, string $code, int $now): ?int
{
    foreach ([0, -1, 1] as $drift) {
        $step = intdiv($now, 30) + $drift;
        if (hash_equals(smash_totp_code($base32, $step), $code)) {
            return $step;
        }
    }
    return null;
}

/**
 * Wrong sign-ins are also counted per internet address: three within 24 hours block that address
 * from signing in for 24 hours. An IPv6 customer holds a whole /64, so that is what is counted.
 */
function smash_dash_ip_key(PDO $db, string $ip): string
{
    $db->exec('CREATE TABLE IF NOT EXISTS dashboard_ip (ip TEXT, at INTEGER)');
    $raw = (string)@inet_pton($ip);
    return strlen($raw) === 16 ? bin2hex(substr($raw, 0, 8)) . '::/64' : $ip;
}

function smash_dash_ip_blocked(PDO $db, string $ip, int $now): bool
{
    $key = smash_dash_ip_key($db, $ip);
    return (int)smash_query($db, 'SELECT COUNT(*) FROM dashboard_ip WHERE ip = ? AND at > ?', [$key, $now - 86400])->fetchColumn() >= 3;
}

function smash_dash_ip_fail(PDO $db, string $ip, int $now): void
{
    $key = smash_dash_ip_key($db, $ip);
    smash_query($db, 'DELETE FROM dashboard_ip WHERE at <= ?', [$now - 86400]);
    smash_query($db, 'INSERT INTO dashboard_ip VALUES (?, ?)', [$key, $now]);
}

function smash_dash_ip_clear(PDO $db, string $ip): void
{
    smash_query($db, 'DELETE FROM dashboard_ip WHERE ip = ?', [smash_dash_ip_key($db, $ip)]);
}

/** Organizer lifts every block. Returns how many wrong tries were forgotten. */
function smash_dash_unblock(PDO $db): int
{
    smash_dash_ip_key($db, '');
    return smash_query($db, 'DELETE FROM dashboard_ip')->rowCount();
}

/** Marks a browser that has signed in successfully; it proves nothing else. */
function smash_dash_device(string $phone, string $pinHash, string $secret): string
{
    return "$phone." . hash_hmac('sha256', "device.$phone.$pinHash", $secret);
}

/** Signed cookie value. Tied to the PIN hash, so changing a PIN signs that person out. */
function smash_dash_token(string $phone, string $pinHash, string $secret, int $expires): string
{
    return "$phone.$expires." . hash_hmac('sha256', "$phone.$expires.$pinHash", $secret);
}

function smash_dash_user(string $token, array $users, string $secret, int $now): ?string
{
    [$phone, $expires] = array_pad(explode('.', $token), 2, '');
    if ($secret === '' || !isset($users[$phone]) || (int)$expires < $now
        || !hash_equals(smash_dash_token($phone, $users[$phone], $secret, (int)$expires), $token)) {
        return null;
    }
    return (string)$phone;
}
