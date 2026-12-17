# Checks in a real WordPress

Use a throw-away site. The checks change its database, and they need `bash`, `curl`, WP-CLI and [Mailpit](https://mailpit.axllent.org/) on port 1025 and 8025 of the same machine, with PHP's `sendmail_path` set to Mailpit. A DDEV web container has all of this.

1. Install the package and the loader in the site. Use an environment that is not `production`, with visitors blocked, for example `staging`.
2. Take `safe-staging.php` from this folder as the settings file.
3. For the checks of mail queues, cron and payments, activate WP Mail SMTP, WP Crontrol, WooCommerce and WooCommerce Stripe Gateway. Without them, `run.sh` leaves these checks out. No check sends anything to a real service.
4. Run all checks in the folder of WordPress:

```bash
bash run.sh https://shop.ddev.site ''      # classic WordPress
bash run.sh https://shop.ddev.site /wp     # Bedrock
```

`broken.sh` breaks and removes each file of the package, one at a time, with a page cache on. It needs a site of its own with the package as a real folder, not a link. Run it once for a protected site and once for production; its first lines say how.

`production.php` checks the other side. Set the environment to `production` and list the host of the site in `production_hosts`, then run `wp eval-file --use-include production.php`.
