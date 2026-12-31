<?php
/**
 * Designed confirmation email for Smash Open entrants. Include-only.
 * Tables and inline styles only: mail programs ignore most modern CSS.
 */
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

/** Said in every tournament email to players and parents, in both the designed and plain versions. */
const SMASH_SPONSOR_LINE = 'National Smash Open 2027 is sponsored by SaskTel.';

function smash_sponsor_row(): string
{
    return '<tr><td align="center" style="padding:14px 16px 18px;background:#ffffff;border-top:1px solid #e5e7eb;"><div style="font-size:13px;letter-spacing:.1em;text-transform:uppercase;color:#021F47;font-weight:800;margin-bottom:10px;">Proudly sponsored by</div>'
        . '<a href="https://www.sasktel.com/" style="text-decoration:none;"><img src="https://naacanada.org/images/sasktel-sponsor-email.png" width="240" height="85" alt="SaskTel" style="display:block;margin:0 auto;border:0;width:240px;max-width:100%;height:auto;" /></a></td></tr>';
}

/**
 * @param array $d reference, player, paid (bool), amount (int), payLink (?string), failed (bool),
 *                 events: list of ['name', 'fee', 'waitlist' (bool), 'partner' (?string)]
 */
function smash_confirmation_html(array $d): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $site = 'https://naacanada.org';
    $page = "$site/programs/tournaments/badminton/national-smash-open-2027/";
    $font = "font-family:'Segoe UI',Helvetica,Arial,sans-serif;";
    $label = "font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:#6b7280;font-weight:700;";
    $row = static fn(string $html, string $pad = '0 16px 16px') => "<tr><td style=\"padding:$pad;\">$html</td></tr>";
    $title = static fn(string $text) => "<div style=\"{$label}margin-bottom:8px;padding-left:15px;\">$text</div>";
    $box = static fn(string $rows) => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;border:1px solid #e5e7eb;border-radius:10px;border-collapse:separate;">' . $rows . '</table>';

    if ($d['paid']) {
        [$badge, $colour, $tint, $headline, $sub] = ['Entry confirmed', '#166534', '#ecfdf3', "You're in!", 'Your payment has been received. See you on court.'];
    } elseif (!empty($d['failed'])) {
        [$badge, $colour, $tint, $headline, $sub] = ['Payment unsuccessful', '#991b1b', '#fef2f2', 'Your payment was not completed', 'Your entry is saved. Try again below to confirm your place.'];
    } elseif ($d['amount'] > 0) {
        [$badge, $colour, $tint, $headline, $sub] = ['Payment needed', '#92400e', '#fffbeb', 'Entry received', 'Pay to confirm your place.'];
    } else {
        [$badge, $colour, $tint, $headline, $sub] = ['Waitlist', '#1e3a8a', '#eff6ff', 'You are on the waitlist', 'Nothing to pay now. We will contact you if a place opens.'];
    }

    $events = '';
    $partnered = false;
    $unmatched = false;
    foreach ($d['events'] as $i => $ev) {
        $note = $ev['waitlist'] ? '<div style="font-size:13px;color:#92400e;">Full: on the waitlist' . ($d['paid'] ? '' : ', not charged') . '</div>' : '';
        if ($ev['partner'] !== null) {
            $partnered = true;
            $unmatched = $unmatched || $ev['partner'] === '';
            $note .= '<div style="font-size:13px;color:#6b7280;">' . ($ev['partner'] !== ''
                ? 'Partner: ' . $e($ev['partner'])
                : 'Partner: we will try to match you, but a match is not guaranteed') . '</div>';
        }
        $line = $i ? 'border-top:1px solid #eef0f3;' : '';
        $events .= "<tr><td style=\"{$line}padding:12px 14px;font-size:15px;color:#111827;\"><strong>" . $e($ev['name']) . "</strong>$note</td>"
            . "<td align=\"right\" valign=\"top\" style=\"{$line}padding:12px 14px;font-size:15px;color:#021F47;font-weight:700;white-space:nowrap;\">"
            . ($ev['waitlist'] ? '&ndash;' : '$' . (int)$ev['fee']) . '</td></tr>';
    }
    $total = '<tr><td style="border-top:2px solid #021F47;padding:12px 14px;font-size:15px;font-weight:700;color:#021F47;">'
        . ($d['paid'] ? 'Paid' : 'Total') . '</td><td align="right" style="border-top:2px solid #021F47;padding:12px 14px;font-size:18px;font-weight:800;color:#021F47;white-space:nowrap;">$'
        . (int)$d['amount'] . ' CAD</td></tr>';

    $pay = '';
    if (!$d['paid'] && $d['amount'] > 0) {
        $pay = $row('<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#fffbeb;border:1px solid #fcd34d;border-radius:10px;"><tr><td style="padding:14px 14px;font-size:15px;line-height:1.7;color:#713f12;">'
            . '<div style="font-weight:800;margin-bottom:6px;">How to pay by Interac e-Transfer</div>'
            . '1. Send <strong>$' . (int)$d['amount'] . ' CAD</strong> to <strong>payments@naacanada.org</strong><br />'
            . '2. Put <strong>' . $e($d['reference']) . '</strong> in the message<br />'
            . '3. Your place is confirmed once we receive it'
            . (empty($d['timed']) ? '' : '<div style="margin-top:10px;padding-top:10px;border-top:1px solid #fcd34d;"><strong>Send your e-Transfer within 2 hours of registering, or your entry becomes invalid.</strong><br />We email your confirmation after we receive your payment, within 6 to 12 hours for e-Transfers.</div>')
            . '</td></tr></table>');
        if (!empty($d['payLink'])) {
            $pay = $row('<a href="' . $e($d['payLink']) . '" style="display:block;padding:15px 16px;text-align:center;background:#83161B;color:#ffffff;border-radius:8px;font-size:16px;font-weight:700;text-decoration:none;">' . (!empty($d['failed']) ? 'Try again: pay $' : 'Pay $') . (int)$d['amount'] . ' by card</a>'
                . '<div style="margin-top:8px;font-size:13px;line-height:1.6;color:#6b7280;text-align:center;">Or pay by e-Transfer below. Pay only once.</div>') . $pay;
        }
    }

    $facts = '';
    foreach ([
        'Date' => 'Saturday, February 27, 2027',
        'Check-in' => 'From 7:30 AM<br />Play starts 8:00 AM',
        'Tournament Location' => 'Green and Gold Gym<br />University of Regina<br />3737 Wascana Parkway<br />Regina, SK',
        'Draws' => 'Published February 20, 2027',
    ] as $k => $v) {
        $line = $facts === '' ? '' : 'border-top:1px solid #eef0f3;';
        $facts .= "<tr><td style=\"{$line}padding:10px 14px;\"><div style=\"{$label}\">$k</div><div style=\"margin-top:2px;font-size:15px;line-height:1.55;color:#111827;\">$v</div></td></tr>";
    }

    $button = static fn(string $href, string $text, string $bg, string $fg) => "<a href=\"$href\" style=\"display:block;margin:0 0 8px;padding:13px 16px;text-align:center;background:$bg;color:$fg;border-radius:8px;font-size:14px;font-weight:700;text-decoration:none;\">$text</a>";

    $small = 'Full refund minus a $5 fee if you cancel in writing before February 15, 2027. No refunds after the draws are published.';
    if ($unmatched) {
        $small = '<strong>If we cannot match you with a partner, your doubles fee is refunded in full.</strong><br />' . $small;
    }
    if ($d['splitNote'] !== '') {
        $small = $e($d['splitNote']) . '<br />' . $small;
    }
    if ($partnered) {
        $small = 'A doubles spot is held only once both partners have registered and paid. If the division fills first, incomplete pairs move to the waitlist.<br />' . $small;
    }

    return '<!doctype html><html><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width,initial-scale=1" /><style>*{box-sizing:border-box}a{word-break:break-word}</style></head>'
        . "<body style=\"margin:0;padding:0;background:#f1f5f9;{$font}\">"
        . "<div style=\"display:none;max-height:0;overflow:hidden;\">$badge: " . $e($d['reference']) . ' for ' . $e($d['player']) . '</div>'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;"><tr><td align="center" style="padding:12px 8px;">'
        . "<table role=\"presentation\" width=\"100%\" cellpadding=\"0\" cellspacing=\"0\" style=\"width:100%;max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden;{$font}\">"
        // Header with logo
        . '<tr><td align="center" style="background:#021F47;padding:22px 24px 18px;border-bottom:4px solid #DDAA40;">'
        . "<img src=\"$site/images/naa-logo-opt.png\" width=\"76\" height=\"76\" alt=\"National Athletics Academy\" style=\"display:block;margin:0 auto 10px;border:0;\" />"
        . '<div style="font-size:12px;letter-spacing:.14em;text-transform:uppercase;color:#DDAA40;font-weight:700;">National Athletics Academy</div>'
        . '<div style="margin-top:4px;font-size:21px;color:#ffffff;font-weight:800;">National Smash Open 2027</div></td></tr>'
        . "<tr><td align=\"center\" style=\"padding:16px 24px 12px;background:#ffffff;\"><img src=\"$site/images/smash-open-2027-logo-email.png\" width=\"260\" height=\"87\" alt=\"National Smash Open 2027\" style=\"display:block;width:260px;max-width:100%;height:auto;border:0;\" /></td></tr>"
        . smash_sponsor_row()
        // Status
        . "<tr><td align=\"center\" style=\"background:$tint;padding:20px 24px;\">"
        . "<div style=\"display:inline-block;padding:4px 12px;border-radius:999px;background:$colour;color:#ffffff;font-size:11px;letter-spacing:.1em;text-transform:uppercase;font-weight:700;\">$badge</div>"
        . "<div style=\"margin-top:10px;font-size:23px;font-weight:800;color:$colour;\">" . $e($headline) . '</div>'
        . '<div style="margin-top:4px;font-size:14px;color:#374151;">' . $e($sub) . '</div></td></tr>'
        // Player and reference
        . $row($box("<tr><td style=\"padding:12px 14px;\"><div style=\"{$label}\">Player</div><div style=\"margin-top:2px;font-size:17px;font-weight:700;color:#111827;\">" . $e($d['player']) . '</div></td></tr>'
            . "<tr><td style=\"border-top:1px solid #eef0f3;padding:12px 14px;\"><div style=\"{$label}\">Entry ID</div><div style=\"margin-top:2px;font-size:20px;font-weight:800;letter-spacing:.04em;color:#83161B;\">" . $e($d['reference']) . '</div></td></tr>'), '18px 16px 16px')
        . $row($title('Your events') . $box($events . $total))
        . $pay
        . $row($title('Tournament day') . $box($facts))
        . $row($button($page, 'Tournament details', '#021F47', '#ffffff')
            . $button('https://www.google.com/maps/search/?api=1&amp;query=Green+and+Gold+Gym+3737+Wascana+Parkway+Regina', 'Directions', '#DDAA40', '#021F47'))
        . $row("<div style=\"font-size:12px;line-height:1.7;color:#6b7280;border-top:1px solid #eef0f3;padding-top:14px;\">$small<br />"
            . "<a href=\"{$page}waiver/\" style=\"color:#83161B;\">Participant waiver</a> &middot; <a href=\"$site/terms/#tournaments\" style=\"color:#83161B;\">Terms</a> &middot; <a href=\"$site/privacy/#tournaments\" style=\"color:#83161B;\">Privacy</a></div>")
        // Footer
        . '<tr><td align="center" style="background:#f8fafc;border-top:1px solid #e5e7eb;padding:16px 24px;font-size:12px;line-height:1.8;color:#6b7280;">'
        . 'Questions? Reply to this email or call (306) 330-9559<br />National Athletics Academy Inc.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** Partner reminder and waitlist notice. @param array $d badge (optional), headline, greeting, intro, bullets (string[]), closing, link ('' for none), button */
