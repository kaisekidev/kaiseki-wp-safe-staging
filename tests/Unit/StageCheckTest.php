<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Kaiseki\WordPress\SafeStaging\Environment;
use Kaiseki\WordPress\SafeStaging\StageCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StageCheckTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function stages(): iterable
    {
        // the stage of the deploy, the environment of the server, the host, is it right
        yield 'staging' => ['staging', 'staging', 'staging.example.com', true];
        yield 'another stage' => ['test', 'staging', 'staging.example.com', false];
        yield 'staging that lets visitors in' => ['staging', 'development', 'staging.example.com', false];
        yield 'staging with the name local' => ['staging', 'local', 'staging.example.com', false];
        yield 'staging with a typo' => ['staging', 'stagin', 'staging.example.com', false];
        yield 'staging without a name' => ['staging', 'production', 'staging.example.com', false];
        yield 'staging on the production host' => ['staging', 'staging', 'example.com', false];
        yield 'production' => ['production', 'production', 'example.com', true];
        yield 'production with a typo' => ['production', 'prod', 'example.com', false];
        yield 'production on an unknown host' => ['production', 'production', 'new.example.com', false];
    }

    #[DataProvider('stages')]
    public function testComparesTheStage(string $stage, string $name, string $host, bool $isRight): void
    {
        $environment = Environment::decide($name, 'https://' . $host, ['example.com']);

        self::assertSame($isRight, StageCheck::problems($environment, $stage) === []);
    }

    public function testWithoutAStageThereIsNothingToCompare(): void
    {
        self::assertSame([], StageCheck::problems(Environment::decide('production', '', []), null));
    }
}
