<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use function array_filter;
use function array_map;
use function chr;
use function count;
use function explode;
use function implode;
use function intdiv;
use function max;
use function mb_ord;
use function mb_str_split;
use function min;
use function preg_match;

/**
 * Writes "müller.example" as "xn--mller-kva.example" (RFC 3492), for servers without the extension
 * intl. Only a site with such a name loads this class.
 */
final class Punycode
{
    private const DIGITS = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /**
     * @param string $host in small letters
     */
    public static function encode(string $host): string
    {
        return implode('.', array_map(
            static fn(string $label): string => preg_match('/[^\x00-\x7f]/', $label) === 1
                ? 'xn--' . self::label($label)
                : $label,
            explode('.', $host)
        ));
    }

    private static function label(string $label): string
    {
        $points = array_map(static fn(string $letter): int => (int)mb_ord($letter, 'UTF-8'), mb_str_split($label, 1, 'UTF-8'));
        $output = implode('', array_map(chr(...), array_filter($points, static fn(int $point): bool => $point < 128)));
        $basic = $done = count(array_filter($points, static fn(int $point): bool => $point < 128));
        $output .= $basic > 0 ? '-' : '';
        $next = 128;
        $delta = 0;
        $bias = 72;
        while ($done < count($points)) {
            $smallest = min([0x10FFFF, ...array_filter($points, static fn(int $point): bool => $point >= $next)]);
            $delta += ($smallest - $next) * ($done + 1);
            $next = $smallest;
            foreach ($points as $point) {
                if ($point < $next) {
                    ++$delta;
                }
                if ($point !== $next) {
                    continue;
                }
                $output .= self::number($delta, $bias);
                $bias = self::bias($delta, $done + 1, $done === $basic);
                $delta = 0;
                ++$done;
            }
            ++$delta;
            ++$next;
        }

        return $output;
    }

    private static function number(int $number, int $bias): string
    {
        $output = '';
        $step = 36;
        while ($number >= ($limit = max(1, min(26, $step - $bias)))) {
            $output .= self::DIGITS[$limit + ($number - $limit) % (36 - $limit)];
            $number = intdiv($number - $limit, 36 - $limit);
            $step += 36;
        }

        return $output . self::DIGITS[$number];
    }

    private static function bias(int $delta, int $count, bool $isFirst): int
    {
        $delta = intdiv($delta, $isFirst ? 700 : 2);
        $delta += intdiv($delta, $count);
        $step = 0;
        while ($delta > 455) {
            $delta = intdiv($delta, 35);
            $step += 36;
        }

        return $step + intdiv(36 * $delta, $delta + 38);
    }
}
