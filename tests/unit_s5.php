<?php
declare(strict_types=1);
// Slice S5 unit checks: operator blocks in the store and the rules. Run with the others: php tests/run.php
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Policy.php';
require __DIR__ . '/../src/Store.php';

$rules = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$zone = new DateTimeZone('Europe/Budapest');
$now = new DateTimeImmutable('2026-11-01 12:00', $zone);
$p = new Policy(array_replace($rules, ['max_per_day' => 1, 'max_per_week' => 1]));
$dir = sys_get_temp_dir() . '/foglalo-s5-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$s = new Store("$dir/bookings.json");

check($p->allowed('2026-11-03 10:00', [], $now, $s->all()), 'free before the block');
$id = $s->block($p, '2026-11-03 10:00', '2026-11-03 12:00', "  Dentist\n ");
$row = array_column($s->all(), null, 'id')[$id];
check($row['note'] === 'Dentist' && $row['block'] === true, 'block saved, note cleaned');
throws(fn() => $s->get($id), OutOfBoundsException::class, 'get() treats a block id as not found');
check(!$p->allowed('2026-11-03 10:30', [], $now, $s->all()) && !$p->allowed('2026-11-03 11:30', [], $now, $s->all()), 'blocked times are busy');
check(!$p->allowed('2026-11-03 09:30', [], $now, $s->all()), 'the buffer applies around a block');
check($p->allowed('2026-11-03 12:30', [], $now, $s->all()), 'the time after the block (and buffer) is free');
check(!in_array('10:00', $p->slots('2026-11-03', [], $now, $s->all()), true), 'blocked time missing from the free list');

// A block never counts against the caps: one booking per day and week is still possible beside it.
check(!$p->capped('2026-11-03', $s->all()), 'a block is not a booking for the caps');
$booking = $s->book($p, '2026-11-03 14:00', ['name' => 'Test', 'email' => 'test@example.com'], [], $now);
check($p->capped('2026-11-03', $s->all()) && $p->capped('2026-11-04', $s->all()), 'the real booking still counts');

check(count(array_filter($s->all(), fn($r) => empty($r['block']))) === 1, 'one real booking beside the block');
$s->cancel($id);
$wide = new Policy(array_replace($rules, ['max_per_day' => 9, 'max_per_week' => 9]));
check($wide->allowed('2026-11-03 10:30', [], $now, $s->all()), 'removing the block frees the time');

foreach ([['2026-11-03 12:00', '2026-11-03 10:00'], ['2026-11-03 10:00', '2026-11-03 10:00'], ['2026-11-03 10:00', '2026-11-04 10:00'], ['x', 'y']] as [$a, $b]) {
    throws(fn() => $s->block($p, $a, $b, ''), InvalidArgumentException::class, "invalid block $a - $b");
}
throws(fn() => $s->block($p, '2026-11-03 10:00', '2026-11-03 11:00', str_repeat('x', 201)), InvalidArgumentException::class, 'note too long');

// Purge keeps a block until its end has passed the retention limit
$id = $s->block($p, '2026-01-05 10:00', '2026-01-05 11:00', '');
check($s->purge($p, new DateTimeImmutable('2026-01-20 12:00', $zone), 30) === 0 && $s->purge($p, new DateTimeImmutable('2026-03-20 12:00', $zone), 30) === 1, 'purge handles blocks by their end');
done();
