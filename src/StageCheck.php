<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use function defined;
use function in_array;
use function sprintf;

/**
 * Compares the running site with the stage that a deploy says it is.
 */
final class StageCheck
{
    /**
     * @param Environment $environment
     * @param ?string     $stage
     *
     * @return list<string>
     */
    public static function problems(Environment $environment, ?string $stage): array
    {
        if ($stage === null || $stage === '') {
            return [];
        }
        $problems = [];
        if ($stage === 'production') {
            if ($environment->name !== 'production') {
                $problems[] = sprintf('This should be production, but the environment is "%s".', $environment->name);
            }
            if ($environment->isProtected) {
                $problems[] = 'This should be production, but the site is protected.';
            }

            return $problems;
        }
        if ($environment->name !== $stage) {
            $problems[] = sprintf(
                'This should be "%s", but the environment is %s. Set WP_ENV.',
                $stage,
                $environment->name === 'production' ? 'not set or "production"' : '"' . $environment->name . '"'
            );
        }
        if (!$environment->isProtected) {
            $problems[] = sprintf('This should be "%s", but the site is not protected.', $stage);
        }

        return $problems;
    }

    /**
     * The page cache answers before any plugin runs, so only early.php can stop it.
     *
     * @param Environment $environment
     */
    public static function pageCacheProblem(Environment $environment): ?string
    {
        $isOff = !defined('WP_CACHE') || in_array(WP_CACHE, [false, null, 0, '0', ''], true);
        if ($isOff || !$environment->isProtected || defined('SAFE_STAGING_EARLY')) {
            return null;
        }

        return 'The page cache is on and can send old pages without the protection. '
            . 'Set WP_CACHE to false on this site, or load early.php in the configuration.';
    }
}
