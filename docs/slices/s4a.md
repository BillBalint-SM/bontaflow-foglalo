# S4a: Timed job

One command for cron keeps Foglaló tidy: it deletes old bookings, writes a dated backup and refreshes the calendar copy.
Code: `bin/job.php` (the command), `src/Job.php` (the actions), `Store::backup()` (the copy, under the store's lock).

## Cron line (shared hosting, every 5 minutes)

```
*/5 * * * * php /path/to/foglalo/bin/job.php /path/outside/webroot/config.json
```

Without a path it uses `FOGLALO_CONFIG`, then `config.json` in the project folder. Cron mails whatever the command prints
to stderr (only failures), so a quiet job is a healthy job. Add `>/dev/null` only if the host mails all output.

## What each action does (one log line each on stdout)

| Action | Behaviour |
| --- | --- |
| `purge` | `Store::purge()` under the lock: bookings and blocks that ended more than `retention_days` (default 180) ago. |
| `backup` | Once a day (operator's `timezone` date), copies the bookings file under the same lock to `<bookings file>.backup-YYYY-MM-DD` (mode 0600, next to it) and keeps the newest `backup_days` (default 7; `0` = off). A second run the same day leaves it alone. |
| `refresh` | `BusyCalendar::refresh()` (S1). Skipped when `busy_ical_url` is empty. A failed fetch keeps the old copy, is a failure of the job. |

Not here: expired holds (#5), mail retry and reminders (#6).

A failing action does not stop the others. Failures print `... <action>: FAILED <reason>` to stderr and the exit code is 1;
a bad settings file or `--now` gives 2; all good gives 0.

## Last-run record (for the setup check, #10)

`job.json` next to the bookings file (mode 0600): `{"last_ok": <Unix time>}`, written only when every action succeeded.
`Job::lastOk($config['data_file'])` returns it, or `null` when the job never ran well. Suggested rule for the check: warn if
older than about 15 minutes.

## Settings

| Key | Example | Meaning |
| --- | --- | --- |
| `backup_days` | `7` | How many dated backups to keep; `0` turns backups off. New key, default 7. |
| `retention_days` | `180` | Existing key, used by purge. |

## Clock for tests

`php bin/job.php config.json --now=2026-03-01T10:00:00+01:00` runs as if it were that moment (a plain argument, no hidden switch).

## Checks

`tests/unit_s4a.php` (actions, pruning, record, failure), `tests/unit_s4a_cli.php` (the command as a process: exit codes,
output lines, fixture calendar server, failed refresh, waiting for the bookings lock).

Note: the unit test prints one `error_log` line from the failing-address case; this is expected.
