<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use ActionScheduler;
use ActionScheduler_ActionFactory;
use ActionScheduler_Store;
use WP_CLI;
use wpdb;

use function _get_cron_array;
use function _set_cron_array;
use function add_action;
use function add_filter;
use function add_query_arg;
use function array_filter;
use function array_slice;
use function array_values;
use function class_exists;
use function count;
use function current_user_can;
use function defined;
use function gmdate;
use function hash_equals;
use function implode;
use function is_admin;
use function is_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function ksort;
use function time;
use function wp_cache_delete;
use function wp_date;
use function wp_doing_cron;
use function wp_get_schedules;

use const PHP_INT_MAX;

/**
 * Stops everything that runs waiting jobs: WP-Cron and Action Scheduler.
 *
 * One named job can always run by hand. When cron opens, jobs from before do not run all at once:
 * a repeated job moves to its next time, a single job is put on hold, ten years ahead.
 *
 * @phpstan-type Job array{hook: string, time: int, source: string}
 */
final class CronGuard
{
    private const HOLD = 10 * YEAR_IN_SECONDS;
    public const RUN_ONE = 'safe_staging_run';

    private int $putOnHold = 0;

    public function __construct(private readonly wpdb $database, private readonly Openings $openings)
    {
    }

    public function register(): void
    {
        add_filter('pre_get_ready_cron_jobs', $this->readyJobs(...), PHP_INT_MAX);
        add_filter('cron_request', $this->signRunOne(...), PHP_INT_MAX);
        add_filter('action_scheduler_queue_runner_concurrent_batches', $this->batches(...), PHP_INT_MAX);
        add_filter('action_scheduler_allow_async_request_runner', $this->allowAsync(...), PHP_INT_MAX);
        add_action('safe_staging_before_cron_opens', $this->settle(...));

        if (defined('WP_CLI') && WP_CLI === true) {
            WP_CLI::add_hook('before_run_command', $this->stopCommand(...));
        }
    }

    /**
     * How many single jobs went on hold when cron opened in this request.
     */
    public function putOnHold(): int
    {
        return $this->putOnHold;
    }

    /**
     * Jobs that wait although their time is over, and jobs on hold.
     *
     * @return array{overdue: list<Job>, held: list<Job>}
     */
    public function waitingJobs(): array
    {
        $jobs = [];
        foreach (self::events() as $event) {
            $jobs[] = ['hook' => $event['hook'], 'time' => $event['time'], 'source' => 'WP-Cron'];
        }
        if ($this->hasActionScheduler()) {
            $actions = $this->database->get_results((string)$this->database->prepare(
                'SELECT hook, UNIX_TIMESTAMP(scheduled_date_gmt) AS time FROM %i
                WHERE status = %s AND (scheduled_date_gmt <= UTC_TIMESTAMP() OR scheduled_date_gmt > %s) LIMIT 1000',
                $this->actionsTable(),
                ActionScheduler_Store::STATUS_PENDING,
                gmdate('Y-m-d H:i:s', time() + self::HOLD / 2)
            ), ARRAY_A);
            foreach (is_array($actions) ? $actions : [] as $action) {
                $action = array_filter((array)$action, is_string(...));
                $jobs[] = [
                    'hook' => $action['hook'] ?? '',
                    'time' => (int)($action['time'] ?? 0),
                    'source' => 'Action Scheduler',
                ];
            }
        }

        return [
            'overdue' => array_values(array_filter($jobs, static fn(array $job): bool => $job['time'] <= time())),
            'held' => array_values(array_filter(
                $jobs,
                static fn(array $job): bool => $job['time'] > time() + self::HOLD / 2
            )),
        ];
    }

    /**
     * An empty list stops the start by a page load, ALTERNATE_WP_CRON and wp-cron.php itself.
     *
     * @param mixed $jobs
     */
    private function readyJobs(mixed $jobs): mixed
    {
        if ($this->openings->isOpen(Openings::CRON)) {
            return $jobs;
        }
        // "Run now" in WP Crontrol puts a copy of the job at the time "1" and starts wp-cron.php.
        $runNow = $this->isRunOne() ? _get_cron_array()[1] ?? [] : [];

        return $runNow === [] ? [] : [1 => $runNow];
    }

    private function isRunOne(): bool
    {
        $signature = $_GET[self::RUN_ONE] ?? null;
        $key = $_GET['doing_wp_cron'] ?? null;
        if (wp_doing_cron() && is_string($signature) && is_string($key)) {
            return $this->openings->canOpen()
                && hash_equals($this->openings->sign(self::RUN_ONE . $key), $signature);
        }

        // WP Crontrol has checked its nonce before it asks for the jobs.
        return is_admin() && ($_GET['crontrol_action'] ?? null) === 'run-cron' && current_user_can('manage_options');
    }

