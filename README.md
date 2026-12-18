# BontaFlow Foglaló

A small booking tool for one person and one service: visitors pick a free time for a call, nobody signs in.
Plain PHP 8.1+ with mbstring, no dependencies, so it runs on ordinary shared hosting.

**Status:** release candidate 1.0.0-rc1. Every planned feature is built and tested on a local server: booking pages in
BontaFlow's look, anti-spam, mails with retry and reminders, confirm by email, busy times from any iCal address, a feed
for your own calendar, an operator area, a setup check, a release zip and install guides. Not yet done: a check with a
real screen reader and calendar apps, and a public demo.

## Busy calendar and operator area

- **Busy times:** set `busy_ical_url` to your calendar's secret iCal address (every major calendar offers one, usually
  under "secret address in iCal format", "publish" or "subscribe"; write `https://` instead of `webcal://`). Leave it
  empty for no outside calendar. If the calendar cannot be read for `busy_max_age_minutes`, no free time is shown.
  Events the reader cannot understand are counted (`busy_calendar.ics.json`); details in `docs/slices/s1.md`.
- **Operator area:** set a password with `php bin/password.php /path/to/config.json` (only its hash is stored), then
  sign in at `?a=admin` to see bookings, cancel one, and block or unblock times. Details and the lockout trade-off in
  `docs/slices/s5.md`.

## Release and install

- Install from a release zip by following `docs/install.en.md` (or `docs/install.hu.md`): it is written for shared
  hosting where you can point the web root at `public/`. Build a zip yourself with `php bin/package.php`.
- Each page links a privacy notice template (`?a=privacy`), filled from your settings. It is a template, not legal advice.

## Check your setup

After filling `config.json`, run `php bin/setup.php /path/to/config.json` (or open the setup view in the operator area).
It lists, in plain words, every setting, file right, mail, calendar and cron problem with its fix, and exits non-zero
until everything is green. Details: `docs/slices/s6.md`.

## Confirm by email (optional)

Set `confirm_by_email` to `true` (needs `smtp`) to hold each new booking until the visitor confirms it from the mail;
unconfirmed holds are released after `hold_minutes`. Details: `docs/slices/s3.md`.

## Bookings in your calendar, meeting link, timed job

- **Your bookings in any calendar app:** set `feed_token` (at least 32 random characters, for example
  `php -r 'echo bin2hex(random_bytes(24));'`) and subscribe to `<base_url>?a=feed&token=<feed_token>`. Keep that address
  private. Details: `docs/slices/s2.md`.
- **Meeting link:** set `meeting_url` to your video room (any vendor); it goes into the mails and calendar files.
- **Reminders and mail retry:** with `reminder_hours` (for example 24) each visitor gets one reminder; a mail that
  fails is retried by the timed job up to `mail_attempts` times. Details: `docs/slices/s4b.md`.
- **Timed job:** add one cron line, every 5 minutes:
  `*/5 * * * * php /path/to/foglalo/bin/job.php /path/outside/webroot/config.json`. It deletes old bookings, keeps
  `backup_days` daily backups and refreshes the calendar copy. Details: `docs/slices/s4a.md`.

## Your own look and wording

Set `theme` (logo and colour or font tokens) and `texts` (any visible text, per language) in the settings file; nothing
else to edit. With both empty, pages keep BontaFlow's CubeFlow look. Example and the list of keys: `docs/slices/s7.md`.
Visitors whose browser runs in another time zone also see their own time next to each time (`docs/slices/s8.md`).

## Run the tests

```bash
php tests/run.php
```

The runner runs every unit file (`tests/unit_*.php`: rules, storage, the parallel booking test, guard, calendar file,
SMTP against a local stand-in) and every HTTP file (`tests/http_*.php`: PHP's built-in server walking every page), and
exits non-zero if any fails.

## Try it locally

```bash
cp config.example.json config.json   # set data_file to a path outside public/
php -S 127.0.0.1:8000 -t public
```

For mail, fill `smtp` (see `smtp_example`), `base_url` and `owner_email` (your own address, for the booking notices). Without `smtp` no mail is sent.

On a host, point the web root at `public/`; `src/`, `config.json` and the bookings file stay outside it.
`FOGLALO_CONFIG` can name another config file.

## Provenance

Written by BontaFlow. The storage and the pages are new. The rule logic and its test cases are adapted from
BontaFlow's own earlier rule file, which BontaFlow wrote itself, with every call into the earlier booking product
removed. Nothing is taken from the code, templates, database schema or wording of any other booking product.

## Licence

MIT, see [LICENSE](LICENSE). The licence covers the code and texts of this repository. It does not cover the
BontaFlow name and logo: do not use them for your own copy or service. The fonts in `public/fonts` are under the SIL
Open Font Licence (`public/fonts/OFL.txt`).
