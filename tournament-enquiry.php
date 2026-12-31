<?php
// National Smash Open 2027 enquiry form: questions about the tournament, mailed to the tournament mailbox.
require_once __DIR__ . '/mail-common.php';
require_once __DIR__ . '/enquiry-lib.php';
require_once __DIR__ . '/smash-open-lib.php';

naa_require_post();
naa_rate_limit('tournament-enquiry', 5);

$result = smash_enquiry_validate($_POST);
naa_fail_on_errors($result['errors']);
$score = naa_require_captcha('tournament_enquiry');

$mail = smash_enquiry_mail($result['clean']);
naa_record_enquiry('Tournament', $result['clean']['name'], $result['clean']['email'], $result['clean']['phone'], $mail['body']);
$sent = naa_send_mail($mail['subject'], $mail['body'], $mail['reply'], $score, $mail['to']);
naa_respond_sent($sent, 'Message received.');
