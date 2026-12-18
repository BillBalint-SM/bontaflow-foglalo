<?php
declare(strict_types=1);
// Polish (#22) unit checks: theme and text value checks, calendar SEQUENCE. Run with the others: php tests/run.php
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Texts.php';
require __DIR__ . '/../src/Theme.php';
require __DIR__ . '/../src/Policy.php';
require __DIR__ . '/../src/Ics.php';

$t = fn(array $theme) => ['theme' => $theme];
check(Theme::tokens($t(['paper' => "#fff\n"])) === [] && Theme::tokens($t(['paper' => "rgb(1 2\t3)"])) === [], 'newline and tab are not a plain space');
check(Theme::tokens($t(['paper' => 'rgb(1 2 3 / 50%)', 'font' => '"Lato", sans-serif'])) !== [], 'plain spaces stay valid');
foreach (['rgb(1 2 3', 'rgb(1 2 3))', ')rgb(1 2 3(', 'color-mix(in srgb, red, rgb(0 0 0)'] as $v) check(Theme::tokens($t(['paper' => $v])) === [], "unbalanced parentheses refused: $v");
check(Theme::tokens($t(['paper' => 'color-mix(in srgb, red, rgb(0 0 0))'])) !== [], 'nested balanced parentheses pass');
check(Theme::problems($t(['paper' => 'rgb(1 2 3'])) === ['theme.paper: value not allowed'], 'unbalanced value listed');
check(Theme::problems($t(['logo' => 5])) === ['theme.logo: must be a file name'] && Theme::problems($t(['logo' => 'a.svg'])) === [], 'non-text logo reported as such');

$texts = Texts::load(__DIR__ . '/../src/texts');
$months = $texts['hu']['months'];
check(Texts::problems($texts, ['hu' => ['months' => $months]]) === [], 'a same-shaped list is fine');
$mixed = $months;
$mixed[3] = 4;
check(Texts::problems($texts, ['hu' => ['months' => $mixed]]) === ['hu.months: wrong type or length'], 'a list element of another type is reported');
check(Texts::override($texts, ['hu' => ['months' => $mixed]]) === $texts, 'and not applied');
check(array_keys($texts['hu']) === array_keys($texts['en']) && isset($texts['hu']['polish_held']), 'polish texts in both languages');

$p = new Policy(json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR));
$row = ['id' => 'a1', 'start' => '2026-11-03 10:00', 'name' => 'A', 'email' => 'a@example.com'];
$ics = Ics::event($row, $p, 'T', 'D', '');
check(preg_match('/\r\nSEQUENCE:(\d+)\r\n/', $ics, $m) === 1 && abs((int)$m[1] - time()) < 5, 'event has SEQUENCE');
check(preg_match('/\r\nLAST-MODIFIED:\d{8}T\d{6}Z\r\n/', $ics) === 1, 'event has LAST-MODIFIED');
$feed = Ics::feed([$row], $p, new DateTimeImmutable('2026-11-01 12:00', new DateTimeZone('Europe/Budapest')), 'T', '');
check(str_contains($feed, 'SEQUENCE:') && str_contains($feed, 'LAST-MODIFIED:'), 'feed events have both too');
done();
