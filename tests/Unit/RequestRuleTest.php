<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Kaiseki\WordPress\SafeStaging\RequestGuard;
use Kaiseki\WordPress\SafeStaging\RequestRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestRuleTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function requests(): iterable
    {
        yield 'the rule' => ['POST', 'search.example.com', '/staging-site/_bulk', true];
        yield 'the other method' => ['PUT', 'search.example.com', '/staging-a/_doc/1', true];
        yield 'another method' => ['DELETE', 'search.example.com', '/staging-a/_doc/1', false];
        yield 'another host' => ['POST', 'example.com', '/staging-a/_bulk', false];
        yield 'another path' => ['POST', 'search.example.com', '/production/_bulk', false];
        yield 'another case' => ['POST', 'search.example.com', '/Staging-a/_bulk', false];
        yield 'a prefix before the path' => ['POST', 'search.example.com', '/x/staging-a/_bulk', false];
        yield 'two dots' => ['POST', 'search.example.com', '/staging-a/../production/_bulk', false];
        yield 'two encoded dots' => ['POST', 'search.example.com', '/staging-a/%2E%2e/production/_bulk', false];
        yield 'a second index' => ['POST', 'search.example.com', '/staging-a,production/_bulk', false];
        yield 'a double slash' => ['POST', 'search.example.com', '/staging-a//production/_bulk', false];
        yield 'an encoded comma' => ['POST', 'search.example.com', '/staging-a%2Cproduction/_bulk', false];
    }

    #[DataProvider('requests')]
    public function testAllowsStrictly(string $method, string $host, string $path, bool $isAllowed): void
    {
        $rule = RequestRule::fromSettings([
            'host' => 'Search.example.com',
            'method' => ['post', 'PUT'],
            'path' => '/staging-*/*',
        ]);

        self::assertSame($isAllowed, $rule?->allows($method, $host, $path));
    }

    public function testKnowsSubdomainsAndAllMethods(): void
    {
        $rule = RequestRule::fromSettings(['host' => '*.example.com', 'method' => '*', 'path' => '/*']);

        self::assertNotNull($rule);
        self::assertTrue($rule->allows('PURGE', 'a.b.example.com', '/'));
        self::assertFalse($rule->allows('GET', 'example.com', '/'));
        self::assertFalse($rule->allows('GET', 'badexample.com', '/'));
    }

    public function testBlocksWidely(): void
    {
        $rule = RequestRule::fromSettings(['host' => 'a.example.com', 'method' => '*', 'path' => '/ping/*']);

        self::assertNotNull($rule);
        self::assertTrue($rule->blocks('GET', 'a.example.com', '/ping/a,b/../c'));
        self::assertTrue($rule->blocks('GET', 'a.example.com', '//ping/1'));
        self::assertTrue($rule->blocks('GET', 'a.example.com', '/.//ping/1'));
        self::assertTrue($rule->blocks('GET', 'a.example.com', '/%70ing/1'));
        self::assertTrue($rule->blocks('GET', 'a.example.com', '/Ping/1'));
        self::assertFalse($rule->blocks('GET', 'a.example.com', '/pong/1'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function wrongRules(): iterable
    {
        yield 'a text' => ['a.example.com'];
        yield 'no path' => [['host' => 'a.example.com', 'method' => 'POST']];
        yield 'no method' => [['host' => 'a.example.com', 'path' => '/']];
        yield 'a path without a slash' => [['host' => 'a.example.com', 'method' => 'POST', 'path' => 'v1']];
        yield 'an address as the host' => [['host' => 'https://a.example.com', 'method' => 'POST', 'path' => '/']];
        yield 'every host' => [['host' => '*', 'method' => 'POST', 'path' => '/*']];
        yield 'an unknown key' => [['host' => 'a.example.com', 'method' => 'POST', 'path' => '/', 'methods' => '*']];
        yield 'a wrong method' => [['host' => 'a.example.com', 'method' => 'GET|POST', 'path' => '/']];
    }

    #[DataProvider('wrongRules')]
    public function testRefusesWrongRules(mixed $rule): void
    {
        self::assertNull(RequestRule::fromSettings($rule));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function paths(): iterable
    {
        yield ['/v1/contacts', '/v1/contacts'];
        yield ['/services/T01234567/B01234567/abcDEFghiJKLmnoPQRstuVWX', '/services/*/*/*'];
        yield ['/bot123456:ABC-DEF/sendMessage', '/*/sendMessage'];
        yield ['/subscriptions', '/subscriptions'];
    }

    #[DataProvider('paths')]
    public function testTheLogHasNoKeys(string $path, string $expected): void
    {
        self::assertSame($expected, RequestGuard::withoutSecrets($path));
    }
}
