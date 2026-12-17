<?php

/**
 * Plugin Name: Safe Staging (loader)
 * Description: Loads the package kaiseki/wp-safe-staging before all other plugins. When the package is missing, a site that is not production stays closed.
 *
 * Copy this file into the folder of the must-use plugins and commit it. Its name makes it the first.
 * When the package or the settings file have another place, define SAFE_STAGING_PACKAGE (a folder) or
 * SAFE_STAGING_CONFIG (a file) in wp-config.php.
 */

declare(strict_types=1);

if (!defined('ABSPATH') || defined('SAFE_STAGING_LOADER')) {
    return;
}

define('SAFE_STAGING_LOADER', true);

(static function (): void {
    $package = defined('SAFE_STAGING_PACKAGE') ? SAFE_STAGING_PACKAGE : __DIR__ . '/wp-safe-staging';
    $reason = 'the package is missing';
    try {
        if (is_file($package . '/wp-safe-staging.php')) {
            require_once $package . '/wp-safe-staging.php';
        }
    } catch (Throwable $error) {
        $reason = $error->getMessage() . ' in ' . $error->getFile() . ':' . $error->getLine();
    }
    if (defined('SAFE_STAGING_READY')) {
        return;
    }

    // The same decision as in the package (Environment::decide): the host decides, without a list the name.
    $clean = static function (mixed $address): string {
        $address = is_string($address) ? trim($address) : '';
        $host = parse_url(str_contains($address, '://') ? $address : 'https://' . $address, PHP_URL_HOST);

        $host = (string)preg_replace('/^www\./', '', rtrim(strtolower((string)$host), '.'));
        $isPlain = preg_match('/[^\x00-\x7f]/', $host) !== 1 || !function_exists('idn_to_ascii');

        return $isPlain ? $host : (idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII) ?: $host);
    };
    $hosts = [];
    try {
        $file = defined('SAFE_STAGING_CONFIG') ? SAFE_STAGING_CONFIG : dirname(ABSPATH, 2) . '/config/safe-staging.php';
        $code = is_file($file) ? (string)file_get_contents($file) : '';
        // With text before "<?php", these two statements stop PHP with an error that nobody can catch.
        $stopsPhp = stripos($code, '<?php') !== 0
            && preg_match('/\bdeclare\s*\(\s*strict_types|\bnamespace\s+[\w\\\\]+\s*[;{]/i', $code) === 1;
        ob_start();
        try {
            $settings = $code === '' || $stopsPhp ? [] : include $file;
        } finally {
            ob_end_clean();
        }
        $hosts = array_filter(array_map($clean, (array)($settings['production_hosts'] ?? [])));
    } catch (Throwable) {
        $reason .= ', and config/safe-staging.php has an error';
    }
    $host = defined('WP_HOME') ? $clean(WP_HOME) : '';
    $name = defined('WP_ENV') && WP_ENV !== '' ? WP_ENV : wp_get_environment_type();
    // A name such as "müller.example" that this server cannot compare does not decide.
    $isClear = $host !== '' && $hosts !== [] && preg_grep('/[^\x00-\x7f]/', [$host, ...$hosts]) === [];
    $isProduction = in_array($host, $hosts, true)
        || (!$isClear && !in_array($name, ['staging', 'development', 'local', 'test'], true));

    error_log('Safe Staging does not work: ' . $reason);
    if ($isProduction) {
        return;
    }
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Safe Staging does not work, so this site stays closed: ' . $reason . PHP_EOL);
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store');
    }
    exit('This protected site is closed: its protection does not work. Details are in the error log of the server.');
})();
