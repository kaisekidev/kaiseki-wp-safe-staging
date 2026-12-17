<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use function array_filter;
use function array_unique;
use function array_values;
use function basename;
use function defined;
use function get_included_files;
use function glob;
use function sprintf;

use const GLOB_ONLYDIR;

/**
 * What is wrong with the protection of this site, for the admin area and "wp staging check".
 */
final class HealthCheck
{
    /**
     * @param Environment $environment
     * @param Config      $config
     *
     * @return list<string>
     */
    public static function problems(Environment $environment, Config $config): array
    {
        $problems = $environment->problem === null ? [] : [$environment->problem];
        // Without a settings file, the missing file is the problem, not each missing setting.
        if ($environment->settings !== null) {
            $problems = [...$problems, ...$config->errors()];
        }
        if ($environment->isProtected) {
            $problems = [...$problems, StageCheck::pageCacheProblem($environment), ...self::problemsOfProtectedSite()];
        }

        return array_values(array_unique(array_filter($problems, is_string(...))));
    }

    /**
     * @return list<string>
     */
    private static function problemsOfProtectedSite(): array
    {
        $problems = [];
        if (Openings::secretFromConfiguration() === '') {
            $problems[] = 'The keys AUTH_KEY, SECURE_AUTH_KEY, LOGGED_IN_KEY and NONCE_KEY are missing or too short, '
                . 'so nothing can be opened.';
        }
        if (!defined('SAFE_STAGING_LOADER')) {
            $problems[] = 'The loader file is not in the folder of the must-use plugins, '
                . 'so nobody notices when the package is missing.';
        }
        if (VisitorGuard::pluginError() !== null) {
            $problems[] = 'Restricted Site Access has an error and does not run. The site stays closed without it: '
                . VisitorGuard::pluginError();
        }
        foreach (get_included_files() as $file) {
            if (basename($file) === 'advanced-cache.php') {
                $problems[] = 'A page cache runs (advanced-cache.php): its pages skip the protection.';
            }
        }
        foreach (['wp-rocket', 'supercache', 'cache-enabler'] as $folder) {
            $pages = glob(WP_CONTENT_DIR . '/cache/' . $folder . '/*', GLOB_ONLYDIR);
            if ($pages !== false && $pages !== []) {
                $problems[] = sprintf(
                    'The folder cache/%s holds cached pages. Delete them: the web server can send them without WordPress.',
                    $folder
                );
            }
        }

        return $problems;
    }
}
