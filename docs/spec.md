# Foglaló behaviour spec

What the booking tool must do, written from observed behaviour and BontaFlow's own rules. No code, templates,
schema or wording of any other booking product is used (see Provenance in the README).

## The booking

- One provider, one service. A visitor picks a free start time and leaves a name and an email address. Nobody signs in.
- Rules come from one config file (`config.example.json`):
  - `duration_minutes`: length of the meeting (default 30).
  - `slot_minutes`: start times step (default 30, so :00 and :30).
  - `weekdays` (ISO 1 = Monday), `start_time`, `end_time`: the window a meeting must fit in fully.
  - `buffer_minutes`: free time kept before and after every meeting and every busy period (default 15).
  - `advance_minutes`: earliest start counted from now (default 2160, 36 hours).
  - `horizon_days`: latest start counted from now (default 30).
  - `reschedule_minutes`: a booking can be moved until this long before its start (default 120). Cancel works any time.
  - `max_per_day`, `max_per_week`: caps on bookings of the service; the week is the ISO week, Monday to Sunday.
  - `retention_days`: a booking is deleted this many days after it ended (default 180).
  - `timezone`: every rule is read in this zone (default Europe/Budapest).
- A cancelled booking is deleted, so it no longer counts towards a cap.
- Visitors on a full day or week simply see no free times. The caps are not shown.

## Failure modes a booking tool must avoid

Each line is a check the tool must pass.

1. **Two parallel requests for the same time must give one booking, not two.** The check and the write run under
   one exclusive lock, and the caps are counted inside the same lock.
2. **A calendar error is never a free time.** If the busy calendar cannot be read, no time is offered and no booking is saved.
3. **A time that is no longer free gives a clear "taken" answer** (HTTP 409 later), never a server error.
4. **The list of shown times and the save check use the same rule**, so a shown time cannot be refused for a
   different reason than a race.
5. **Daylight saving and week edges:** caps count plain local dates, so the clock change does not move a day or a week.
6. **Rescheduling does not count the booking being moved** against the caps.
7. **A visitor who waits long is not refused:** an expired form stamp brings the form back with the input kept and a fresh stamp.
8. **A calendar that cannot be read never shows free times**, also when the busy times come from an outside iCal address.
9. **Moving has its own answer.** A move closer than `reschedule_minutes` to the start is refused as "too late"
   (not as "taken"), and cancelling stays possible at any time from the manage link.
10. **Visitor input is checked at the edge:** a name of 1–200 characters without control characters, a valid email of
    at most 254 characters, both trimmed.

## Lessons for later slices

From BontaFlow's own test records; each becomes a check in its slice.

- **Pages (slice 2):** times are shown in the provider's zone; a visitor whose browser zone is unknown gets the
  provider's zone, never UTC. A late or failed availability answer never shows as free, and switching day clears the
  old choice. Week paging works across the year end and the clock change. A full week offers "next week" and a
  "no suitable time?" link to the contact page. The manage page always opens, so cancel stays reachable.
  320 px wide without sideways scrolling, 44 px touch targets, full keyboard use, Hungarian and English.
- **Calendar (slice 3, vendor-neutral):** read only busy times, never event details, from the operator's secret
  iCal address; offer bookings as a private feed the operator subscribes to. A meeting link that a vendor makes late is
  only for optional adapters; with one, send it in a follow-up email (HTML and plain text),
  never for a cancelled or past booking, and allow a retry after a send error.
- **Operations (slice 4):** retention deletes the calendar event first, then the booking; on a calendar sign-in
  error the booking stays for the next run. A failed timed job sends one alert, and the next success re-arms it.
  Admin pages stay behind a login; the data file stays outside the web root.

## Pages (slice 2, built)

- Server-rendered HTML, no JavaScript, no cookies, so there is no late or failed availability answer to show as free.
  `public/index.php` is the only file under the web root.
- Flow: week view → details form → booking → manage page (move or cancel). Without an asked week the page opens on
  the first week that has a free time.
- A GET never changes data. Free times on the week view are links to the details form; moving and cancelling are
  POST buttons on the manage page, because mail scanners and link previews open the manage link.
- No CSRF token: nobody signs in, and every change needs the secret booking id.
- Answers: taken time 409 with fresh times; too late to move 409; invalid input 422 with the input kept; unknown id 404,
  the same for every bad id; calendar not readable 503 with `Retry-After`; anything else a plain 500 with no details.
- Headers: a strict Content-Security-Policy (only the own stylesheet), `Referrer-Policy: no-referrer`,
  `no-store` and `noindex` on every page that shows a booking.
- Language from `?lang=hu|en`, else Accept-Language (English only when it starts with `en`). Hungarian texts are informal.
- `busy_calendar` must be `"none"` until slice 3; any other value fails closed (503).
- Look: BontaFlow's CubeFlow Design-system is the default theme: night opening with the copper arc, step path, paper body, cut-corner bricks with hard lips, Archivo and Fraunces (OFL, `public/fonts/OFL.txt`). Another business changes the tokens in `public/style.css` and sets its own `logo` in the config. On phones the days are a swiped row and the times come before the summary card.

## Anti-spam and mail (built 2026-12-18)

