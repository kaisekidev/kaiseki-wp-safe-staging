<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use Closure;
use wpdb;

use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function constant;
use function defined;
use function do_action;
use function hash_equals;
use function hash_hmac;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function md5;
use function min;
use function str_starts_with;
use function strlen;
use function substr;
use function time;
use function wp_cache_delete;
use function wp_json_encode;

use const ARRAY_FILTER_USE_KEY;

/**
 * What is open now, until when, and who opened it.
 *
 * Each opening is signed with the keys from the configuration of this site, its address and the
 * time when its options table was created. A row from another site, a changed row, and any row
 * after a database import (which creates the table again) have a wrong signature and count as
 * closed.
 *
 * @phpstan-type Opening array{kind: string, start: int, until: int, by: string}
 */
final class Openings
{
    public const VISITORS = 'visitors';
    public const MAIL = 'mail';
    public const CRON = 'cron';
    private const SERVICE = 'service:';
    private const OPTION = 'safe_staging_openings';

    /** @var array<string, Opening>|null */
    private ?array $openings = null;
    private ?string $tableCreated = null;

    public function __construct(
        private readonly wpdb $database,
        private readonly Config $config,
        private readonly string $home,
        private readonly string $secret,
    ) {
    }

    /**
     * The keys and salts of this site, or an empty string when they are missing or too short.
     */
    public static function secretFromConfiguration(): string
    {
        $secret = '';
        foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY'] as $name) {
            $value = defined($name) ? constant($name) : '';
            if (!is_string($value) || strlen($value) < 32 || $value === 'put your unique phrase here') {
                return '';
            }
            $secret .= $value;
        }

