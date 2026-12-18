<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// S1 over HTTP: a second built-in PHP server serves the fixture calendars; the app reads them as busy_ical_url.

$dir = sys_get_temp_dir() . '/foglalo-s1http-' . bin2hex(random_bytes(4));
mkdir($dir);
$calPort = freePort();
$cal = proc_open([PHP_BINARY, '-S', "127.0.0.1:$calPort", '-t', __DIR__ . '/fixtures/ical', __DIR__ . '/fixtures/ical/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
cleanupOnExit([$cal], $dir);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $calPort); $i++) usleep(100000);

/** Starts the app with its own data folder and the given settings; returns [port, data folder]. */
$app = function (string $name, array $override) use ($dir): array {
    $config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
    mkdir("$dir/$name");
    $config = $override + ['data_file' => "$dir/$name/bookings.json", 'min_fill_seconds' => 0, 'max_per_address_day' => 9, 'smtp' => null] + $config;
    file_put_contents("$dir/$name.json", json_encode($config));
    $port = freePort();
    cleanupOnExit([serve("$dir/$name.json", $port)], "$dir/$name");
    return [$port, "$dir/$name"];
};
$slots = fn(int $port) => preg_match_all('/href="\?a=details&amp;start=([^"&]+)/', http('GET', '', [], '', $port)[2], $m) ? array_map('rawurldecode', $m[1]) : [];
$url = fn(string $file) => "http://127.0.0.1:$calPort/$file";

// Control: an empty address means "no outside calendar", times at 10:00 are offered
[$none, ] = $app('none', ['busy_ical_url' => '']);
[$status, , ] = http('GET', '', [], '', $none);
$free = $slots($none);
$ten = array_values(array_filter($free, fn($s) => str_ends_with($s, ' 10:00')));
check($status === 200 && $ten !== [], 'empty busy_ical_url: week page 200 with 10:00 times');

// Weekday 10:00-11:00 meeting: not offered, cannot be booked (409), other times still work
[$busy, $busyDir] = $app('busy', ['busy_ical_url' => $url('weekdays.ics')]);
[$status, , $body] = http('GET', '', [], '', $busy);
$offered = $slots($busy);
check($status === 200 && $offered !== [] && !array_filter($offered, fn($s) => str_ends_with($s, ' 10:00') || str_ends_with($s, ' 10:30')), 'overlapping times are not offered');
check(is_file("$busyDir/busy_calendar.ics") && (fileperms("$busyDir/busy_calendar.ics") & 0777) === 0600, 'copy kept next to the bookings file, mode 0600');
$stamp = fn(string $start, int $port) => preg_match('/name="stamp" value="([^"]+)"/', http('GET', '?a=details&start=' . rawurlencode($start), [], '', $port)[2], $m) ? $m[1] : '';
$post = fn(string $start, int $port) => http('POST', '?a=book', ['start' => $start, 'name' => 'Teszt Elek', 'email' => 'elek@example.com', 'stamp' => $stamp($offered[0], $port)], '', $port)[0];
check($post($ten[0], $busy) === 409, 'a time overlapping the busy period cannot be booked');
check($post($ten[0], $none) === 303, 'the same time books without the calendar (control)');
check($post($offered[0], $busy) === 303, 'a free time still books');

// A failed refresh keeps a copy younger than the maximum age; an older one, or none, fails closed with 503
$dead = 'http://127.0.0.1:' . freePort() . '/busy.ics';
foreach ([['young', 10, 200], ['stale', 31, 503], ['missing', null, 503]] as [$name, $minutes, $expect]) {
    [$port, $data] = $app($name, ['busy_ical_url' => $dead]);
    if ($minutes !== null) { copy(__DIR__ . '/fixtures/ical/weekdays.ics', "$data/busy_calendar.ics"); touch("$data/busy_calendar.ics", time() - $minutes * 60); }
    [$status, $headers, $body] = http('GET', '', [], '', $port);
    check($status === $expect, "$name copy and unreachable address: $status");
    if ($expect === 503) check(!str_contains($body, 'a=details') && isset($headers['retry-after']), "$name: no free time shown");
    else check(!array_filter($slots($port), fn($s) => str_ends_with($s, ' 10:00')), "$name: old copy still blocks 10:00");
}

// Server answers but not with a calendar (404, or a text file): no copy, so unavailable
foreach (['nothing-here.ics', 'notical.txt'] as $i => $file) {
    [$port, $data] = $app("bad$i", ['busy_ical_url' => $url($file)]);
    check(http('GET', '', [], '', $port)[0] === 503 && !is_file("$data/busy_calendar.ics"), "$file gives 503 and no copy");
}

// An address that redirects (302) is followed: the answer of the last hop counts
[$port, ] = $app('moved', ['busy_ical_url' => $url('moved.ics')]);
[$status] = http('GET', '', [], '', $port);
$moved = $slots($port);
check($status === 200 && $moved !== [] && !array_filter($moved, fn($s) => str_ends_with($s, ' 10:00')), 'redirected address: week page 200, 10:00 not offered');

// Events the reader cannot read are counted with their reasons next to the copy (for the setup check), owner-only
[$port, $data] = $app('skips', ['busy_ical_url' => $url('ignored.ics')]);
check(http('GET', '', [], '', $port)[0] === 200, 'calendar with unreadable events still answers 200');
$meta = json_decode((string)@file_get_contents("$data/busy_calendar.ics.json"), true);
check(($meta['skipped'] ?? null) === 2 && array_keys($meta['reasons'] ?? []) === ["unknown time zone 'Nowhere/Invented'", 'unsupported RRULE BYSETPOS']
    && abs(($meta['attempt'] ?? 0) - time()) < 30 && (fileperms("$data/busy_calendar.ics.json") & 0777) === 0600, 'skipped count, reasons and last attempt stored, mode 0600');
check(!str_contains(file_get_contents("$data/busy_calendar.ics.json"), 'fixture'), 'no event details (UIDs) in the stored reasons');

// Refresh settings come from the config: a copy 10 minutes old is refreshed when busy_refresh_minutes is 5 (default)
[$port, $data] = $app('refresh', ['busy_ical_url' => $url('weekdays.ics')]);
copy(__DIR__ . '/fixtures/ical/basic.ics', "$data/busy_calendar.ics");
touch("$data/busy_calendar.ics", time() - 600);
http('GET', '', [], '', $port);
check(file_get_contents("$data/busy_calendar.ics") === file_get_contents(__DIR__ . '/fixtures/ical/weekdays.ics'), 'an old copy is refreshed from the address');
done('HTTP checks');
