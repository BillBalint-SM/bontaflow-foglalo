# Slice notes

Each slice writes its own note here as `docs/slices/<slice>.md` (for example `s1.md`): what it adds, its settings with
example values, and how to use it. The orchestrator folds the note into `docs/spec.md`, `README.md`, `STATUS.md` and
`config.example.json` after the slice is merged. Builders never edit those four files.

## File ownership

| File or area | Owner |
| --- | --- |
| `docs/spec.md`, `README.md`, `STATUS.md`, `config.example.json` | orchestrator only, after a merge |
| `tests/helper.php`, `tests/unit_core.php`, `tests/http_core.php`, `tests/run.php`, `src/texts/core.php` | the P0 prefactor only; a helper need goes to the orchestrator |
| route list and dispatch in `src/App.php` | any slice, one line at its alphabetical place |
| `docs/slices/<slice>.md`, own test files, own fixtures, own texts file, new source files | the slice that creates them |

A slice may also change the existing code its ticket names. If it must change anything else, or a region another slice of the same Wave changes, it stops and reports.

## Where a slice puts things

- Tests: `tests/unit_<slice>.php` and `tests/http_<slice>.php`. Each starts with `require __DIR__ . '/helper.php';`,
  uses `check()`, and ends with `done()` (or `done('HTTP checks')`). `php tests/run.php` runs every such file.
- Texts: `src/texts/<slice>.php`, returning `['hu' => [...], 'en' => [...]]`. A key already in another file is an
  error (the core unit tests catch it), so prefix keys with the slice name.
- Routes: one line in the allowed-methods list and one in the `match`, both in alphabetical order.
