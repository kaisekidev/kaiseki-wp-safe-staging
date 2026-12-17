<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Kaiseki\WordPress\SafeStaging\Environment;
use Kaiseki\WordPress\SafeStaging\Punycode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function dirname;
use function escapeshellarg;
use function file_put_contents;
use function shell_exec;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function var_export;

use const PHP_BINARY;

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

        $umlaut = ['müller.example'];
        $ascii = ['xn--mller-kva.example'];
        yield 'an umlaut in the list' => ['production', 'https://xn--mller-kva.example', $umlaut, false, false];
        yield 'an umlaut in WP_HOME' => ['production', 'https://www.müller.example', $ascii, false, false];
        yield 'a large umlaut' => ['production', 'https://müller.example', ['MÜLLER.example'], false, false];
        yield 'another umlaut' => ['staging', 'https://möller.example', $umlaut, true, false];
        yield 'staging of an umlaut' => ['production', 'https://staging.müller.example', $ascii, true, true];
        $broken = ["m\xfcller.example"];
        yield 'a broken umlaut, production' => ['production', 'https://xn--mller-kva.example', $broken, false, true];
        yield 'a broken umlaut, staging' => ['staging', 'https://staging.example', $broken, true, true];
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

    /**
     * @return iterable<array{string, string}>
     */
    public static function names(): iterable
    {
        yield ['münchen.example', 'xn--mnchen-3ya.example'];
        yield ['bücher.straße.example', 'xn--bcher-kva.xn--strae-oqa.example'];
        yield ['äöü.example', 'xn--4ca0bs.example'];
        yield ['пример.example', 'xn--e1afmkfd.example'];
        yield ['例え.example', 'xn--r8jz45g.example'];
    }

    #[DataProvider('names')]
    public function testWritesANameInOneSpelling(string $name, string $ascii): void
    {
        self::assertSame($ascii, Environment::host($name));
        self::assertSame($ascii, Punycode::encode($name));
    }

    public function testComparesUmlautsWithoutIntl(): void
    {
        $code = sprintf(
            'require %s; echo Kaiseki\WordPress\SafeStaging\Environment::host("https://www.MÜLLER.example");',
            var_export(dirname(__DIR__, 2) . '/src/Environment.php', true)
        );
        $command = escapeshellarg(PHP_BINARY) . ' -d disable_functions=idn_to_ascii -r ' . escapeshellarg($code);

        self::assertSame('xn--mller-kva.example', shell_exec($command));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function filesThatPrintText(): iterable
    {
        $settings = "return ['production_hosts' => ['example.com']];";

        // the file, are its settings valid
        yield 'a byte order mark' => ["\xEF\xBB\xBF<?php " . $settings, true];
        yield 'an empty line' => ["\n<?php " . $settings, true];
        yield 'text after the end' => ["<?php \$a = 1; ?>\n\n\n<?php " . $settings, true];
        yield 'a forgotten print_r' => ['<?php declare(strict_types=1); print_r(1); ' . $settings, true];
        yield 'a byte order mark and an error' => ["\xEF\xBB\xBF<?php missing();", false];
        yield 'a byte order mark and declare' => ["\xEF\xBB\xBF<?php\ndeclare(strict_types=1);\n" . $settings, false];
        yield 'a byte order mark and namespace' => ["\xEF\xBB\xBF<?php namespace A\\B; " . $settings, false];
    }

    #[DataProvider('filesThatPrintText')]
    public function testASettingsFilePrintsNothing(string $code, bool $isValid): void
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'settings');
        file_put_contents($file, $code);
        $this->expectOutputString('');
        $environment = Environment::fromSettingsFile($file);
        unlink($file);

        self::assertNotNull($environment->problem);
        self::assertSame($isValid ? ['production_hosts' => ['example.com']] : null, $environment->settings);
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
