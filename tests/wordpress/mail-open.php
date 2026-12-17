<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

// The sender "wordpress@localhost" is no valid address, and WordPress would stop with an error.
add_filter('wp_mail_from', static fn(): string => 'site@team.example');

use PHPMailer\PHPMailer\PHPMailer;

// Runs while mail is open: only addresses of @team.example are allowed.
$label = $args[0] ?? 'core';
clear_mailpit();
$file = wp_tempnam('attachment');
file_put_contents($file, 'content');

$recipients = static function (): array {
    sleep(1);
    $all = [];
    foreach (mailpit()['messages'] as $message) {
        foreach (['To', 'Cc', 'Bcc'] as $field) {
            foreach ($message[$field] ?? [] as $person) {
                $all[] = strtolower($person['Address']);
            }
        }
    }
    sort($all);

    return $all;
};

$result = wp_mail(
    'Inside <Inside@Team.Example>, outside@example.invalid',
    "$label mixed",
    'Text',
    ['Cc: copy@team.example, copy@example.invalid', 'Bcc: blind@example.invalid', 'Bcc: blind@team.example'],
    [$file]
);
$last = log_entries('mail')[0] ?? [];
ok("$label: open, the caller gets true", $result === true);
ok(
    "$label: open, only allowed addresses get the mail",
    $recipients() === ['blind@team.example', 'copy@team.example', 'inside@team.example'],
    $recipients()
);
ok("$label: open, the log shows all and the allowed ones", count($last['to']) === 6 && count($last['sent_to']) === 3, $last);
ok("$label: open, the attachment is sent", (mailpit()['messages'][0]['Attachments'] ?? 0) === 1);

clear_mailpit();
foreach (
    [
        'outside@example.invalid',
        'x@team.example.example.invalid',
        'x@sub.team.example',
        'x@notteam.example',
        '"a@team.example" <x@example.invalid>',
        'a@team.example@example.invalid',
    ] as $address
) {
    wp_mail($address, "$label refused", 'Text');
}
ok("$label: open, look-alike addresses get nothing", $recipients() === [], $recipients());

// A header that only the mail program reads.
$add = static function (PHPMailer $mailer): void {
    $mailer->addCustomHeader('Bcc', 'hidden@example.invalid');
    $mailer->addCC('late@example.invalid');
};
add_action('phpmailer_init', $add, PHP_INT_MAX);
wp_mail('inside@team.example', "$label late recipient", 'Text');
ok("$label: open, a late recipient gets nothing", $recipients() === ['inside@team.example'], $recipients());
remove_action('phpmailer_init', $add, PHP_INT_MAX);

clear_mailpit();
foreach (['mail', 'smtp'] as $transport) {
    $mailer = new PHPMailer(true);
    $mailer->setFrom('site@team.example');
    $mailer->addAddress('inside@team.example');
    $mailer->addBCC('own@example.invalid');
    $mailer->Subject = 'own';
    $mailer->Body = 'Text';
    if ($transport === 'smtp') {
        $mailer->isSMTP();
        $mailer->Host = 'localhost';
        $mailer->Port = 1025;
        $mailer->SMTPAutoTLS = false;
    }

    try {
        $mailer->send();
    } catch (Throwable) {
    }
    ok("own PHPMailer, $transport: open, a mail with a wrong recipient is not sent", $recipients() === [], $recipients());
}
