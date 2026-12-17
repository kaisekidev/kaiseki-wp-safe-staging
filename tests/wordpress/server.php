<?php

/**
 * A fake outside server for "php -S": writes down each request, and redirects when the path says so.
 */

declare(strict_types=1);

file_put_contents(
    '/tmp/safe-staging-received',
    $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . PHP_EOL,
    FILE_APPEND
);
if (preg_match('~^(?:/allowed)?/redirect/(\d+)(/.*)$~', (string)$_SERVER['REQUEST_URI'], $match) === 1) {
    header('Location: ' . $match[2], true, (int)$match[1]);

    return;
}
header('Content-Type: application/json');
echo '{"ok":true}';
