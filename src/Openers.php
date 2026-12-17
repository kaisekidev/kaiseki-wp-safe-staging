<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use WP_Error;
use WP_User;
use wpdb;

use function __;
use function add_action;
use function add_filter;
use function defined;
use function get_userdata;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function strtolower;
use function wp_get_current_user;
use function wp_installing;

use const PHP_INT_MAX;

/**
 * Who may open something in the admin area: administrators with an address that the project names.
 *
 * The accounts on a staging site are a copy, and its mail is readable for every administrator. So
 * an address alone proves little: here, other accounts cannot get such an address, and other
 * administrators cannot change an account that has one, whatever its role is.
 */
final class Openers
{
    public const CAPABILITY = 'manage_options';

    public function __construct(private readonly wpdb $database, private readonly AddressList $addresses)
    {
    }

    public function register(): void
    {
        if ($this->addresses->isEmpty()) {
            return;
        }
        add_filter('wp_pre_insert_user_data', $this->keepAddress(...), PHP_INT_MAX, 3);
        add_action('user_profile_update_errors', $this->explain(...), 10, 3);
        add_filter('map_meta_cap', $this->protectAccounts(...), PHP_INT_MAX, 4);
    }

    public function areConfigured(): bool
    {
        return !$this->addresses->isEmpty();
    }

    public function mayOpen(WP_User $user): bool
    {
        return $user->exists()
            && $user->has_cap(self::CAPABILITY)
            && $this->addresses->contains($user->user_email);
    }

    /**
     * Whether a mail to this address is only for people who may open things (password links).
     *
     * @param string $address
     */
    public function isOpenersAddress(string $address): bool
    {
        return $this->addresses->contains($address);
    }

    /**
     * Nobody else gives an account an address that may open things: not on the profile page, not by
     * the link in the confirmation mail, not with a new account.
     *
     * @param mixed $data
     * @param bool  $isUpdate
     * @param ?int  $userId
     */
    private function keepAddress(mixed $data, bool $isUpdate, ?int $userId): mixed
    {
        if (!is_array($data) || !is_string($data['user_email'] ?? null) || $this->mayGiveAddress()) {
            return $data;
        }
        $address = $data['user_email'];
        $user = $isUpdate ? get_userdata((int)$userId) : false;
        $before = $user instanceof WP_User ? $user->user_email : '';
        if (!$this->addresses->contains($address) || strtolower($address) === strtolower($before)) {
            return $data;
        }
        if (!$isUpdate) {
            return [];
        }

        return ['user_email' => $before] + $data;
    }

    private function explain(WP_Error $errors, bool $isUpdate, object $user): void
    {
        $address = $user->user_email ?? null;
        if (!is_string($address) || !$this->addresses->contains($address) || $this->mayGiveAddress()) {
            return;
        }
        $before = $isUpdate && is_numeric($user->ID ?? null) ? get_userdata((int)$user->ID) : false;
        if ($before instanceof WP_User && strtolower($before->user_email) === strtolower($address)) {
            return;
        }
        $errors->add('safe_staging_address', __(
            'On this protected site, only a person who may open things can use an address of this domain.',
            'wp-safe-staging'
        ));
    }

    /**
     * @param mixed             $capabilities
     * @param string            $capability
     * @param int               $userId
     * @param array<int, mixed> $arguments
     */
    private function protectAccounts(mixed $capabilities, string $capability, int $userId, array $arguments): mixed
    {
        if (
            !in_array($capability, ['edit_user', 'delete_user', 'remove_user', 'promote_user'], true)
            || !is_numeric($arguments[0] ?? null) || (int)$arguments[0] === $userId
        ) {
            return $capabilities;
        }
        $target = get_userdata((int)$arguments[0]);
        $actor = get_userdata($userId);
        if (
            $target instanceof WP_User && $this->addresses->contains($target->user_email)
            && !($actor instanceof WP_User && $this->mayOpen($actor))
        ) {
            return ['do_not_allow'];
        }

        return $capabilities;
    }

    private function mayGiveAddress(): bool
    {
        return (defined('WP_CLI') && WP_CLI === true)
            || $this->isFirstAccount()
            || $this->mayOpen(wp_get_current_user());
    }

    /**
     * The installer makes the first account: there is nobody yet who could allow it. wp_installing()
     * alone proves nothing, because wp-activate.php sets it on every site.
     */
    private function isFirstAccount(): bool
    {
        return wp_installing() && $this->database->get_var((string)$this->database->prepare(
            'SELECT EXISTS (SELECT 1 FROM %i)',
            $this->database->users
        )) === '0';
    }
}
