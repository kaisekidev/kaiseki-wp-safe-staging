<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Kaiseki\WordPress\SafeStaging\AddressList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressListTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'the address' => ['one@example.org', true];
        yield 'another address of its domain' => ['two@example.org', false];
        yield 'a longer address' => ['otherone@example.org', false];
        yield 'an address with more behind it' => ['one@example.org.evil.test', false];
        yield 'the domain' => ['any.name+tag@example.com', true];
        yield 'capital letters' => ['Any@EXAMPLE.com', true];
        yield 'a subdomain' => ['a@sub.example.com', false];
        yield 'a longer domain' => ['a@example.com.evil.test', false];
        yield 'a domain with the same end' => ['a@notexample.com', false];
        yield 'two @' => ['a@example.com@evil.test', false];
        yield 'two @, the other way' => ['a@evil.test@example.com', false];
        yield 'a quoted @' => ['"a@evil.test"@example.com', false];
        yield 'a second line' => ["a@example.com\nb@evil.test", false];
        yield 'a list' => ['a@example.com,b@evil.test', false];
        yield 'a name' => ['A <a@example.com>', false];
        yield 'no name' => ['@example.com', false];
        yield 'nothing' => ['', false];
    }

    #[DataProvider('addresses')]
    public function testMatchesStrictly(string $address, bool $isInList): void
    {
        self::assertSame($isInList, (new AddressList(['one@example.org', '@Example.com']))->contains($address));
    }

    public function testFindsAddressesInAHeader(): void
    {
        self::assertSame(
            ['a@example.com', 'b@example.com', 'c@example.com'],
            AddressList::addressesIn("A <a@example.com>, b@example.com;\r\n \"C\" <c@example.com>")
        );
    }
}
