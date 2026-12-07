<?php
// National Smash Open 2027 registration handler. GET: is it open? POST: save an entry.
require_once __DIR__ . '/mail-common.php'; // also loads private/naa_config.php
require_once __DIR__ . '/smash-open-lib.php';

header('Cache-Control: no-store');

$open = smash_is_open(defined('SMASH_REGISTRATION_OPEN') && SMASH_REGISTRATION_OPEN === true);
$cardKey = defined('SMASH_STRIPE_SECRET_KEY') ? SMASH_STRIPE_SECRET_KEY : '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (isset($_GET['invite'])) {
        naa_rate_limit('smash-invite', 30);
        $path = defined('SMASH_DB_PATH') ? SMASH_DB_PATH : dirname(__DIR__) . '/private/smash-open.sqlite';
        naa_json(200, ['invite' => $open && is_string($_GET['invite']) ? smash_invite_lookup(smash_db('sqlite:' . $path), $_GET['invite']) : null]);
    }
    naa_json(200, ['open' => $open, 'card' => $cardKey !== '']);
}
naa_require_post();
naa_rate_limit('smash', 15);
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
    $path = defined('SMASH_DB_PATH') ? SMASH_DB_PATH : dirname(__DIR__) . '/private/smash-open.sqlite';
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
    $page = 'https://naacanada.org/programs/tournaments/badminton/national-smash-open-2027/register/';
    $fields = [
        'mode' => 'payment',
        'client_reference_id' => $saved['reference'],
        'success_url' => $page . '?paid=' . $saved['reference'],
        'cancel_url' => $page . '?unpaid=' . $saved['reference'],
        'line_items' => [[
            'quantity' => 1,
            'price_data' => [
                'currency' => 'cad',
                'unit_amount' => $saved['amount'] * 100,
                'product_data' => ['name' => "National Smash Open 2027 entry {$saved['reference']}"],
            ],
        ]],
    ];
    $fields['customer_email'] = $payer;

    $ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
    curl_setopt_array($ch, [
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_USERPWD => $cardKey . ':',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
    ]);
    $session = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    if (!empty($session['url'])) {
        $response['checkoutUrl'] = $session['url'];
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

// Full registration details to the admin mailbox; replying goes to the person who pays.
if (!naa_send_mail("[Smash Open entry] {$saved['reference']}", smash_notice_body($entry, $saved), $payer, $score, 'admin@naacanada.org')) {
    error_log("Smash Open: admin email failed for {$saved['reference']} (entry is saved)");
}

// Card entries get their mail from the Stripe webhook once paid; everything else gets it now.
if (empty($response['checkoutUrl'])) {
    smash_send_entry_mail(smash_db('sqlite:' . $path), $saved['reference']);
}
