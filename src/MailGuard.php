<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use PHPMailer\PHPMailer\PHPMailer;

use function add_action;
use function add_filter;
use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function implode;
use function is_array;
use function is_scalar;
use function is_string;
use function preg_match;
use function preg_split;
use function remove_action;
use function substr;
use function trim;

use const PHP_INT_MAX;

/**
 * Catches all mail. While mail is open, it goes only to the addresses of the project.
 *
 * Three lines: "pre_wp_mail" catches the normal case. "phpmailer_init" checks the finished mail;
 * it also works when a plugin removed the first filter, as the queue of WP Mail SMTP does. The
 * functions in phpmailer-functions.php stand between every PHPMailer object and the network.
 */
final class MailGuard
{
    private const MAX_BODY = 200_000;

    private static ?self $instance = null;
    private bool $isSending = false;

    public function __construct(
        private readonly Openings $openings,
        private readonly Config $config,
        private readonly Log $log,
    ) {
    }

    public function register(): void
    {
        self::$instance = $this;
        require_once __DIR__ . '/phpmailer-functions.php';

        add_filter('pre_wp_mail', $this->catch(...), PHP_INT_MAX, 2);
        // "phpmailer_init" follows this filter directly: so the check is always the last callback.
        $check = $this->check(...);
        add_action('phpmailer_init', $check, PHP_INT_MAX);
        add_filter('wp_mail_charset', static function (mixed $charset) use ($check): mixed {
            remove_action('phpmailer_init', $check, PHP_INT_MAX);
            add_action('phpmailer_init', $check, PHP_INT_MAX);

            return $charset;
        }, PHP_INT_MAX);
        $done = function (): void {
            $this->isSending = false;
        };
        add_action('wp_mail_succeeded', $done);
        add_action('wp_mail_failed', $done);
    }

    /**
     * Whether a checked mail is on its way: only then may a plugin call the interface of its mail service.
     */
    public function isSending(): bool
    {
        return $this->isSending && $this->openings->isOpen(Openings::MAIL);
    }

    /**
     * For phpmailer-functions.php: may PHPMailer open a connection to a mail server?
     *
     * @param string $server
     */
    public static function mayConnect(string $server): bool
    {
        if (self::$instance === null || self::$instance->openings->isOpen(Openings::MAIL)) {
            return true;
        }
        self::$instance->log->addRequest(['method' => 'SMTP', 'host' => $server, 'path' => '', 'caller' => '']);

        return false;
    }

    /**
     * For phpmailer-functions.php: may mail go to every address in these texts?
     *
     * @param string ...$texts
     */
    public static function mayDeliver(string ...$texts): bool
    {
        if (self::$instance === null) {
            return true;
        }
        $addresses = AddressList::addressesIn(implode(',', $texts));
        foreach ($addresses as $address) {
            if (!self::$instance->config->mailTo->contains($address)) {
                return false;
            }
        }

        return $addresses !== [] && self::$instance->openings->isOpen(Openings::MAIL);
    }

    /**
     * For phpmailer-functions.php: a mail that reached PHP's mail() and was stopped there.
     *
     * @param string $to
     * @param string $subject
     * @param string $body
     * @param string $headers
     */
    public static function logStopped(string $to, string $subject, string $body, string $headers): void
    {
        self::$instance?->log->addMail([
            'subject' => $subject,
            'to' => [$to],
            'headers' => self::lines($headers),
            'body' => substr($body, 0, self::MAX_BODY),
            'sent_to' => [],
            'attachments' => [],
        ]);
    }

