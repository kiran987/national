<?php
// National Smash Open 2027 organizer dashboard: registrations per division. Players appear as first name and last initial only.
require_once __DIR__ . '/mail-common.php'; // loads private/naa_config.php
require_once __DIR__ . '/smash-open-lib.php';
require_once __DIR__ . '/smash-open-dash-lib.php';
require_once __DIR__ . '/enquiry-lib.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/html; charset=utf-8');
// The page may load only its own images, styles and the one script below, post only to itself and never be framed.
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$users = defined('SMASH_DASHBOARD_USERS') ? SMASH_DASHBOARD_USERS : [];
$secret = defined('SMASH_DASHBOARD_SECRET') ? SMASH_DASHBOARD_SECRET : '';
$path = defined('SMASH_DB_PATH') ? SMASH_DB_PATH : dirname(__DIR__) . '/private/smash-open.sqlite';
$self = '/smash-open-dashboard.php';
$local = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $_SERVER['HTTP_HOST'] ?? '') === 1;
$cookie = static fn(string $value, int $expires, string $name = 'so_dash') => setcookie($name, $value,
    ['expires' => $expires, 'path' => $self, 'secure' => !$local, 'httponly' => true, 'samesite' => 'Strict']);

// Authenticator keys, for whoever has set one up. A signed-in cookie is tied to the key as well as the PIN,
// so adding or changing it signs that person out everywhere.
$totpFile = dirname($path) . '/dashboard-totp.json';
$totp = is_file($totpFile) ? (array)json_decode((string)file_get_contents($totpFile), true) : [];
$keys = [];
foreach ($users as $number => $hash) {
    $keys[$number] = $hash . ($totp[$number] ?? '');
}

$message = '';
$payment = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['record']);
$marking = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['unsubscribe']);
// A damaged key file must not quietly turn the second step off.
if (is_file($totpFile) && !$totp) {
    $users = $keys = [];
}
// "PIN accepted, waiting for the code": signed differently from a session, and good for five minutes.
$stepSecret = $secret === '' ? '' : "$secret|code";
// The visitor's own address, passed on by Cloudflare (the server accepts no other route in).
$ip = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
$blockedText = 'This connection is blocked for 24 hours after 3 wrong tries.';
$signIn = static function (string $number) use ($cookie, $keys, $secret, $self, $ip, $path) {
    smash_dash_ip_clear(smash_db('sqlite:' . $path), $ip);
    $expires = time() + 8 * 3600;
    $cookie(smash_dash_token($number, $keys[$number], $secret, $expires), $expires);
    $cookie(smash_dash_device($number, $keys[$number], $secret), time() + 90 * 86400, 'so_device');
    $cookie('', 1, 'so_step');
    header("Location: $self", true, 303);
    exit;
};
$waiting = smash_dash_user((string)($_COOKIE['so_step'] ?? ''), $keys, $stepSecret, time());

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$payment && !$marking) {
    if (isset($_POST['logout'])) {
        $cookie('', 1);
        $cookie('', 1, 'so_step');
        header("Location: $self", true, 303);
        exit;
    }
    $blocked = smash_dash_ip_blocked($attempts = smash_db('sqlite:' . $path), $ip, time());
    if ($blocked) {
        // Nothing is checked at all, so a blocked address learns nothing even with the right PIN.
        $message = $blockedText;
        $waiting = null;
    } elseif (isset($_POST['code'])) {
        $code = is_string($_POST['code']) ? preg_replace('/\D/', '', $_POST['code']) : '';
        $result = $waiting !== null && isset($totp[$waiting]) ? smash_dash_code(smash_db('sqlite:' . $path), $waiting, $totp[$waiting], $code, time()) : 'wrong';
        if ($result === 'ok') {
            $signIn($waiting);
        }
        $message = $result === 'locked' ? 'Too many wrong tries. Please try again later.'
            : ($waiting === null ? 'That took too long. Please sign in again.' : 'That code does not match. Use the newest code in your app.');
        smash_dash_ip_fail($attempts, $ip, time());
        if (smash_dash_ip_blocked($attempts, $ip, time())) {
            $message = $blockedText;
            $waiting = null;
        }
    } else {
        $phone = is_string($_POST['phone'] ?? null) ? $_POST['phone'] : '';
        $pin = is_string($_POST['pin'] ?? null) ? $_POST['pin'] : '';
        $digits = smash_dash_phone($phone);
        $known = isset($keys[$digits]) && hash_equals(smash_dash_device($digits, $keys[$digits], $secret), (string)($_COOKIE['so_device'] ?? ''));
        $result = $users && $secret !== '' ? smash_dash_login(smash_db('sqlite:' . $path), $users, $phone, $pin, time(), $known) : 'wrong';
        if ($result === 'ok' && isset($totp[$digits])) {
            $expires = time() + 300;
            $cookie(smash_dash_token($digits, $keys[$digits], $stepSecret, $expires), $expires, 'so_step');
            header("Location: $self", true, 303);
            exit;
        }
        if ($result === 'ok') {
            $signIn($digits);
        }
        $waiting = null;
        $message = $result === 'locked' ? 'Too many wrong tries. Please try again later.' : 'That mobile number and PIN do not match.';
        smash_dash_ip_fail($attempts, $ip, time());
        if (smash_dash_ip_blocked($attempts, $ip, time())) {
            $message = $blockedText;
        }
    }
}

