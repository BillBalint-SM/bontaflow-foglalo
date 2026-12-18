<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Setup.php';
require __DIR__ . '/fixtures/setup/cases.php';
// S6 setup check: the correct fixture is all green, each broken fixture reports its one problem, texts are complete.

$env = setup_env('s6unit');
$now = new DateTimeImmutable('2026-11-02T10:00:00+01:00');
$configPath = "{$env['dir']}/config.json";
$texts = Texts::load(__DIR__ . '/../src/texts');
check(!array_diff_key($texts['hu'], $texts['en']) && !array_diff_key($texts['en'], $texts['hu']), 'HU and EN texts have the same keys');
$run = function (array $config, ?int $job) use ($now, $configPath) { setup_job($config, $now, $job); return Setup::run($config, $configPath, $now); };
$key = fn(array $results, string $level) => array_values(array_unique(array_map(fn($r) => $r[1], array_filter($results, fn($r) => $r[0] === $level))));

// All green
$good = setup_good($env);
$results = $run($good, 120);
check(Setup::red($results) === 0 && $key($results, 'red') === [] && $key($results, 'warn') === [], 'the correct set reports no red and no warning: ' . json_encode($results));
check(array_map(fn($r) => $r[1], $results) === ['s6_settings_ok', 's6_dir_ok', 's6_web_ok', 's6_smtp_ok', 's6_ical_ok', 's6_job_ok'], 'one green line per check');
$ical = array_values(array_filter($results, fn($r) => $r[1] === 's6_ical_ok'))[0][2];
check($ical === ['127.0.0.1', 4, 30], 'busy periods counted from the fixture calendar: ' . json_encode($ical));

// Secrets never show, in either language
$all = '';
foreach (['hu', 'en'] as $lang) foreach (Setup::lines($results, $texts[$lang]) as [, $text]) $all .= "$text\n";
foreach (['S3cretPass-Invented', $good['feed_token'], 'basic.ics', $good['operator_password_hash']] as $secret) check(!str_contains($all, $secret), 'no secret in the output');

// One problem each
if (function_exists('posix_geteuid') && posix_geteuid() === 0) $skippedRo = true; // root can write anywhere
file_put_contents("{$env['dir']}/ro/job.json", '{}');
chmod("{$env['dir']}/ro", 0500);
foreach (setup_cases($env) as $name => [$set, $expect, $level, $job, $alsoRed]) {
    if ($name === 'dir_not_writable' && isset($skippedRo)) continue;
    $config = setup_apply($good, $set);
    $results = $run($config, $job);
    $found = array_values(array_filter($results, fn($r) => $r[1] === $expect && $r[0] === $level));
    check($found !== [], "$name reports $expect as $level: " . json_encode($results));
    $reds = array_values(array_diff($key($results, 'red'), $name === 'dir_not_writable' ? ['s6_job_never'] : [])); // the unwritable folder cannot hold the job record
    check($reds === [...($level === 'red' ? [$expect] : []), ...$alsoRed], "$name has no other red line: " . json_encode($reds));
    check(Setup::red($results) > 0 === ($level === 'red' || $alsoRed), "$name: red count follows the level");
    foreach (['hu', 'en'] as $lang) foreach (Setup::lines($results, $texts[$lang]) as [, $text]) {
        check($text !== '' && !str_contains($text, 'S3cretPass-Invented') && !str_contains($text, 'basic.ics'), "$name: sentence in $lang without secrets");
    }
}
chmod("{$env['dir']}/ro", 0700);

// The skipped events come with their reasons
$config = setup_apply($good, ['busy_ical_url' => "http://127.0.0.1:{$env['cal']}/ignored.ics"]);
$skipped = array_values(array_filter($run($config, 120), fn($r) => $r[1] === 's6_ical_skipped'))[0][2];
check($skipped[0] === 2 && str_contains($skipped[1], 'BYSETPOS') && str_contains($skipped[1], 'Nowhere/Invented'), 'skipped events counted with reasons: ' . json_encode($skipped));

// A check never changes the real calendar copy
check(!is_file("{$env['dir']}/data/busy_calendar.ics"), 'the check leaves no calendar copy behind');
done();
