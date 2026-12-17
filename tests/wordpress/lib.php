<?php

/**
 * Helpers for the checks that run inside a real WordPress with "wp eval-file".
 */

declare(strict_types=1);

function ok(string $name, bool $isTrue, mixed $seen = null): void
{
    echo ($isTrue ? 'ok    ' : 'FAIL  ') . $name . ($isTrue || $seen === null ? '' : ' – saw ' . json_encode($seen)) . PHP_EOL;
}

/**
 * What really left PHP as mail: the messages in Mailpit.
 *
 * @param string $path
 */
function mailpit(string $path = 'messages'): array
{
    $json = file_get_contents('http://localhost:8025/api/v1/' . $path);

    return (array)json_decode((string)$json, true);
}

function clear_mailpit(): void
{
    file_get_contents(
        'http://localhost:8025/api/v1/messages',
        false,
        stream_context_create(['http' => ['method' => 'DELETE']])
    );
}

/**
 * What really reached another server: the requests that tests/wordpress/server.php wrote down.
 */
function received(): array
{
    $lines = @file('/tmp/safe-staging-received', FILE_IGNORE_NEW_LINES);

    return $lines === false ? [] : $lines;
}

function clear_received(): void
{
    file_put_contents('/tmp/safe-staging-received', '');
}

/**
 * The value of a private property or the result of "wp staging": the state as another process sees it.
 *
 * @param string $command
 */
function staging(string $command): string
{
    return (string)shell_exec('wp staging ' . $command . ' 2>&1');
}

function log_entries(string $kind): array
{
    global $wpdb;
    $rows = $wpdb->get_results($wpdb->prepare(
        'SELECT hits, data FROM %i WHERE kind = %s ORDER BY id DESC',
        $wpdb->prefix . 'safe_staging_log',
        $kind
    ));

    return array_map(static fn(object $row): array => (array)json_decode($row->data, true) + ['hits' => (int)$row->hits], $rows);
}
