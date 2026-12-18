# Polish (#22)

Small follow-ups from the Wave 1–2 reviews.

- **Theme values** (`src/Theme.php`): "whitespace" means a plain space only; parentheses must balance; a non-text `theme.logo`
  is reported as "must be a file name". Patterns end in `D` so a trailing newline no longer passes.
- **Text overrides** (`src/Texts.php`): a list override must match the built-in list in length and in each element's type.
- **Week page**: a screen-reader-only level-2 heading (the existing `days_label` text) sits between the page title and the
  day headings, so no level is skipped. Visually unchanged.
- **Second-zone time**: `.slot small` and `.s8-mine` use `--muted` (6.6:1 on white), smaller and lighter.
- **Held bookings**: the operator list shows `polish_held` under a held booking, styled `.held` (copper-deep, 6.3:1 on white).
- **`meeting_url`**: the app now also ignores a link with `"`, `<` or `>`. The setup check (S6, not changed here) still
  accepts such a link without a warning; extend its pattern in the same way when S6 is next touched.
- **Calendar file and feed**: `LAST-MODIFIED` and `SEQUENCE` added. The store keeps no revision number, so both come from
  the time of export (`SEQUENCE` = Unix seconds): a file fetched after a move always outranks an older one. Limit: the
  number passes 2^31 in 2038. Real calendar-app check is left to #23.
- Feed token in host logs: noted in `docs/slices/s2.md`.
- Not here: backup `@unlink` (done in #6).

Tests: `tests/unit_polish.php`, `tests/http_polish.php`.
