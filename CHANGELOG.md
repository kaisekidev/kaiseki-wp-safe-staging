# Changelog

All notable changes to this project will be documented in this file, in reverse chronological order by release.

## 1.0.0 - 2026-12-18

First release.

- On staging and local sites, mail, cron jobs and requests to other servers are blocked. Payments work only in test mode.
- Staging sites are closed to visitors. Local sites stay open.
- The protection is code, so a copy of the production database cannot switch it off.
- An administrator with an allowed address can open mail, cron, visitors or a service for a limited time. Then it closes again by itself.
- `wp staging check` shows if a site is protected.

## Unreleased

### Added

- Protection for every site that is not production: visitors, mail, cron and queues, requests to other services, payments.
- Openings that end by themselves, on an admin page and with `wp staging`.
- Host names with letters such as "ü" match in both spellings.
- A loader that closes a protected site when the package is missing or broken.
- `bin/check.php` and `wp staging check`, which compare the environment with the stage of a deploy.
- A German translation.
