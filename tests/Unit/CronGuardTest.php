<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Closure;
use Kaiseki\WordPress\SafeStaging\Config;
use Kaiseki\WordPress\SafeStaging\CronGuard;
use Kaiseki\WordPress\SafeStaging\Openings;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Override;
use PHPUnit\Framework\TestCase;

use function array_diff;
use function array_key_first;
use function define;
use function defined;
use function json_encode;
use function reset;
use function str_repeat;
use function time;

final class CronGuardTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const JOBS = [1 => ['a job' => ['key' => ['args' => []]]], 5 => ['another job' => ['key' => ['args' => []]]]];

    /** @var array<string, Closure(mixed): mixed> */
    private array $filters = [];

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // A constant of WordPress.
        defined('YEAR_IN_SECONDS') || define('YEAR_IN_SECONDS', 31536000);
    }

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        Functions\when('wp_json_encode')->alias(json_encode(...));
        Functions\when('wp_cache_delete')->justReturn(true);
        Functions\when('wp_doing_cron')->justReturn(true);
        Functions\when('is_admin')->justReturn(false);
        Functions\when('_get_cron_array')->justReturn(self::JOBS);
    }

    #[Override]
    protected function tearDown(): void
    {
        $_GET = [];
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testNoJobRunsWhileCronIsClosed(): void
    {
        $this->start();

        self::assertSame([], $this->filters['pre_get_ready_cron_jobs'](null));
        self::assertSame([], $this->filters['pre_get_ready_cron_jobs'](self::JOBS));
        self::assertSame(0, $this->filters['action_scheduler_queue_runner_concurrent_batches'](5));
        self::assertFalse($this->filters['action_scheduler_allow_async_request_runner'](true));
    }

    public function testJobsRunWhileCronIsOpen(): void
    {
        $this->start()->open('cron', 60, 'somebody');

        self::assertNull($this->filters['pre_get_ready_cron_jobs'](null));
        self::assertSame(5, $this->filters['action_scheduler_queue_runner_concurrent_batches'](5));
        self::assertTrue($this->filters['action_scheduler_allow_async_request_runner'](true));
    }

    public function testOneJobRunsByHandOnlyWithTheRightSignature(): void
    {
        $openings = $this->start();
        $_GET = ['doing_wp_cron' => '1.5', CronGuard::RUN_ONE => $openings->sign(CronGuard::RUN_ONE . '1.5')];
        self::assertSame([1 => self::JOBS[1]], $this->filters['pre_get_ready_cron_jobs'](null));

        $_GET['doing_wp_cron'] = '1.6';
        self::assertSame([], $this->filters['pre_get_ready_cron_jobs'](null));
    }

    public function testMovesTheJobsOfTheDatabaseAndNotOfAnOldObjectCache(): void
    {
        $deleted = [];
        Functions\when('wp_cache_delete')->alias(static function (string $key) use (&$deleted): bool {
            $deleted[] = $key;

            return true;
        });
        // WordPress keeps the list in "alloptions" or, with autoload off, in its own entry.
        Functions\when('_get_cron_array')->alias(static function () use (&$deleted): array {
            return array_diff(['alloptions', 'cron'], $deleted) === [] ? self::JOBS : [];
        });
        Functions\when('wp_get_schedules')->justReturn([]);
        $written = [];
        Functions\when('_set_cron_array')->alias(static function (array $jobs) use (&$written): bool {
            $written = $jobs;

            return true;
        });
        $settle = null;
        Actions\expectAdded('safe_staging_before_cron_opens')->once()->whenHappen(
            static function (Closure $callback) use (&$settle): void {
                $settle = $callback;
            }
        );
        $this->start();
        self::assertInstanceOf(Closure::class, $settle);
        $settle();

        self::assertCount(1, $written);
        self::assertGreaterThan(time() + 300000000, array_key_first($written));
        self::assertCount(2, (array)reset($written));
    }

    private function start(): Openings
    {
        $names = [
            'pre_get_ready_cron_jobs',
            'action_scheduler_queue_runner_concurrent_batches',
            'action_scheduler_allow_async_request_runner',
        ];
        foreach ($names as $name) {
            Filters\expectAdded($name)->once()->whenHappen(function (Closure $filter) use ($name): void {
                $this->filters[$name] = $filter;
            });
        }
        $database = (new FakeDatabase())->connection();
        $openings = new Openings($database, new Config([]), 'https://staging.example.com', str_repeat('a', 32));
        (new CronGuard($database, $openings))->register();

        return $openings;
    }
}
