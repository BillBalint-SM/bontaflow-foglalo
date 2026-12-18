<?php
declare(strict_types=1);
// S3 unit checks: held bookings in the store and the rules (busy, caps, expiry), confirm, and the timed job's release action.
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Job.php';

$dir = sys_get_temp_dir() . '/foglalo-s3-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$config = ['data_file' => "$dir/bookings.json", 'busy_ical_url' => '', 'max_per_day' => 1, 'confirm_by_email' => true]
    + json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$policy = new Policy($config);
$store = new Store($config['data_file']);
$at = fn(string $t) => new DateTimeImmutable($t, new DateTimeZone('Europe/Budapest'));
$now = $at('2026-03-02 08:00');
$who = ['name' => 'Teszt Elek', 'email' => 'elek@example.com'];

// A held booking: stored with state and expiry, busy and counted against the caps
$id = $store->book($policy, '2026-03-09 10:00', $who, [], $now, 'hu', 30);
$row = $store->get($id);
check($row['state'] === 'held' && $row['expires'] === $now->modify('+30 minutes')->format('c'), 'held row has state and expiry');
throws(fn() => $store->book($policy, '2026-03-09 10:00', $who, [], $now), Taken::class, 'held time is busy');
throws(fn() => $store->book($policy, '2026-03-09 14:00', $who, [], $now), Taken::class, 'held booking counts against max_per_day');
check(!in_array('10:00', $policy->slots('2026-03-09', [], $now, $store->all()), true), 'held time is not offered');

// Without a hold: no state at all, the same as before S3
$plain = (new Store("$dir/plain.json"))->book($policy, '2026-03-10 10:00', $who, [], $now);
check(!isset((new Store("$dir/plain.json"))->get($plain)['state']), 'a normal booking has no state');

// Expired: ignored at read time even before the job deletes it
$later = $now->modify('+31 minutes');
check(in_array('10:00', $policy->slots('2026-03-09', [], $later, $store->all()), true), 'expired hold is free again');
throws(fn() => $store->get($id, $later), OutOfBoundsException::class, 'expired hold is not found');
throws(fn() => $store->confirm($id, $later), OutOfBoundsException::class, 'expired hold cannot be confirmed');
check(count($store->all()) === 1, 'the row is still there until the job runs');
$id2 = $store->book($policy, '2026-03-09 10:00', $who, [], $later);
check(!isset($store->get($id2)['state']), 'the freed time can be booked');

// Confirm: held to confirmed, once; the expiry goes
$id3 = $store->book($policy, '2026-03-10 14:00', $who, [], $now, 'en', 30);
check($store->confirm($id3, $now->modify('+5 minutes')) === true, 'confirm changes a hold');
$row = $store->get($id3);
check($row['state'] === 'confirmed' && !isset($row['expires']) && $store->confirm($id3, $later) === false, 'confirmed has no expiry; a second confirm changes nothing');
check(!Policy::expired($row, $later->modify('+9 days')), 'a confirmed booking never expires');
throws(fn() => $store->confirm(str_repeat('0', 32), $now), OutOfBoundsException::class, 'unknown id');

// The job: releases expired holds only when confirm_by_email is on, and logs it
$store->book($policy, '2026-03-11 10:00', $who, [], $now, 'hu', 30); // expired by the job's clock
$job = fn(array $c) => (new Job($c))->run($at('2026-03-05 10:00'));
$off = $job(['confirm_by_email' => false] + $config);
check($off[0] && count($off[1]) === 3 && count($store->all()) === 4, 'setting off: three actions, nothing released');
[$ok, $log] = $job($config);
$ids = array_column($store->all(), 'id');
check($ok && str_contains(end($log), 'holds: released 2 expired hold') && count($ids) === 2 && in_array($id3, $ids, true), 'job releases both expired holds and keeps the confirmed ones: ' . end($log));
done();
