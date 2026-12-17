<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use Throwable;
use WP_CLI;

use function __;
use function add_action;
use function add_filter;
use function array_filter;
use function array_intersect_key;
use function array_merge;
use function array_values;
use function auth_redirect;
use function defined;
use function esc_html;
use function esc_html__;
use function esc_url;
use function home_url;
use function in_array;
use function is_admin;
use function is_array;
use function is_blog_installed;
use function is_file;
use function is_string;
use function is_user_logged_in;
use function nocache_headers;
use function parse_url;
use function realpath;
use function rest_get_url_prefix;
use function sprintf;
use function status_header;
use function str_starts_with;
use function trim;
use function WP_CLI\Utils\is_plugin_skipped;
use function wp_die;
use function wp_doing_ajax;
use function wp_get_nocache_headers;
use function wp_installing;
use function wp_login_url;
use function wp_register_plugin_realpath;
use function wp_send_json;
use function wp_unslash;

use const PHP_INT_MAX;
use const PHP_INT_MIN;
use const PHP_SAPI;
use const PHP_URL_PATH;

/**
 * Lets only logged-in users in, at every entry point of WordPress.
 *
 * Restricted Site Access checks only requests that show a page. So this class checks first, on
 * "init", and keeps that plugin active as a second line: whatever its settings from the database
 * say, nobody gets past the check here.
 */
final class VisitorGuard
{
    private const PLUGIN = 'restricted-site-access/restricted_site_access.php';
    /** What wp-cron.php and "Run now" of WP Crontrol read. */
    private const CRON_PARAMETERS = ['doing_wp_cron' => 1, 'crontrol-single-event' => 1, CronGuard::RUN_ONE => 1];

    private static ?string $pluginError = null;

    public function __construct(private readonly Openings $openings)
    {
    }

    public function register(): void
    {
        add_action('init', $this->block(...), PHP_INT_MIN);
        add_filter('pre_option_blog_public', $this->blogPublic(...), PHP_INT_MAX);
        add_filter('wp_headers', $this->noCacheHeaders(...), PHP_INT_MAX);
        add_filter('pre_option_users_can_register', $this->registration(...), PHP_INT_MAX);

        if (!self::hasPlugin() || $this->isPluginSkipped()) {
            return;
        }
        add_action('muplugins_loaded', $this->loadPlugin(...), PHP_INT_MAX);
        add_filter('option_active_plugins', $this->withPlugin(...), PHP_INT_MAX);
        add_filter('default_option_active_plugins', $this->withPlugin(...), PHP_INT_MAX);
        add_filter('pre_update_option_active_plugins', $this->withPlugin(...), PHP_INT_MAX);
        add_filter('plugin_action_links_' . self::PLUGIN, $this->withoutDeactivateLink(...), PHP_INT_MAX);
        add_action('deactivate_plugin', $this->explainDeactivation(...));
        add_filter('restricted_site_access_is_restricted', $this->isRestricted(...), PHP_INT_MAX);
    }

    public static function hasPlugin(): bool
    {
        return is_file(WP_PLUGIN_DIR . '/' . self::PLUGIN);
    }

    /**
     * Why Restricted Site Access does not run although it is installed.
     */
    public static function pluginError(): ?string
    {
        return self::$pluginError;
    }

    /**
     * Loads the plugin shortly before WordPress does it. An error in it must not stop the login: it
     * is only the second line here.
     */
    private function loadPlugin(): void
    {
        $file = WP_PLUGIN_DIR . '/' . self::PLUGIN;

        try {
            wp_register_plugin_realpath($file);
            include_once $file;
        } catch (Throwable $error) {
            self::$pluginError = $error->getMessage();
        }
    }

    /**
     * With "wp --skip-plugins" a person can repair a site whose plugins stop PHP, this one too.
     */
    private function isPluginSkipped(): bool
    {
        return defined('WP_CLI') && WP_CLI === true && is_plugin_skipped(WP_PLUGIN_DIR . '/' . self::PLUGIN);
    }

