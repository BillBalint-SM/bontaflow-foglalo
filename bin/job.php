<?php
declare(strict_types=1);
// The timed job for cron: php bin/job.php [path/to/config.json] [--now=2026-01-05T10:00:00+01:00]
// --now fixes the clock (for tests); without it the real time is used. Exit code 1 when any action failed.
require __DIR__ . '/../src/Job.php';

$now = new DateTimeImmutable('now');
$path = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--now=')) {
        try { $now = new DateTimeImmutable(substr($arg, 6)); } catch (Exception) { fwrite(STDERR, "Bad --now value.\n"); exit(2); }
    } else {
        $path = $arg;
    }
}
$path ??= getenv('FOGLALO_CONFIG') ?: __DIR__ . '/../config.json';
$config = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
if (!is_array($config) || !isset($config['data_file'], $config['timezone'])) { fwrite(STDERR, "Cannot read the settings file: $path\n"); exit(2); }

[$ok, $log] = (new Job($config))->run($now);
foreach ($log as $line) {
    $line = $now->format('c') . ' ' . $line;
    str_contains($line, 'FAILED') ? fwrite(STDERR, $line . "\n") : print($line . "\n");
}
exit($ok ? 0 : 1);
