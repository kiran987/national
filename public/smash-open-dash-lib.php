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

/** First initial and last name, e.g. "D. Kiran". */
function smash_short_name(string $first, string $last): string
{
    return mb_strtoupper(mb_substr(trim($first), 0, 1)) . '. ' . trim($last);
}

/**
 * The rows behind the counts: section (completed, waiting, pending, waitlist), event, short names,
 * references, payment, note and photo opt-out. Nothing else about a player leaves the database.
 */
function smash_dashboard_entries(PDO $db): array
{
    $typed = static function (string $full): string {
        $words = preg_split('/\s+/u', trim($full));
        return smash_short_name($words[0], (string)end($words));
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
 * 'ok', 'wrong' or 'locked'. A 5-digit PIN is short, so wrong tries are limited per number:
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
    return smash_locked($db, static function () use ($db, $users, $phone, $bucket, $pin, $now) {
        $since = static fn(int $seconds) => (int)smash_query($db, 'SELECT COUNT(*) FROM dashboard_fails WHERE phone = ? AND at > ?', [$bucket, $now - $seconds])->fetchColumn();
        if ($since(900) >= 5 || $since(86400) >= 20) {
            return 'locked';
        }
        if (password_verify($pin, $users[$phone])) {
            smash_query($db, 'DELETE FROM dashboard_fails WHERE phone = ?', [$bucket]);
            return 'ok';
        }
        smash_query($db, 'DELETE FROM dashboard_fails WHERE at <= ?', [$now - 86400]);
        smash_query($db, 'INSERT INTO dashboard_fails VALUES (?, ?)', [$bucket, $now]);
        return 'wrong';
    });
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
