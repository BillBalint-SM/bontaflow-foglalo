<?php
declare(strict_types=1);
// S11 unit checks: the repository and the release zip carry the MIT licence and the demo example settings.
require __DIR__ . '/helper.php';
$root = realpath(__DIR__ . '/..');
check(str_starts_with((string)file_get_contents("$root/LICENSE"), "MIT License\n\nCopyright (c) 2026 BontaFlow"), 'LICENSE is MIT, copyright BontaFlow');
check(str_contains((string)file_get_contents("$root/README.md"), 'does not cover the' . "\nBontaFlow name and logo"), 'README keeps the name and logo outside the licence');
if (!class_exists(ZipArchive::class)) { echo "SKIP S11 zip checks (no zip extension)\n"; exit(0); }

$dir = sys_get_temp_dir() . '/foglalo-s11-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$p = proc_open([PHP_BINARY, "$root/bin/package.php", '9.8.7', "--out=$dir"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
stream_get_contents($pipes[1]);
check(proc_close($p) === 0, 'the zip is built');
$zip = new ZipArchive();
check($zip->open("$dir/foglalo-9.8.7.zip") === true, 'the zip opens');
check($zip->getFromName('foglalo-9.8.7/LICENSE') === file_get_contents("$root/LICENSE"), 'the zip holds the LICENSE');
$demo = json_decode((string)$zip->getFromName('foglalo-9.8.7/config.demo.example.json'), true);
check(is_array($demo) && empty($demo['smtp']) && ($demo['feed_token'] ?? '') === '', 'the zip holds the demo example settings, without mail or feed');
$zip->close();
done();
