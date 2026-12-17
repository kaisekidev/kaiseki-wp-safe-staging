<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Kaiseki\WordPress\SafeStaging\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_keys;

final class ConfigTest extends TestCase
{
    private const HOSTS = ['production_hosts' => ['example.com']];
    private const RULE = ['host' => 'api.example.com', 'method' => 'POST', 'path' => '/v1/*'];

    public function testTheSmallestSettingsHaveNoErrorAndOpenNothing(): void
    {
        $config = new Config(self::HOSTS);

        self::assertSame([], $config->errors());
        self::assertSame(['local', 'development'], $config->visitorsIn);
        self::assertTrue($config->openers->isEmpty());
        self::assertTrue($config->mailTo->isEmpty());
        self::assertSame([], $config->allowRequests);
        self::assertSame([], $config->services);
        self::assertSame(2 * 3600, $config->defaultSeconds);
        self::assertSame(24 * 3600, $config->maxSeconds);
    }

    public function testReadsCompleteSettings(): void
    {
        $config = new Config(self::HOSTS + [
            'visitors_in' => [],
            'openers' => ['@example.com'],
            'default_hours' => 0.5,
            'max_hours' => 4,
            'mail_to' => ['test@example.com'],
            'mail_requests' => [self::RULE],
            'allow_requests' => [self::RULE],
            'block_requests' => [self::RULE],
            'services' => ['crm' => [self::RULE]],
            'gateways' => ['invoice'],
            'log_days' => 1,
            'log_max' => 10,
        ]);

        self::assertSame([], $config->errors());
        self::assertSame(1800, $config->defaultSeconds);
        self::assertSame(4 * 3600, $config->maxSeconds);
        self::assertSame(['crm'], array_keys($config->services));
        self::assertTrue($config->openers->contains('a@example.com'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function wrongSettings(): iterable
    {
        yield 'no array' => ['production_hosts'];
        yield 'nothing' => [null];
        yield 'no hosts' => [[]];
        yield 'an unknown key' => [self::HOSTS + ['mail_too' => ['@example.com']]];
        foreach (['visitors_in', 'openers', 'mail_to', 'gateways'] as $key) {
            yield "$key is a text" => [self::HOSTS + [$key => 'staging']];
            yield "$key holds a number" => [self::HOSTS + [$key => [1]]];
        }
        foreach (['mail_requests', 'allow_requests', 'block_requests'] as $key) {
            yield "$key is a text" => [self::HOSTS + [$key => 'x']];
            yield "$key has a rule without a method" => [
                self::HOSTS + [$key => [['host' => 'a.example.com', 'path' => '/']]],
            ];
        }
        yield 'openers is a domain without @' => [self::HOSTS + ['openers' => ['example.com']]];
        yield 'openers is everybody' => [self::HOSTS + ['openers' => ['@']]];
        yield 'services is a list' => [self::HOSTS + ['services' => [[self::RULE]]]];
        yield 'visitors on production' => [self::HOSTS + ['visitors_in' => ['production']]];
        yield 'more than a day' => [self::HOSTS + ['max_hours' => 25]];
        yield 'a time as a text' => [self::HOSTS + ['max_hours' => '4']];
        yield 'no time' => [self::HOSTS + ['default_hours' => 0]];
        yield 'log_days too long' => [self::HOSTS + ['log_days' => 365]];
    }

    #[DataProvider('wrongSettings')]
    public function testAWrongSettingIsAnErrorAndOpensNothing(mixed $settings): void
    {
        $config = new Config($settings);

        self::assertNotSame([], $config->errors());
        self::assertTrue($config->openers->isEmpty());
        self::assertTrue($config->mailTo->isEmpty());
        self::assertSame([], $config->allowRequests);
        self::assertSame([], $config->mailRequests);
        self::assertSame([], $config->gateways);
        self::assertLessThanOrEqual(24 * 3600, $config->maxSeconds);
        self::assertLessThanOrEqual(30, $config->logDays);
    }

    public function testAnUnknownKeyClosesTheSiteForVisitors(): void
    {
        self::assertSame([], (new Config(self::HOSTS + ['visitor_in' => []]))->visitorsIn);
        self::assertSame([], (new Config('x'))->visitorsIn);
    }

    public function testAWrongBlockRuleStopsEverything(): void
    {
        $config = new Config(self::HOSTS + ['block_requests' => [['host' => 'a.example.com']]]);

        self::assertTrue($config->blockRequests[0]->blocks('GET', 'other.example.com', '/'));
    }
}
