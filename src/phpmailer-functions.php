<?php

/**
 * The last line before a mail leaves PHP.
 *
 * PHPMailer calls these PHP functions without a leading backslash, so PHP looks for them in its
 * namespace first. Every PHPMailer object passes here, also one that a plugin made for itself.
 * On a site without protection this file is not loaded.
 */

declare(strict_types=1);

namespace PHPMailer\PHPMailer;

use Kaiseki\WordPress\SafeStaging\MailGuard;

use function implode;
use function is_array;
use function preg_match;
use function preg_match_all;
use function preg_replace;

use const STREAM_CLIENT_CONNECT;

/**
 * @param string                       $to
 * @param string                       $subject
 * @param string                       $message
 * @param array<string, string>|string $headers
 * @param string                       $params
 */
function mail(string $to, string $subject, string $message, string|array $headers = '', string $params = ''): bool
{
    $text = is_array($headers) ? implode("\n", $headers) : $headers;
    $unfolded = (string)preg_replace('/\R[ \t]+/', ' ', $text);
    preg_match_all('/^(?:resent-)?(?:to|cc|bcc):(.*)$/im', $unfolded, $recipients);
    if (!MailGuard::mayDeliver($to, ...$recipients[1])) {
        MailGuard::logStopped($to, $subject, $message, $text);

        return true;
    }

    return $params === '' ? \mail($to, $subject, $message, $headers) : \mail($to, $subject, $message, $headers, $params);
}

/**
 * The sendmail program reads its recipients from the text of the mail: it stays closed.
 *
 * @param string $command
 * @param string $mode
 */
function popen(string $command, string $mode): false
{
    MailGuard::mayConnect('sendmail');

    return false;
}

/**
 * @param string        $address
 * @param ?int          $errorCode
 * @param ?string       $errorMessage
 * @param ?float        $timeout
 * @param int<0, 7>     $flags
 * @param resource|null $context
 *
 * @return false|resource
 */
function stream_socket_client(
    string $address,
    ?int &$errorCode = null,
    ?string &$errorMessage = null,
    ?float $timeout = null,
    int $flags = STREAM_CLIENT_CONNECT,
    $context = null,
) {
    if (!MailGuard::mayConnect($address)) {
        $errorMessage = 'Safe Staging blocks mail.';

        return false;
    }

    return \stream_socket_client($address, $errorCode, $errorMessage, $timeout, $flags, $context);
}

/**
 * @param string  $hostname
 * @param int     $port
 * @param ?int    $errorCode
 * @param ?string $errorMessage
 * @param ?float  $timeout
 *
 * @return false|resource
 */
function fsockopen(
    string $hostname,
    int $port = -1,
    ?int &$errorCode = null,
    ?string &$errorMessage = null,
    ?float $timeout = null,
) {
    if (!MailGuard::mayConnect($hostname . ':' . $port)) {
        $errorMessage = 'Safe Staging blocks mail.';

        return false;
    }

    return \fsockopen($hostname, $port, $errorCode, $errorMessage, $timeout);
}

/**
 * @param resource     $stream
 * @param string       $data
 * @param ?int<0, max> $length
 */
function fwrite($stream, string $data, ?int $length = null): int|false
{
    if (preg_match('/^RCPT TO:(.*)/i', $data, $recipient) === 1 && !MailGuard::mayDeliver($recipient[1])) {
        throw new Exception('Safe Staging: this address is not in the list "mail_to".');
    }

    return \fwrite($stream, $data, $length);
}
