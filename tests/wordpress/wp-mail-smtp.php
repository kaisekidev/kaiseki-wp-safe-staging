<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

// WP Mail SMTP with a queue from a copied database, its test mail, and a mailer that uses an API.
use WPMailSMTP\Queue\Queue;

$isOpen = ($args[0] ?? '') === 'open';
$state = $isOpen ? 'open' : 'closed';
global $wpdb, $wp_filter;
clear_mailpit();
(new WPMailSMTP\Queue\Migration())->init();
(new WPMailSMTP\Tasks\Meta())->create_table();
update_option(ActionScheduler_DataController::STATUS_FLAG, 'complete');
$queue = wp_mail_smtp()->get_queue();
ok('the queue table exists', $queue->is_valid_db());
$wpdb->query('TRUNCATE ' . Queue::get_table_name());

// Put two mails into the queue as production does it: without the hooks of Safe Staging.
$kept = $wp_filter;
$wp_filter = array_map(static fn(WP_Hook $hook): WP_Hook => clone $hook, $wp_filter);
remove_all_filters('pre_wp_mail');
remove_all_filters('wp_mail_charset');
remove_all_actions('phpmailer_init');
wp_mail_smtp()->get_processor()->hooks();
add_filter('wp_mail_smtp_mail_catcher_send_enqueue_email', '__return_true');
wp_mail(['inside@team.example', 'outside@example.invalid'], 'queued on production', 'Text', ['Bcc: blind@example.invalid']);
wp_mail('outside@example.invalid', 'queued on production 2', 'Text');
$wp_filter = $kept;
ok('two mails are in the queue', $queue->count_queued_emails() === 2, $queue->count_queued_emails());

// Run the queue as its scheduled job does it.
$queue->process();
$actions = as_get_scheduled_actions(['hook' => 'wp_mail_smtp_send_enqueued_email', 'status' => 'pending', 'per_page' => 10]);
ok('the queue made two jobs', count($actions) === 2, array_unique(array_map(
    static fn(ActionScheduler_Action $action): string => $action->get_hook(),
    as_get_scheduled_actions(['status' => 'pending', 'per_page' => 50])
)));
foreach ($actions as $id => $action) {
    ActionScheduler::runner()->process_action($id, 'Test');
}
sleep(1);
$sent = [];
foreach (mailpit()['messages'] as $message) {
    foreach ([...($message['To'] ?? []), ...($message['Cc'] ?? []), ...($message['Bcc'] ?? [])] as $person) {
        $sent[] = $person['Address'];
    }
}
ok(
    "queue, $state: " . ($isOpen ? 'only the allowed address gets the mail' : 'nothing is sent'),
    $sent === ($isOpen ? ['inside@team.example'] : []),
    $sent
);
$logged = array_slice(array_column(log_entries('mail'), 'subject'), 0, 4);
ok("queue, $state: the mails are in the log", array_slice($logged, 0, 2) === ['queued on production 2', 'queued on production'], $logged);

clear_mailpit();
wp_mail(
    'outside@example.invalid',
    'test mail of the plugin',
    'Text',
    ['X-Mailer-Type:WPMailSMTP/Admin/Test']
);
sleep(1);
ok("test mail of the plugin, $state: nothing is sent", mailpit()['messages'] === []);

// A mailer with an API. The last filter answers instead of the real server.
$options = new WPMailSMTP\Options();
$stored = get_option('wp_mail_smtp');
$options->set(['mail' => ['mailer' => 'smtp2go'], 'smtp2go' => ['api_key' => 'fake']], false, false);
$requests = [];
add_filter('pre_http_request', static function (mixed $answer, array $arguments, string $url) use (&$requests): mixed {
    if ($answer === false) {
        $requests[] = $url . ' ' . (is_string($arguments['body']) ? $arguments['body'] : json_encode($arguments['body']));

        return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => '{"data":{"succeeded":1}}', 'headers' => [], 'cookies' => [], 'filename' => null];
    }

    return $answer;
}, PHP_INT_MAX, 3);
wp_mail(['inside@team.example', 'outside@example.invalid'], 'by the API', 'Text');
if ($isOpen) {
    ok('API mailer, open: one request goes out', count($requests) === 1, $requests);
    ok('API mailer, open: without the outside address', !str_contains($requests[0] ?? '', 'outside'), $requests);
} else {
    ok('API mailer, closed: no request goes out', $requests === [], $requests);
}
$requests = [];
wp_remote_post('https://api.smtp2go.com/v3/email/send', ['body' => 'directly']);
ok("API of the mail service, $state: a direct call is blocked", $requests === [], $requests);
update_option('wp_mail_smtp', $stored);
