# S4b: Mail retry and reminders

A mail that fails to send is kept and sent again by the timed job (S4a); the visitor gets one reminder before the call.
Code: `Store::queue/claimMail/requeueMail/claimReminders` (the outbox lives in the booking's row), `Job::retryMail/remind`,
`Notice::reminder` (the reminder text), `App::retry` (queues a failed mail), `src/texts/s4b.php`.
Both job actions run only when `smtp` is set; they come after `purge`, `backup`, `refresh` and `holds`.

## Retry

- A failed visitor or owner mail (booked, moved, confirmed, hold) goes into `outbox` on the booking's row, with its
  ready-to-send subject and text, as try 1. The job sends it again when it is due: after 5, 15, 45, 135 ... minutes
  (`Store::backoff`, times three each try).
- At most once: the job takes the due mails out of the outbox under the bookings lock before it sends them, so a
  second run never sees them. After a failed send `requeueMail` puts the mail back with the try counted and the next
  backoff time; after `mail_attempts` tries in all (first send included) it is dropped and the last failure is logged to
  stderr (`gave up on a 'booked' mail after 3 tries; last failure: ...`), which cron mails to the owner. `mail_attempts` 1
  turns retry off. The SMTP talk runs outside the lock.
- Written for one time (#33): every queued mail and reminder carries the booking `start` it was written for (the page
  passes the start of the booking it wrote the mail from, so a move by another request in between is caught too). If the
  booking has moved since, claiming or putting it back drops it and logs `dropped a 'booked' mail written for <old>: the
  booking moved to <new>`, so a booking moved while its mail was being sent never gets the old mail later.
- Put-back failure (#33): when a mail cannot be put back (the bookings file cannot be locked or written), the step fails
  and logs every claimed but unsent mail (`lost a 'booked' mail for the booking at <start> (...)`) before the reminder
  step starts.
- Known limit: if the process dies between taking the mails and sending or putting them back, those mails are lost
  (a fatal error logs `the job stopped with N claimed mail(s) unsent`; a hard kill logs nothing). This was chosen over
  the opposite risk, a mail sent twice.
- Bounded run time: the retry and the reminder steps each send for at most 60 seconds (`new Job($config, $budget)`), and
  the run stops sending at the first connection failure or timeout; the reminder step is then skipped. Mails left over go
  back without a try counted and are due on the next run.
- Dropped unsent: the booking is cancelled, purged, started or an expired hold; a hold mail once the booking is confirmed;
  any other mail while it is still held. A move drops the pending mails about the old time (the new "moved" mail replaces them).
- The cancellation mail has no booking row left to live in, so it is not retried (only logged, as before).

## Reminder

`reminder_hours` (default 0 = off): the job mails the visitor once when a confirmed booking starts within that many hours.
Text in the booking's language, with the video link (`meeting_url`) and the manage link. The booking is marked first, so a
refused or left-over reminder goes to the outbox (kind `reminder`) and is retried like any mail, never sent twice. A booking made inside the
window gets none (the visitor was just told), a held one gets none until confirmed, a move re-arms it. The job should run at
least about every 15 minutes for the reminder to arrive on time (cron every 5).

## Settings

| Key | Example | Meaning |
| --- | --- | --- |
| `reminder_hours` | `24` | Hours before the start; `0` = no reminder. New, default 0. |
| `mail_attempts` | `5` | Total tries per mail, first send included. New, default 5. |

## Checks

`tests/unit_s4b.php` (outbox rules, backoff, claim without put-back, time budget, stop on connection failure, reminder claiming, reminder text), `tests/unit_s33.php` (start stamp, drop after a move at put-back and at claim, two requests at once (a mail server that moves the booking during the send), kept reminder's start, put-back failure
logged by a mail server that locks the store out), `tests/unit_s4b_cli.php` (`bin/job.php` with
`--now=` and the fake SMTP server, refusing then accepting: retry, backoff, give-up, refused then delivered, once only, no mail for cancelled/past/held,
reminder once, refused reminder retried, off).
Also from #22: the backup pruning uses `@unlink` (two jobs may delete the same old backup), and the expected `error_log` line of
`unit_s4a.php` is silenced.
