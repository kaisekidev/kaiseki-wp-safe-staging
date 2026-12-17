<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use function add_filter;
use function array_filter;
use function array_merge;
use function base64_decode;
use function get_option;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function str_starts_with;
use function strtolower;

use const ARRAY_FILTER_USE_KEY;
use const PHP_INT_MAX;

/**
 * Keeps WooCommerce away from real money. There is no opening for this.
 *
 * Stripe runs in test mode and does not see its live keys. Other payment methods are offered only
 * when they move no money: the offline methods of WooCommerce and those that the project names.
 */
final class PaymentGuard
{
    private const STRIPE = 'woocommerce_stripe_settings';
    private const STRIPE_FORCED = [
        'testmode' => 'yes',
        'publishable_key' => '',
        'secret_key' => '',
        'webhook_secret' => '',
        'refresh_token' => '',
    ];
    private const OFFLINE = ['bacs', 'cheque', 'cod'];

    private bool $isRaw = false;

    /**
     * @param list<string> $gateways
     */
    public function __construct(private readonly array $gateways)
    {
    }

    public function register(): void
    {
        add_filter('option_' . self::STRIPE, $this->forceTestMode(...), PHP_INT_MAX);
        add_filter('pre_update_option_' . self::STRIPE, $this->keepStoredKeys(...), PHP_INT_MAX);
        add_filter('woocommerce_available_payment_gateways', $this->harmless(...), PHP_INT_MAX);
    }

    /**
     * @param list<string> $headers
     */
    public static function hasLiveKey(array $headers): bool
    {
        return self::hasKey($headers, '/^(?:sk|rk|pk)_live_/');
    }

    /**
     * @param list<string> $headers
     */
    public static function hasTestKey(array $headers): bool
    {
        return self::hasKey($headers, '/^(?:sk|rk)_test_/');
    }

    /**
     * @param list<string> $headers
     * @param string       $pattern
     */
    private static function hasKey(array $headers, string $pattern): bool
    {
        foreach ($headers as $header) {
            if (preg_match('/^authorization:\s*(basic|bearer)\s+(\S+)/i', $header, $match) !== 1) {
                continue;
            }
            $key = strtolower($match[1]) === 'basic' ? (string)base64_decode($match[2], true) : $match[2];
            if (preg_match($pattern, $key) === 1) {
                return true;
            }
        }

        return false;
    }

    private function forceTestMode(mixed $settings): mixed
    {
        return is_array($settings) && !$this->isRaw ? array_merge($settings, self::STRIPE_FORCED) : $settings;
    }

    /**
     * A save in the admin area brings the forced values back: the stored ones stay as they are.
     *
     * @param mixed $settings
     */
    private function keepStoredKeys(mixed $settings): mixed
    {
        if (!is_array($settings)) {
            return $settings;
        }
        $this->isRaw = true;
        $stored = get_option(self::STRIPE);
        $this->isRaw = false;
        foreach (self::STRIPE_FORCED as $key => $forced) {
            if (($settings[$key] ?? null) === $forced && is_array($stored) && isset($stored[$key])) {
                $settings[$key] = $stored[$key];
            }
        }

        return $settings;
    }

    private function harmless(mixed $gateways): mixed
    {
        if (!is_array($gateways)) {
            return $gateways;
        }
        $settings = get_option(self::STRIPE);
        $key = is_array($settings) ? $settings['test_secret_key'] ?? '' : '';
        $hasTestKey = is_string($key) && preg_match('/^(?:sk|rk)_test_/', $key) === 1;

        return array_filter(
            $gateways,
            fn(string $id): bool => $id === 'stripe' || str_starts_with($id, 'stripe_')
                ? $hasTestKey
                : in_array($id, [...self::OFFLINE, ...$this->gateways], true),
            ARRAY_FILTER_USE_KEY
        );
    }
}
