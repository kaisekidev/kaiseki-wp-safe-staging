<?php

/**
 * Checks the environment of a server before a deploy goes live. Needs no database.
 *
 *     php web/app/mu-plugins/wp-safe-staging/bin/check.php --stage=staging --root=/path/of/the/project
 *
 * The folder "root" holds vendor/autoload.php and config/application.php (Bedrock). It ends with
 * the code 1 when something is wrong.
 */

declare(strict_types=1);

use Kaiseki\WordPress\SafeStaging\Config;
use Kaiseki\WordPress\SafeStaging\Environment;
use Kaiseki\WordPress\SafeStaging\StageCheck;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$safeStagingOptions = getopt('', ['stage:', 'root:']);
$safeStagingRoot = is_string($safeStagingOptions['root'] ?? null) ? $safeStagingOptions['root'] : (string)getcwd();
$safeStagingFail = static function (string ...$problems): never {
    fwrite(STDERR, 'Safe Staging: ' . implode(PHP_EOL . 'Safe Staging: ', $problems) . PHP_EOL);
    exit(1);
};
if (!is_string($safeStagingOptions['stage'] ?? null) || $safeStagingOptions['stage'] === '') {
    $safeStagingFail('Say which stage this server should be, for example --stage=staging.');
}
foreach (['vendor/autoload.php', 'config/application.php'] as $safeStagingFile) {
    if (!is_file($safeStagingRoot . '/' . $safeStagingFile)) {
        $safeStagingFail(sprintf(
            '%s/%s does not exist. Give the folder of the project with --root.',
            $safeStagingRoot,
            $safeStagingFile
        ));
    }
}
// In the global scope, as wp-config.php does it: the configuration may set global variables.
try {
    require_once $safeStagingRoot . '/vendor/autoload.php';
    require_once $safeStagingRoot . '/config/application.php';
} catch (Throwable $safeStagingError) {
    $safeStagingFail('config/application.php has an error: ' . $safeStagingError->getMessage());
}

(static function (string $stage, string $root, Closure $fail): void {
    foreach (['Environment', 'StageCheck', 'AddressList', 'RequestRule', 'Config'] as $class) {
        require_once dirname(__DIR__) . '/src/' . $class . '.php';
    }
    $environment = Environment::fromSettingsFile(
        defined('SAFE_STAGING_CONFIG') && is_string(SAFE_STAGING_CONFIG)
            ? SAFE_STAGING_CONFIG
            : $root . '/config/safe-staging.php'
    );
    $problems = array_filter([
        ...StageCheck::problems($environment, $stage),
        StageCheck::pageCacheProblem($environment),
        $environment->problem,
    ], is_string(...));
    if ($environment->settings !== null) {
        $problems = [...$problems, ...(new Config($environment->settings))->errors()];
    }
    if ($problems !== []) {
        $fail(...array_values(array_unique($problems)));
    }
    echo sprintf(
        'Safe Staging: environment "%s" on %s is %s.',
        $environment->name,
        $environment->host,
        $environment->isProtected ? 'protected' : 'production'
    ) . PHP_EOL;
})($safeStagingOptions['stage'], $safeStagingRoot, $safeStagingFail);
