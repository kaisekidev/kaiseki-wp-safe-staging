<?php

declare(strict_types=1);

namespace Kaiseki\Test\WordPress\SafeStaging\Unit;

use Mockery;
use Mockery\MockInterface;
use wpdb;

use function json_decode;
use function json_encode;
use function str_contains;

/**
 * A database that keeps one row: the openings.
 */
final class FakeDatabase
{
    public ?string $row = null;
    public string $tableCreated = '1000';
    public bool $isReadOnly = false;
    public bool $isLocked = false;

    public function connection(): wpdb
    {
        /** @var MockInterface&wpdb $connection */
        $connection = Mockery::mock(wpdb::class);
        $connection->options = 'wp_options';
        $connection->allows('suppress_errors')->andReturn(false);
        $connection->allows('prepare')->andReturnUsing(
            static fn(string $query, string ...$values): string => (string)json_encode([$query, $values])
        );
        $connection->allows('get_var')->andReturnUsing(fn(string $query): ?string => match (true) {
            str_contains($query, 'GET_LOCK') => $this->isLocked ? '0' : '1',
            str_contains($query, 'RELEASE_LOCK') => '1',
            str_contains($query, 'CREATE_TIME') => $this->tableCreated,
            default => $this->row,
        });
        $connection->allows('query')->andReturnUsing(function (string $query): bool {
            if ($this->isReadOnly) {
                return false;
            }
            /** @var array{string, array{string, string, string, string}} $parts */
            $parts = json_decode($query, true);
            $this->row = $parts[1][2];

            return true;
        });

        return $connection;
    }
}
