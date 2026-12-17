<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use wpdb;

use function add_action;
use function array_filter;
use function bin2hex;
use function get_option;
use function gmdate;
use function is_array;
use function json_decode;
use function md5;
use function random_bytes;
use function serialize;
use function time;
use function update_option;
use function wp_installing;
use function wp_json_encode;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PARTIAL_OUTPUT_ON_ERROR;

/**
 * Keeps caught mail and blocked requests for a few days, in a table of its own: exports and the
 * search of WordPress do not know it.
 *
 * @phpstan-type Entry array{id: int, hits: int, time: int, data: array<array-key, mixed>}
 */
final class Log
{
    public const MAIL = 'mail';
    public const REQUEST = 'request';
    private const CLEANED = 'safe_staging_cleaned';

    public function __construct(private readonly wpdb $database, private readonly Config $config)
    {
    }

    public function register(): void
    {
        // Once a day on any request: the log must get shorter without cron and without new entries.
        add_action('init', function (): void {
            if (wp_installing() || get_option(self::CLEANED) === gmdate('Y-m-d')) {
                return;
            }
            update_option(self::CLEANED, gmdate('Y-m-d'));
            $this->clean();
        });
    }

    /**
     * @param array<string, mixed> $data
     */
    public function addMail(array $data): void
    {
        $this->add(self::MAIL, bin2hex(random_bytes(16)), $data);
    }

    /**
     * Equal requests share one entry with a counter.
     *
     * @param array<string, mixed> $data
     */
    public function addRequest(array $data): void
    {
        $this->add(self::REQUEST, md5(serialize($data)), $data);
    }

    /**
     * @param string $kind
     * @param int    $limit
     *
     * @return list<Entry>
     */
    public function entries(string $kind, int $limit = 50): array
    {
        $this->clean();

        return $this->read($this->database->prepare(
            'SELECT id, hits, logged_at, data FROM %i WHERE kind = %s ORDER BY logged_at DESC, id DESC LIMIT %d',
            $this->table(),
            $kind,
            $limit
        ));
    }

    /**
     * @param int $id
     *
     * @return Entry|null
     */
    public function mail(int $id): ?array
    {
        $this->clean();

        return $this->read($this->database->prepare(
            'SELECT id, hits, logged_at, data FROM %i WHERE kind = %s AND id = %d',
            $this->table(),
            self::MAIL,
            $id
        ))[0] ?? null;
    }

    private function table(): string
    {
        return $this->database->prefix . 'safe_staging_log';
    }

    /**
     * @param string               $kind
     * @param string               $fingerprint
     * @param array<string, mixed> $data
     */
    private function add(string $kind, string $fingerprint, array $data): void
    {
        $query = $this->database->prepare(
            'INSERT INTO %i (kind, fingerprint, hits, logged_at, data) VALUES (%s, %s, 1, %d, %s)
            ON DUPLICATE KEY UPDATE hits = hits + 1, logged_at = VALUES(logged_at)',
            $this->table(),
            $kind,
            $fingerprint,
            time(),
            (string)wp_json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)
        );
        $this->quietly(function () use ($query): void {
            if ($this->database->query((string)$query) === false) {
                $this->createTable();
                $this->database->query((string)$query);
            }
        });
        $this->clean();
    }

    private function clean(): void
    {
        $this->quietly(function (): void {
            $this->database->query((string)$this->database->prepare(
                'DELETE FROM %i WHERE logged_at < %d',
                $this->table(),
                time() - $this->config->logDays * DAY_IN_SECONDS
            ));
            foreach ([self::MAIL, self::REQUEST] as $kind) {
                $newestTooMany = $this->database->get_var((string)$this->database->prepare(
                    'SELECT id FROM %i WHERE kind = %s ORDER BY logged_at DESC, id DESC LIMIT %d, 1',
                    $this->table(),
                    $kind,
                    $this->config->logMax
                ));
                if ($newestTooMany === null) {
                    continue;
                }
                $this->database->query((string)$this->database->prepare(
                    'DELETE old FROM %i old JOIN %i newest ON newest.id = %d
                    WHERE old.kind = %s AND (old.logged_at, old.id) <= (newest.logged_at, newest.id)',
                    $this->table(),
                    $this->table(),
                    $newestTooMany,
                    $kind
                ));
            }
        });
    }

    /**
     * @param ?string $query
     *
     * @return list<Entry>
     */
    private function read(?string $query): array
    {
        $rows = [];
        $this->quietly(function () use (&$rows, $query): void {
            $rows = $this->database->get_results((string)$query, ARRAY_A);
        });
        $entries = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $row = array_filter($row, is_string(...));
            $data = json_decode($row['data'] ?? '', true);
            $entries[] = [
                'id' => (int)($row['id'] ?? 0),
                'hits' => (int)($row['hits'] ?? 0),
                'time' => (int)($row['logged_at'] ?? 0),
                'data' => is_array($data) ? $data : [],
            ];
        }

        return $entries;
    }

    private function createTable(): void
    {
        $this->database->query((string)$this->database->prepare(
            'CREATE TABLE IF NOT EXISTS %i (
                id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
                kind varchar(10) NOT NULL,
                fingerprint char(32) NOT NULL,
                hits int unsigned NOT NULL,
                logged_at int unsigned NOT NULL,
                data longtext NOT NULL,
                UNIQUE KEY entry (kind, fingerprint),
                KEY age (kind, logged_at)
            )',
            $this->table()
        ) . ' ' . $this->database->get_charset_collate());
    }

    /**
     * A missing table (after a database copy) is no error worth a message.
     *
     * @param callable $work
     */
    private function quietly(callable $work): void
    {
        $suppressed = $this->database->suppress_errors();
        $work();
        $this->database->suppress_errors($suppressed);
    }
}
