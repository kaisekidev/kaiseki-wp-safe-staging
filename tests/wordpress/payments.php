<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

// Needs WooCommerce and WooCommerce Stripe Gateway. Each key here is invented.
const OPTION = 'woocommerce_stripe_settings';
const LIVE = [
    'enabled' => 'yes',
    'testmode' => 'no',
    'publishable_key' => 'pk_live_invented',
    'secret_key' => 'sk_live_invented',
    'webhook_secret' => 'whsec_invented',
    'refresh_token' => 'rt_invented',
    'test_publishable_key' => '',
    'test_secret_key' => '',
    'title' => 'Card',
];
global $wpdb;
$raw = static fn(): array => (array)maybe_unserialize($wpdb->get_var($wpdb->prepare(
    "SELECT option_value FROM $wpdb->options WHERE option_name = %s",
    OPTION
)));
$store = static function (array $settings) use ($wpdb): void {
    delete_option(OPTION);
    $wpdb->insert($wpdb->options, ['option_name' => OPTION, 'option_value' => serialize($settings), 'autoload' => 'yes']);
    wp_cache_flush();
};
$offered = static function (): array {
    WC()->payment_gateways()->payment_gateways = [];
    WC()->payment_gateways()->init();

    return array_keys(WC()->payment_gateways()->get_available_payment_gateways());
};
foreach (['bacs', 'cod', 'cheque'] as $id) {
    update_option("woocommerce_{$id}_settings", ['enabled' => 'yes', 'title' => $id]);
}
final class WC_Gateway_Safe_Staging_Test extends WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id = 'other_live_gateway';
        $this->enabled = 'yes';
    }

    public function is_available(): bool
    {
        return true;
    }
}
add_filter('woocommerce_payment_gateways', static fn(array $all): array => [...$all, WC_Gateway_Safe_Staging_Test::class]);
// So that Stripe asks no server for its account.
$sent = [];
add_filter('pre_http_request', static function (mixed $answer, array $arguments, string $url) use (&$sent): mixed {
    if ($answer === false) {
        $sent[] = $arguments['method'] . ' ' . $url . ' ' . json_encode($arguments['headers'] ?? []);

        return new WP_Error('test', 'The test sends nothing.');
    }

    return $answer;
}, PHP_INT_MAX, 3);

$store(LIVE);
$seen = get_option(OPTION);
ok('Stripe is in test mode', $seen['testmode'] === 'yes' && WC_Stripe_Mode::is_test());
ok('… and does not see a live key', !str_contains(serialize($seen), '_live_') && $seen['refresh_token'] === '');
$list = $offered();
ok('with live keys only, Stripe is not offered', !array_filter($list, static fn(string $id): bool => str_starts_with($id, 'stripe')), $list);
ok('another gateway is not offered', !in_array('other_live_gateway', $list, true), $list);
ok('the offline gateways are offered', array_diff(['bacs', 'cod', 'cheque'], $list) === [], $list);

$seen['title'] = 'New title';
update_option(OPTION, $seen);
ok('a save keeps the live keys and the mode in the database', $raw() === array_merge(LIVE, ['title' => 'New title']), $raw());
$gateway = new WC_Stripe_UPE_Payment_Gateway();
$gateway->update_option('capture', 'no');
ok('… also a save by the gateway', $raw()['secret_key'] === LIVE['secret_key'] && $raw()['testmode'] === 'no', $raw());
ok('… and the new value is there', $raw()['capture'] === 'no');

$sent = [];
WC_Stripe_API::set_secret_key('sk_live_invented');

try {
    WC_Stripe_API::request(['amount' => 1], 'charges');
} catch (Throwable) {
}
ok('a charge with a live key does not go out', $sent === [], $sent);
WC_Stripe_API::set_secret_key('sk_test_invented');

try {
    WC_Stripe_API::request(['amount' => 1], 'charges');
} catch (Throwable) {
}
ok('a charge with a test key goes out', count($sent) === 1 && str_contains($sent[0], 'api.stripe.com/v1/charges'), $sent);

$sent = [];
WC_Stripe::get_instance()->connect->refresh_connection();
ok('the refresh of the Stripe connection does not go out', $sent === [], $sent);

$store(['test_publishable_key' => 'pk_test_invented', 'test_secret_key' => 'sk_test_invented'] + LIVE);
WC_Stripe_API::set_secret_key('');
$list = $offered();
$kept = apply_filters('woocommerce_available_payment_gateways', ['stripe' => 1, 'stripe_klarna' => 1, 'other_live_gateway' => 1]);
ok('with test keys, Stripe may be offered', array_keys($kept) === ['stripe', 'stripe_klarna'], $kept);
echo '      offered now: ', implode(', ', $list), PHP_EOL;
delete_option(OPTION);