function smash_reminder_html(array $d): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $bold = static fn(string $s): string => preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $e($s));
    $site = 'https://naacanada.org';
    $p = 'margin:0 0 14px;font-size:15px;line-height:1.65;color:#1f2937;word-break:break-word;';
    $bullets = '';
    foreach ($d['bullets'] as $bullet) {
        $bullets .= '<li style="margin:0 0 8px;">' . $bold($bullet) . '</li>';
    }
    $button = $d['link'] === '' ? '' : "<tr><td style=\"padding:0 20px 18px;\"><a href=\"{$e($d['link'])}\" style=\"display:block;padding:15px 16px;text-align:center;background:#83161B;color:#ffffff;border-radius:8px;font-size:15px;font-weight:700;text-decoration:none;\">{$e($d['button'])}</a></td></tr>";

    return '<!doctype html><html><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width,initial-scale=1" /><style>*{box-sizing:border-box}</style></head>'
        . "<body style=\"margin:0;padding:0;background:#f1f5f9;font-family:'Segoe UI',Helvetica,Arial,sans-serif;\">"
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;"><tr><td align="center" style="padding:12px 8px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden;">'
        . '<tr><td align="center" style="background:#021F47;padding:22px 24px 18px;border-bottom:4px solid #DDAA40;">'
        . "<img src=\"$site/images/naa-logo-opt.png\" width=\"76\" height=\"76\" alt=\"National Athletics Academy\" style=\"display:block;margin:0 auto 10px;border:0;\" />"
        . '<div style="font-size:12px;letter-spacing:.14em;text-transform:uppercase;color:#DDAA40;font-weight:700;">National Athletics Academy</div>'
        . '<div style="margin-top:4px;font-size:21px;color:#ffffff;font-weight:800;">National Smash Open 2027</div></td></tr>'
        . "<tr><td align=\"center\" style=\"padding:16px 24px 12px;background:#ffffff;\"><img src=\"$site/images/smash-open-2027-logo-email.png\" width=\"260\" height=\"87\" alt=\"National Smash Open 2027\" style=\"display:block;width:260px;max-width:100%;height:auto;border:0;\" /></td></tr>"
        . smash_sponsor_row()
        . '<tr><td align="center" style="background:#fffbeb;padding:20px 24px;">'
        . '<div style="display:inline-block;padding:4px 12px;border-radius:999px;background:#92400e;color:#ffffff;font-size:11px;letter-spacing:.1em;text-transform:uppercase;font-weight:700;">' . $e($d['badge'] ?? 'Partner registration pending') . '</div>'
        . '<div style="margin-top:10px;font-size:20px;line-height:1.4;font-weight:800;color:#021F47;">' . $e($d['headline']) . '</div></td></tr>'
        . "<tr><td style=\"padding:18px 20px 4px;\"><p style=\"$p\">{$e($d['greeting'])}</p><p style=\"$p\">" . nl2br($bold($d['intro'])) . '</p>'
        . ($bullets === '' ? '' : "<ul style=\"margin:0 0 14px;padding-left:20px;font-size:15px;line-height:1.65;color:#1f2937;\">$bullets</ul>")
        . '</td></tr>'
        . $button
        . '<tr><td style="padding:0 20px 18px;font-size:14px;line-height:1.65;color:#374151;"><strong>Event Date: Saturday, February 27, 2027</strong><br />Tournament Location: Green and Gold Gym, University of Regina</td></tr>'
        . '<tr><td align="center" style="background:#f8fafc;border-top:1px solid #e5e7eb;padding:16px 24px;font-size:12px;line-height:1.8;color:#6b7280;">'
        . str_replace('info@naacanada.org', '<a href="mailto:info@naacanada.org" style="color:#0b4aa2;">info@naacanada.org</a>', $e($d['closing']))
        . '<br />National Athletics Academy Inc.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** "You are both registered" email. @param array $d reference, player, partner, event */
