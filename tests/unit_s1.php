<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/BusyCalendar.php';
// S1 busy calendar reader: fixture calendars in tests/fixtures/ical, expected busy periods written out by hand.

$zone = new DateTimeZone('Europe/Budapest');
$from = new DateTimeImmutable('2026-10-01 00:00', $zone);
$to = new DateTimeImmutable('2027-02-01 00:00', $zone);
/** Busy periods of a fixture as 'Y-m-d H:i-H:i' in the operator's zone, sorted. */
$read = function (string $file, ?DateTimeImmutable $f = null, ?DateTimeImmutable $t = null) use ($zone, $from, $to): array {
    $out = array_map(function ($p) use ($zone) {
        $s = (new DateTimeImmutable($p['start']))->setTimezone($zone);
        $e = (new DateTimeImmutable($p['end']))->setTimezone($zone);
        return $s->format('Y-m-d H:i') . '-' . ($s->format('Y-m-d') === $e->format('Y-m-d') ? $e->format('H:i') : $e->format('Y-m-d H:i'));
    }, BusyCalendar::expand(file_get_contents(__DIR__ . "/fixtures/ical/$file"), $zone, $f ?? $from, $t ?? $to));
    sort($out);
    return $out;
};

check($read('basic.ics') === ['2026-11-03 10:00-11:00', '2026-11-04 10:00-11:00', '2026-11-05 14:00-15:30', '2026-11-06 00:00-2026-11-07 00:00'],
    'timed TZID, UTC, floating with DURATION, all-day');
check($read('outlook.ics') === ['2026-11-09 08:00-08:30', '2026-11-10 15:00-16:00'], 'Windows zone names (Central Europe, Eastern)');
check($read('folded.ics') === ['2026-11-13 10:00-11:00'], 'folded lines, CRLF');
check($read('ignored.ics') === ['2026-11-12 14:00-15:00'], 'cancelled, transparent, bad zone and unsupported rule skipped; alarm ignored');
$reasons = [];
BusyCalendar::expand(file_get_contents(__DIR__ . '/fixtures/ical/ignored.ics'), $zone, $from, $to, $reasons);
check($reasons === ["unknown time zone 'Nowhere/Invented'", 'unsupported RRULE BYSETPOS'], 'unreadable events reported with a reason each; cancelled and transparent are not failures');

$rec = $read('recurring.ics');
$has = fn(string $p) => in_array($p, $rec, true);
check($has('2026-11-02 09:00-10:00') && $has('2026-11-09 09:00-10:00') && $has('2026-11-16 09:00-10:00') && !$has('2026-11-23 09:00-10:00'), 'weekly with COUNT=3');
check($has('2026-11-10 13:00-13:30') && $has('2026-11-11 13:00-13:30') && $has('2026-11-12 13:00-13:30') && !$has('2026-11-13 13:00-13:30'), 'daily with UNTIL');
check($has('2026-11-10 15:00-16:00') && $has('2026-12-08 15:00-16:00') && $has('2027-01-12 15:00-16:00') && !$has('2027-02-09 15:00-16:00') && count(preg_grep('/ 15:00-16:00$/', $rec)) === 3, 'monthly 2TU');
check($has('2026-11-16 08:00-08:30') && !$has('2026-11-17 08:00-08:30') && $has('2026-11-18 08:00-08:30') && $has('2026-11-19 08:00-08:30'), 'EXDATE removes one occurrence');
check($has('2026-11-19 16:00-17:00') && !$has('2026-11-26 16:00-17:00') && $has('2026-11-27 10:00-11:00') && $has('2026-12-03 16:00-17:00'), 'RECURRENCE-ID moves one occurrence');
check($has('2026-11-20 12:00-13:00') && !$has('2026-11-27 12:00-13:00'), 'cancelled override drops its occurrence');
check($has('2026-10-19 09:00-10:00') && $has('2026-10-26 09:00-10:00'), 'weekly series keeps the wall-clock hour across the DST change');
check($has('2027-01-01 00:00-2027-01-02 00:00') && count(preg_grep('/^2027-01-01/', $rec)) === 1, 'yearly all-day event');

// Only periods overlapping the asked range; a series started long ago still counts (COUNT from its start)
$one = $read('recurring.ics', new DateTimeImmutable('2026-11-09 09:30', $zone), new DateTimeImmutable('2026-11-09 09:45', $zone));
check($one === ['2026-11-09 09:00-10:00'], 'range filter keeps only the overlapping occurrence');
check($read('basic.ics', new DateTimeImmutable('2026-11-03 11:00', $zone), new DateTimeImmutable('2026-11-04 09:00', $zone)) === [], 'a period ending exactly at the range start is outside');

throws(fn() => BusyCalendar::expand(file_get_contents(__DIR__ . '/fixtures/ical/notical.txt'), $zone, $from, $to), RuntimeException::class, 'non-iCal file is a failure');

// Fetch and copy: a copy is written 0600, a failed fetch keeps it, a stale or missing copy is "unavailable"
$dir = sys_get_temp_dir() . '/foglalo-s1-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$copy = "$dir/busy.ics";
$cal = fn(string $url) => new BusyCalendar($url, $copy, $zone, 5, 30, 2);
$now = new DateTimeImmutable('now');
$fixture = 'file://' . __DIR__ . '/fixtures/ical/basic.ics';
check($cal($fixture)->periods($from, $to, $now) === null && !is_file($copy), 'file:// address refused, no copy: unavailable');
$dead = 'http://127.0.0.1:' . freePort() . '/busy.ics';
check($cal($dead)->periods($from, $to, $now) === null, 'unreachable address, no copy: unavailable');
copy(__DIR__ . '/fixtures/ical/basic.ics', $copy);
touch($copy, $now->getTimestamp() - 10 * 60);
check(count($cal($dead)->periods($from, $to, $now) ?? []) === 4, 'failed refresh keeps the 10-minute-old copy');
touch($copy, $now->getTimestamp() - 31 * 60);
check($cal($dead)->periods($from, $to, $now) === null, 'copy older than the maximum age: unavailable');
check($cal($dead)->periods($from, $to, $now->modify('-1 hour')) !== null, 'age is measured against the given clock');

// A silent address is tried at most once a minute; failing closed by age is unchanged
$slow = new BusyCalendar($dead, "$dir/slow.ics", $zone, 5, 30, 2);
copy(__DIR__ . '/fixtures/ical/basic.ics', "$dir/slow.ics");
touch("$dir/slow.ics", $now->getTimestamp() - 10 * 60);
$slow->periods($from, $to, $now);
check(($slow->meta()['attempt'] ?? null) === $now->getTimestamp(), 'failed attempt recorded');
check($slow->periods($from, $to, $now->modify('+30 seconds')) !== null && $slow->meta()['attempt'] === $now->getTimestamp(), 'no new attempt within a minute');
$slow->periods($from, $to, $now->modify('+61 seconds'));
check($slow->meta()['attempt'] === $now->getTimestamp() + 61, 'tried again after a minute');
check($slow->periods($from, $to, $now->modify('+21 minutes')) === null, 'throttled or not, a copy older than the maximum age is unavailable');
done();
