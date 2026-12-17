# kaiseki/wp-safe-staging

A copy of a live WordPress site is dangerous: it has the real customers, the real keys and the real waiting jobs. This must-use plugin makes such a staging site do nothing outward and closes it to visitors. You can open single things for a limited time, and they close by themselves. On production the plugin does nothing.

On a protected site:

| What | Closed | When you open it |
|---|---|---|
| Visitors | Only logged-in users see the site. Others get a page with a login link. | Everybody sees the site. Search engines still get `noindex`. |
| Mail | Nothing is sent. The sending code gets "sent", and administrators find the mail under Tools. | Mail goes only to the addresses that the project allows. |
| Cron and queues | No job runs by itself (WP-Cron and Action Scheduler). You can run one job by hand. | New jobs run. Jobs from before do not (see below). |
| Other services | Requests that write are blocked. Requests that read (`GET`, `HEAD`) go out. | One service at a time, with the rules of the project. |
| Payments | Only test mode. There is no switch. | – |

## Installation

Requires PHP 8.2 and WordPress 6.2 or newer. Tested with WordPress 6.9 and 7.0.

```bash
composer require kaiseki/wp-safe-staging
```

1. The package must land in the folder `wp-safe-staging` of the must-use plugins. Bedrock does this already. Elsewhere, set `installer-paths` for `type:wordpress-muplugin`, or copy the folder there: it also works without Composer.
2. Copy `loader/00-safe-staging.php` into the folder of the must-use plugins and **commit it**. It loads the package before all other plugins. When the package is missing or broken, it closes a protected site with an error 503 and leaves production alone.
3. Write the settings file `config/safe-staging.php` (next section) and commit it.
4. Add the check to the deploy (see "Check the environment").

Other places are possible with two constants in the configuration: `SAFE_STAGING_PACKAGE` (the folder of the package) and `SAFE_STAGING_CONFIG` (the settings file). The default settings file is `config/safe-staging.php`, two folders above WordPress, as in Bedrock.

### Classic WordPress

Set these in `wp-config.php`, above the line that loads `wp-settings.php`. Keep the settings file outside the public folder if you can.

```php
define('WP_HOME', 'https://shop.example.com'); // on staging: https://staging.shop.example.com
define('WP_ENVIRONMENT_TYPE', 'production');   // on staging: staging
define('SAFE_STAGING_CONFIG', dirname(__DIR__) . '/safe-staging.php');
```

`WP_HOME` must be a fixed text, as above. Do not make it from the request (`$_SERVER['HTTP_HOST']`): then a visitor could choose the host name, and the host name decides about the protection.

### Sites with a page cache

**Set `WP_CACHE` to `false` on staging.** WordPress loads a page cache (`advanced-cache.php`) before all plugins, so an old cached page could go out to visitors.

As a second line, for a staging site where somebody switches the cache on, load `early.php` in the configuration. It keeps the cache off on every protected site. Bedrock, in `config/application.php`:

```php
try {
    if (is_file($early = dirname(__DIR__) . '/web/app/mu-plugins/wp-safe-staging/early.php')) {
        require_once $early;
    }
} catch (Throwable) {
}
```

Classic WordPress, in `wp-config.php`: the same, with the path `__DIR__ . '/wp-content/mu-plugins/wp-safe-staging/early.php'`.

Keep the `is_file` and the `try`: without them, a missing or broken file stops production. This has a limit: when `early.php` itself is missing or broken and `WP_CACHE` is on, the old cached page goes out, because the cache answers before the loader can close the site. With `WP_CACHE` off, this cannot happen. `wp staging check` and `bin/check.php` report a protected site that has its page cache on without this file.

A cache in front of PHP (Nginx, Varnish, a CDN) is outside of WordPress: switch it off on staging and empty it.

## Settings

Only `production_hosts` is necessary. This is a complete example for an invented shop:

```php
<?php

return [
    // The host names of the production site. "www." makes no difference.
    'production_hosts' => ['shop.example.com'],

    // Environments where visitors are not blocked. Mail, jobs and services are closed there too.
    // Never name an environment of a server here that the internet can reach.
    'visitors_in' => ['local', 'development'],

    // Administrators with one of these addresses may open things. Without this, only WP-CLI can.
    'openers' => ['@agency.example'],
    'default_hours' => 2,
    'max_hours' => 24,

    // Open mail goes only to these addresses: a full address, or a domain with "@".
    'mail_to' => ['@agency.example', 'orders@shop.example.com'],
    // Only for a mail plugin that sends through a web service: the request that sends.
    'mail_requests' => [
        ['host' => 'api.mailservice.example', 'method' => 'POST', 'path' => '/v3/send'],
    ],

    // Requests that write and are always allowed.
    'allow_requests' => [
        ['host' => 'search.example.net', 'method' => ['POST', 'PUT', 'DELETE'], 'path' => '/staging-shop-*'],
        ['host' => 'api.tax.example', 'method' => 'POST', 'path' => '/v1/calculate'],
    ],
    // Requests that are never allowed, also when they only read.
    'block_requests' => [
        ['host' => 'monitor.example.net', 'method' => '*', 'path' => '/heartbeat/*'],
    ],

    // Services that a person can open. The name appears on the admin page.
    'services' => [
        'newsletter' => [
            ['host' => '*.newsletter.example', 'method' => ['POST', 'PUT'], 'path' => '/3.0/lists/*'],
        ],
    ],

    // More payment methods that move no money. Bank transfer, cheque and cash on delivery are built in.
    'gateways' => ['invoice'],

    // How long the lists of mail and requests keep entries, and how many.
    'log_days' => 3,
    'log_max' => 200,
];
```