    /**
     * @param mixed                   $result
     * @param array<array-key, mixed> $mail   the arguments of wp_mail()
     */
    private function catch(mixed $result, array $mail): mixed
    {
        if ($this->openings->isOpen(Openings::MAIL)) {
            return $result;
        }
        $headers = self::lines($mail['headers'] ?? []);
        $recipients = self::addresses($mail['to'] ?? '');
        foreach ($headers as $header) {
            if (preg_match('/^(?:cc|bcc)\s*:(.*)$/is', $header, $match) === 1) {
                $recipients = [...$recipients, ...self::addresses($match[1])];
            }
        }
        $this->log->addMail([
            'subject' => self::text($mail['subject'] ?? ''),
            'to' => $recipients,
            'headers' => $headers,
            'body' => substr(self::text($mail['message'] ?? ''), 0, self::MAX_BODY),
            'sent_to' => [],
            'attachments' => array_map(basename(...), self::lines($mail['attachments'] ?? [])),
        ]);

        return true;
    }

    private function check(PHPMailer &$mailer): void
    {
        $to = self::pairs($mailer->getToAddresses());
        $cc = self::pairs($mailer->getCcAddresses());
        $bcc = self::pairs($mailer->getBccAddresses());
        $mailer->clearAllRecipients();
        foreach ($this->allowed($to) as [$address, $name]) {
            $mailer->addAddress($address, $name);
        }
        foreach ($this->allowed($cc) as [$address, $name]) {
            $mailer->addCC($address, $name);
        }
        foreach ($this->allowed($bcc) as [$address, $name]) {
            $mailer->addBCC($address, $name);
        }
        $all = [...$to, ...$cc, ...$bcc];
        $allowed = array_column($this->allowed($all), 0);
        // PHP's mail() also reads recipients from headers that a plugin added by hand.
        $headers = array_filter(
            self::pairs($mailer->getCustomHeaders()),
            static fn(array $header): bool => preg_match('/^(?:resent-)?(?:to|cc|bcc)$/i', trim($header[0])) !== 1
        );
        $mailer->clearCustomHeaders();
        foreach ($headers as [$name, $value]) {
            $mailer->addCustomHeader($name, $value);
        }

        $this->log->addMail([
            'subject' => $mailer->Subject,
            'to' => array_column($all, 0),
            'headers' => array_map(static fn(array $header): string => implode(': ', $header), array_values($headers)),
            'body' => substr($mailer->Body, 0, self::MAX_BODY),
            'sent_to' => $allowed,
            'attachments' => array_map(
                static fn(mixed $attachment): string => is_array($attachment) ? self::text($attachment[2] ?? '') : '',
                array_values($mailer->getAttachments())
            ),
        ]);
        $this->isSending = $allowed !== [];
        if ($allowed === []) {
            $mailer = new SilentMailer($mailer);
        }
    }

    /**
     * @param mixed $value
     *
     * @return list<string>
     */
    private static function lines(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/\R/', $value);
        }
        $lines = array_map(self::text(...), is_array($value) ? array_values($value) : []);

        return array_values(array_filter($lines, static fn(string $line): bool => trim($line) !== ''));
    }

    /**
     * @param mixed $value
     *
     * @return list<string>
     */
    private static function addresses(mixed $value): array
    {
        $list = is_array($value) ? $value : explode(',', self::text($value));

        return array_values(array_filter(array_map(
            static fn(mixed $address): string => trim(self::text($address)),
            $list
        ), static fn(string $address): bool => $address !== ''));
    }

    /**
     * @param list<array{string, string}> $recipients
     *
     * @return list<array{string, string}>
     */
    private function allowed(array $recipients): array
    {
        if (!$this->openings->isOpen(Openings::MAIL)) {
            return [];
        }

        return array_values(array_filter(
            $recipients,
            fn(array $recipient): bool => $this->config->mailTo->contains($recipient[0])
        ));
    }

    /**
     * PHPMailer keeps recipients and headers as lists of two texts.
     *
     * @param array<array-key, mixed> $list
     *
     * @return list<array{string, string}>
     */
    private static function pairs(array $list): array
    {
        return array_values(array_map(
            static fn(mixed $pair): array => is_array($pair)
                ? [self::text($pair[0] ?? ''), self::text($pair[1] ?? '')]
                : ['', ''],
            $list
        ));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : '';
    }
}
