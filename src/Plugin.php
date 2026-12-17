<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use wpdb;

use function __;
use function add_action;
use function define;
use function defined;
use function determine_locale;
use function dirname;
use function get_option;
use function header;
use function headers_sent;
use function in_array;
use function is_admin;
use function is_string;
use function load_textdomain;
use function sprintf;
use function str_starts_with;
use function strpos;
use function substr;

use const PHP_INT_MIN;
use const PHP_SAPI;

/**
 * Starts the protection. Only protected sites load this class.
 */
final class Plugin
{
    private static ?self $instance = null;

    private function __construct(
        public readonly Environment $environment,
        public readonly Config $config,
        public readonly Openings $openings,
        public readonly Openers $openers,
        public readonly Log $log,
        public readonly CronGuard $cron,
        public readonly bool $blocksVisitors,
    ) {
    }

    public static function start(Environment $environment, wpdb $database): self
    {
        $home = defined('WP_HOME') ? WP_HOME : get_option('home');
        $home = is_string($home) ? $home : '';
        $config = new Config($environment->settings);
        $openings = new Openings($database, $config, $home, Openings::secretFromConfiguration());
        $log = new Log($database, $config);
        $openers = new Openers($database, $config->openers);
        $cron = new CronGuard($database, $openings);
        $mail = new MailGuard($openings, $config, $log);
        $blocksVisitors = !in_array($environment->name, $config->visitorsIn, true);

        $mail->register();
        (new RequestGuard($openings, $config, $log, $mail, $home))->register();
        $cron->register();
        (new PaymentGuard($config->gateways))->register();
        add_action('init', static function (): void {
            // One German file for all: de_AT, de_CH and the formal variants.
            if (str_starts_with(determine_locale(), 'de')) {
                load_textdomain('wp-safe-staging', dirname(__DIR__) . '/languages/wp-safe-staging-de_DE.mo');
            }
        }, PHP_INT_MIN);
        if ($blocksVisitors) {
            (new VisitorGuard($openings))->register();
        }
        $openers->register();
        $log->register();

        // For page caches that WordPress did not start, but that store pages later in the request.
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow');
        }

        $plugin = self::$instance = new self($environment, $config, $openings, $openers, $log, $cron, $blocksVisitors);
        (new AdminBar($plugin))->register();
        if (is_admin()) {
            (new AdminPage($plugin))->register();
        }

        return $plugin;
    }

    /**
     * Whether project code must not do this now. An unknown kind is closed.
     *
     * @param string $kind
     */
    public static function isClosed(string $kind): bool
    {
        if (self::$instance === null) {
            return false;
        }
        if ($kind === Openings::VISITORS && !self::$instance->blocksVisitors) {
            return false;
        }

        return !self::$instance->openings->isOpen($kind);
    }

    /**
     * The name of a kind for people.
     *
     * @param string $kind
     */
    public static function label(string $kind): string
    {
        return match ($kind) {
            Openings::VISITORS => __('Visitors', 'wp-safe-staging'),
            Openings::MAIL => __('Mail', 'wp-safe-staging'),
            Openings::CRON => __('Cron jobs and queues', 'wp-safe-staging'),
            default => sprintf(
                /* translators: %s: name of an outside service */
                __('Service "%s"', 'wp-safe-staging'),
                substr($kind, (int)strpos($kind, ':') + 1)
            ),
        };
    }
}
