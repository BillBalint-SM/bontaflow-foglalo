# Keyboard focus in the day strip (issue 3)

Below 48 rem (phones, and a desktop browser at 200 % zoom) the week and move pages show the days as a swiped row (`.week`,
`overflow-x: auto`, scroll snap). Tabbing from the last time of one day to the first of the next left the focused time outside the screen.

## Measured before (Playwright, Chromium, 100 times on the week page, Tab through each)

| Width | Focused times not fully inside the viewport |
| --- | --- |
| 320 px | 40 of 99 (first: Tuesday 09:00 at x = 258–432 of 305) |
| 390 px | 40 of 99 |
| 720 px | 40 of 99 |

## Fix and why this one

`public/zone.js` now starts with a `focusin` listener: when a time (`.slot`) gets focus it calls
`scrollIntoView({ inline: 'nearest', block: 'nearest' })`, which scrolls the day row (and the page) only as much as needed.
It is the smaller of the two options: three lines in the script the pages already load, no CSS change, the 1440 px layout and the
swipe row on phones stay as they are. Stacking the days below the breakpoint would replace the phone layout with a very long
list (and the same list at 200 % zoom) for a keyboard-only problem. The listener sits before the script's early returns, so it
works whether or not the visitor's zone is asked for. Known limit: without JavaScript the browser's own scrolling applies
(the old behaviour); the pages stay usable by touch.

## Measured after (same run, week page and move page, 80 and 100 times)

| Page | 320 px | 390 px | 720 px |
| --- | --- | --- | --- |
| week | 0 of 80 off screen, no sideways page scroll | 0 of 80, none | 0 of 80, none |
| move | 0 of 100, none | 0 of 100, none | 0 of 100, none |

Every focused time was fully inside the viewport horizontally (left >= 0, right <= viewport width). Not run: a real phone,
Firefox or Safari, 200 % zoom as such (the widths stand in for it).

## Two follow-ups from the screen-reader work (#40)

- `id="form-error"` goes only to the notice of the details form (`App::page` checks `$here['a'] === 'details'`); the 429 page and
  other alerts have none (they are not tied to a field).
- The page title takes the first sentence of the notice; a dot right after a digit (a date or number) no longer ends it
  (`(?<!\d)`). Limit: a sentence that really ends in a number ("... on 2026.") runs on to the next sentence end.

## Checks

`tests/http_focus.php`: the script is served and holds the listener before its early returns, the title keeps "21." in a notice,
the 422 form has the id once, the 429 page has none. The focus behaviour itself was measured in the browser, as above.
