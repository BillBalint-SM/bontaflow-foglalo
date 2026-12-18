<?php
declare(strict_types=1);
// Slice S7 unit checks: theme tokens and text overrides. Run with the others: php tests/run.php
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Texts.php';
require __DIR__ . '/../src/Theme.php';

// Theme: no setting means no link and no change
check(Theme::head([]) === '' && Theme::head(['theme' => []]) === '' && Theme::tokens(['theme' => []]) === [], 'no theme, no stylesheet link');
check(Theme::logo(['logo' => 'a.svg']) === 'a.svg' && Theme::logo(['logo' => 'a.svg', 'theme' => ['logo' => 'b.svg']]) === 'b.svg' && Theme::logo([]) === '', 'theme logo wins over the old logo setting');
$c = ['theme' => ['paper' => '#fff8f0', 'copper' => 'rgb(10 20 30 / 50%)', 'font' => '"Lato", system-ui, sans-serif', 'logo' => 'x.svg']];
check(Theme::css($c) === ":root { --paper: #fff8f0; --copper: rgb(10 20 30 / 50%); --font: \"Lato\", system-ui, sans-serif; }\n", 'tokens become custom properties');
check(Theme::head($c) !== '' && Theme::problems($c) === [], 'valid theme has no problems');

// Unsafe or unknown entries are left out and reported
$bad = ['theme' => ['paper' => '#fff; } body { display: none', 'ink' => 'url(x.png)', 'teal' => 5, 'font' => '"Lato', 'nope' => '#000', 'night' => '#000']];
check(Theme::css($bad) === ":root { --night: #000; }\n", 'only the safe value is served');
check(Theme::problems($bad) === ['theme.paper: value not allowed', 'theme.ink: value not allowed', 'theme.teal: value not allowed', 'theme.font: value not allowed', 'theme.nope: unknown key'], 'problems listed');
check(Theme::problems(['theme' => 'red']) !== [], 'a non-object theme is reported');

// Texts: override per language and key; mistakes are reported and skipped
$texts = Texts::load(__DIR__ . '/../src/texts');
check(Texts::override($texts, null) === $texts && Texts::override($texts, []) === $texts && Texts::problems($texts, null) === [], 'no overrides, texts unchanged');
$over = ['hu' => ['title' => 'Foglalás nálam'], 'en' => ['title' => 'Book with me']];
$out = Texts::override($texts, $over);
check($out['hu']['title'] === 'Foglalás nálam' && $out['en']['title'] === 'Book with me' && $out['hu']['with'] === $texts['hu']['with'], 'single strings overridden, the rest kept');
$wrong = ['hu' => ['no_such_key' => 'x', 'title' => ['a'], 'months' => ['only one']], 'de' => ['title' => 'x']];
check(Texts::problems($texts, $wrong) === ['hu.no_such_key: unknown key', 'hu.title: wrong type or length', 'hu.months: wrong type or length', 'texts.de: unknown language'], 'unknown keys, types and languages reported');
check(Texts::override($texts, $wrong) === $texts, 'reported entries are not applied');
check(Texts::problems($texts, 'x') !== [], 'a non-object texts setting is reported');
done();
