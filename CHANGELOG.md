# Changelog

## 1.0.0-rc1 (2026-12-18)

First release candidate of Foglaló, BontaFlow's own booking tool (plain PHP 8.1+, no dependencies).

- Booking pages for one person and one service, in Hungarian and English; nobody signs in, no cookies, no JavaScript needed.
- Rules from one settings file: opening days and hours, length, buffer, earliest and latest start, daily and weekly caps, move limit.
- Two requests for the same time give one booking; a calendar that cannot be read never shows free times.
- Busy times from the operator's own calendar (secret iCal address), read only as busy periods.
- Operator area: bookings, cancel, block and unblock times, setup check; password stored as a hash.
- Look and wording: theme tokens, logo and any visible text from the settings file.
- Visitor time zone shown next to the operator's; private calendar feed of bookings; meeting link in mails and calendar files.
- Anti-spam without a third party; confirmation mails over SMTP; optional hold until the visitor confirms by email.
- Timed job for cron: purge of old bookings, daily backups, calendar refresh, release of expired holds, mail retry with backoff, reminders (`reminder_hours`).
- Setup check (`bin/setup.php`) listing every settings, file, mail, calendar and cron problem with its fix.
- Release package (`bin/package.php`), install guide (Hungarian and English) and a privacy notice template filled from the settings.

Not included: a licence (the owner has not chosen one yet; until then all rights are reserved).