$session = (string)($_COOKIE['so_dash'] ?? '');
$user = smash_dash_user($session, $keys, $secret, time());
// Names sit beside the database in the private folder; they are only for the greeting.
$namesFile = dirname($path) . '/dashboard-names.json';
$names = is_file($namesFile) ? (array)json_decode((string)file_get_contents($namesFile), true) : [];
$name = $user === null ? '' : smash_dash_name($names, $user);
// Only numbers listed in the private folder may record payments; everyone else can only look.
$adminsFile = dirname($path) . '/dashboard-admins.json';
$admins = is_file($adminsFile) ? (array)json_decode((string)file_get_contents($adminsFile), true) : [];
$isAdmin = $user !== null && smash_dash_is_admin($admins, $user);
$today = (new DateTimeImmutable('now', new DateTimeZone('America/Regina')))->format('Y-m-d');

$flash = null;
if ($payment) {
    if (!$isAdmin || !hash_equals(smash_dash_csrf($session, $secret), (string)($_POST['proof'] ?? ''))) {
        http_response_code(403);
        $flash = ['ok' => false, 'message' => 'You are not signed in as the administrator, or the page was out of date. Nothing was changed.'];
    } else {
        $db = smash_db('sqlite:' . $path);
        $flash = smash_record_etransfer($db, $_POST, $name, $today);
        if ($flash['ok']) {
            // Every record is also reported to the tournament mailbox, so a wrong or unexpected one is noticed.
            $row = smash_payments($db)[0];
            naa_send_mail('[Smash Open] e-Transfer recorded for ' . smash_id_of($row),
                "e-Transfer recorded on the dashboard\n\nEntry ID: " . smash_id_of($row) . "\nReference: {$row['transfer_ref']}\nReceived: {$row['paid_on']}\n"
                . 'Amount: $' . number_format($row['cents'] / 100, 2) . "\nRecorded by: $name\n\n{$flash['message']}\n", NAA_MAIL_TO, 0.0, SMASH_OFFICE_EMAIL);
            if ($flash['paid']) {
                // A card entry paid this way never had its partner invited.
                smash_send_paid_mail($db, $flash['ref'], $flash['was'] === 'card');
            }
        }
    }
}
// Enquiries hold families' contact details, so only the administrator sees, exports or changes them.
$enquiryView = $isAdmin && ($_GET['view'] ?? '') === 'enquiries';
if ($marking) {
    if (!$isAdmin || !hash_equals(smash_dash_csrf($session, $secret), (string)($_POST['proof'] ?? '')) || !is_string($_POST['unsubscribe'])) {
        http_response_code(403);
        $flash = ['ok' => false, 'message' => 'You are not signed in as the administrator, or the page was out of date. Nothing was changed.'];
    } else {
        naa_set_unsubscribed(naa_enquiry_db(), $_POST['unsubscribe'], ($_POST['off'] ?? '') === '1');
        header("Location: $self?view=enquiries", true, 303);
        exit;
    }
}
if ($enquiryView) {
    $enquiries = naa_enquiries(naa_enquiry_db());
    $registered = naa_registered_emails(smash_db('sqlite:' . $path));
    $search = is_string($_GET['q'] ?? null) ? mb_substr($_GET['q'], 0, 80) : '';
    $missing = isset($_GET['missing']);
    if (($_GET['export'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="naa-enquiries-' . $today . '.csv"');
        echo "\xEF\xBB\xBF" . naa_enquiry_csv(naa_filter_enquiries($enquiries, $registered, $search, $missing), $registered);
        exit;
    }
}
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Smash Open 2027 dashboard</title>
<style>
  *{box-sizing:border-box}
  body{margin:0;background:#f8fafc;color:#0f172a;font:15px/1.45 system-ui,"Segoe UI",Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased}
  .wrap{max-width:1120px;margin:0 auto;padding:0 16px}
  header{background:#fff;border-bottom:1px solid #e2e8f0}
  .brand{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px 16px;padding:8px 0;border-bottom:1px solid #f1f5f9;font-size:12px;color:#64748b}
  .logos{display:flex;align-items:center;gap:14px}
  .logos .crest{width:52px;height:52px;object-fit:contain}
  .logos .smash{height:52px;width:auto;max-width:200px;object-fit:contain}
  .head{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;padding:14px 0}
  h1{margin:0;font-size:21px;letter-spacing:-.01em}
  .live{display:inline-block;margin-left:8px;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;vertical-align:3px;background:#ecfdf5;color:#047857;border:1px solid #a7f3d0}
  .live.off{background:#0f172a;color:#fff;border-color:#0f172a}
  .sub{margin:2px 0 0;font-size:13px;color:#64748b}
  .account{display:grid;gap:10px;width:100%}
  .account form{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:0}
  .account .btn{display:flex;justify-content:center;align-items:center;min-height:42px;font-size:14px}
  @media(min-width:700px){.account{display:flex;align-items:center;gap:16px;width:auto}.account form{display:flex;gap:8px}.account .btn{min-height:38px;padding:0 14px;font-size:13px}}
  .me{display:flex;align-items:center;gap:9px;font-size:14px;line-height:1.25}
  .me small{display:block;font-size:11px;color:#64748b}
  .avatar{display:grid;place-items:center;width:36px;height:36px;border-radius:50%;background:#021F47;color:#fff;font-weight:700}
  button,input,select{font:inherit}
  .btn{padding:8px 14px;border-radius:9px;border:1px solid #cbd5e1;background:#fff;color:#334155;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none}
  main.wrap{padding-top:24px;padding-bottom:64px;display:grid;gap:16px}
  .card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 1px 2px rgba(15,23,42,.05)}
  .kpis{display:grid;grid-template-columns:repeat(2,1fr);gap:12px}
  .kpi{text-align:left;padding:14px;cursor:pointer;color:inherit}
  .kpi span{display:flex;justify-content:space-between;align-items:center;gap:8px;font-size:11px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:#64748b}
  .kpi i{width:10px;height:10px;border-radius:50%;flex:none}
  .kpi b{display:block;margin-top:6px;font-size:28px;line-height:1.1}
  .kpi b small{font-size:14px;font-weight:400;color:#94a3b8}
  .kpi p{margin:4px 0 0;font-size:12px;color:#64748b}
  .kpi[aria-pressed=true]{border-color:#0f172a;box-shadow:0 0 0 1px #0f172a}
  .bar{display:block;height:5px;border-radius:99px;background:#e2e8f0;overflow:hidden;margin-top:8px}
  .bar em{display:block;height:100%;background:#10b981;border-radius:99px}
  .panel{padding:14px}
  .title{display:flex;justify-content:space-between;align-items:center;margin:0 0 10px;font-size:11px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:#64748b}
  .divs{display:grid;grid-template-columns:repeat(2,1fr);gap:8px}
  .div{text-align:left;padding:10px;border-radius:10px;border:1px solid #e2e8f0;background:#f8fafc;color:#1e293b;cursor:pointer}
  .div strong{display:flex;justify-content:space-between;gap:6px;font-size:12px}
  .div span{display:block;margin-top:3px;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .div[aria-pressed=true]{background:#0f172a;border-color:#0f172a;color:#fff}
  .div[aria-pressed=true] .bar{background:#334155}
  .search{width:100%;max-width:420px;padding:9px 12px;border:1px solid #cbd5e1;border-radius:9px}
  .tools{display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;font-size:12px;color:#64748b}
  .list h2{display:flex;justify-content:space-between;margin:0;padding:12px 14px;font-size:15px;border-bottom:1px solid #e2e8f0}
  .row{display:grid;grid-template-columns:1fr auto;gap:4px 12px;padding:12px 14px;border-top:1px solid #f1f5f9}
  .row:first-of-type{border-top:0}
  .who{font-weight:700}
  .meta{font-size:12px;color:#64748b}
  .ref{font-family:ui-monospace,Consolas,monospace}
  .row>div:nth-child(2){text-align:right}
  .tags{grid-column:1/-1;display:flex;flex-wrap:wrap;align-items:center;gap:6px}
  .pill{padding:2px 9px;border-radius:999px;font-size:11px;font-weight:700;white-space:nowrap;border:1px solid}
  .completed{background:#ecfdf5;color:#047857;border-color:#a7f3d0}
  .waiting{background:#fff7ed;color:#9a3412;border-color:#fed7aa}
  .pending{background:#fffbeb;color:#92400e;border-color:#fde68a}
  .waitlist{background:#eef2ff;color:#4338ca;border-color:#c7d2fe}
  .optout{background:#faf5ff;color:#7e22ce;border-color:#e9d5ff}
  .none{padding:14px;font-size:13px;color:#94a3b8}
  dialog.admin{width:min(720px,calc(100vw - 24px));max-height:90vh;overflow:auto;border:0;border-radius:16px;padding:18px;box-shadow:0 24px 60px rgba(15,23,42,.35);color:inherit}
  dialog.admin::backdrop{background:rgba(15,23,42,.55)}
  .admin .top{display:flex;justify-content:space-between;align-items:center;gap:12px}
  .admin h2{margin:0;font-size:17px}
  .admin .flash{margin-top:12px}
  .btn.primary{background:#047857;border-color:#047857;color:#fff}
  .badge{display:inline-block;min-width:20px;margin-left:6px;padding:0 6px;border-radius:999px;background:#fff;color:#047857;font-size:12px;text-align:center}
  .admin form{display:grid;gap:14px 16px;align-items:end;margin-top:16px}
  .admin form p{margin:0;text-align:center}
  .admin label{min-width:0}
  @media(min-width:620px){.admin form{grid-template-columns:1fr 1fr}.admin form button,.admin form p{grid-column:1/-1}}
  .admin label{display:block;font-size:13px;font-weight:600}
  .admin input,.admin select{display:block;width:100%;height:46px;margin-top:6px;padding:0 12px;border:1px solid #cbd5e1;border-radius:9px;background:#fff;font-size:16px}
  .save{padding:13px;border:0;border-radius:9px;background:#047857;color:#fff;font-weight:700;cursor:pointer}
  .history{margin:18px 0 4px}
  .admin .row{padding:10px 0}
  .flash{margin:0;padding:12px 14px;border-radius:12px;border:1px solid;font-weight:600}
  .good{background:#ecfdf5;border-color:#a7f3d0;color:#047857}
  .bad{background:#fef2f2;border-color:#fecaca;color:#991b1b}
  .check{display:flex;align-items:center;gap:6px;font-size:13px}
  .tags form{margin:0 0 0 auto}
  .btn.small{padding:4px 10px;font-size:12px}
  .said{grid-column:1/-1;font-size:13px}
  .said summary{cursor:pointer;color:#64748b}
  .said pre{margin:8px 0 0;padding:10px;background:#f8fafc;border-radius:8px;font:12px/1.5 ui-monospace,Consolas,monospace;white-space:pre-wrap;overflow-wrap:anywhere}
  .row .meta a{overflow-wrap:anywhere}
  .login{max-width:360px;margin:32px auto;padding:20px}
  .login label{display:block;margin-bottom:12px;font-weight:600;font-size:14px}
  .login input{display:block;width:100%;margin-top:4px;padding:12px;border:1px solid #cbd5e1;border-radius:9px;font-size:17px}
  .login button{width:100%;padding:13px;border:0;border-radius:9px;background:#0f172a;color:#fff;font-weight:700;cursor:pointer}
  .again{text-align:center}
  .error{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:8px;padding:10px 12px;margin:0 0 12px}
  [hidden]{display:none!important}
  @media(min-width:700px){.kpis{grid-template-columns:repeat(4,1fr)}.divs{grid-template-columns:repeat(4,1fr)}
    .row{grid-template-columns:1.4fr 1fr 210px}.row>div:nth-child(2){text-align:left}.tags{grid-column:auto;justify-content:flex-end}}
  @media(min-width:1000px){.divs{grid-template-columns:repeat(5,1fr)}}
</style>
</head>
<body>
<header><div class="wrap">
  <div class="brand"><span class="logos"><img src="/images/naa-logo-sm.webp" alt="National Athletics Academy" class="crest"><?php if (!$enquiryView): ?><img src="/images/smash-open-2027-logo.webp" alt="National Smash Open 2027" class="smash"><?php endif; ?></span><span><?= $enquiryView ? 'National Athletics Academy' : 'Saturday, February 27, 2027 &middot; Green and Gold Gym, University of Regina' ?></span></div>
  <div class="head">
    <div>
      <h1><?= $enquiryView ? 'Website enquiries' : 'National Smash Open 2027' ?><?php if ($user !== null && !$enquiryView): $open = smash_is_open(defined('SMASH_REGISTRATION_OPEN') && SMASH_REGISTRATION_OPEN === true); ?><span class="live<?= $open ? '' : ' off' ?>">Registration <?= $open ? 'open' : 'closed' ?></span><?php endif; ?></h1>
      <p class="sub"><?= $enquiryView ? 'All website forms' : 'Registration dashboard' ?><?php if ($user !== null): ?> &middot; updated <?= $e((new DateTimeImmutable('now', new DateTimeZone('America/Regina')))->format('M j, g:i A')) ?><?php endif; ?></p>
    </div>
    <?php if ($user !== null): ?>
    <div class="account">
      <span class="me"><span class="avatar" aria-hidden="true"><?= $e(mb_strtoupper(mb_substr($name, 0, 1))) ?></span><span>Welcome, <strong><?= $e($name) ?></strong><small><?= $isAdmin ? 'Administrator' : 'View only' ?></small></span></span>
      <?php if ($isAdmin && !$enquiryView):
          $unpaid = (int)smash_db('sqlite:' . $path)->query('SELECT COUNT(*) FROM registrations WHERE paid_at IS NULL AND cancelled_at IS NULL AND amount > 0')->fetchColumn(); ?>
      <button type="button" class="btn primary" id="open-record">Record e-Transfer <span class="badge"><?= $unpaid ?></span></button>
      <?php endif; ?>
      <?php if ($isAdmin): ?><a class="btn" href="<?= $self ?><?= $enquiryView ? '' : '?view=enquiries' ?>"><?= $enquiryView ? 'Back to registrations' : 'Enquiries' ?></a><?php endif; ?>
      <form method="post" action="<?= $self ?>"><a class="btn" href="<?= $self ?><?= $enquiryView ? '?view=enquiries' : '' ?>">Refresh</a> <button class="btn" name="logout" value="1">Sign out</button></form>
    </div>
    <?php endif; ?>
  </div>
</div></header>

<?php if ($user === null): ?>
<main class="wrap">
  <?php if ($waiting !== null): ?>
  <form class="card login" method="post" action="<?= $self ?>">
    <?php if ($message !== ''): ?><p class="error" role="alert"><?= $e($message) ?></p><?php endif; ?>
    <label>Authenticator code<input name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" data-digits="6" placeholder="6-digit code from your app" required autofocus></label>
    <button>Verify</button>
  </form>
  <form class="again" method="post" action="<?= $self ?>"><button class="btn" name="logout" value="1">Start again</button></form>
  <?php else: ?>
  <form class="card login" method="post" action="<?= $self ?>">
    <?php if (!$users || $secret === ''): ?><p class="error">The dashboard login is not set up yet.</p><?php endif; ?>
    <?php if ($message !== ''): ?><p class="error" role="alert"><?= $e($message) ?></p><?php endif; ?>
    <label>Mobile number<input name="phone" type="tel" inputmode="numeric" autocomplete="username" placeholder="Enter your 10-digit mobile number" pattern="[0-9]{10}" title="Enter exactly 10 digits" data-digits="10" required></label>
    <label>6-digit PIN<input name="pin" type="password" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="current-password" data-digits="6" required></label>
    <button>Sign in</button>
  </form>
  <?php endif; ?>
</main>
<script nonce="<?= $nonce ?>">
// Digits only, and no more than the field takes. A pasted "+1 (306) ..." is tidied rather than cut off.
document.querySelectorAll('[data-digits]').forEach((box) => box.addEventListener('input', () => {
  const max = Number(box.dataset.digits);
  let digits = box.value.replace(/\D/g, '');
  if (max === 10 && digits.length === 11 && digits.startsWith('1')) digits = digits.slice(1);
  box.value = digits.slice(0, max);
}));
</script>
<?php elseif ($enquiryView): ?>
<main class="wrap"><?= naa_enquiries_html($enquiries, $registered, smash_dash_csrf($session, $secret), $self, $search, $missing) ?></main>
<?php else:
    $db = smash_db('sqlite:' . $path);
    // View only: from here the database refuses any change.
    $db->exec('PRAGMA query_only = ON');
    $divisions = smash_dashboard($db);
    $entries = smash_dashboard_entries($db);
    $events = smash_config()['events'];
    $total = static fn(string $key) => array_sum(array_column($divisions, $key));
    $capacity = array_sum(array_column($divisions, 'cap'));
    $filled = $total('completed');
    $percent = static fn(int $n, ?int $of) => $of ? min(100, (int)round(100 * $n / $of)) : 0;
    $sections = [
        'completed' => ['Completed entries', 'Completed', 'Paid; a doubles pair counts once', '#10b981'],
        'waiting' => ['Waiting for partner', 'Waiting partner', 'Paid, partner not complete yet', '#f97316'],
        'pending' => ['Payment pending', 'Payment pending', 'Registered, not paid yet', '#f59e0b'],
        'waitlist' => ['Waitlist', 'Waitlist', 'Division full', '#6366f1'],
    ];
?>
<main class="wrap">
  <?php if ($flash): ?><p class="flash <?= $flash['ok'] ? 'good' : 'bad' ?>" role="status"><?= $e($flash['message']) ?></p><?php endif; ?>
  <?php if ($isAdmin):
      smash_payments_table($db = smash_db('sqlite:' . $path));
      $owing = smash_query($db, 'SELECT entry_no, first_name, last_name, amount, reference FROM registrations WHERE paid_at IS NULL AND cancelled_at IS NULL AND amount > 0 ORDER BY entry_no')->fetchAll();
      $history = smash_payments($db);
      $typed = $flash && !$flash['ok'] ? $_POST : [];
      $value = static fn(string $k, string $else = '') => $e(is_string($typed[$k] ?? null) ? $typed[$k] : $else);
  ?>
  <dialog class="admin" id="record-box" aria-labelledby="record-title"<?= $flash && !$flash['ok'] ? ' data-open' : '' ?>>
    <div class="top"><h2 id="record-title">Record an e-Transfer payment</h2><button type="button" class="btn" id="close-record">Close</button></div>
    <?php if ($flash && !$flash['ok']): ?><p class="flash bad" role="alert"><?= $e($flash['message']) ?></p><?php endif; ?>
    <?php if (!$owing): ?><p class="none">Every entry is paid.</p><?php else: ?>
    <form method="post" action="<?= $self ?>" id="record">
      <input type="hidden" name="proof" value="<?= $e(smash_dash_csrf($session, $secret)) ?>">
      <label>Entry
        <select name="entry" required>
          <option value="">Choose an unpaid entry</option>
          <?php foreach ($owing as $o):
              $left = (int)$o['amount'] - (int)smash_query($db, 'SELECT COALESCE(SUM(cents), 0) FROM payments WHERE reference = ?', [$o['reference']])->fetchColumn() / 100; ?>
          <option value="<?= $e(smash_id_of($o)) ?>" data-due="<?= $e((string)$left) ?>"<?= ($typed['entry'] ?? '') === smash_id_of($o) ? ' selected' : '' ?>><?= $e(smash_id_of($o) . ' · ' . smash_short_name($o['first_name'], $o['last_name']) . ' · owes $' . $left) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>e-Transfer reference number<input name="reference" maxlength="40" autocomplete="off" value="<?= $value('reference') ?>" required></label>
      <label>Date received<input name="date" type="date" min="2026-12-01" max="<?= $today ?>" value="<?= $value('date', $today) ?>" required></label>
      <label>Amount received (CAD)<input name="amount" inputmode="decimal" pattern="\d{1,4}(\.\d{1,2})?" value="<?= $value('amount') ?>" required></label>
      <button class="save" name="record" value="1">Save payment</button>
      <p class="meta">When the full amount is recorded, the entry is marked paid and the confirmation email is sent.</p>
    </form>
    <?php endif; ?>
    <?php if ($history): ?>
    <p class="title history">Recorded payments</p>
    <?php foreach ($history as $h): ?>
    <div class="row"><div><div class="who"><?= $e(smash_id_of($h) . ' · ' . smash_short_name($h['first_name'], $h['last_name'])) ?></div><div class="meta">Ref <span class="ref"><?= $e($h['transfer_ref']) ?></span></div></div>
      <div><div><?= $e('$' . number_format($h['cents'] / 100, 2)) ?></div><div class="meta">Received <?= $e($h['paid_on']) ?></div></div>
      <div class="tags"><span class="meta">by <?= $e($h['recorded_by']) ?></span></div></div>
    <?php endforeach; ?>
    <?php endif; ?>
  </dialog>
  <?php endif; ?>
  <div class="kpis">
    <?php foreach ($sections as $key => [, $label, $hint, $dot]): ?>
    <button type="button" class="card kpi" data-section="<?= $key ?>" aria-pressed="false">
      <span><?= $label ?><i style="background:<?= $dot ?>"></i></span>
      <b><?= $total($key) ?><?php if ($key === 'completed'): ?><small> / <?= $capacity ?></small><?php endif; ?></b>
      <?php if ($key === 'completed'): ?><div class="bar"><em style="width:<?= $percent($filled, $capacity) ?>%"></em></div><?php endif; ?>
      <p><?= $hint ?></p>
    </button>
    <?php endforeach; ?>
  </div>

  <div class="card panel">
    <p class="title"><span>Divisions &middot; completed / spots</span><span>Tap to filter</span></p>
    <div class="divs">
      <?php foreach ($divisions as $d): ?>
      <button type="button" class="div" data-event="<?= $e($d['id']) ?>" aria-pressed="false">
        <strong><b><?= $e($d['id']) ?></b><b><?= $d['completed'] ?>/<?= $d['cap'] ?></b></strong>
        <span><?= $e($d['name']) ?></span>
        <div class="bar"><em style="width:<?= $percent($d['completed'], $d['cap']) ?>%"></em></div>
      </button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="card panel tools">
    <input class="search" id="q" type="search" placeholder="Search name or Entry ID" aria-label="Search name or Entry ID">
    <button type="button" class="btn" id="clear" hidden>Clear filters</button>
  </div>

  <?php foreach ($sections as $key => [$heading]):
      $rows = array_filter($entries, static fn(array $r) => $r['section'] === $key);
      if ($key === 'waitlist' && !$rows) {
          continue;
      } ?>
  <section class="card list" data-list="<?= $key ?>">
    <h2><span><?= $heading ?></span><span class="count"><?= count($rows) ?></span></h2>
    <?php foreach ($rows as $r): ?>
    <div class="row" data-event="<?= $e($r['event']) ?>" data-text="<?= $e(mb_strtolower(implode(' ', array_merge($r['names'], $r['refs'])))) ?>">
      <div>
        <div class="who"><?= $e(implode(' + ', $r['names'])) ?></div>
        <div class="meta">Entry ID: <span class="ref"><?= $e(implode(' · ', $r['refs'])) ?></span></div>
      </div>
      <div>
        <div><?= $e($events[$r['event']]['name']) ?></div>
        <?php if ($r['note'] !== ''): ?><div class="meta"><?= $e($r['note']) ?></div><?php endif; ?>
      </div>
      <div class="tags">
        <span class="pill <?= $key ?>"><?= $e($key === 'waitlist' ? 'Waitlist' : $r['payment']) ?></span>
        <?php if ($r['optout']): ?><span class="pill optout">No photos</span><?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
    <div class="none"<?= $rows ? ' hidden' : '' ?>>None right now.</div>
  </section>
  <?php endforeach; ?>
</main>
<script nonce="<?= $nonce ?>">
(() => {
  let section = '', event = '';
  const q = document.getElementById('q'), clear = document.getElementById('clear');
  const apply = () => {
    const text = q.value.trim().toLowerCase();
    document.querySelectorAll('[data-list]').forEach((list) => {
      list.hidden = section !== '' && list.dataset.list !== section;
      let shown = 0;
      list.querySelectorAll('.row').forEach((row) => {
        row.hidden = (event !== '' && row.dataset.event !== event) || !row.dataset.text.includes(text);
        if (!row.hidden) shown++;
      });
      list.querySelector('.count').textContent = shown;
      list.querySelector('.none').hidden = shown > 0;
    });
    document.querySelectorAll('.kpi').forEach((b) => b.setAttribute('aria-pressed', b.dataset.section === section));
    document.querySelectorAll('.div').forEach((b) => b.setAttribute('aria-pressed', b.dataset.event === event));
    clear.hidden = !section && !event && !text;
  };
  document.querySelectorAll('.kpi').forEach((b) => b.addEventListener('click', () => { section = section === b.dataset.section ? '' : b.dataset.section; apply(); }));
  document.querySelectorAll('.div').forEach((b) => b.addEventListener('click', () => { event = event === b.dataset.event ? '' : b.dataset.event; apply(); }));
  q.addEventListener('input', apply);
  const box = document.getElementById('record-box');
  if (box) {
    document.getElementById('open-record').addEventListener('click', () => box.showModal());
    document.getElementById('close-record').addEventListener('click', () => box.close());
    if (box.hasAttribute('data-open')) box.showModal();
  }
  const record = document.getElementById('record');
  if (record) {
    // Fill in what is owed, and ask once before saving: a full payment emails the family.
    record.entry.addEventListener('change', () => { record.amount.value = record.entry.selectedOptions[0].dataset.due || ''; });
    record.addEventListener('submit', (ev) => {
      if (!confirm('Save $' + record.amount.value + ' for ' + record.entry.value + '?')) ev.preventDefault();
    });
  }
  clear.addEventListener('click', () => { section = ''; event = ''; q.value = ''; apply(); });
})();
</script>
<?php endif; ?>
</body>
</html>