function smash_pair_html(array $d): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $site = 'https://naacanada.org';
    $label = 'font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:#6b7280;font-weight:700;';
    $box = static function (array $items) use ($label): string {
        $rows = '';
        foreach ($items as $name => $value) {
            $line = $rows === '' ? '' : 'border-top:1px solid #eef0f3;';
            $rows .= "<tr><td style=\"{$line}padding:10px 14px;\"><div style=\"{$label}\">$name</div><div style=\"margin-top:2px;font-size:15px;line-height:1.55;color:#111827;\">$value</div></td></tr>";
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;border:1px solid #e5e7eb;border-radius:10px;border-collapse:separate;">' . $rows . '</table>';
    };

    return '<!doctype html><html><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width,initial-scale=1" /><style>*{box-sizing:border-box}</style></head>'
        . "<body style=\"margin:0;padding:0;background:#f1f5f9;font-family:'Segoe UI',Helvetica,Arial,sans-serif;\">"
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;"><tr><td align="center" style="padding:12px 8px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden;">'
        . '<tr><td align="center" style="background:#021F47;padding:22px 24px 18px;border-bottom:4px solid #DDAA40;">'
        . "<img src=\"$site/images/naa-logo-opt.png\" width=\"76\" height=\"76\" alt=\"National Athletics Academy\" style=\"display:block;margin:0 auto 10px;border:0;\" />"
        . '<div style="font-size:12px;letter-spacing:.14em;text-transform:uppercase;color:#DDAA40;font-weight:700;">National Athletics Academy</div>'
        . '<div style="margin-top:4px;font-size:21px;color:#ffffff;font-weight:800;">National Smash Open 2027</div></td></tr>'
        . "<tr><td align=\"center\" style=\"padding:16px 24px 12px;background:#ffffff;\"><img src=\"$site/images/smash-open-2027-logo-email.png\" width=\"260\" height=\"87\" alt=\"National Smash Open 2027\" style=\"display:block;width:260px;max-width:100%;height:auto;border:0;\" /></td></tr>"
        . smash_sponsor_row()
        . '<tr><td align="center" style="background:#ecfdf3;padding:20px 24px;">'
        . '<div style="display:inline-block;padding:4px 12px;border-radius:999px;background:#166534;color:#ffffff;font-size:11px;letter-spacing:.1em;text-transform:uppercase;font-weight:700;">Doubles pair confirmed</div>'
        . '<div style="margin-top:10px;font-size:19px;line-height:1.45;font-weight:800;color:#166534;">' . $e($d['player']) . ' and ' . $e($d['partner']) . ' are successfully registered for ' . $e($d['event']) . '</div></td></tr>'
        . '<tr><td style="padding:18px 16px 16px;">' . $box([
            'Event' => '<strong>' . $e($d['event']) . '</strong>', 'Player' => $e($d['player']), 'Partner' => $e($d['partner']),
            'Payment' => 'Received from both players', 'Your Entry ID' => '<strong>' . $e($d['reference']) . '</strong>',
        ]) . '</td></tr>'
        . '<tr><td style="padding:0 16px 16px;">' . $box([
            'Date' => 'Saturday, February 27, 2027', 'Check-in' => 'From 7:30 AM',
            'Tournament Location' => 'Green and Gold Gym<br />University of Regina<br />3737 Wascana Parkway, Regina, SK',
            'Draws' => 'Published February 20, 2027',
        ]) . '</td></tr>'
        . '<tr><td align="center" style="background:#f8fafc;border-top:1px solid #e5e7eb;padding:16px 24px;font-size:12px;line-height:1.8;color:#6b7280;">'
        . 'Questions? info@naacanada.org or (306) 330-9559<br />National Athletics Academy Inc.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** @param array $d player, partner, event, fee (dollars), guardian ('' for an adult), phone, email, link */
function smash_invite_html(array $d): string
{
    $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $site = 'https://naacanada.org';
    $label = 'font-size:11px;letter-spacing:.1em;text-transform:uppercase;color:#6b7280;font-weight:700;';
    $row = static fn(string $html) => "<tr><td style=\"padding:0 16px 16px;\">$html</td></tr>";
    $box = static function (array $items) use ($label): string {
        $rows = '';
        foreach ($items as $name => $value) {
            $line = $rows === '' ? '' : 'border-top:1px solid #eef0f3;';
            $rows .= "<tr><td style=\"{$line}padding:10px 14px;\"><div style=\"{$label}\">$name</div><div style=\"margin-top:2px;font-size:15px;line-height:1.55;color:#111827;word-break:break-word;\">$value</div></td></tr>";
        }
        return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;border:1px solid #e5e7eb;border-radius:10px;border-collapse:separate;">' . $rows . '</table>';
    };
    $title = static fn(string $text) => "<div style=\"{$label}margin-bottom:8px;padding-left:15px;\">$text</div>";

    $who = ['Player' => $e($d['player'])];
    if ($d['guardian'] !== '') {
        $who['Parent or guardian'] = $e($d['guardian']);
    }
    $who['Phone'] = '<a href="tel:' . $e(preg_replace('/[^\d+]/', '', $d['phone'])) . '" style="color:#0b4aa2;">' . $e($d['phone']) . '</a>';
    $who['Email'] = '<a href="mailto:' . $e($d['email']) . '" style="color:#0b4aa2;">' . $e($d['email']) . '</a>';

    return '<!doctype html><html><head><meta charset="utf-8" /><meta name="viewport" content="width=device-width,initial-scale=1" /><style>*{box-sizing:border-box}</style></head>'
        . "<body style=\"margin:0;padding:0;background:#f1f5f9;font-family:'Segoe UI',Helvetica,Arial,sans-serif;\">"
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f5f9;"><tr><td align="center" style="padding:12px 8px;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;max-width:560px;background:#ffffff;border-radius:14px;overflow:hidden;">'
        . '<tr><td align="center" style="background:#021F47;padding:22px 24px 18px;border-bottom:4px solid #DDAA40;">'
        . "<img src=\"$site/images/naa-logo-opt.png\" width=\"76\" height=\"76\" alt=\"National Athletics Academy\" style=\"display:block;margin:0 auto 10px;border:0;\" />"
        . '<div style="font-size:12px;letter-spacing:.14em;text-transform:uppercase;color:#DDAA40;font-weight:700;">National Athletics Academy</div>'
        . '<div style="margin-top:4px;font-size:21px;color:#ffffff;font-weight:800;">National Smash Open 2027</div></td></tr>'
        . "<tr><td align=\"center\" style=\"padding:16px 24px 12px;background:#ffffff;\"><img src=\"$site/images/smash-open-2027-logo-email.png\" width=\"260\" height=\"87\" alt=\"National Smash Open 2027\" style=\"display:block;width:260px;max-width:100%;height:auto;border:0;\" /></td></tr>"
        . smash_sponsor_row()
        . '<tr><td align="center" style="background:#eff6ff;padding:20px 24px;">'
        . '<div style="display:inline-block;padding:4px 12px;border-radius:999px;background:#1e3a8a;color:#ffffff;font-size:11px;letter-spacing:.1em;text-transform:uppercase;font-weight:700;">Doubles invitation</div>'
        . '<div style="margin-top:10px;font-size:19px;line-height:1.4;font-weight:800;color:#021F47;">' . $e($d['player']) . ' named ' . $e($d['partner']) . ' as their partner</div></td></tr>'
        . '<tr><td style="padding:18px 16px 16px;">' . $box([
            'Event' => $e($d['event']),
            'Doubles fee' => '$' . (2 * (int)$d['fee']) . ' CAD per pair, split equally between the two players',
            'Your share' => '<strong>$' . (int)$d['fee'] . ' CAD</strong>',
        ]) . '</td></tr>'
        . $row($title('Who invited you') . $box($who))
        . $row("<a href=\"{$e($d['link'])}\" style=\"display:block;padding:15px 16px;text-align:center;background:#83161B;color:#ffffff;border-radius:8px;font-size:15px;font-weight:700;text-decoration:none;\">" . ($d['guardian'] !== '' ? 'Complete entry, sign waiver and pay' : 'Complete entry and pay') . "</a>"
            . '<div style="margin-top:8px;font-size:13px;line-height:1.6;color:#374151;text-align:center;">' . ($d['guardian'] !== '' ? 'A parent or guardian signs for a player under 18. ' : '') . 'You can also add a singles event on the same form.</div>'
            . '<div style="margin-top:8px;font-size:13px;line-height:1.6;color:#6b7280;text-align:center;">Spots are limited. A pair is confirmed only once both players have registered and paid, and incomplete pairs cannot be guaranteed a place. Please register as soon as possible.</div>')
        . $row($title('Tournament day') . $box(['Date' => 'Saturday, February 27, 2027', 'Tournament Location' => 'Green and Gold Gym<br />University of Regina<br />3737 Wascana Parkway, Regina, SK']))
        . $row("<div style=\"font-size:12px;line-height:1.7;color:#6b7280;border-top:1px solid #eef0f3;padding-top:14px;\">If you do not know this player or do not want to take part, ignore this email. Nothing is entered for you.<br />"
            . "<a href=\"$site/programs/tournaments/badminton/national-smash-open-2027/waiver/\" style=\"color:#83161B;\">Participant waiver</a> &middot; <a href=\"$site/privacy/#tournaments\" style=\"color:#83161B;\">Privacy</a></div>")
        . '<tr><td align="center" style="background:#f8fafc;border-top:1px solid #e5e7eb;padding:16px 24px;font-size:12px;line-height:1.8;color:#6b7280;">'
        . 'Questions? info@naacanada.org or (306) 330-9559<br />National Athletics Academy Inc.</td></tr>'
        . '</table></td></tr></table></body></html>';
}
