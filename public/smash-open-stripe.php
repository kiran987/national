<?php
// Stripe webhook: marks a Smash Open entry paid after Checkout succeeds.
require_once __DIR__ . '/mail-common.php'; // loads private/naa_config.php
require_once __DIR__ . '/smash-open-lib.php';

naa_require_post();
$payload = (string)file_get_contents('php://input');
$secret = defined('SMASH_STRIPE_WEBHOOK_SECRET') ? SMASH_STRIPE_WEBHOOK_SECRET : '';
if (!smash_stripe_signature_ok($payload, $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '', $secret, time())) {
    naa_json(400, ['error' => 'Bad signature']);
}

$event = json_decode($payload, true);
$session = $event['data']['object'] ?? [];
$done = ['checkout.session.completed', 'checkout.session.async_payment_succeeded'];
if (in_array($event['type'] ?? '', $done, true) && ($session['payment_status'] ?? '') === 'paid') {
    $path = defined('SMASH_DB_PATH') ? SMASH_DB_PATH : dirname(__DIR__) . '/private/smash-open.sqlite';
    $db = smash_db('sqlite:' . $path);
    $ref = (string)($session['client_reference_id'] ?? '');
    $due = smash_query($db, 'SELECT amount FROM registrations WHERE reference = ?', [$ref])->fetchColumn();
    if ($due !== false && ($session['currency'] ?? '') === 'cad' && (int)($session['amount_total'] ?? -1) === (int)$due * 100) {
        // Stripe may send the same event twice: confirm only the first time it turns paid.
        $first = smash_query($db, 'UPDATE registrations SET paid_at = ? WHERE reference = ? AND paid_at IS NULL AND cancelled_at IS NULL', [date('c'), $ref])->rowCount() > 0;
        $mail = $first ? smash_confirmation($db, $ref) : null;
        if ($mail && !naa_send_mail($mail['subject'], $mail['body'], NAA_MAIL_TO, 0.0, $mail['to'], false, $mail['html'])) {
            error_log("Smash Open: confirmation email failed for $ref");
        }
    } else {
        error_log("Smash Open: payment did not match an entry ($ref)");
    }
}
naa_json(200, ['received' => true]);
