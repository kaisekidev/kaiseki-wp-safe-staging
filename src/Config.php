<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function max;
use function min;
use function preg_match;
use function sprintf;
use function trim;

/**
 * The settings of the project, checked.
 *
 * A wrong entry is left out or replaced by the strict default, and noted as an error: it never
 * opens anything.
 */
final class Config
{
    private const KEYS = [
        'production_hosts',
        'visitors_in',
        'openers',
        'default_hours',
        'max_hours',
        'mail_to',
        'mail_requests',
        'allow_requests',
        'block_requests',
        'services',
        'gateways',
        'log_days',
        'log_max',
    ];

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> environments that visitors may see */
    public readonly array $visitorsIn;
    public readonly AddressList $openers;
    public readonly AddressList $mailTo;
    /** @var list<RequestRule> */
    public readonly array $mailRequests;
    /** @var list<RequestRule> */
    public readonly array $allowRequests;
    /** @var list<RequestRule> */
    public readonly array $blockRequests;
    /** @var array<string, list<RequestRule>> */
    public readonly array $services;
    /** @var list<string> payment methods that move no money */
    public readonly array $gateways;
    public readonly int $defaultSeconds;
    public readonly int $maxSeconds;
    public readonly int $logDays;
    public readonly int $logMax;

    public function __construct(mixed $settings)
    {
        if (!is_array($settings)) {
            $this->errors[] = 'The settings file must return an array.';
            $settings = ['visitors_in' => []];
        }
        foreach (array_diff(array_map(strval(...), array_keys($settings)), self::KEYS) as $key) {
            $this->errors[] = sprintf('Unknown setting "%s". Until this is correct, no environment is open to visitors.', $key);
            $settings['visitors_in'] = [];
        }

        $hosts = $this->strings($settings, 'production_hosts', []);
        if ($hosts === []) {
            $this->errors[] = 'The setting "production_hosts" must list the host names of the production site.';
        }
        $visitorsIn = $this->strings($settings, 'visitors_in', ['local', 'development']);
        if (in_array('production', $visitorsIn, true)) {
            // A staging site without an environment has this name.
            $this->errors[] = 'The setting "visitors_in" must not name "production". The production site is never blocked.';
        }
        $this->visitorsIn = array_values(array_diff($visitorsIn, ['production']));
        $this->openers = $this->addresses($settings, 'openers');
        $this->mailTo = $this->addresses($settings, 'mail_to');
        $this->mailRequests = $this->rules($settings['mail_requests'] ?? [], 'mail_requests');
        $this->allowRequests = $this->rules($settings['allow_requests'] ?? [], 'allow_requests');
        $errorsBefore = count($this->errors);
        $blockRequests = $this->rules($settings['block_requests'] ?? [], 'block_requests');
        // Nobody knows what a wrong rule wanted to stop, so all requests stop, also those that read.
        $this->blockRequests = count($this->errors) === $errorsBefore
            ? $blockRequests
            : [new RequestRule('*', ['*'], '/*')];
        $this->gateways = $this->strings($settings, 'gateways', []);
        $this->services = $this->serviceRules($settings['services'] ?? []);
        $this->maxSeconds = (int)($this->number($settings, 'max_hours', 24, 24) * 3600);
        $this->defaultSeconds = min(
            (int)($this->number($settings, 'default_hours', 2, 24) * 3600),
            $this->maxSeconds
        );
        $this->logDays = max(1, (int)$this->number($settings, 'log_days', 3, 30));
        $this->logMax = max(1, (int)$this->number($settings, 'log_max', 200, 2000));
    }

    /**
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @param array<array-key, mixed> $settings
     * @param string                  $key
     * @param list<string>            $default
     *
     * @return list<string>
     */
    private function strings(array $settings, string $key, array $default): array
    {
        if (!array_key_exists($key, $settings)) {
            return $default;
        }
        if (!is_array($settings[$key])) {
            $this->errors[] = sprintf('The setting "%s" must be a list.', $key);

            return [];
        }
        $strings = [];
        foreach ($settings[$key] as $value) {
            if (is_string($value) && trim($value) !== '') {
                $strings[] = trim($value);

                continue;
            }
            $this->errors[] = sprintf('The setting "%s" has an entry that is not a text.', $key);
        }

        return $strings;
    }

    /**
     * @param array<array-key, mixed> $settings
     * @param string                  $key
     */
    private function addresses(array $settings, string $key): AddressList
    {
        $valid = [];
        foreach ($this->strings($settings, $key, []) as $entry) {
            if (AddressList::isValidEntry($entry)) {
                $valid[] = $entry;

                continue;
            }
            $this->errors[] = sprintf(
                'The setting "%s" has the entry "%s". Write an address (name@example.com) or a domain (@example.com).',
                $key,
                $entry
            );
        }

        return new AddressList($valid);
    }

    /**
     * @param mixed  $rules
     * @param string $key
     *
     * @return list<RequestRule>
     */
    private function rules(mixed $rules, string $key): array
    {
        if (!is_array($rules)) {
            $this->errors[] = sprintf('The setting "%s" must be a list of rules.', $key);

            return [];
        }
        $valid = [];
        foreach ($rules as $entry) {
            $rule = RequestRule::fromSettings($entry);
            if ($rule !== null) {
                $valid[] = $rule;

                continue;
            }
            $this->errors[] = sprintf(
                'The setting "%s" has a wrong rule. A rule needs "host", "method" and "path", and the path starts with "/".',
                $key
            );
        }

        return $valid;
    }

    /**
     * @param mixed $services
     *
     * @return array<string, list<RequestRule>>
     */
    private function serviceRules(mixed $services): array
    {
        if (!is_array($services)) {
            $this->errors[] = 'The setting "services" must be a list of names with rules.';

            return [];
        }
        $valid = [];
        foreach ($services as $name => $rules) {
            if (!is_string($name) || preg_match('/^[a-z0-9_-]+$/D', $name) !== 1) {
                $this->errors[] = sprintf(
                    'The service "%s" needs a name of small letters, numbers, "-" and "_".',
                    (string)$name
                );

                continue;
            }
            $valid[$name] = $this->rules($rules, 'services › ' . $name);
        }

        return $valid;
    }

    /**
     * @param array<array-key, mixed> $settings
     * @param string                  $key
     * @param int                     $default
     * @param int                     $max
     */
    private function number(array $settings, string $key, int $default, int $max): float
    {
        $value = $settings[$key] ?? $default;
        if ((!is_int($value) && !is_float($value)) || !($value > 0)) {
            $this->errors[] = sprintf('The setting "%s" must be a number above 0.', $key);

            return (float)$default;
        }
        if ($value > $max) {
            $this->errors[] = sprintf('The setting "%s" can be at most %d.', $key, $max);

            return (float)$max;
        }

        return (float)$value;
    }
}
