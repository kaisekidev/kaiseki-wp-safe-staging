<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use WP_Admin_Bar;

use function __;
use function add_action;
use function array_keys;
use function array_map;
use function current_user_can;
use function esc_html;
use function esc_html__;
use function implode;
use function sanitize_key;
use function sprintf;
use function wp_date;

/**
 * Shows on every page that the site is protected, and what is open.
 */
final class AdminBar
{
    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_action('admin_bar_menu', $this->add(...), 100);
    }

    public static function time(int $time): string
    {
        $format = wp_date('Y-m-d', $time) === wp_date('Y-m-d') ? 'H:i' : 'Y-m-d H:i';

        return (string)wp_date($format, $time);
    }

    private function add(WP_Admin_Bar $bar): void
    {
        $openings = $this->plugin->openings->all();
        $labels = array_map(Plugin::label(...), array_keys($openings));
        /* translators: %s: list of what is open */
        $open = sprintf(__('Open: %s', 'wp-safe-staging'), implode(', ', $labels));
        $bar->add_node([
            'id' => 'safe-staging',
            'title' => $openings === []
                ? esc_html__('Protected site', 'wp-safe-staging')
                : '<span style="background:#b32d2e;color:#fff;padding:2px 8px;border-radius:3px">'
                    . esc_html($open) . '</span>',
        ] + (current_user_can(Openers::CAPABILITY) ? ['href' => AdminPage::url()] : []));
        foreach ($openings as $kind => $opening) {
            $bar->add_node([
                'id' => 'safe-staging-' . sanitize_key($kind),
                'parent' => 'safe-staging',
                'title' => esc_html(sprintf(
                    /* translators: 1: what is open, 2: time, 3: user name */
                    __('%1$s: open until %2$s, opened by %3$s', 'wp-safe-staging'),
                    Plugin::label($kind),
                    self::time($opening['until']),
                    $opening['by']
                )),
            ]);
        }
    }
}
