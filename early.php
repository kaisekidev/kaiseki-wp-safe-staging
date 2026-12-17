<?php

/**
 * Composer loads this file before WordPress starts.
 *
 * WordPress loads the page cache (advanced-cache.php) before any plugin, so a must-use plugin is
 * too late to stop it: a cached page would go out without a check. This file leaves a filter for
 * WordPress that keeps the page cache off on a protected site.
 */

declare(strict_types=1);

(static function (): void {
    $keepOff = static fn(mixed $isEnabled): bool => $isEnabled === true
        && !Kaiseki\WordPress\SafeStaging\Environment::current()->isProtected;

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
