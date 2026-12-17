<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use function array_unique;
use function array_values;
use function preg_match;
use function preg_match_all;
use function str_starts_with;
use function strpos;
use function strtolower;
use function substr;
use function trim;

/**
 * A list of email addresses and domains ("name@example.com", "@example.com").
 *
 * The match is strict: the whole address, or the whole domain after the only "@". A subdomain
 * does not match its parent domain.
 */
final class AddressList
{
    private const ADDRESS = '/^[^@\s<>,;:"\'()\\\\\[\]\x00-\x1f\x7f]+@[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D';

    /**
     * @param list<string> $entries
     */
    public function __construct(private readonly array $entries)
    {
    }

    public static function isValidEntry(string $entry): bool
    {
        $entry = strtolower($entry);

        return preg_match(self::ADDRESS, str_starts_with($entry, '@') ? 'x' . $entry : $entry) === 1;
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }

    public function contains(string $address): bool
    {
        $address = strtolower(trim($address));
        if (preg_match(self::ADDRESS, $address) !== 1) {
            return false;
        }
        $domain = substr($address, (int)strpos($address, '@'));
        foreach ($this->entries as $entry) {
            $entry = strtolower($entry);
            if ($entry === $address || $entry === $domain) {
                return true;
            }
        }

        return false;
    }

    /**
     * All parts of a header value or a "To" string that hold an "@".
     *
     * @param string $text
     *
     * @return list<string>
     */
    public static function addressesIn(string $text): array
    {
        preg_match_all('/[^\s<>,;:"]*@[^\s<>,;"]*/', $text, $matches);

        return array_values(array_unique($matches[0]));
    }
}