A rule needs `host`, `method` and `path`. `*.example.com` stands for all subdomains, the method `*` for all methods, and `*` in a path for any text. In a rule that allows, this text cannot contain a comma.

**A mistake protects more, never less.** An unknown key or a wrong type is an error on the admin page and in `wp staging check`. With an unknown key, no environment is open to visitors. With a wrong rule in `block_requests`, all requests stop. `visitors_in` cannot name `production`, because a server without an environment has this name. Production uses nothing but `production_hosts`. Most errors in the file do not stop it, a syntax error for example: then only the name of the environment decides, with a warning. PHP cannot catch a few errors, such as a function that exists twice: they stop production too, so run `bin/check.php` before the new version goes live, it fails for them. Text before `<?php` or after `?>`, also an empty line or a hidden byte order mark, gives a warning, and the settings stay valid. One case is different: with such text before `<?php`, a file with `declare(strict_types=1)` or a namespace is not read, because PHP would stop, and only the name of the environment decides.

PHP can keep an old settings file in its cache (OPcache). Reload PHP after a change, as after every deploy.

## Which sites are protected

The host decides. When `WP_HOME` is one of the `production_hosts`, the site is production. Every other host is protected. The name of the environment (`WP_ENV`, or `WP_ENVIRONMENT_TYPE`) must agree. When no name is set, WordPress takes `production`:

| Host | Name | Result |
|---|---|---|
| production host | `production` | not protected |
| production host | another name, also a typing mistake such as `prod` | **not protected**, with a warning: the live site must never stop |
| other host | `production` | **protected**, with a warning |
| other host | any other name | protected |
| no `WP_HOME`, or no `production_hosts` | `staging`, `development`, `local`, `test` | protected, with a warning |
| no `WP_HOME`, or no `production_hosts` | anything else | not protected, with a warning |

A name with letters such as "ü" matches in both spellings, `müller.example` and `xn--mller-kva.example`. When a server cannot compare a name, only the name of the environment decides, and the warning says which spelling to write. On a server without the PHP extension `intl`, write the `xn--` spelling: the loader needs it when the package is broken.

A warning is a red notice for administrators, and `wp staging check` fails.

**One risk stays with you:** when production moves to a new domain, add this domain to `production_hosts` first. Without it, the new production site is protected: no mail, no jobs, no visitors. The check in the deploy finds this.

### Check the environment

Run this in the deploy, after the new files and the `.env` are in place and before the new version goes live. It needs no database and ends with the code 1 when something is wrong. `--stage` is the name of the environment that the deploy expects, and the two must be the same. So `--stage=staging` fails for a server with `WP_ENV=development`, where visitors could come in, and for a server without `WP_ENV`.

```bash
php web/app/mu-plugins/wp-safe-staging/bin/check.php --stage=production --root=/path/of/the/new/release
```

With Deployer 7, for example:

```php
task('deploy:check-stage', function () {
    run('cd {{release_path}} && {{bin/php}} web/app/mu-plugins/wp-safe-staging/bin/check.php'
        . ' --stage=' . escapeshellarg(get('labels')['stage'])
        . ' --root={{release_path}}');
});
before('deploy:symlink', 'deploy:check-stage');
```

Each host needs the label `stage` with the same name as its `WP_ENV`, for example `->setLabels(['stage' => 'staging'])`, and `{{bin/php}}` must be PHP 8.2 or newer.

`bin/check.php` reads the configuration of Bedrock. On a classic site, use `wp staging check --stage=production`.

## Open and close

Under **Tools → Protected site**, or with WP-CLI:

```bash
wp staging status                  # what is open
wp staging allow mail --for=2h     # visitors, mail, cron or service:NAME; 30m, 2h, …
wp staging close mail              # or: close all
wp staging check --stage=staging   # is the environment correct?
wp staging mail                    # caught mail; "wp staging mail 12" shows one
wp staging requests                # blocked requests
```

- An opening ends by its time, not by a job.
- To open or to close needs `GET_LOCK` in the database. Where it is not allowed, as on some database clusters, nothing can be opened, or closed before its time, and the command says so.
- A fresh copy of the database closes everything, and a row that somebody changed by hand is worthless: each opening is signed for this site and this database.
- On the admin page, only administrators whose address is in `openers` can open things. Others cannot give such an address to an account, and cannot change or delete an account that has one, whatever its role is. WP-CLI can. Other administrators can see the page, but not the text of a mail to an opener, such as a link to set a new password.
- Every logged-in user can see the site, with any role.
- While visitors are blocked, nobody can register an account.
- This protects against mistakes, not against an administrator who wants to do damage: an administrator who can install plugins can run any code.

