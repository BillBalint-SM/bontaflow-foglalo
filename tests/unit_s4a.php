<?php
declare(strict_types=1);
// Slice S4a unit checks: the job class (purge, daily backup with pruning, last-run record) and Store::backup.
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Job.php';

$dir = sys_get_temp_dir() . '/foglalo-s4a-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config = ['data_file' => "$dir/bookings.json", 'busy_ical_url' => '', 'retention_days' => 30, 'backup_days' => 2] + $config;
$job = new Job($config);
$at = fn(string $t) => new DateTimeImmutable($t, new DateTimeZone('Europe/Budapest'));

// First run, no bookings yet (the purge creates the empty file): a good run
[$ok, $log] = $job->run($at('2026-02-28 10:00'));
check($ok && count($log) === 3, 'first run ok');
check(Job::lastOk($config['data_file']) === $at('2026-02-28 10:00')->getTimestamp(), 'last good run recorded');
check((fileperms("$dir/job.json") & 0777) === 0600, 'record is mode 0600');

// Purge: an old booking and an old block go, a recent one stays
file_put_contents($config['data_file'], json_encode([
    ['id' => 'a', 'start' => '2026-01-05 10:00', 'name' => 'Old', 'email' => 'o@example.com'],
    ['id' => 'b', 'block' => true, 'start' => '2026-01-06 10:00', 'end' => '2026-01-06 11:00', 'note' => ''],
    ['id' => 'c', 'start' => '2026-02-27 10:00', 'name' => 'Recent', 'email' => 'r@example.com'],
]));
[$ok, $log] = $job->run($at('2026-03-01 10:00'));
check(array_column((new Store($config['data_file']))->all(), 'id') === ['c'], 'purge removed the old booking and block only');
check(str_contains($log[0], 'removed 2'), 'purge line says how many');

// Backup: dated, 0600, once a day, pruned to backup_days
$b1 = "{$config['data_file']}.backup-2026-03-01";
check(is_file($b1) && (fileperms($b1) & 0777) === 0600, 'dated backup written, mode 0600');
check(array_column(json_decode(file_get_contents($b1), true), 'id') === ['c'], 'backup holds the bookings');
file_put_contents($b1, '[]');
$job->run($at('2026-03-01 18:00'));
check(file_get_contents($b1) === '[]', 'a second run the same day leaves the backup alone');
$job->run($at('2026-03-02 10:00'));
$job->run($at('2026-03-03 10:00'));
$left = array_map('basename', glob("{$config['data_file']}.backup-*"));
sort($left);
check($left === ['bookings.json.backup-2026-03-02', 'bookings.json.backup-2026-03-03'], 'only backup_days backups kept: ' . implode(',', $left));
check(!glob("$dir/*.tmp"), 'no temp files left');

// A failing action: the others still run, no record update
file_put_contents("$dir/busy_calendar.ics.json", '{}');
$bad = new Job(['busy_ical_url' => 'ftp://nope.invalid/x.ics'] + $config);
$logFile = ini_set('error_log', '/dev/null'); // the expected error_log line is not wanted in the test output
[$ok, $log] = $bad->run($at('2026-03-04 10:00'));
ini_set('error_log', $logFile === false ? '' : $logFile);
check(!$ok && str_contains($log[2], 'refresh: FAILED') && is_file("{$config['data_file']}.backup-2026-03-04"), 'refresh failure reported, backup still done');
check(Job::lastOk($config['data_file']) === $at('2026-03-03 10:00')->getTimestamp(), 'a failed run does not move the last-ok time');

// backup_days 0 = off
$off = new Job(['backup_days' => 0] + $config);
[, $log] = $off->run($at('2026-03-05 10:00'));
check(str_contains($log[1], 'off') && !is_file("{$config['data_file']}.backup-2026-03-05"), 'backup_days 0 turns backups off');
done();
