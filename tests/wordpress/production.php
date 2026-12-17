<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

// Run this with the environment "production" on a production host: nothing of the package is there.
global $wp_filter, $wpdb;
$folder = realpath(dirname(__DIR__, 2));
$isOurs = static function (mixed $callback) use ($folder): bool {
    if (is_object($callback) && !$callback instanceof Closure) {
        $callback = [$callback, '__invoke'];
    }
    $function = is_array($callback) ? new ReflectionMethod(...$callback) : new ReflectionFunction($callback);

    return str_starts_with((string)$function->getFileName(), (string)$folder);
};
$hooks = [];
foreach ($wp_filter as $name => $hook) {
    foreach ($hook->callbacks as $callbacks) {
        foreach ($callbacks as $callback) {
            try {
                if ($isOurs($callback['function'])) {
                    $hooks[] = $name;
                }
            } catch (ReflectionException) {
            }
        }
    }
}
// The command "wp staging" loads two classes more than a request of a visitor.
$files = array_filter(get_included_files(), static fn(string $file): bool => str_starts_with($file, (string)$folder)
    && !str_contains($file, '/tests/') && !str_contains($file, 'StagingCommand'));
ok('the site is not protected', !Kaiseki\WordPress\SafeStaging\Environment::current()->isProtected);
ok('no hook', $hooks === [], $hooks);
ok('two files', count($files) === 2, array_values($files));
ok('no option and no table', (int)$wpdb->get_var(
    "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE 'safe\_staging%'"
) === 0 && $wpdb->get_var("SHOW TABLES LIKE '%safe_staging%'") === null);
ok('nothing is closed', !safe_staging_is_closed('mail') && !safe_staging_is_closed('service:x'));
ok('the normal transport of Requests', WpOrg\Requests\Requests::$transport === []
    || !in_array(Kaiseki\WordPress\SafeStaging\GuardedTransport::class, WpOrg\Requests\Requests::$transport, true));

$start = hrtime(true);
for ($i = 0; $i < 1000; ++$i) {
    Kaiseki\WordPress\SafeStaging\Environment::fromSettingsFile(Kaiseki\WordPress\SafeStaging\Environment::settingsFile());
}
printf("      the decision takes %.3f ms\n", (hrtime(true) - $start) / 1e9);
