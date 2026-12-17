<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use WP_Error;
use WpOrg\Requests\Capability;
use WpOrg\Requests\Requests;

use function add_filter;
use function array_filter;
use function array_map;
use function array_values;
use function debug_backtrace;
use function dirname;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_iterable;
use function is_scalar;
use function is_string;
use function parse_url;
use function preg_grep;
use function preg_match;
use function rtrim;
use function serialize;
use function str_replace;
use function str_starts_with;
use function stripos;
use function strtolower;
use function strtoupper;
use function trim;

use const DEBUG_BACKTRACE_IGNORE_ARGS;
use const PHP_INT_MAX;
use const PHP_URL_HOST;
use const PHP_URL_PORT;

/**
 * Stops requests that write to other servers.
 *
 * "pre_http_request" answers the caller with a WP_Error, as if the server did not answer: plugins
 * expect that case, while an invented answer could make them store a wrong state. The transport
 * below it sees every request again, also redirects and direct calls of the Requests library.
 */
final class RequestGuard
{
    /** Calls of WordPress itself that only read, but use POST. */
    private const ALLOWED = [
        ['host' => 'api.wordpress.org', 'method' => 'POST', 'path' => '/core/*'],
        ['host' => 'api.wordpress.org', 'method' => 'POST', 'path' => '/plugins/*'],
        ['host' => 'api.wordpress.org', 'method' => 'POST', 'path' => '/themes/*'],
        ['host' => 'api.wordpress.org', 'method' => 'POST', 'path' => '/translations/*'],
    ];

    /** Heartbeats: a GET that tells a monitor "production is fine". */
    private const BLOCKED = [
        ['host' => 'uptime.betterstack.com', 'method' => '*', 'path' => '/api/v1/heartbeat/*'],
        ['host' => 'betteruptime.com', 'method' => '*', 'path' => '/api/v1/heartbeat/*'],
        ['host' => 'heartbeat.uptimerobot.com', 'method' => '*', 'path' => '/*'],
        ['host' => 'push.statuscake.com', 'method' => '*', 'path' => '/*'],
        ['host' => 'hc-ping.com', 'method' => '*', 'path' => '/*'],
        ['host' => 'cronitor.link', 'method' => '*', 'path' => '/*'],
        ['host' => 'nosnch.in', 'method' => '*', 'path' => '/*'],
    ];

    /** The reading calls of Elasticsearch, on a server that "allow_requests" names. */
    private const SEARCH = '~/(?:_search|_msearch|_mget|_count)$~D';

    /** @var list<RequestRule> */
    private readonly array $allowed;
    /** @var list<RequestRule> */
    private readonly array $blocked;

    public function __construct(
        private readonly Openings $openings,
        private readonly Config $config,
        private readonly Log $log,
        private readonly MailGuard $mail,
        private readonly string $home,
    ) {
        $rules = static fn(array $list): array => array_values(
            array_filter(array_map(RequestRule::fromSettings(...), $list), is_object(...))
        );
        $this->allowed = [...$rules(self::ALLOWED), ...$config->allowRequests];
        $this->blocked = [...$rules(self::BLOCKED), ...$config->blockRequests];
    }

    public function register(): void
    {
        add_filter('pre_http_request', $this->answer(...), PHP_INT_MAX, 3);

        GuardedTransport::$guard = $this;
        foreach ([[], [Capability::SSL => true], [Capability::SSL => false]] as $capabilities) {
            Requests::$transport[serialize($capabilities)] = GuardedTransport::class;
        }
    }

