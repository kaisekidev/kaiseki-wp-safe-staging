<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Kaiseki\WordPress\SafeStaging\Config;
use Kaiseki\WordPress\SafeStaging\Openings;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function json_encode;
use function str_repeat;
use function str_replace;
use function time;

final class OpeningsTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private FakeDatabase $database;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        $this->database = new FakeDatabase();
        Functions\when('wp_json_encode')->alias(json_encode(...));
        Functions\when('wp_cache_delete')->justReturn(true);
    }

    #[Override]
    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function testOpensAndCloses(): void
    {
        $openings = $this->openings();

        self::assertTrue($openings->open('mail', 60, 'somebody'));
        self::assertTrue($openings->open('visitors', 60, 'somebody'));
        self::assertTrue($this->openings()->isOpen('mail'));
        self::assertTrue($openings->close('mail'));
        self::assertFalse($this->openings()->isOpen('mail'));
        self::assertTrue($this->openings()->isOpen('visitors'));
        self::assertTrue($openings->close('all'));
        self::assertSame([], $this->openings()->all());
    }

    public function testOpensAtMostForTheLongestTime(): void
    {
        $this->openings()->open('mail', 999999, 'somebody');

        self::assertLessThanOrEqual(time() + 3600, $this->openings()->all()['mail']['until']);
    }

    public function testOpensOneServiceAtATime(): void
    {
        $this->openings()->open('service:one', 60, 'somebody');
        $this->openings()->open('service:two', 60, 'somebody');

        self::assertSame('two', $this->openings()->openService());
        self::assertCount(1, $this->openings()->all());
    }

    public function testAnUnknownKindDoesNotOpen(): void
    {
        self::assertFalse($this->openings()->open('payments', 60, 'somebody'));
        self::assertFalse($this->openings()->open('service:three', 60, 'somebody'));
        self::assertNull($this->database->row);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function changes(): iterable
    {
        yield 'a later end' => ['"until":', '"until":1'];
        yield 'another kind' => ['"kind":"mail"', '"kind":"cron"'];
        yield 'another name' => ['somebody', 'nobody'];
        yield 'another signature' => ['"signature":"', '"signature":"0'];
        yield 'no signature' => ['"signature"', '"x"'];
    }

    #[DataProvider('changes')]
    public function testAChangedRowIsClosed(string $from, string $to): void
    {
        $this->openings()->open('mail', 60, 'somebody');
        $row = (string)$this->database->row;
        $this->database->row = str_replace($from, $to, $row);

        self::assertNotSame($row, $this->database->row);
        self::assertSame([], $this->openings()->all());
    }

    public function testTheRowOfAnotherPlaceIsClosed(): void
    {
        $this->openings()->open('mail', 60, 'somebody');

        self::assertSame([], $this->openings('https://other.example')->all());
        self::assertSame([], $this->openings(secret: str_repeat('b', 32))->all());
        self::assertSame([], $this->openings(secret: '')->all());
        $this->database->tableCreated = '2000';
        self::assertSame([], $this->openings()->all());
    }

    public function testNothingOpensWithoutKeys(): void
    {
        self::assertFalse($this->openings(secret: '')->open('mail', 60, 'somebody'));
    }

    public function testSaysWhenTheDatabaseDoesNotTakeTheChange(): void
    {
        $this->openings()->open('mail', 60, 'somebody');
        $this->database->isReadOnly = true;

        self::assertFalse($this->openings()->close('mail'));
        self::assertFalse($this->openings()->close('all'));
        self::assertFalse($this->openings()->open('visitors', 60, 'somebody'));
    }

    public function testSaysWhenAnotherPersonHasTheLock(): void
    {
        $this->openings()->open('mail', 60, 'somebody');
        $this->database->isLocked = true;

        self::assertFalse($this->openings()->close('mail'));
        self::assertFalse($this->openings()->close('visitors'));
        self::assertFalse($this->openings()->open('visitors', 60, 'somebody'));
        $this->database->isLocked = false;
        self::assertSame(['mail'], array_keys($this->openings()->all()));
    }

    public function testWhatClosesWhileOldJobsMoveStaysClosed(): void
    {
        $this->openings()->open('mail', 60, 'somebody');
        Actions\expectDone('safe_staging_before_cron_opens')->once()->whenHappen(function (): void {
            self::assertFalse($this->openings()->isOpen('cron'));
            self::assertTrue($this->openings()->close('mail'));
        });

        self::assertTrue($this->openings()->open('cron', 60, 'somebody'));
        self::assertSame(['cron'], array_keys($this->openings()->all()));
    }

    public function testMovesOldJobsOnlyWhenCronWasClosed(): void
    {
        Actions\expectDone('safe_staging_before_cron_opens')->once();

        $this->openings()->open('cron', 60, 'somebody');
        $this->openings()->open('cron', 120, 'somebody');
    }

    private function openings(string $home = 'https://staging.example.com', ?string $secret = null): Openings
    {
        $config = new Config([
            'production_hosts' => ['example.com'],
            'max_hours' => 1,
            'services' => ['one' => [], 'two' => []],
        ]);

        return new Openings($this->database->connection(), $config, $home, $secret ?? str_repeat('a', 32));
    }
}
