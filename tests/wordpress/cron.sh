#!/usr/bin/env bash
# Checks cron and Action Scheduler. Needs WP Crontrol and a plugin with Action Scheduler.
#   bash cron.sh URL-OF-WP-CRON [curl options for the host]
url=$1; shift
ran=/tmp/safe-staging-ran
ok() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FAIL  $1 – expected '$2', saw '$3'"; fi; }
ran() { sort "$ran" | uniq -c | awk '{print $2"x"$1}' | paste -sd' '; : > "$ran"; }
call() { curl -ks -m 20 -o /dev/null -w '%{http_code}' "$@"; }

# A small plugin that writes down which job ran.
plugin=$(wp eval 'echo WPMU_PLUGIN_DIR;')/zz-safe-staging-test.php
cat > "$plugin" <<'PHP'
<?php
add_filter('cron_schedules', static fn($all) => $all + ['safe_staging_test' => ['interval' => 600, 'display' => 'Test']]);
foreach (['repeated', 'single', 'as_repeated', 'as_single', 'as_async', 'new'] as $name) {
    add_action('safe_staging_test_' . $name, static function () use ($name) {
        file_put_contents('/tmp/safe-staging-ran', $name . PHP_EOL, FILE_APPEND);
    });
}
PHP
chmod 644 "$plugin"
: > "$ran"; chmod 666 "$ran"
jobs='
foreach (["repeated", "single", "new"] as $n) { wp_unschedule_hook("safe_staging_test_" . $n); }
foreach (["as_repeated", "as_single", "as_async"] as $n) { as_unschedule_all_actions("safe_staging_test_" . $n); }
wp_schedule_event(time() - 100000, "safe_staging_test", "safe_staging_test_repeated");
wp_schedule_single_event(time() - 100000, "safe_staging_test_single");
as_schedule_recurring_action(time() - 100000, 600, "safe_staging_test_as_repeated");
as_schedule_single_action(time() - 100000, "safe_staging_test_as_single");
as_enqueue_async_action("safe_staging_test_as_async");'

wp staging close all >/dev/null
wp eval "$jobs"

call "$@" "$url" >/dev/null; sleep 2
ok "closed: wp-cron.php runs nothing" "" "$(ran)"
call "$@" "$url?doing_wp_cron=1&safe_staging_run=1" >/dev/null; sleep 1
ok "closed: a wrong signature runs nothing" "" "$(ran)"
wp cron event run --due-now >/dev/null 2>&1; code=$?
ok "closed: wp cron event run --due-now runs nothing" "" "$(ran)"
ok "… and is no error" 0 $code
wp cron event run --all >/dev/null 2>&1
ok "closed: wp cron event run --all runs nothing" "" "$(ran)"
wp action-scheduler run >/dev/null 2>&1; code=$?
ok "closed: wp action-scheduler run runs nothing" "" "$(ran)"
ok "… and is no error" 0 $code
wp eval 'do_action("action_scheduler_run_queue", "Test");' ; ok "closed: the queue runner runs nothing" "" "$(ran)"
wp eval 'ActionScheduler::runner()->run();' ; ok "closed: … also when it is called directly" "" "$(ran)"
wp eval 'spawn_cron();'; sleep 2; ok "closed: spawn_cron() runs nothing" "" "$(ran)"
wp eval 'define("ALTERNATE_WP_CRON", true); wp_cron(); _wp_cron();' >/dev/null 2>&1; ok "closed: ALTERNATE_WP_CRON runs nothing" "" "$(ran)"

wp cron event run safe_staging_test_single >/dev/null 2>&1
ok "closed: one named job runs by hand" "singlex1" "$(ran)"
id=$(wp eval 'echo as_get_scheduled_actions(["hook" => "safe_staging_test_as_single", "status" => "pending"], "ids")[0];')
wp action-scheduler action run "$id" >/dev/null 2>&1
ok "closed: one named action runs by hand" "as_singlex1" "$(ran)"

wp eval "$jobs"; : > "$ran"
wp staging allow cron --for=30m
call "$@" "$url" >/dev/null; sleep 2
wp cron event run --due-now >/dev/null 2>&1
wp action-scheduler run >/dev/null 2>&1
ok "open: no job from before runs" "" "$(ran)"
wp eval '
$next = wp_next_scheduled("safe_staging_test_repeated") - time();
echo ($next > 0 && $next <= 600 ? "ok   " : "FAIL "), " open: a repeated job moved to its next time ($next s)\n";
$next = wp_next_scheduled("safe_staging_test_single") - time();
echo ($next > 300000000 ? "ok   " : "FAIL "), " open: a single job is on hold ($next s)\n";
foreach (["as_repeated" => [1, 600], "as_single" => [300000000, PHP_INT_MAX], "as_async" => [300000000, PHP_INT_MAX]] as $name => [$min, $max]) {
    $next = as_next_scheduled_action("safe_staging_test_" . $name);
    $ids = as_get_scheduled_actions(["hook" => "safe_staging_test_" . $name, "status" => "pending"], "ids");
    global $wpdb;
    $date = $wpdb->get_var($wpdb->prepare("SELECT UNIX_TIMESTAMP(scheduled_date_gmt) - UNIX_TIMESTAMP(UTC_TIMESTAMP()) FROM {$wpdb->prefix}actionscheduler_actions WHERE action_id = %d", end($ids)));
    echo (count($ids) === 1 && $date >= $min && $date <= $max ? "ok   " : "FAIL "), " open: action $name waits (", count($ids), " × $date s)\n";
}'
# In one process, so that no other one runs the new jobs before this check sees them.
ok "open: opening again leaves new jobs alone" "1 1" "$(wp eval '
global $wpdb;
wp_schedule_single_event(time() - 1, "safe_staging_test_new"); as_schedule_single_action(time() - 1, "safe_staging_test_new");
WP_CLI::runcommand("staging allow cron --quiet", ["launch" => false]);
$action = $wpdb->get_var("SELECT scheduled_date_gmt <= UTC_TIMESTAMP() FROM {$wpdb->prefix}actionscheduler_actions WHERE hook = \"safe_staging_test_new\" AND status = \"pending\"");
echo (int)(wp_next_scheduled("safe_staging_test_new") <= time()), " ", (int)$action;
wp_unschedule_hook("safe_staging_test_new"); as_unschedule_all_actions("safe_staging_test_new");' | tail -1)"
# WordPress starts cron at most once a minute, also from WP-CLI. Take over that start.
wp eval 'delete_transient("doing_cron"); wp_schedule_single_event(time() - 1, "safe_staging_test_new");'
call "$@" "$url?doing_wp_cron=$(wp eval 'echo get_transient("doing_cron");')" >/dev/null; sleep 2
ok "open: a new job runs" "newx1" "$(ran)"
wp eval 'as_enqueue_async_action("safe_staging_test_new");'
wp action-scheduler run >/dev/null 2>&1
ok "open: a new action runs" "newx1" "$(ran)"
wp staging status | tail -1
wp cron event run safe_staging_test_single >/dev/null 2>&1
ok "a job on hold runs by hand" "singlex1" "$(ran)"

wp staging close all >/dev/null
wp eval 'foreach (["repeated", "single", "new"] as $n) { wp_unschedule_hook("safe_staging_test_" . $n); }
foreach (["as_repeated", "as_single", "as_async", "new"] as $n) { as_unschedule_all_actions("safe_staging_test_" . $n); }'
rm -f "$plugin" "$ran"
