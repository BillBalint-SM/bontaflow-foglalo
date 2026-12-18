<?php
declare(strict_types=1);
// Slice S4a CLI checks: bin/job.php run as cron runs it, with a fixed clock (--now) and a fixture calendar server.
require __DIR__ . '/helper.php';

$dir = sys_get_temp_dir() . '/foglalo-s4acli-' . bin2hex(random_bytes(4));
mkdir($dir);
$calPort = freePort();
$cal = proc_open([PHP_BINARY, '-S', "127.0.0.1:$calPort", '-t', __DIR__ . '/fixtures/ical', __DIR__ . '/fixtures/ical/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
cleanupOnExit([$cal], $dir);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $calPort); $i++) usleep(100000);

$data = "$dir/bookings.json";
$config = ['data_file' => $data, 'busy_ical_url' => "http://127.0.0.1:$calPort/basic.ics", 'retention_days' => 30, 'backup_days' => 3]
    + json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
file_put_contents("$dir/config.json", json_encode($config));
file_put_contents($data, json_encode([['id' => 'a', 'start' => '2026-01-05 10:00', 'name' => 'Old', 'email' => 'o@example.com']]));

$job = function (string $now, ?string $cfg = null) use ($dir) {
    $cfg ??= "$dir/config.json";
    $p = proc_open([PHP_BINARY, __DIR__ . '/../bin/job.php', $cfg, "--now=$now"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [stream_get_contents($pipes[1]), stream_get_contents($pipes[2]), proc_close($p)];
};

[$out, $err, $code] = $job('2026-03-01T10:00:00+01:00');
check($code === 0 && $err === '', "all actions ok, exit 0 ($err)");
check(count(explode("\n", trim($out))) === 3 && preg_match('/purge: removed 1.*\n.*backup: written.*\n.*refresh: calendar copy refreshed/', $out) === 1, 'one line per action: ' . $out);
check(is_file("$dir/busy_calendar.ics") && is_file("$data.backup-2026-03-01") && json_decode(file_get_contents($data), true) === [], 'copy fetched, backup written, old booking purged');
check(json_decode(file_get_contents("$dir/job.json"), true)['last_ok'] === (new DateTimeImmutable('2026-03-01T10:00:00+01:00'))->getTimestamp(), 'last good run recorded with the fixed clock');

// Failed refresh: old copy kept, exit 1, other actions still done, record not moved
$copy = file_get_contents("$dir/busy_calendar.ics");
file_put_contents("$dir/bad.json", json_encode(['busy_ical_url' => "http://127.0.0.1:$calPort/notical.txt"] + $config));
[$out, $err, $code] = $job('2026-03-02T10:00:00+01:00', "$dir/bad.json");
check($code === 1 && str_contains($err, 'refresh: FAILED'), 'failed refresh: exit 1 and a FAILED line');
check(file_get_contents("$dir/busy_calendar.ics") === $copy && is_file("$data.backup-2026-03-02"), 'old copy kept, backup still done');
check(json_decode(file_get_contents("$dir/job.json"), true)['last_ok'] === (new DateTimeImmutable('2026-03-01T10:00:00+01:00'))->getTimestamp(), 'failed run leaves the last-ok time');

// The same lock as the pages: while a page holds it, the job waits
$lock = fopen("$data.lock", 'c');
flock($lock, LOCK_EX);
$p = proc_open([PHP_BINARY, __DIR__ . '/../bin/job.php', "$dir/config.json", '--now=2026-03-03T10:00:00+01:00'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
stream_set_blocking($pipes[1], false);
usleep(1500000);
check(proc_get_status($p)['running'] && !is_file("$data.backup-2026-03-03"), 'job waits while the bookings lock is held');
flock($lock, LOCK_UN);
stream_set_blocking($pipes[1], true);
stream_get_contents($pipes[1]);
check(proc_close($p) === 0 && is_file("$data.backup-2026-03-03"), 'job finishes once the lock is free');

// Bad input
[, $err, $code] = $job('not a time');
check($code === 2 && $err !== '', 'a bad --now value is refused');
[, , $code] = $job('2026-03-01T10:00:00+01:00', "$dir/missing.json");
check($code === 2, 'a missing settings file is refused');
done('CLI checks');