    /**
     * @param string $url
     * @param string $method
     * @param mixed  $headers an array or a text
     */
    public function isAllowed(string $url, string $method, mixed $headers = []): bool
    {
        $parts = (array)parse_url($url);
        $host = rtrim(strtolower($parts['host'] ?? ''), '.');
        $path = $parts['path'] ?? '/';
        $method = strtoupper(trim($method));
        $headers = $this->headerLines($headers);

        if ($host === '' || PaymentGuard::hasLiveKey($headers)) {
            return false;
        }
        foreach ($this->blocked as $rule) {
            if ($rule->blocks($method, $host, $path)) {
                return false;
            }
        }
        $changesMethod = preg_grep('/^x-(?:http-)?method(?:-override)?:/i', $headers) !== [];
        if (in_array($method, ['GET', 'HEAD'], true) && !$changesMethod) {
            return true;
        }
        // Programs read such addresses in different ways: nobody can say where the request goes.
        if (isset($parts['user']) || preg_match('/[\s\\\\\x00-\x1f]/', $url) === 1) {
            return false;
        }
        if ($this->isOwnAddress($url) || ($host === 'api.stripe.com' && PaymentGuard::hasTestKey($headers))) {
            return true;
        }
        if ($method === 'POST' && !$changesMethod && preg_match(self::SEARCH, $path) === 1) {
            foreach ($this->config->allowRequests as $rule) {
                if ($rule->isFor($host)) {
                    return true;
                }
            }
        }
        $service = $this->openings->openService();
        $rules = [
            ...$this->allowed,
            ...($service !== null ? $this->config->services[$service] ?? [] : []),
            ...($this->mail->isSending() ? $this->config->mailRequests : []),
        ];

        foreach ($rules as $rule) {
            if ($rule->allows($method, $host, $path)) {
                return true;
            }
        }

        return false;
    }

    public function log(string $url, string $method): void
    {
        $parts = parse_url($url);
        $this->log->addRequest([
            'method' => strtoupper(trim($method)),
            'host' => strtolower($parts['host'] ?? ''),
            'path' => self::withoutSecrets($parts['path'] ?? '/'),
            'caller' => self::caller(),
        ]);
    }

    /**
     * Some services have the key in the path. A part that looks like a key becomes "*", which is
     * also what a rule in the settings needs.
     *
     * @param string $path
     */
    public static function withoutSecrets(string $path): string
    {
        return implode('/', array_map(
            static fn(string $part): string => preg_match('~^(?=.*\d).{9,}$|^.{24,}$~D', $part) === 1 ? '*' : $part,
            explode('/', $path)
        ));
    }

    private function answer(mixed $answer, mixed $arguments, string $url): mixed
    {
        $arguments = is_array($arguments) ? $arguments : [];
        $method = is_string($arguments['method'] ?? null) ? $arguments['method'] : 'GET';
        if ($answer !== false || $this->isAllowed($url, $method, $arguments['headers'] ?? [])) {
            return $answer;
        }
        $this->log($url, $method);

        return new WP_Error('http_request_not_executed', 'Safe Staging blocked this request to another server.');
    }

    private function isOwnAddress(string $url): bool
    {
        $host = static fn(string $address): string => strtolower((string)parse_url($address, PHP_URL_HOST));
        $port = static fn(string $address): int => (int)(
            parse_url($address, PHP_URL_PORT) ?? (stripos($address, 'http://') === 0 ? 80 : 443)
        );

        return $host($url) === $host($this->home) && in_array($port($url), [$port($this->home), 80, 443], true);
    }

    /**
     * @param mixed $headers
     *
     * @return list<string>
     */
    private function headerLines(mixed $headers): array
    {
        if (is_string($headers)) {
            return explode("\n", str_replace("\r", '', $headers));
        }
        $lines = [];
        foreach (is_iterable($headers) ? $headers : [] as $name => $value) {
            foreach ((array)$value as $line) {
                $lines[] = (is_string($name) ? $name . ': ' : '') . (is_scalar($line) ? (string)$line : '');
            }
        }

        return $lines;
    }

    /**
     * The folder of the plugin or theme that made the request.
     */
    private static function caller(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = $frame['file'] ?? '';
            if (
                !str_starts_with($file, dirname(__DIR__) . '/')
                && preg_match('~/((?:mu-)?plugins|themes)/([^/]+)~', $file, $match) === 1
                && $match[2] !== 'wp-safe-staging'
            ) {
                return $match[1] . '/' . $match[2];
            }
        }

        return 'WordPress';
    }
}
