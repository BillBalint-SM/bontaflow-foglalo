<?php
declare(strict_types=1);
// S9 unit checks: bin/package.php builds a versioned zip with the right files and nothing private; the texts have both languages.
require __DIR__ . '/helper.php';
if (!class_exists(ZipArchive::class)) { echo "SKIP S9 package checks (no zip extension)\n"; exit(0); }

$dir = sys_get_temp_dir() . '/foglalo-s9-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$root = realpath(__DIR__ . '/..');
$run = function (string ...$args) use ($root) {
    $p = proc_open([PHP_BINARY, "$root/bin/package.php", ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [stream_get_contents($pipes[1]), stream_get_contents($pipes[2]), proc_close($p)];
};

[$out, $err, $code] = $run('9.8.7', "--out=$dir");
check($code === 0 && is_file("$dir/foglalo-9.8.7.zip") && str_contains($out, 'foglalo-9.8.7.zip'), "the zip is built and named with the version ($err)");
$zip = new ZipArchive();
check($zip->open("$dir/foglalo-9.8.7.zip") === true, 'the zip opens');
$names = [];
for ($i = 0; $i < $zip->numFiles; $i++) $names[] = $zip->getNameIndex($i);
check(count($names) > 20 && count(array_filter($names, fn($n) => !str_starts_with($n, 'foglalo-9.8.7/'))) === 0, 'everything sits in one folder named after the version');
$rel = array_map(fn($n) => substr($n, strlen('foglalo-9.8.7/')), $names);

foreach (['public/index.php', 'public/style.css', 'public/fonts/OFL.txt', 'src/App.php', 'src/texts/core.php', 'src/texts/s9.php', 'bin/job.php', 'bin/setup.php', 'bin/password.php',
    'config.example.json', 'README.md', 'CHANGELOG.md', 'docs/install.hu.md', 'docs/install.en.md'] as $want) {
    check(in_array($want, $rel, true), "the zip holds $want");
}
$bad = array_filter($rel, fn($f) => preg_match('~^(tests|\.git|dist|docs/slices)(/|$)|(^|/)(config\.json|foglalo\.key|foglalo-limits\.json[^/]*|[^/]*\.lock|[^/]*\.tmp|[^/]*\.eml|bookings[^/]*\.json[^/]*|busy_calendar[^/]*|job\.json|operator\.json|\.gitignore|\.env[^/]*)$|^bin/package\.php$~', $f));
check($bad === [], 'no tests, fixtures, keys, data, settings or build script in the zip: ' . implode(', ', $bad));
check(in_array(true, array_map(fn($f) => str_starts_with($f, 'public/'), $rel), true) && count(array_filter($rel, fn($f) => str_starts_with($f, 'public/') && str_ends_with($f, '.php'))) === 1, 'only index.php is code under public/');

// The example settings in the zip carry no secret: no password hash, no feed token, an empty smtp, no iCal address
$example = json_decode((string)$zip->getFromName('foglalo-9.8.7/config.example.json'), true);
check($example['operator_password_hash'] === '' && $example['feed_token'] === '' && $example['busy_ical_url'] === '' && empty($example['smtp']) && ($example['smtp_example']['password'] ?? '') === '', 'the example settings hold no secret');
$zip->close();

// Version: from the argument, else the newest CHANGELOG heading; a bad one is refused
[$out, , $code] = $run("--out=$dir");
preg_match('/^## (\S+)/m', file_get_contents("$root/CHANGELOG.md"), $m);
check($code === 0 && is_file("$dir/foglalo-{$m[1]}.zip"), 'without an argument the version comes from CHANGELOG.md');
[, $err, $code] = $run('../evil', "--out=$dir");
check($code === 2 && $err !== '', 'a bad version is refused');
check(preg_match('/^## \S+ \(\d{4}-\d{2}-\d{2}\)/m', file_get_contents("$root/CHANGELOG.md")) === 1, 'the changelog has a dated version heading');

// Texts: both languages, same keys, nothing empty
$texts = require "$root/src/texts/s9.php";
check(array_keys($texts['hu']) === array_keys($texts['en']) && !in_array('', [...$texts['hu'], ...$texts['en']], true), 's9 texts: same keys in both languages, none empty');
done();
