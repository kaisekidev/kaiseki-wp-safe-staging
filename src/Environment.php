<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use Throwable;

use function array_diff;
use function array_map;
use function defined;
use function dirname;
use function getenv;
use function in_array;
use function is_array;
use function is_file;
use function is_string;
use function parse_url;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

use const PHP_URL_HOST;

/**
 * Decides whether this site is protected.
 *
 * The host name decides when the project lists its production hosts: it is the one fact that a
 * missing or copied setting cannot change. Without the list only the name of the environment is
 * left; then a site is protected only when the name is a known stage, so that a typo on the
 * production server does not lock the visitors out.
 *
 * This class runs on production too: no WordPress function, no database, no other file than
 * the settings of the project.
 */
final class Environment
{
    /** Names that mean "not production" when the project lists no production hosts. */
    public const STAGES = ['staging', 'development', 'local', 'test'];

    private static ?self $current = null;

    /**
     * @param string  $name
     * @param string  $host
     * @param bool    $isProtected
     * @param ?string $problem
     * @param mixed   $settings    what the settings file of the project returns, not yet checked
     */
    private function __construct(
        public readonly string $name,
        public readonly string $host,
        public readonly bool $isProtected,
        public readonly ?string $problem,
        public readonly mixed $settings = null,
    ) {
    }

    /**
     * The decision for the running site.
     */
    public static function current(): self
    {
        return self::$current ??= self::fromSettingsFile(self::settingsFile());
    }

    public static function settingsFile(): string
    {
        if (defined('SAFE_STAGING_CONFIG') && is_string(SAFE_STAGING_CONFIG)) {
            return SAFE_STAGING_CONFIG;
        }

        return dirname(ABSPATH, 2) . '/config/safe-staging.php';
    }

    public static function fromSettingsFile(string $file): self
    {
        $settings = null;
        $fileProblem = null;

        try {
            if (is_file($file)) {
                $settings = include $file;
            } else {
                $fileProblem = 'The settings file config/safe-staging.php is missing.';
            }
        } catch (Throwable $error) {
            $fileProblem = 'The settings file config/safe-staging.php has an error: ' . $error->getMessage();
        }

        $hosts = is_array($settings) ? $settings['production_hosts'] ?? [] : [];
        $decision = self::decide(
            self::environmentName(),
            defined('WP_HOME') && is_string(WP_HOME) ? WP_HOME : '',
            is_array($hosts) ? $hosts : [$hosts]
        );

        return new self(
            $decision->name,
            $decision->host,
            $decision->isProtected,
            $fileProblem ?? $decision->problem,
            $settings
        );
    }

    /**
     * @param string                  $name
     * @param string                  $home
     * @param array<array-key, mixed> $productionHosts
     */
    public static function decide(string $name, string $home, array $productionHosts): self
    {
        $host = self::host($home);
        $hosts = array_diff(array_map(
            static fn(mixed $entry): string => is_string($entry) ? self::host($entry) : '',
            $productionHosts
        ), ['']);
        $saysProduction = $name === 'production';

        if ($host === '' || $hosts === []) {
            $isProtected = in_array($name, self::STAGES, true);
            $problem = $host === ''
                ? 'WP_HOME is not set, so only the name of the environment decides.'
                : 'The setting "production_hosts" is missing, so only the name of the environment decides.';
            if (!$isProtected && !$saysProduction) {
                $problem .= sprintf(' The environment "%s" is unknown: this site is NOT protected.', $name);
            }

            return new self($name, $host, $isProtected, $problem);
        }

        $isProductionHost = in_array($host, $hosts, true);
        $problem = null;
        if ($isProductionHost && !$saysProduction) {
            $problem = sprintf(
                'The host %s is a production host, but the environment is "%s". This site is NOT protected. Set WP_ENV to "production", or correct "production_hosts".',
                $host,
                $name
            );
        }
        if (!$isProductionHost && $saysProduction) {
            $problem = sprintf(
                'The environment is "production" or not set, but the host %s is not a production host. This site is protected. Set WP_ENV to the name of the stage, or add the host to "production_hosts".',
                $host
            );
        }

        return new self($name, $host, !$isProductionHost, $problem);
    }

    /**
     * The host of an address or a plain host name, without "www." and without the port.
     *
     * @param string $address
     */
    public static function host(string $address): string
    {
        $address = trim($address);
        if ($address === '') {
            return '';
        }
        $host = parse_url(str_contains($address, '://') ? $address : 'https://' . $address, PHP_URL_HOST);
        $host = is_string($host) ? rtrim(strtolower($host), '.') : '';

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private static function environmentName(): string
    {
        if (defined('WP_ENV') && is_string(WP_ENV) && WP_ENV !== '') {
            return WP_ENV;
        }
        if (defined('WP_ENVIRONMENT_TYPE') && is_string(WP_ENVIRONMENT_TYPE) && WP_ENVIRONMENT_TYPE !== '') {
            return WP_ENVIRONMENT_TYPE;
        }
        $name = getenv('WP_ENVIRONMENT_TYPE');

        return is_string($name) && $name !== '' ? $name : 'production';
    }
}
