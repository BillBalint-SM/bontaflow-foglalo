# BontaFlow Foglaló: notes for contributors and coding agents

A small, self-hosted booking tool in plain PHP, written from scratch by BontaFlow.

- **Provenance:** build only from observed behaviour and this repository's own files. Never copy or adapt code,
  templates, schema, table names or language keys of another booking product.
- **Private data:** no real names, email addresses, server paths, hostnames or credentials in the code, tests or
  history. Tests use `example.com` addresses and temporary folders.
- **Check:** `php tests/run.php` runs every `tests/unit_*.php` and `tests/http_*.php` file and fails if any one fails.
  Core: `unit_core.php` (rules, storage, parallel booking test) and `http_core.php` (every page over HTTP).
- **Where things go:** a feature adds its own `tests/unit_<slice>.php`, `tests/http_<slice>.php`,
  `src/texts/<slice>.php` and `docs/slices/<slice>.md`, and one alphabetical line per route in `src/App.php`
  (details: `docs/slices/README.md`).
- Plan and acceptance criteria: `docs/spec.md`; current state: `STATUS.md`; open work: this repository's Issues.