        return $secret;
    }

    public function canOpen(): bool
    {
        return $this->secret !== '';
    }

    /**
     * @return list<string>
     */
    public function kinds(): array
    {
        return [
            self::VISITORS,
            self::MAIL,
            self::CRON,
            ...array_map(static fn(string $name): string => self::SERVICE . $name, array_keys($this->config->services)),
        ];
    }

    public function isOpen(string $kind): bool
    {
        return isset($this->all()[$kind]);
    }

    /**
     * The name of the service that is open, if any.
     */
    public function openService(): ?string
    {
        foreach (array_keys($this->all()) as $kind) {
            if (str_starts_with($kind, self::SERVICE)) {
                return substr($kind, strlen(self::SERVICE));
            }
        }

        return null;
    }

    /**
     * @return array<string, Opening> by kind
     */
    public function all(): array
    {
        $this->openings ??= $this->load();

        return array_filter(
            $this->openings,
            static fn(array $opening): bool => $opening['start'] <= time() && $opening['until'] > time()
        );
    }

    /**
     * Opens one kind. A second service closes the first: only one service is open at a time.
     *
     * @param string $kind
     * @param int    $seconds
     * @param string $by
     */
    public function open(string $kind, int $seconds, string $by): bool
    {
        if (!$this->canOpen() || !in_array($kind, $this->kinds(), true) || $seconds < 1) {
            return false;
        }
        $this->openings = null;
        $now = time();
        // Before anything counts as open, and before the list is read: this can take a while. While
        // cron is open, waiting jobs are new ones: they run as usual. So are jobs that become due
        // from now on, because another person can open cron in this time.
        if ($kind === self::CRON && !$this->isOpen(self::CRON)) {
            do_action('safe_staging_before_cron_opens', $now);
        }

        return $this->change(function (array $openings) use ($kind, $seconds, $by): array {
            if (str_starts_with($kind, self::SERVICE)) {
                $openings = $this->withoutServices($openings);
            }
            $openings[$kind] = [
                'kind' => $kind,
                'start' => time(),
                'until' => time() + min($seconds, $this->config->maxSeconds),
                'by' => $by,
            ];

            return $openings;
        }, fn(): bool => $this->isOpen($kind));
    }

    /**
     * @param string $kind one kind, or "all"
     *
     * @return bool whether it is closed now
     */
    public function close(string $kind): bool
    {
        return $this->change(
            static fn(array $openings): array => $kind === 'all' ? [] : array_diff_key($openings, [$kind => true]),
            fn(): bool => $kind === 'all' ? $this->all() === [] : !$this->isOpen($kind)
        );
    }

    /**
     * Reads the list, changes it, writes it, and reads it again. Two people can do this at the same
     * time: without the lock, the second one would write back what the first one closed.
     *
     * @param Closure(array<string, Opening>): array<string, Opening> $change
     * @param Closure(): bool                                         $isDone
     */
    private function change(Closure $change, Closure $isDone): bool
    {
        // The lock is for the whole database server.
        $lock = 'safe_staging_' . md5($this->home . '|' . $this->database->options);
        $hasLock = $this->database->get_var((string)$this->database->prepare('SELECT GET_LOCK(%s, 10)', $lock));
        if ($hasLock !== '1') {
            return false;
        }

        try {
            $this->openings = null;
            $this->save($change($this->all()));

            return $isDone();
        } finally {
            $this->database->get_var((string)$this->database->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * Signs a value with the secret of this site, for one request to itself.
     *
     * @param string $value
     */
    public function sign(string $value): string
    {
        return $this->secret === '' ? '' : hash_hmac('sha256', $value . '|' . $this->home, $this->secret);
    }

    /**
     * @return array<string, Opening>
     */
    private function load(): array
    {
        if (!$this->canOpen()) {
            return [];
        }
        // Straight from the database: an object cache can still hold the row from before an import.
        $suppressed = $this->database->suppress_errors();
        $stored = $this->database->get_var((string)$this->database->prepare(
            'SELECT option_value FROM %i WHERE option_name = %s',
            $this->database->options,
            self::OPTION
        ));
        $this->database->suppress_errors($suppressed);

        $rows = is_string($stored) ? json_decode($stored, true) : null;
        $openings = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $opening = $this->verified($row);
            if ($opening !== null) {
                $openings[$opening['kind']] = $opening;
            }
        }

        return $openings;
    }

    /**
     * @param mixed $row
     *
     * @return Opening|null
     */
    private function verified(mixed $row): ?array
    {
        if (
            !is_array($row)
            || !is_string($row['kind'] ?? null) || !is_string($row['by'] ?? null)
            || !is_int($row['start'] ?? null) || !is_int($row['until'] ?? null)
            || !is_string($row['signature'] ?? null)
        ) {
            return null;
        }
        $opening = [
            'kind' => $row['kind'],
            'start' => $row['start'],
            'until' => $row['until'],
            'by' => $row['by'],
        ];
        $isValid = in_array($opening['kind'], $this->kinds(), true)
            && $opening['until'] > time()
            && $opening['until'] - $opening['start'] <= $this->config->maxSeconds
            && $this->tableCreated() !== ''
            && hash_equals($this->signature($opening), $row['signature']);

        return $isValid ? $opening : null;
    }

    /**
     * Straight to the database, as in load(): update_option() compares with the object cache, and
     * writes nothing when an old value there is equal.
     *
     * @param array<string, Opening> $openings
     */
    private function save(array $openings): void
    {
        $rows = [];
        foreach ($openings as $opening) {
            $rows[] = $opening + ['signature' => $this->signature($opening)];
        }
        $this->database->query((string)$this->database->prepare(
            'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)
            ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)',
            $this->database->options,
            self::OPTION,
            (string)wp_json_encode($rows),
            'no'
        ));
        wp_cache_delete(self::OPTION, 'options');
        $this->openings = null;
        $this->tableCreated = null;
    }

    /**
     * @param Opening $opening
     */
    private function signature(array $opening): string
    {
        return $this->sign((string)wp_json_encode([
            $opening['kind'],
            $opening['start'],
            $opening['until'],
            $opening['by'],
            $this->tableCreated(),
        ]));
    }

    /**
     * Empty when the database does not tell: then nothing counts as open.
     */
    private function tableCreated(): string
    {
        if ($this->tableCreated === null) {
            $created = $this->database->get_var((string)$this->database->prepare(
                'SELECT UNIX_TIMESTAMP(CREATE_TIME) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                $this->database->options
            ));
            $this->tableCreated = is_string($created) ? $created : '';
        }

        return $this->tableCreated;
    }

    /**
     * @param array<string, Opening> $openings
     *
     * @return array<string, Opening>
     */
    private function withoutServices(array $openings): array
    {
        return array_filter(
            $openings,
            static fn(string $kind): bool => !str_starts_with($kind, self::SERVICE),
            ARRAY_FILTER_USE_KEY
        );
    }
}
