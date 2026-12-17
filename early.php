<?php

/**
 * Keeps the page cache off on a protected site.
 *
 * WordPress loads the page cache (advanced-cache.php) before any plugin, so a must-use plugin is
 * too late to stop it: an old cached page would go out without a check. A project with a page cache
 * loads this file in its configuration, before WordPress starts. It leaves a filter for WordPress.
 * It runs on production too: an error here must never reach WordPress.
 */

declare(strict_types=1);

use Kaiseki\WordPress\SafeStaging\Environment;

(static function (): void {
    define('SAFE_STAGING_EARLY', true);
    $keepOff = static function (mixed $isEnabled): mixed {
        try {
            if (!class_exists(Environment::class)) {
                require_once __DIR__ . '/src/Environment.php';
            }

            return Environment::current()->isProtected ? false : $isEnabled;
        } catch (Throwable) {
            // The package is broken. The loader of the project decides without it: it ends the
            // request on a protected site, and comes back here on production.
            $folder = defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . '/mu-plugins';
            if (is_file($folder . '/00-safe-staging.php')) {
                require_once $folder . '/00-safe-staging.php';
            }

            return $isEnabled;
        }
    };

    if (function_exists('add_filter')) {
        add_filter('enable_loading_advanced_cache_dropin', $keepOff, PHP_INT_MAX);

        return;
    }
    // WordPress turns this array into real hooks when it starts (WP_Hook::build_preinitialized_hooks).
    $hooks = $GLOBALS['wp_filter'] ?? [];
    if (is_array($hooks)) {
        $hooks['enable_loading_advanced_cache_dropin'][PHP_INT_MAX]['safe-staging'] = [
            'function' => $keepOff,
            'accepted_args' => 1,
        ];
        $GLOBALS['wp_filter'] = $hooks;
    }
})();
