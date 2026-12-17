<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

global $wpdb;
$table = $wpdb->prefix . 'safe_staging_log';
$count = static fn(): int => (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));

$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
wp_mail('a@example.invalid', 'zqxsubject', 'zqxtext');
ok('the first entry makes the table', $count() === 1);
$wpdb->query($wpdb->prepare('UPDATE %i SET logged_at = logged_at - 4 * 86400', $table));
delete_option('safe_staging_cleaned');
shell_exec('wp eval ""');
ok('a request of the next day removes old entries, without cron', $count() === 0, $count());
for ($i = 0; $i < 210; ++$i) {
    wp_mail('a@example.invalid', 'zqxsubject', 'zqxtext');
}
ok('the list has a largest number', $count() === 200, $count());

ok('the search does not find a caught mail', (new WP_Query(['s' => 'zqxsubject', 'post_type' => 'any']))->posts === []);
$export = (string)shell_exec('wp export --stdout 2>/dev/null');
ok('the export has no caught mail', $export !== '' && !str_contains($export, 'zqxsubject'));
$wpdb->query($wpdb->prepare('DELETE FROM %i', $table));
