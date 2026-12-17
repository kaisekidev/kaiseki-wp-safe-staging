# Changelog

All notable changes to this project will be documented in this file, in reverse chronological order by release.

## Unreleased

### Added

- Protection for every site that is not production: visitors, mail, cron and queues, requests to other services, payments.
- Openings that end by themselves, on an admin page and with `wp staging`.
- Host names with letters such as "ü" match in both spellings.
- A loader that closes a protected site when the package is missing or broken.
- `bin/check.php` and `wp staging check`, which compare the environment with the stage of a deploy.
- A German translation.