- **Anti-spam without a third party:** a hidden trap field; a signed form stamp (HMAC, key generated once into
  `foglalo.key` next to the bookings file, mode 0600) that must be at least `min_fill_seconds` and at most two hours old,
  otherwise the form comes back with the input kept and a fresh stamp; at most `max_per_address_day` bookings or moves a
  day per network address and per email address (keyed hashes in `foglalo-limits.json`; cancelling gives none back).
  Limit: this stops scripted bots, not a person or a replayed stamp. The stronger fix is holding a slot until the
  visitor confirms by email (the `confirm_by_email` setting).
- **Mail:** plain text over SMTP (`ssl` or `starttls` with certificate checks; `none` only to this machine). Visitor
  and operator get a mail on booking, move and cancel, in the booking's language; the visitor's address is the only visitor
  text in a header, and a name with a link is refused. Links come from `base_url`, never from the request. Mail goes
  out after the booking is saved; a failed send never undoes it, is logged, and the page says the mail did not go.
- **Calendar file:** `?a=ics&id=…` gives an `.ics` event (UTC, CRLF, folded lines). Its UID is a hash, and it carries no
  manage link, because calendar files get shared.

## Busy calendar and operator area (built 2026-12-18)

- **S1 busy calendar (#2, PR #18):** busy times from any secret iCal address; recurring, all-day and time-zone events;
  fails closed by age; one fetch attempt a minute; unreadable events are skipped and counted for the setup check (#10).
  Settings `busy_ical_url`, `busy_refresh_minutes`, `busy_max_age_minutes`. Note: `docs/slices/s1.md`.
- **S5 operator area (#7, PR #19):** sign-in with a hashed password, session cookie (HttpOnly, SameSite=Strict, Secure
  on HTTPS), CSRF tokens, lockout after 5 failures; bookings list, cancel with the visitor mail, blocked times (busy, never
  against caps, never readable by visitor routes). Note: `docs/slices/s5.md`.

## Theme, texts and the visitor's time zone (built 2026-12-18)

- **S7 theme and texts (#8, PR #21):** `theme` and `texts` settings; theme served as the app's own stylesheet, so the
  security policy stays strict; mistakes are not applied and are listed for the setup check (#10). Note: `docs/slices/s7.md`.
- **S8 visitor time zone (#9, PR #24):** one small external script sends the browser zone once; the visitor's time shows
  next to each time, never stored. Real screen-reader pass moved to #23; polish (heading order, second-time style, theme
  value checks) in #22. Note: `docs/slices/s8.md`.

## Calendar out and timed job (built 2026-12-18)

- **S2 bookings feed and meeting link (#3, PR #26):** private iCal feed of coming confirmed bookings (token of at least
  32 characters, constant-time check), same hashed UIDs as the per-booking file; `meeting_url` (any http(s) link) in
  mails, file and feed. Desktop calendar import check moved to #23. Note: `docs/slices/s2.md`.
- **S4a timed job (#4, PR #27):** `bin/job.php` for cron: purge, daily backup (0600, `backup_days`), calendar refresh;
  one log line per action, exit 1 on any failure, `last_ok` for the setup check. Note: `docs/slices/s4a.md`.

## Confirm by email and setup check (built 2026-12-18)

- **S3 confirm by email (#5, PR #29):** `confirm_by_email` and `hold_minutes`; a held booking counts as busy and against
  caps, is confirmed only by a POST from the manage page reached by mail, cannot be moved or exported until confirmed,
  and is released by the timed job when it expires. Note: `docs/slices/s3.md`.
- **S6 setup check (#10, PR #30):** `bin/setup.php` and an operator view; settings, folder rights, data files over HTTP
  (catch-all hosts reported as "check by hand"), SMTP with an optional test mail, the iCal address with skipped events,
  the timed job's last run, theme and text problems; no secret printed. Note: `docs/slices/s6.md`.

## Mail retry, reminders and polish (built 2026-12-18)

- **S4b mail retry and reminders (#6, PR #34):** outbox per booking; the timed job sends each mail at most once
  (claimed out of the outbox under the lock), retries failures with backoff up to `mail_attempts`, stops at the first
  connection failure and within 60 s; `reminder_hours` sends one reminder per booking in its language. Edge cases in #33.
  Note: `docs/slices/s4b.md`.
- **Polish (#22, PR #32):** theme and text value checks, week heading order, second-zone and held-marker styles,
  stricter meeting link, SEQUENCE and LAST-MODIFIED in calendar files. Note: `docs/slices/polish.md`.

## Release package and privacy template (built 2026-12-18)

- **S9 (#11, PR #37):** `bin/package.php` builds a versioned zip (public, src, bin without the build script, example
  settings, README, CHANGELOG, install guides, font licence; never tests, keys, data or settings); install guides in
  Hungarian and English for shared hosting, including updates and hosts without a terminal; `?a=privacy` template filled
  from settings, linked from every visitor and operator page. Note: `docs/slices/s9.md`.
- **Outbox edge cases (#33, PR #36):** a queued mail carries the start it was written for and is dropped when the booking
  moved; a failed requeue logs the lost mails.

## Slices

1. Rule engine and storage with tests (built).
2. HTTP pages: pick a time, details, confirmation, manage link (move or cancel). Hungarian and English (built).
3. Calendar, vendor-neutral: busy times from any iCal address, bookings as a private ICS feed, `meeting_url` setting.
4. Email and anti-spam (built); retention job, backup, mail retry.
