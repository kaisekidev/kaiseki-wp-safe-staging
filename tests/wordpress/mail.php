<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

// The sender "wordpress@localhost" is no valid address, and WordPress would stop with an error.
add_filter('wp_mail_from', static fn(): string => 'site@team.example');

use PHPMailer\PHPMailer\PHPMailer;

const INSIDE = 'inside@team.example';
const OUTSIDE = 'outside@example.invalid';

$label = $args[0] ?? 'core';
clear_mailpit();
shell_exec('wp staging close all');

// ---- closed
$result = wp_mail([INSIDE, OUTSIDE], "$label closed", 'Text', ['Cc: Copy <copy@example.invalid>', 'Bcc: blind@team.example']);
$last = log_entries('mail')[0] ?? [];
ok("$label: closed, the caller gets true", $result === true, $result);
ok("$label: closed, nothing is sent", count(mailpit()['messages']) === 0, count(mailpit()['messages']));
ok("$label: closed, the log has all recipients", count($last['to'] ?? []) === 4 && $last['sent_to'] === [], $last);

$late = static fn(): mixed => null;
add_filter('pre_wp_mail', $late, PHP_INT_MAX);
wp_mail(OUTSIDE, "$label late filter", 'Text');
remove_filter('pre_wp_mail', $late, PHP_INT_MAX);
ok("$label: a later pre_wp_mail filter does not send", count(mailpit()['messages']) === 0);
ok("$label: … and the mail is in the log", (log_entries('mail')[0]['subject'] ?? '') === "$label late filter");

$before = count(log_entries('mail'));
global $wp_filter;
$kept = $wp_filter;
remove_all_filters('pre_wp_mail');
remove_all_filters('wp_mail_succeeded');
$result = wp_mail(OUTSIDE, "$label without first line", 'Text');
ok("$label: without the first line nothing is sent", count(mailpit()['messages']) === 0);
ok("$label: … the caller gets true", $result === true, $result);
ok("$label: … the mail is in the log once", count(log_entries('mail')) === $before + 1);

remove_all_filters('phpmailer_init');
remove_all_filters('wp_mail_charset');
$result = wp_mail(OUTSIDE, "$label without hooks", 'Text');
ok("$label: without any hook nothing is sent", count(mailpit()['messages']) === 0, mailpit()['messages']);
$wp_filter = $kept;

// ---- a PHPMailer object that a plugin made itself
require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
$own = static function (string $transport, array $recipients, string $header = ''): bool {
    $mailer = new PHPMailer(true);
    $mailer->setFrom('site@team.example');
    foreach ($recipients as $recipient) {
        $mailer->addAddress($recipient);
    }
    if ($header !== '') {
        $mailer->addCustomHeader($header);
    }
    $mailer->Subject = 'own ' . $transport;
    $mailer->Body = 'Text';
    if ($transport === 'smtp') {
        $mailer->isSMTP();
        $mailer->Host = 'localhost';
        $mailer->Port = 1025;
        $mailer->SMTPAutoTLS = false;
        $mailer->Timeout = 5;
    }
    if ($transport === 'sendmail') {
        $mailer->isSendmail();
    }

    try {
        return $mailer->send();
    } catch (Throwable) {
        return false;
    }
};
foreach (['mail', 'smtp', 'sendmail'] as $transport) {
    $own($transport, [INSIDE]);
    ok("own PHPMailer, $transport: closed, nothing is sent", count(mailpit()['messages']) === 0);
}
$blocked = array_column(log_entries('request'), 'method');
ok('own PHPMailer, smtp: the stopped connection is in the log', in_array('SMTP', $blocked, true), $blocked);
