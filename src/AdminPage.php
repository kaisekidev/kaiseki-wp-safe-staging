<?php

declare(strict_types=1);

namespace Kaiseki\WordPress\SafeStaging;

use function __;
use function add_action;
use function add_management_page;
use function add_query_arg;
use function admin_url;
use function array_count_values;
use function array_map;
use function array_unique;
use function check_admin_referer;
use function current_user_can;
use function esc_attr;
use function esc_attr__;
use function esc_html__;
use function esc_url;
use function explode;
use function floor;
use function htmlspecialchars;
use function implode;
use function is_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function nl2br;
use function number_format_i18n;
use function preg_match;
use function printf;
use function selected;
use function sort;
use function sprintf;
use function wp_die;
use function wp_get_current_user;
use function wp_nonce_field;
use function wp_safe_redirect;
use function wp_unslash;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const SORT_NUMERIC;

/**
 * Tools › Protected site: what is open, caught mail, blocked requests, waiting jobs.
 */
final class AdminPage
{
    private const SLUG = 'safe-staging';

    public function __construct(private readonly Plugin $plugin)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_management_page(
                __('Protected site', 'wp-safe-staging'),
                __('Protected site', 'wp-safe-staging'),
                Openers::CAPABILITY,
                self::SLUG,
                $this->show(...)
            );
        });
        add_action('admin_post_' . self::SLUG, $this->save(...));
        add_action('admin_notices', $this->notices(...));
    }

    public static function url(): string
    {
        return admin_url('tools.php?page=' . self::SLUG);
    }

    private function save(): void
    {
        check_admin_referer(self::SLUG);
        $user = wp_get_current_user();
        if (!$this->plugin->openers->mayOpen($user)) {
            wp_die(
                esc_html__('You may not open or close anything on this site.', 'wp-safe-staging'),
                '',
                ['response' => 403]
            );
        }
        $kind = is_string($_POST['kind'] ?? null) ? wp_unslash($_POST['kind']) : '';
        if (isset($_POST['close'])) {
            $isDone = $this->plugin->openings->close($kind);
        } else {
            $hours = is_numeric($_POST['hours'] ?? null) ? (float)$_POST['hours'] : 0.0;
            $isDone = $this->plugin->openings->open($kind, (int)($hours * HOUR_IN_SECONDS), $user->user_login);
        }
        if (!$isDone) {
            wp_die(
                esc_html__('This did not work. Go back and look at what is open now.', 'wp-safe-staging'),
                '',
                ['response' => 500, 'back_link' => true]
            );
        }
        wp_safe_redirect(self::url());
        exit;
    }

    private function notices(): void
    {
        if (!current_user_can(Openers::CAPABILITY)) {
            return;
        }
        foreach (HealthCheck::problems($this->plugin->environment, $this->plugin->config) as $problem) {
            printf(
                '<div class="notice notice-error"><p><strong>%s</strong> %s</p></div>',
                esc_html__('Protection of this site:', 'wp-safe-staging'),
                \esc_html($problem)
            );
        }
    }

    private function show(): void
    {
        echo '<div class="wrap"><h1>' . esc_html__('Protected site', 'wp-safe-staging') . '</h1>';
        $id = $_GET['mail'] ?? null;
        $mail = is_numeric($id) ? $this->plugin->log->mail((int)$id) : null;
        if ($mail !== null) {
            $this->showMail($mail['data'], $mail['time']);
        } else {
            echo '<p>' . esc_html__(
                'This is a copy of the website. It sends no mail and no data, runs no jobs by itself and takes no real payments. You can open single things for a limited time. They close by themselves.',
                'wp-safe-staging'
            ) . '</p>';
            $this->showOpenings();
            $this->showMails();
            $this->showRequests();
            $this->showJobs();
        }
        echo '</div>';
    }

    private function showOpenings(): void
    {
        $mayOpen = $this->plugin->openers->mayOpen(wp_get_current_user());
        if (!$this->plugin->openings->canOpen()) {
            $mayOpen = false;
        } elseif (!$this->plugin->openers->areConfigured()) {
            $this->note(__(
                'Nobody can open anything here: the project has no setting "openers" in config/safe-staging.php. The command "wp staging allow" works.',
                'wp-safe-staging'
            ));
        } elseif (!$mayOpen) {
            $this->note(__(
                'You can see everything here, but only administrators with an address that the project allows can open something.',
                'wp-safe-staging'
            ));
        }

        $openings = $this->plugin->openings->all();
        $rows = [];
        foreach ($this->plugin->openings->kinds() as $kind) {
            if ($kind === Openings::VISITORS && !$this->plugin->blocksVisitors) {
                $rows[] = [
                    \esc_html(Plugin::label($kind)),
                    esc_html__('Not blocked in this environment', 'wp-safe-staging'),
                    '',
                ];

                continue;
            }
            $opening = $openings[$kind] ?? null;
            $rows[] = [
                \esc_html(Plugin::label($kind)),
                $opening === null
                    ? esc_html__('Closed', 'wp-safe-staging')
                    : '<strong style="color:#b32d2e">' . \esc_html(sprintf(
                        /* translators: 1: time, 2: user name */
                        __('Open until %1$s, opened by %2$s', 'wp-safe-staging'),
                        AdminBar::time($opening['until']),
                        $opening['by']
                    )) . '</strong>',
                $mayOpen ? $this->form($kind, $opening !== null) : '',
            ];
        }
        $this->table(__('What is open', 'wp-safe-staging'), [
            __('What', 'wp-safe-staging'),
            __('State', 'wp-safe-staging'),
            '',
        ], $rows);
        echo '<p>' . esc_html__(
            'Open mail goes only to the addresses that the project allows. Only one service is open at a time. Live payments are never possible.',
            'wp-safe-staging'
        ) . '</p>';
    }

    private function form(string $kind, bool $isOpen): string
    {
        $fields = sprintf(
            '<input type="hidden" name="action" value="%s"><input type="hidden" name="kind" value="%s">%s',
            esc_attr(self::SLUG),
            esc_attr($kind),
            wp_nonce_field(self::SLUG, '_wpnonce', true, false)
        );
        if ($isOpen) {
            $fields .= sprintf(
                '<button class="button" name="close" value="1">%s</button>',
                esc_html__('Close now', 'wp-safe-staging')
            );
        } else {
            $fields .= sprintf(
                '<select name="hours" aria-label="%s">%s</select> <button class="button">%s</button>',
                esc_attr__('For how long', 'wp-safe-staging'),
                $this->hourOptions(),
                esc_html__('Open', 'wp-safe-staging')
            );
        }

        return sprintf(
            '<form method="post" action="%s" style="margin:0">%s</form>',
            esc_url(admin_url('admin-post.php')),
            $fields
        );
    }

    private function hourOptions(): string
    {
        $default = $this->plugin->config->defaultSeconds / HOUR_IN_SECONDS;
        $max = $this->plugin->config->maxSeconds / HOUR_IN_SECONDS;
        $choices = array_unique([0.5, 1, 2, 4, 8, 24, $default, $max], SORT_NUMERIC);
        sort($choices);
        $options = '';
        foreach ($choices as $hours) {
            if ($hours > $max) {
                continue;
            }
            $options .= sprintf(
                '<option value="%s"%s>%s</option>',
                esc_attr((string)$hours),
                selected((float)$hours, (float)$default, false),
                \esc_html(sprintf(
                    /* translators: %s: number of hours */
                    __('%s h', 'wp-safe-staging'),
                    number_format_i18n((float)$hours, floor($hours) === (float)$hours ? 0 : 1)
                ))
            );
        }

        return $options;
    }

    private function showMails(): void
    {
        $rows = [];
        foreach ($this->plugin->log->entries(Log::MAIL) as $entry) {
            $subject = self::text($entry['data']['subject'] ?? '');
            $sentTo = self::text($entry['data']['sent_to'] ?? []);
            $rows[] = [
                \esc_html(AdminBar::time($entry['time'])),
                sprintf(
                    '<a href="%s">%s</a>',
                    esc_url(add_query_arg('mail', $entry['id'], self::url())),
                    \esc_html($subject !== '' ? $subject : __('(no subject)', 'wp-safe-staging'))
                ),
                \esc_html(self::text($entry['data']['to'] ?? [])),
                \esc_html($sentTo !== '' ? $sentTo : '–'),
            ];
        }
        $this->table(__('Mail', 'wp-safe-staging'), [
            __('Time', 'wp-safe-staging'),
            __('Subject', 'wp-safe-staging'),
            __('To', 'wp-safe-staging'),
            __('Really sent to', 'wp-safe-staging'),
        ], $rows);
        echo '<p>' . \esc_html(sprintf(
            /* translators: %d: number of days */
            __('This list keeps entries for %d days.', 'wp-safe-staging'),
            $this->plugin->config->logDays
        )) . '</p>';
    }

    /**
     * @param array<array-key, mixed> $mail
     * @param int                     $time
     */
    private function showMail(array $mail, int $time): void
    {
        printf('<p><a href="%s">%s</a></p>', esc_url(self::url()), esc_html__('Back to the list', 'wp-safe-staging'));
        $sentTo = self::text($mail['sent_to'] ?? []);
        $attachments = self::text($mail['attachments'] ?? []);
        $this->table(self::text($mail['subject'] ?? ''), [], [
            [esc_html__('Time', 'wp-safe-staging'), \esc_html(AdminBar::time($time))],
            [esc_html__('To', 'wp-safe-staging'), \esc_html(self::text($mail['to'] ?? []))],
            [esc_html__('Really sent to', 'wp-safe-staging'), \esc_html($sentTo !== '' ? $sentTo : '–')],
            [esc_html__('Headers', 'wp-safe-staging'), nl2br(\esc_html(self::text($mail['headers'] ?? [], "\n")))],
            [esc_html__('Attachments', 'wp-safe-staging'), \esc_html($attachments !== '' ? $attachments : '–')],
        ]);

        // A password link for a person who may open things must not help another administrator.
        $mayOpen = $this->plugin->openers->mayOpen(wp_get_current_user());
        foreach (AddressList::addressesIn(self::text($mail['to'] ?? [], ',')) as $address) {
            if (!$mayOpen && $this->plugin->openers->isOpenersAddress($address)) {
                $this->note(__('You may not read the text of this mail.', 'wp-safe-staging'));

                return;
            }
        }
        $body = self::text($mail['body'] ?? '');
        $html = preg_match('/<[a-z!][^>]*>/i', $body) === 1
            ? $body
            : '<pre style="white-space:pre-wrap">' . \esc_html($body) . '</pre>';
        // No scripts, and no images from other servers: opening the mail must not tell anyone.
        $policy = '<meta http-equiv="Content-Security-Policy" '
            . 'content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:">';
        printf(
            '<iframe sandbox title="%s" srcdoc="%s" style="%s"></iframe>',
            esc_attr__('Text of the mail', 'wp-safe-staging'),
            htmlspecialchars($policy . $html, ENT_QUOTES | ENT_SUBSTITUTE),
            'width:100%;height:600px;background:#fff;border:1px solid #c3c4c7;margin-top:1em'
        );
    }

    private function showRequests(): void
    {
        $rows = [];
        foreach ($this->plugin->log->entries(Log::REQUEST) as $entry) {
            $address = self::text($entry['data']['host'] ?? '') . self::text($entry['data']['path'] ?? '');
            $rows[] = [
                \esc_html(AdminBar::time($entry['time'])),
                \esc_html((string)$entry['hits']),
                '<code>' . \esc_html(self::text($entry['data']['method'] ?? '')) . '</code>',
                '<code>' . \esc_html($address) . '</code>',
                \esc_html(self::text($entry['data']['caller'] ?? '')),
            ];
        }
        $this->table(__('Blocked requests to other servers', 'wp-safe-staging'), [
            __('Last time', 'wp-safe-staging'),
            __('Count', 'wp-safe-staging'),
            __('Method', 'wp-safe-staging'),
            __('Address', 'wp-safe-staging'),
            __('From', 'wp-safe-staging'),
        ], $rows);
    }

    private function showJobs(): void
    {
        $rows = [];
        foreach ($this->plugin->cron->waitingJobs() as $state => $jobs) {
            $counts = array_count_values(array_map(
                static fn(array $job): string => $job['source'] . '|' . $job['hook'],
                $jobs
            ));
            foreach ($counts as $job => $count) {
                [$source, $hook] = explode('|', $job, 2);
                $rows[] = [
                    '<code>' . \esc_html($hook) . '</code>',
                    \esc_html($source),
                    \esc_html((string)$count),
                    $state === 'held'
                        ? esc_html__('On hold: runs only by hand', 'wp-safe-staging')
                        : esc_html__('Waits until cron opens', 'wp-safe-staging'),
                ];
            }
        }
        $this->table(__('Waiting jobs', 'wp-safe-staging'), [
            __('Job', 'wp-safe-staging'),
            __('From', 'wp-safe-staging'),
            __('Count', 'wp-safe-staging'),
            __('State', 'wp-safe-staging'),
        ], $rows);
        echo '<p>' . esc_html__(
            'When you open cron, repeated jobs move to their next time and single jobs go on hold. You can run one job by hand at any time, for example with WP Crontrol.',
            'wp-safe-staging'
        ) . '</p>';
    }

    private function note(string $text): void
    {
        printf('<div class="notice notice-info inline"><p>%s</p></div>', \esc_html($text));
    }

    /**
     * @param string             $title
     * @param list<string>       $head
     * @param list<list<string>> $rows  cells of escaped HTML
     */
    private function table(string $title, array $head, array $rows): void
    {
        echo '<h2>' . \esc_html($title) . '</h2>';
        if ($rows === []) {
            echo '<p>' . esc_html__('Nothing.', 'wp-safe-staging') . '</p>';

            return;
        }
        echo '<table class="widefat striped">';
        if ($head !== []) {
            echo '<thead><tr><th>' . implode('</th><th>', array_map(esc_html(...), $head)) . '</th></tr></thead>';
        }
        foreach ($rows as $row) {
            echo '<tr><td>' . implode('</td><td>', $row) . '</td></tr>';
        }
        echo '</table>';
    }

    private static function text(mixed $value, string $separator = ', '): string
    {
        if (is_array($value)) {
            return implode($separator, array_map(static fn(mixed $part): string => self::text($part), $value));
        }

        return is_scalar($value) ? (string)$value : '';
    }
}
