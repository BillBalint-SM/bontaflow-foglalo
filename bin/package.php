<?php
declare(strict_types=1);
// Builds the release zip: php bin/package.php [version] [--out=folder]
// Without a version it reads the newest one from CHANGELOG.md. The zip holds only the files listed in $include below
// (never tests, fixtures, .git, keys, data or a settings file), all under one folder named foglalo-<version>.
$root = dirname(__DIR__);
$version = null;
$out = $root . '/dist';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) $out = substr($arg, 6);
    else $version = $arg;
}
$version ??= preg_match('/^## (\S+)/m', (string)@file_get_contents("$root/CHANGELOG.md"), $m) ? $m[1] : null;
if ($version === null || !preg_match('/^[0-9][0-9A-Za-z.\-]*$/', $version)) { fwrite(STDERR, "Give a version like 1.0.0 (or add one to CHANGELOG.md).\n"); exit(2); }
if (!class_exists(ZipArchive::class)) { fwrite(STDERR, "The PHP zip extension is needed to build the package.\n"); exit(2); }

$include = ['public', 'src', 'bin', 'config.example.json', 'config.demo.example.json', 'LICENSE', 'README.md', 'CHANGELOG.md', 'docs/install.hu.md', 'docs/install.en.md'];
$skip = fn(string $path) => preg_match('~(^|/)(\.git[^/]*|config\.json|foglalo\.key|foglalo-limits\.json[^/]*|[^/]*\.lock|[^/]*\.tmp|[^/]*\.eml|bookings[^/]*\.json[^/]*|bin/package\.php)$~', $path) === 1;
$files = [];
foreach ($include as $entry) {
    $full = "$root/$entry";
    if (is_file($full)) { $files[] = $entry; continue; }
    if (!is_dir($full)) { fwrite(STDERR, "Missing: $entry\n"); exit(1); }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr($f->getPathname(), strlen($root) + 1);
        if ($f->isFile() && !$skip($rel)) $files[] = $rel;
    }
}
sort($files);

is_dir($out) || mkdir($out, 0775, true);
$zipPath = rtrim($out, '/') . "/foglalo-$version.zip";
@unlink($zipPath);
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE) !== true) { fwrite(STDERR, "Cannot write $zipPath\n"); exit(1); }
foreach ($files as $rel) {
    $zip->addFile("$root/$rel", "foglalo-$version/$rel");
    $zip->setExternalAttributesName("foglalo-$version/$rel", ZipArchive::OPSYS_UNIX, (0100644) << 16); // fixed mode, never the builder's
}
if (!$zip->close()) { fwrite(STDERR, "Cannot finish $zipPath\n"); exit(1); }
echo "$zipPath: " . count($files) . " files\n";