    private function signRunOne(mixed $request): mixed
    {
        if (
            !is_array($request) || !is_string($request['url'] ?? null) || !is_scalar($request['key'] ?? null)
            || $this->openings->isOpen(Openings::CRON) || !$this->isRunOne()
        ) {
            return $request;
        }
        $request['url'] = add_query_arg(
            self::RUN_ONE,
            $this->openings->sign(self::RUN_ONE . $request['key']),
            $request['url']
        );

        return $request;
    }

    private function batches(mixed $batches): mixed
    {
        return $this->openings->isOpen(Openings::CRON) ? $batches : 0;
    }

    private function allowAsync(mixed $isAllowed): mixed
    {
        return $this->openings->isOpen(Openings::CRON) ? $isAllowed : false;
    }

    /**
     * These commands read the list of jobs themselves, so no filter reaches them. They end without
     * an error: a server that calls them each minute has done nothing wrong.
     *
     * @param list<string>         $arguments
     * @param array<string, mixed> $options
     */
    private function stopCommand(array $arguments, array $options): void
    {
        if ($this->openings->isOpen(Openings::CRON)) {
            return;
        }
        $command = implode(' ', array_slice($arguments, 0, 3));
        $runsAllJobs = $command === 'cron event run'
            && (($options['all'] ?? false) !== false
                || (($options['due-now'] ?? false) !== false && count($arguments) === 3));
        $runsQueue = array_slice($arguments, 0, 2) === ['action-scheduler', 'run'];
        if (!$runsAllJobs && !$runsQueue) {
            return;
        }
        WP_CLI::warning(
            'Nothing ran: cron is closed on this protected site. Open it with "wp staging allow cron", or run one job with '
            . ($runsQueue ? '"wp action-scheduler action run ID".' : '"wp cron event run HOOK".')
        );
        WP_CLI::halt(0);
    }

    /**
     * @param int $now jobs that are due at this time are old
     */
    private function settle(int $now): void
    {
        // After an import, an object cache can still have the jobs from before.
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('cron', 'options');
        $schedules = wp_get_schedules();
        $jobs = [];
        $this->putOnHold = 0;
        foreach (self::events() as ['time' => $time, 'hook' => $hook, 'key' => $key, 'event' => $event]) {
            if ($time > $now) {
                $jobs[$time][$hook][$key] = $event;

                continue;
            }
            $schedule = is_string($event['schedule'] ?? null) ? $event['schedule'] : '';
            $interval = $schedules[$schedule]['interval'] ?? $event['interval'] ?? 0;
            $interval = is_numeric($interval) ? (int)$interval : 0;
            $next = $interval > 0 ? $now + $interval - ($now - $time) % $interval : $now + self::HOLD;
            $this->putOnHold += $interval > 0 ? 0 : 1;
            $jobs[$next][$hook][$key] ??= $event;
        }
        ksort($jobs);
        _set_cron_array($jobs);

        if ($this->hasActionScheduler()) {
            $this->settleActions($now);
        }
    }

    private function settleActions(int $now): void
    {
        $overdue = 'status = %s AND claim_id = 0 AND scheduled_date_gmt <= %s';
        $due = gmdate('Y-m-d H:i:s', $now);
        $repeated = $this->database->get_col((string)$this->database->prepare(
            'SELECT action_id FROM %i WHERE ' . $overdue . ' AND schedule NOT LIKE %s AND schedule NOT LIKE %s',
            $this->actionsTable(),
            ActionScheduler_Store::STATUS_PENDING,
            $due,
            '%SimpleSchedule%',
            '%NullSchedule%'
        ));
        $store = ActionScheduler_Store::instance();
        foreach (array_filter($repeated, is_string(...)) as $id) {
            $action = $store->fetch_action($id);
            if ($action->get_schedule()->is_recurring()) {
                (new ActionScheduler_ActionFactory())->repeat($action);
                $store->cancel_action($id);
            }
        }
        $held = $now + self::HOLD;
        $this->putOnHold += (int)$this->database->query((string)$this->database->prepare(
            'UPDATE %i SET scheduled_date_gmt = %s, scheduled_date_local = %s WHERE ' . $overdue,
            $this->actionsTable(),
            gmdate('Y-m-d H:i:s', $held),
            wp_date('Y-m-d H:i:s', $held),
            ActionScheduler_Store::STATUS_PENDING,
            $due
        ));
    }

    /**
     * @return list<array{time: int, hook: string, key: string, event: array<array-key, mixed>}>
     */
    private static function events(): array
    {
        $list = [];
        foreach (_get_cron_array() as $time => $hooks) {
            foreach (is_array($hooks) ? $hooks : [] as $hook => $events) {
                foreach (is_array($events) ? $events : [] as $key => $event) {
                    $list[] = [
                        'time' => (int)$time,
                        'hook' => (string)$hook,
                        'key' => (string)$key,
                        'event' => (array)$event,
                    ];
                }
            }
        }

        return $list;
    }

    private function actionsTable(): string
    {
        return $this->database->prefix . 'actionscheduler_actions';
    }

    private function hasActionScheduler(): bool
    {
        return class_exists('ActionScheduler', false) && ActionScheduler::is_initialized();
    }
}
