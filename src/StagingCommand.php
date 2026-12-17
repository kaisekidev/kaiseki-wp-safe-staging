<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use WP_CLI;

use function array_filter;
use function array_unique;
use function count;
use function implode;
use function in_array;
use function is_array;
use function preg_match;
use function sprintf;
use function str_ends_with;
use function time;
use function wp_json_encode;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Shows and changes the protection of a staging site.
 */
final class StagingCommand
{
    public function __construct(
        private readonly Environment $environment,
        private readonly ?Plugin $plugin,
    ) {
    }

    /**
     * Shows what is open.
     */
    public function status(): void
    {
        $plugin = $this->plugin;
        if ($plugin === null) {
            WP_CLI::log(sprintf('This site is not protected (environment "%s").', $this->environment->name));

            return;
        }
        $openings = $plugin->openings->all();
        $rows = [];
        foreach ($plugin->openings->kinds() as $kind) {
            $opening = $openings[$kind] ?? null;
            $isFree = $kind === Openings::VISITORS && !$plugin->blocksVisitors;
            $rows[] = [
                'kind' => $kind,
                'state' => $opening !== null ? 'open' : ($isFree ? 'not blocked here' : 'closed'),
                'until' => $opening !== null ? AdminBar::time($opening['until']) : '',
                'opened by' => $opening['by'] ?? '',
            ];
        }
        WP_CLI::log(sprintf('This site is protected (environment "%s").', $this->environment->name));
        WP_CLI\Utils\format_items('table', $rows, ['kind', 'state', 'until', 'opened by']);
        $waiting = $plugin->cron->waitingJobs();
        WP_CLI::log(sprintf('Jobs: %d wait, %d on hold.', count($waiting['overdue']), count($waiting['held'])));
        foreach (HealthCheck::problems($this->environment, $plugin->config) as $problem) {
            WP_CLI::warning($problem);
        }
    }

    /**
     * Opens one thing for a limited time.
     *
     * ## OPTIONS
     *
     * <kind>
     * : visitors, mail, cron or service:NAME.
     *
     * [--for=<time>]
     * : How long, for example 30m or 2h.
     *
     * @param array{0: string}      $arguments
     * @param array<string, string> $options
     */
    public function allow(array $arguments, array $options): void
    {
        $plugin = $this->protectedSite();
        [$kind] = $arguments;
        if (!in_array($kind, $plugin->openings->kinds(), true)) {
            WP_CLI::error(sprintf('Unknown kind "%s". Use one of: %s.', $kind, implode(', ', $plugin->openings->kinds())));
        }
        $seconds = isset($options['for'])
            ? $this->seconds($options['for'], $plugin->config->maxSeconds)
            : $plugin->config->defaultSeconds;
        if (!$plugin->openings->open($kind, $seconds, 'WP-CLI')) {
            WP_CLI::error('This did not work: it is still closed. Either the database did not take the change, or "wp staging check" shows why.');
        }
        $held = $plugin->cron->putOnHold();
        if ($held > 0) {
            WP_CLI::log(sprintf('Single jobs from before that went on hold: %d. They run only by hand.', $held));
        }
        WP_CLI::success(sprintf('Open until %s: %s.', AdminBar::time(time() + $seconds), $kind));
    }

    /**
     * Closes one thing, or everything.
     *
     * ## OPTIONS
     *
     * <kind>
     * : visitors, mail, cron, service:NAME or all.
     *
     * @param array{0: string} $arguments
     */
    public function close(array $arguments): void
    {
        $plugin = $this->protectedSite();
        if (!in_array($arguments[0], ['all', ...$plugin->openings->kinds()], true)) {
            WP_CLI::error(sprintf('Unknown kind "%s".', $arguments[0]));
        }
        if (!$plugin->openings->close($arguments[0])) {
            WP_CLI::error(sprintf('This did not work: "%s" is still open. The database did not take the change.', $arguments[0]));
        }
        WP_CLI::success(sprintf('Closed: %s.', $arguments[0]));
    }

    /**
     * Checks the environment and the settings. Ends with an error when something is wrong.
     *
     * ## OPTIONS
     *
     * [--stage=<stage>]
     * : The stage that this site should be, for example staging.
     *
     * @param list<string>          $arguments
     * @param array<string, string> $options
     */
    public function check(array $arguments, array $options): void
    {
        $config = $this->plugin !== null ? $this->plugin->config : new Config($this->environment->settings);
        $problems = [
            ...StageCheck::problems($this->environment, $options['stage'] ?? null),
            ...HealthCheck::problems($this->environment, $config),
        ];
        foreach (array_unique($problems) as $problem) {
            WP_CLI::warning($problem);
        }
        if ($problems !== []) {
            WP_CLI::error('The check failed.');
        }
        WP_CLI::success(sprintf(
            'Environment "%s" on %s: %s.',
            $this->environment->name,
            $this->environment->host,
            $this->environment->isProtected ? 'protected' : 'production, not protected'
        ));
    }

    /**
     * Lists caught mail, or shows one.
     *
     * ## OPTIONS
     *
     * [<id>]
     * : The number of a mail.
     *
     * @param list<string> $arguments
     */
    public function mail(array $arguments): void
    {
        $plugin = $this->protectedSite();
        if (!isset($arguments[0])) {
            $this->showEntries($plugin, Log::MAIL, ['subject', 'to', 'sent_to']);

            return;
        }
        $mail = $plugin->log->mail((int)$arguments[0]);
        if ($mail === null) {
            WP_CLI::error('This mail does not exist.');
        }
        WP_CLI::log((string)wp_json_encode($mail, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Lists the requests to other servers that were blocked.
     */
    public function requests(): void
    {
        $this->showEntries($this->protectedSite(), Log::REQUEST, ['hits', 'method', 'host', 'path', 'caller']);
    }

    private function seconds(string $time, int $max): int
    {
        if (preg_match('/^[1-9]\d{0,4}[mh]$/D', $time) !== 1) {
            WP_CLI::error('Write the time like 30m or 2h.');
        }
        $seconds = (int)$time * (str_ends_with($time, 'h') ? HOUR_IN_SECONDS : MINUTE_IN_SECONDS);
        if ($seconds > $max) {
            WP_CLI::error(sprintf('At most %s hours.', (string)($max / HOUR_IN_SECONDS)));
        }

        return $seconds;
    }

    /**
     * @param Plugin       $plugin
     * @param string       $kind
     * @param list<string> $columns
     */
    private function showEntries(Plugin $plugin, string $kind, array $columns): void
    {
        $rows = [];
        foreach ($plugin->log->entries($kind) as $entry) {
            $row = ['id' => $entry['id'], 'time' => AdminBar::time($entry['time']), 'hits' => $entry['hits']];
            foreach ($entry['data'] as $name => $value) {
                $row[$name] = is_array($value) ? implode(', ', array_filter($value, is_scalar(...))) : $value;
            }
            $rows[] = $row;
        }
        WP_CLI\Utils\format_items('table', $rows, ['id', 'time', ...$columns]);
    }

    private function protectedSite(): Plugin
    {
        if ($this->plugin !== null) {
            return $this->plugin;
        }
        WP_CLI::error('This site is not protected: there is nothing to open or to close.');
        exit(1);
    }
}
