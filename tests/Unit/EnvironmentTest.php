<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Kaiseki\WordPress\SafeStaging\Environment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class EnvironmentTest extends TestCase
{
    private const HOSTS = ['example.com', 'www.shop.example.com'];

    /**
     * @return iterable<string, array{string, string, array<array-key, mixed>, bool, bool}>
     */
    public static function sites(): iterable
    {
        $live = 'https://www.example.com';
        $stage = 'https://staging.example.com';

        // name, WP_HOME, hosts, is it protected, is there a problem
        yield 'production' => ['production', $live, self::HOSTS, false, false];
        yield 'production without www.' => ['production', 'https://example.com/', self::HOSTS, false, false];
        yield 'production, second host' => ['production', 'https://shop.example.com:443', self::HOSTS, false, false];
        yield 'staging' => ['staging', $stage, self::HOSTS, true, false];
        yield 'local' => ['development', 'https://example.test:8443', self::HOSTS, true, false];
        yield 'an unknown name on another host' => ['review-12', 'https://r12.example.net', self::HOSTS, true, false];

        yield 'a typo on the production host stays off' => ['prod', $live, self::HOSTS, false, true];
        yield 'staging on the production host stays off' => ['staging', $live, self::HOSTS, false, true];
        yield 'staging without a name is protected' => ['production', $stage, self::HOSTS, true, true];
        yield 'a subdomain is not the host' => ['production', 'https://x.example.com', self::HOSTS, true, true];
        yield 'a longer name is not the host' => ['production', 'https://example.com.evil.test', self::HOSTS, true, true];

        yield 'production without a list stays off' => ['production', $live, [], false, true];
        yield 'production with a useless list stays off' => ['production', $live, ['', 5, null], false, true];
        yield 'a typo without a list stays off' => ['prod', $live, [], false, true];
        yield 'staging without a list is protected' => ['staging', $stage, [], true, true];
        yield 'local without a list is protected' => ['local', $stage, [], true, true];
        yield 'production without WP_HOME stays off' => ['production', '', self::HOSTS, false, true];
        yield 'staging without WP_HOME is protected' => ['staging', '', self::HOSTS, true, true];
        yield 'WP_HOME that is no address' => ['production', 'https://', self::HOSTS, false, true];
    }

    /**
     * @param string                  $name
     * @param string                  $home
     * @param array<array-key, mixed> $hosts
     * @param bool                    $isProtected
     * @param bool                    $hasProblem
     */
    #[DataProvider('sites')]
    public function testDecides(string $name, string $home, array $hosts, bool $isProtected, bool $hasProblem): void
    {
        $environment = Environment::decide($name, $home, $hosts);

        self::assertSame($isProtected, $environment->isProtected);
        self::assertSame($hasProblem, $environment->problem !== null);
    }

    public function testReadsTheHost(): void
    {
        self::assertSame('example.com', Environment::host('HTTPS://WWW.Example.com.:8443/path'));
        self::assertSame('example.com', Environment::host(' example.com '));
        self::assertSame('', Environment::host(''));
    }

    public function testAMissingSettingsFileIsAProblemAndNoError(): void
    {
        $environment = Environment::fromSettingsFile(__DIR__ . '/missing.php');

        self::assertFalse($environment->isProtected);
        self::assertStringContainsString('missing', (string)$environment->problem);
    }

    public function testABrokenSettingsFileIsAProblemAndNoError(): void
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'settings');
        file_put_contents($file, '<?php return [;');
        $environment = Environment::fromSettingsFile($file);
        unlink($file);

        self::assertFalse($environment->isProtected);
        self::assertStringContainsString('has an error', (string)$environment->problem);
    }
}
