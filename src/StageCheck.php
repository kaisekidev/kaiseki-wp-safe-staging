<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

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
        if ($environment->name === 'production') {
            $problems[] = sprintf(
                'This should be "%s", but the environment is not set or says "production". Set WP_ENV.',
                $stage
            );
        }
        if (!$environment->isProtected) {
            $problems[] = sprintf('This should be "%s", but the site is not protected.', $stage);
        }

        return $problems;
    }
}
