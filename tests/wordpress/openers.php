<?php

declare(strict_types=1);

require __DIR__ . '/lib.php';

// The settings of the test allow openers at this domain.
$domain = 'team.example';
$name = 'safe-staging-' . wp_generate_password(6, false);
$make = static function (string $login, string $address, string $role): WP_User {
    $id = wp_insert_user(['user_login' => $login, 'user_email' => $address, 'user_pass' => 'x', 'role' => $role]);

    return new WP_User(is_int($id) ? $id : 0);
};
$plugin = (new ReflectionClass(Kaiseki\WordPress\SafeStaging\Plugin::class))->getStaticPropertyValue('instance');
$mayOpen = static fn(WP_User $user): bool => $plugin->openers->mayOpen(new WP_User($user->ID));

$opener = $make($name . 'a', $name . 'a@' . $domain, 'administrator');
$editor = $make($name . 'b', $name . 'b@' . $domain, 'editor');
$other = $make($name . 'c', $name . 'c@example.invalid', 'administrator');
$subdomain = $make($name . 'd', $name . 'd@x.' . $domain, 'administrator');
$longer = $make($name . 'e', $name . 'e@' . $domain . '.example', 'administrator');
ok('an administrator with a right address may open', $mayOpen($opener));
ok('an editor may not', !$mayOpen($editor));
ok('an administrator with another address may not', !$mayOpen($other));
ok('a subdomain is another domain', !$mayOpen($subdomain));
ok('a longer domain is another domain', !$mayOpen($longer));
ok('nobody may not', !$mayOpen(new WP_User(0)));

ok('another administrator cannot edit the account', !user_can($other, 'edit_user', $opener->ID));
ok('… and not delete it', !user_can($other, 'delete_user', $opener->ID));
ok('a person who may open can edit it', user_can($opener, 'edit_user', $opener->ID));
wp_set_current_user($opener->ID); // WooCommerce looks at the current user here.
ok('… and can edit others', user_can($opener, 'edit_user', $other->ID));
wp_set_current_user(0);
ok('everybody can edit the own account', user_can($other, 'edit_user', $other->ID));

require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ([$opener, $editor, $other, $subdomain, $longer] as $user) {
    wp_delete_user($user->ID);
}