    private function block(): void
    {
        if ($this->openings->isOpen(Openings::VISITORS) || is_user_logged_in()) {
            return;
        }
        if ($this->isScript('wp-cron.php')) {
            // It shows nothing, and the cron guard decides what runs. A plugin that answers a parameter
            // finds none here, as long as it does not read the address of the request itself.
            $_GET = $_REQUEST = array_intersect_key($_GET, self::CRON_PARAMETERS);
            $_POST = [];

            return;
        }
        if ($this->isException()) {
            return;
        }
        if (is_admin() && !wp_doing_ajax()) {
            auth_redirect();
        }
        status_header(403);
        nocache_headers();
        $text = __('This is a protected copy of the website. Please log in to see it.', 'wp-safe-staging');
        if ($this->isRestRequest()) {
            wp_send_json(['code' => 'rest_not_logged_in', 'message' => $text, 'data' => ['status' => 401]], 401);
        }
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';
        wp_die(
            sprintf(
                '<h1>%s</h1><p>%s</p><p><a class="button" href="%s">%s</a></p>',
                esc_html__('Protected site', 'wp-safe-staging'),
                esc_html($text),
                esc_url(wp_login_url($uri)),
                esc_html__('Log in', 'wp-safe-staging')
            ),
            esc_html__('Protected site', 'wp-safe-staging'),
            ['response' => 403]
        );
    }

    /**
     * The login page, the command line, and the installer of an empty site.
     */
    private function isException(): bool
    {
        return PHP_SAPI === 'cli'
            || $this->isScript('wp-login.php')
            || (wp_installing() && !is_blog_installed());
    }

    private function isScript(string $name): bool
    {
        $script = is_string($_SERVER['SCRIPT_FILENAME'] ?? null) ? realpath($_SERVER['SCRIPT_FILENAME']) : false;

        return PHP_SAPI !== 'cli' && $script !== false && $script === realpath(ABSPATH . $name);
    }

    /**
     * Nobody makes an account while the site is closed. The settings page and WP-CLI
     * still see the stored value.
     *
     * @param mixed $value
     */
    private function registration(mixed $value): mixed
    {
        return PHP_SAPI === 'cli' || is_admin() || $this->openings->isOpen(Openings::VISITORS) ? $value : 0;
    }

    private function isRestRequest(): bool
    {
        if (isset($_GET['rest_route'])) {
            return true;
        }
        $path = is_string($_SERVER['REQUEST_URI'] ?? null) ? parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) : '';
        $prefix = '/' . trim((string)parse_url(home_url('/'), PHP_URL_PATH) . rest_get_url_prefix(), '/');

        return is_string($path) && str_starts_with($path . '/', $prefix . '/');
    }

    /**
     * 2 means "restricted" to the plugin. Without the plugin, WordPress would take it as "public".
     */
    private function blogPublic(): string
    {
        return self::hasPlugin() && self::$pluginError === null && !$this->openings->isOpen(Openings::VISITORS) ? '2' : '0';
    }

    private function isRestricted(mixed $isRestricted): mixed
    {
        return $this->openings->isOpen(Openings::VISITORS) ? false : $isRestricted;
    }

    /**
     * A cache in front of the site must not keep a page that was open for two hours.
     *
     * @param mixed $headers
     */
    private function noCacheHeaders(mixed $headers): mixed
    {
        return is_array($headers) ? array_merge($headers, wp_get_nocache_headers()) : $headers;
    }

    /**
     * @param mixed $plugins
     *
     * @return list<mixed>
     */
    private function withPlugin(mixed $plugins): array
    {
        $plugins = is_array($plugins) ? array_values($plugins) : [];
        if (self::$pluginError !== null) {
            return array_values(array_filter($plugins, static fn(mixed $plugin): bool => $plugin !== self::PLUGIN));
        }

        return in_array(self::PLUGIN, $plugins, true) ? $plugins : [...$plugins, self::PLUGIN];
    }

    private function withoutDeactivateLink(mixed $links): mixed
    {
        if (!is_array($links)) {
            return $links;
        }
        unset($links['deactivate']);

        return ['safe-staging' => esc_html__('Always active on a protected site', 'wp-safe-staging')] + $links;
    }

    private function explainDeactivation(string $plugin): void
    {
        if ($plugin === self::PLUGIN && defined('WP_CLI') && WP_CLI === true) {
            WP_CLI::warning('Restricted Site Access stays active: this site is protected.');
        }
    }
}
