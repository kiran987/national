<?php
// National Smash Open 2027 registration handler. GET: is it open? POST: save an entry.
require_once __DIR__ . '/mail-common.php'; // also loads private/naa_config.php
require_once __DIR__ . '/smash-open-lib.php';

header('Cache-Control: no-store');

$open = smash_is_open(defined('SMASH_REGISTRATION_OPEN') && SMASH_REGISTRATION_OPEN === true);
$cardKey = defined('SMASH_STRIPE_SECRET_KEY') ? SMASH_STRIPE_SECRET_KEY : '';

$path = defined('SMASH_DB_PATH') ? SMASH_DB_PATH : dirname(__DIR__) . '/private/smash-open.sqlite';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (isset($_GET['invite'])) {
        naa_rate_limit('smash-invite', 30);
        $code = is_string($_GET['invite']) ? $_GET['invite'] : '';
        $db = smash_db('sqlite:' . $path);
        naa_json(200, ['invite' => $open ? smash_invite_lookup($db, $code) : null, 'registered' => smash_invite_done($db, $code)]);
    }
    if (isset($_GET['pay'])) {
        naa_rate_limit('smash-invite', 30);
        $entry = smash_pay_lookup(smash_db('sqlite:' . $path), is_string($_GET['pay']) ? $_GET['pay'] : '');
        unset($entry['email']);
        naa_json(200, ['pay' => $entry, 'card' => $cardKey !== '']);
    }
    naa_json(200, ['open' => $open, 'card' => $cardKey !== '']);
}
naa_require_post();
naa_rate_limit('smash', 15);

// Paying for an entry already saved. The private link code stands in for the form checks,
// and it works after registration closes.
if (isset($_POST['pay'])) {
    $token = is_string($_POST['pay']) ? $_POST['pay'] : '';
    $due = smash_pay_lookup(smash_db('sqlite:' . $path), $token);
    if (!$due || $due['paid'] || $due['amount'] <= 0 || $cardKey === '') {
        naa_json(409, ['success' => false, 'error' => 'There is nothing to pay on this link. Email info@naacanada.org if that looks wrong.']);
    }
    $url = smash_checkout_url(smash_checkout_fields($due['reference'], $due['amount'], $due['email'], $token, $due['entry_id']), $cardKey);
    if ($url === null) {
        error_log("Smash Open: Stripe checkout failed for {$due['reference']}");
        naa_json(502, ['success' => false, 'error' => 'The card page could not be opened. Please try again, or pay by e-Transfer.']);
    }
    naa_json(200, ['success' => true, 'checkoutUrl' => $url]);
}

if (!$open) {
    naa_json(403, ['success' => false, 'error' => 'Registration is not open.']);
}

$result = smash_validate($_POST);
if (($result['clean']['payment'] ?? '') === 'card' && $cardKey === '') {
    $result['errors'][] = 'Card payment is not available yet. Choose e-transfer.';
}
naa_fail_on_errors($result['errors']);
$score = naa_require_captcha('smash_register');
$entry = $result['clean'];
// Part of the consent record. Cloudflare passes the visitor's own address in this header.
$entry['ip'] = filter_var($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''), FILTER_VALIDATE_IP) ?: '';

try {
    $saved = smash_register(smash_db('sqlite:' . $path), $entry);
} catch (SmashDuplicate $e) {
    naa_json(409, ['success' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Smash Open registration failed: ' . $e->getMessage());
    naa_json(500, ['success' => false, 'error' => 'We could not save your entry. Please email info@naacanada.org.']);
}

$response = ['success' => true] + $saved + ['payment' => $entry['payment']];
$payer = $entry['minor'] ? $entry['guardian_email'] : $entry['email'];

if ($entry['payment'] === 'card' && $saved['amount'] > 0) {
    $db = smash_db('sqlite:' . $path);
    $token = substr((string)smash_pay_link($db, $saved['reference']), -32);
    $url = smash_checkout_url(smash_checkout_fields($saved['reference'], $saved['amount'], $payer, $token, $saved['entry_id']), $cardKey);
    if ($url !== null) {
        $response['checkoutUrl'] = $url;
    } else {
        error_log("Smash Open: Stripe checkout failed for {$saved['reference']}");
    }
}

// Answer the player first: sending mail takes longer than everything else.
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');
echo json_encode($response);
session_write_close();
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

// Full registration details to the tournament mailbox; replying goes to the person who pays.
if (!naa_send_mail("[Smash Open entry] {$saved['entry_id']}", smash_notice_body($entry, $saved), $payer, $score, SMASH_OFFICE_EMAIL)) {
    error_log("Smash Open: admin email failed for {$saved['reference']} (entry is saved)");
}

// Card entries get their mail from the Stripe webhook: confirmed once paid, or "not completed"
// with ways to retry if the checkout runs out. Everything else gets it now.
if (empty($response['checkoutUrl'])) {
    smash_send_entry_mail(smash_db('sqlite:' . $path), $saved['reference']);
}
