<?php

/**
 * Plugin Name:  Safe Staging
 * Plugin URI:   https://github.com/kaisekidev/kaiseki-wp-safe-staging
 * Description:  Makes a staging site do nothing outward and closes it to visitors. On production it does nothing.
 * Author:       Kaiseki
 * Author URI:   https://www.kaiseki.dev
 * License:      MIT
 * Text Domain:  wp-safe-staging
 * Domain Path:  /languages
 * Requires PHP: 8.2
 */

declare(strict_types=1);

use Kaiseki\WordPress\SafeStaging\Environment;
use Kaiseki\WordPress\SafeStaging\Plugin;
use Kaiseki\WordPress\SafeStaging\StagingCommand;

if (!defined('ABSPATH') || defined('SAFE_STAGING_READY')) {
    return;
}

if (!function_exists('safe_staging_is_closed')) {
    /**
     * Whether project code must not do this now: "visitors", "mail", "cron" or "service:NAME".
     *
     * For code that WordPress cannot stop, such as an own curl or SOAP client. Always false on production.
     */
    function safe_staging_is_closed(string $kind): bool
    {
        return class_exists(Plugin::class, false) && Plugin::isClosed($kind);
    }
}

// The folder also works without Composer, when it is only copied.
if (!class_exists(Environment::class)) {
    require_once __DIR__ . '/src/Environment.php';
}

(static function (): void {
    $environment = Environment::current();
    $isCommandLine = defined('WP_CLI') && WP_CLI;

    if ($environment->isProtected || $isCommandLine) {
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Kaiseki\\WordPress\\SafeStaging\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $file = __DIR__ . '/src/' . substr($class, strlen($prefix)) . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        });
    }

    $plugin = $environment->isProtected ? Plugin::start($environment, $GLOBALS['wpdb']) : null;

    if ($isCommandLine) {
        WP_CLI::add_command('staging', new StagingCommand($environment, $plugin));
    }
    if ($plugin === null && $environment->problem !== null) {
        add_action('admin_notices', static function () use ($environment): void {
            if (current_user_can('manage_options')) {
                printf(
                    '<div class="notice notice-error"><p><strong>Safe Staging:</strong> %s</p></div>',
                    esc_html((string)$environment->problem)
                );
            }
        });
    }

    define('SAFE_STAGING_READY', true);
})();