### Jobs from before

A copy of production has hundreds of overdue jobs: reminders, renewals, exports. They must not all run at the moment when somebody opens cron. So, on opening:

- a **repeated** job moves to its next normal time,
- a **single** job goes on hold: it stays in the list, ten years ahead, and runs only by hand. `wp staging allow cron` says how many there are, and the admin page lists them.

Jobs that are made while cron is open run as usual, also when you open it again for more time. One job by hand is always possible, also when cron is closed: "Run now" in [WP Crontrol](https://wordpress.org/plugins/wp-crontrol/), "Run" in Action Scheduler, or `wp cron event run NAME`. `wp cron event run --due-now` and `--all` do nothing while cron is closed, and say so.

### Blocked requests

The code that sends gets a `WP_Error`, as if the other server did not answer. Plugins expect this case. An invented good answer could make them store a wrong state, for example "this contact exists there".

Some requests use `POST` but only read. These work always: the update checks of WordPress, and Stripe with a test key. The Elasticsearch calls `_search`, `_msearch`, `_mget` and `_count` work on each host that has a rule in `allow_requests`. Heartbeats that tell a monitor "production is fine" are blocked although they read: Better Stack, UptimeRobot, StatusCake, Healthchecks, Cronitor and Dead Man's Snitch are built in, others go into `block_requests`.

**Elasticsearch:** give staging its own index prefix and allow only this prefix, as in the example. Do not allow `/_bulk` without an index: there the names are in the body, and the plugin does not look at the body. `/staging-shop-*` also allows `/staging-shop-x/_bulk`, where a body can name another index.

### Payments

WooCommerce offers only payment methods that move no money, and Stripe in test mode. The live keys of Stripe read as empty. They stay in the database, also when somebody saves the settings page. A request with a live Stripe key is blocked, also when it only reads.

## Your own code

WordPress cannot stop everything. Ask before your own code writes to another server:

```php
if (function_exists('safe_staging_is_closed') && safe_staging_is_closed('service:newsletter')) {
    return;
}
```

The answer is always `false` on production. The kinds are `visitors`, `mail`, `cron` and `service:NAME`.

## What this plugin cannot stop

- Code that does not use the HTTP functions of WordPress: own cURL, Guzzle, most SDKs, SOAP, FTP, sockets. Also a call of the `Requests` library with its own `transport` option. Error reports, for example from Sentry, go out through such a way: this is wanted.
- A mail that a program sends without `wp_mail()` and PHPMailer, for example with PHP's `mail()`.
- A `GET` that changes something at the other server, also one with a parameter such as `?_method=DELETE`. Add it to `block_requests`.
- A plugin that changes the method of a request at the last moment, in the hook `http_api_curl`.
- What the browser sends: analytics, tag managers, chats, embedded forms, payment fields. Use test keys there, or leave the script out on staging.
- A plugin that answers a visitor before WordPress reaches its `init` step, or on the login page: the login page must work for everybody.
- A plugin that answers on `wp-cron.php` and reads the address of the request itself (`$_SERVER['REQUEST_URI']`, `filter_input()`). The usual `$_GET` and `$_POST` are empty there.
- What others send to staging: webhooks get an error 403 while visitors are blocked.
- Files that the web server sends without PHP, such as uploads. Protect them in the server.
- Application passwords: a client outside gets an error 401 while visitors are blocked.
- A multisite network: not tested.

[Restricted Site Access](https://wordpress.org/plugins/restricted-site-access/) is a second line for visitors: when it is installed, it is always active on a protected site, and its "Deactivate" link is gone. It is not necessary. When it has an error while it loads, it does not run, the site stays closed without it, and the check reports it. PHP cannot catch every error, for example a function that exists twice, and an error in a later step of the plugin is not caught either: then the site stays closed, but the login can fail too. `wp --skip-plugins` still works, so you can repair or delete the plugin.

## On production

The plugin adds no hook, no option, no table and no admin page; only WP-CLI gets the command `wp staging`. It reads the settings file and compares the host. Only when the environment is wrong, administrators get a notice.

On a protected site it makes the table `PREFIX_safe_staging_log` and the options `safe_staging_openings` and `safe_staging_cleaned`. The table has the text of caught mail. It is not in the search or in the WordPress export, but it is in a copy of the database: leave it out when you pass one on.

## Why there is no ConfigProvider

Other Kaiseki packages register through a `ConfigProvider` and [`kaiseki/wp-hook`](https://github.com/kaisekidev/kaiseki-wp-hook). This one must work before the project's own code starts, when the project's code is broken, and in projects without a container. So it has its own loader and a settings file that is a plain array.

## Development

```bash
composer install
composer check
```

`tests/wordpress` has the checks that need a real WordPress: see [its README](tests/wordpress/README.md).

## License

MIT, see [LICENSE](LICENSE).
