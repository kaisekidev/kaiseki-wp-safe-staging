<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use function array_diff;
use function array_intersect;
use function array_keys;
use function array_map;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function rawurldecode;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function strtoupper;
use function substr;

/**
 * One kind of request: host, methods and path.
 *
 * "*.example.com" stands for every subdomain, the method "*" for every method, and "*" in a path
 * for any text. In a rule that allows, this text has no comma: in an Elasticsearch path, a comma
 * names a second index.
 */
final class RequestRule
{
    /**
     * @param string       $host
     * @param list<string> $methods
     * @param string       $path
     */
    public function __construct(
        private readonly string $host,
        private readonly array $methods,
        private readonly string $path,
    ) {
    }

    /**
     * @param mixed $rule an entry of the settings
     */
    public static function fromSettings(mixed $rule): ?self
    {
        if (!is_array($rule) || array_diff(array_keys($rule), ['host', 'method', 'path']) !== []) {
            return null;
        }
        $host = $rule['host'] ?? null;
        $path = $rule['path'] ?? null;
        $methods = $rule['method'] ?? null;
        if (is_string($methods)) {
            $methods = [$methods];
        }
        if (
            !is_string($host) || preg_match('/^(?:\*\.)?[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/iD', $host) !== 1
            || !is_string($path) || !str_starts_with($path, '/')
            || !is_array($methods) || $methods === []
        ) {
            return null;
        }
        $names = [];
        foreach ($methods as $method) {
            if (!is_string($method) || preg_match('/^(?:[a-z]+|\*)$/iD', $method) !== 1) {
                return null;
            }
            $names[] = strtoupper($method);
        }

        return new self(strtolower($host), $names, $path);
    }

    /**
     * Strict: for rules that let a request through.
     *
     * @param string $method
     * @param string $host
     * @param string $path
     */
    public function allows(string $method, string $host, string $path): bool
    {
        // cURL resolves "/a/../b" before it sends, a comma can name a second target, and servers
        // read "//" in different ways.
        return preg_match('~\.\.|%2e|/\./|%2c|//~i', $path) !== 1
            && $this->matches($method, $host, $path, '[^,]*');
    }

    /**
     * Wide: for rules that stop a request.
     *
     * @param string $method
     * @param string $host
     * @param string $path
     */
    public function blocks(string $method, string $host, string $path): bool
    {
        $plain = (string)preg_replace('~(?:/\.?(?=/))+~', '', rawurldecode($path));

        return $this->matches($method, $host, $path, '.*', 'i') || $this->matches($method, $host, $plain, '.*', 'i');
    }

    /**
     * Whether the rule is about this host, whatever the method and the path are.
     *
     * @param string $host
     */
    public function isFor(string $host): bool
    {
        return in_array($this->host, [$host, '*'], true)
            || (str_starts_with($this->host, '*.') && str_ends_with($host, substr($this->host, 1)));
    }

    private function matches(string $method, string $host, string $path, string $anyText, string $flags = ''): bool
    {
        $pattern = implode($anyText, array_map(
            static fn(string $part): string => preg_quote($part, '~'),
            explode('*', $this->path)
        ));

        return array_intersect([$method, '*'], $this->methods) !== []
            && $this->isFor($host)
            && preg_match('~^' . $pattern . '$~Ds' . $flags, $path) === 1;
    }
}
