<?php
declare(strict_types=1);
// Core unit checks (rules, storage, guard, calendar file, mailer). Run with the others: php tests/run.php
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Texts.php';
require __DIR__ . '/../src/Policy.php';
require __DIR__ . '/../src/Store.php';
require __DIR__ . '/../src/Guard.php';
require __DIR__ . '/../src/Mailer.php';
require __DIR__ . '/../src/Ics.php';

$rules = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$p = new Policy($rules);
$zone = new DateTimeZone('Europe/Budapest');
$now = new DateTimeImmutable('2026-11-01 12:00', $zone); // Sunday
$row = fn(string $id, string $start) => ['id' => $id, 'start' => $start];

// Window, notice and horizon
foreach (['2026-11-03 09:00', '2026-11-03 18:30', '2026-12-01 12:00'] as $s) check($p->allowed($s, [], $now), "valid edge $s");
foreach (['2026-11-02 09:00', '2026-11-03 08:59', '2026-11-03 18:31', '2026-11-07 10:00', '2026-12-01 12:01'] as $s) check(!$p->allowed($s, [], $now), "invalid $s");

// Busy calendar and buffer
check(!$p->allowed('2026-11-03 10:00', [['start' => '2026-11-03T10:30:00+01:00', 'end' => '2026-11-03T12:00:00+01:00']], $now), 'busy overlap');
check(!$p->allowed('2026-11-03 10:00', [['start' => '2026-11-03 10:44', 'end' => '2026-11-03 12:00']], $now), 'buffer kept');
check($p->allowed('2026-11-03 10:00', [['start' => '2026-11-03 10:45', 'end' => '2026-11-03 12:00']], $now), 'buffer edge free');
check(!$p->allowed('2026-11-03 10:00', [['start' => '2026-11-03T00:00:00+01:00', 'end' => '2026-11-04T00:00:00+01:00']], $now), 'all-day busy');
throws(fn() => $p->allowed('2026-11-03 10:00', null, $now), RuntimeException::class, 'calendar error is never free');
throws(fn() => $p->slots('2026-11-03', null, $now), RuntimeException::class, 'calendar error shows no times');
throws(fn() => $p->allowed('2026-11-03 10:00', [['start' => '2026-11-03 12:00', 'end' => '2026-11-03 11:00']], $now), RuntimeException::class, 'reversed busy period');
check(!$p->allowed('2026-11-03 10:07', [], $now) && !$p->allowed('2026-11-03 10:15', [], $now), 'off-grid start refused');
throws(fn() => $p->allowed('2026-02-30 10:00', [], $now), RuntimeException::class, 'impossible date');

// Shown times use the same rule as saving
$slots = $p->slots('2026-11-03', [], $now);
check($slots[0] === '09:00' && end($slots) === '18:30' && count($slots) === 20, 'slots every 30 min 09:00-18:30');
check($p->slots('2026-11-03', [], $now, [$row('a', '2026-11-03 12:00')]) === [], 'daily cap hides the day');

// Caps
check(!$p->allowed('2026-11-03 14:00', [], $now, [$row('a', '2026-11-03 09:00')]), 'second on same day');
check($p->allowed('2026-11-04 14:00', [], $now, [$row('a', '2026-11-03 09:00')]), 'other day free');
check($p->allowed('2026-11-03 14:00', [], $now, [$row('a', '2026-11-03 09:00')], 'a'), 'moved booking not counted');
$week = [$row('1', '2026-11-02 09:00'), $row('2', '2026-11-03 09:00'), $row('3', '2026-11-04 09:00'), $row('4', '2026-11-05 09:00'), $row('5', '2026-11-06 09:00')];
check(!$p->allowed('2026-11-06 15:00', [], $now, $week), 'sixth in week');
check($p->allowed('2026-11-06 15:00', [], $now, array_slice($week, 0, 4)), 'fifth in week');
check($p->allowed('2026-11-09 15:00', [], $now, $week), 'Monday after full week');
$sunday = [...array_slice($week, 0, 4), $row('5', '2026-11-08 09:00')];
check(!$p->allowed('2026-11-06 15:00', [], $now, $sunday), 'Sunday counts in its week');
check($p->allowed('2026-11-09 15:00', [], $now, $sunday), 'Sunday not in next week');
check($p->week('2026-11-08') === ['2026-11-02', '2026-11-09'], 'ISO week of Sunday');
check($p->week('2026-10-25') === ['2026-10-19', '2026-10-26'] && $p->week('2026-10-26') === ['2026-10-26', '2026-11-02'], 'DST week edges');
$dstNow = new DateTimeImmutable('2026-10-20 12:00', $zone);
check($p->slots('2026-10-26', [], $dstNow)[0] === '09:00', 'slots right after DST change');

// Week paging: first bookable week, clamp to the horizon, malformed input, year end, clock change
check($p->weekOf(null, $now) === '2026-11-02', 'first week');
check($p->weekOf('2026-11-05', $now) === '2026-11-02', 'any day maps to its Monday');
check($p->weekOf('2026-10-01', $now) === '2026-11-02', 'past week clamped');
check($p->weekOf('2027-03-01', $now) === '2026-11-30', 'week after horizon clamped');
foreach (['2026-13-01', 'x', '2026-11-5', '2026-02-30'] as $bad) check($p->weekOf($bad, $now) === '2026-11-02', "malformed week $bad");
$yearEnd = new DateTimeImmutable('2026-12-28 12:00', $zone);
check($p->weekOf(null, $yearEnd) === '2026-12-28' && $p->weekOf('2027-01-06', $yearEnd) === '2027-01-04', 'year end weeks');
check($p->weekOf('2026-10-25', new DateTimeImmutable('2026-10-20 12:00', $zone)) === '2026-10-19', 'week across clock change');

// Reschedule limit
check($p->canReschedule('2026-11-01 14:00', $now) && !$p->canReschedule('2026-11-01 13:59', $now), 'two-hour reschedule limit');

// Store: book, taken, buffer between bookings, move, cancel, purge
$dir = sys_get_temp_dir() . '/foglalo-test-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir); // removes the folder even when a check fails
$file = "$dir/bookings.json";
$s = new Store($file);
$me = ['name' => 'Test', 'email' => 'test@example.com'];
$big = new Policy(array_replace($rules, ['max_per_day' => 9, 'max_per_week' => 9]));
$id = $s->book($big, '2026-11-03 10:00', $me, [], $now);
check(strlen($id) === 32 && count($s->all()) === 1, 'booked');
check($s->get($id)['start'] === '2026-11-03 10:00', 'get by id');
throws(fn() => $s->get('nope'), OutOfBoundsException::class, 'get unknown id');
check((fileperms($file) & 0777) === 0600, 'bookings file private (0600)');
throws(fn() => $s->book($big, '2026-11-03 10:00', $me, [], $now), Taken::class, 'same time is taken, not an error');
throws(fn() => $s->book($big, '2026-11-03 10:30', $me, [], $now), Taken::class, 'buffer between own bookings');
check($s->book($big, '2026-11-03 11:00', $me, [], $now) !== '', 'next free slot after buffer');
throws(fn() => $s->book($big, '2026-11-04 10:00', ['name' => 'X', 'email' => 'nope'], [], $now), InvalidArgumentException::class, 'bad email');
throws(fn() => $s->book($big, '2026-11-04 10:00', ['name' => "A\nB", 'email' => 'a@example.com'], [], $now), InvalidArgumentException::class, 'control character in name');
foreach (['Buy now https://spam.example', 'visit www.spam.example'] as $ad) throws(fn() => $s->book($big, '2026-11-04 10:00', ['name' => $ad, 'email' => 'a@example.com'], [], $now), InvalidArgumentException::class, "link in name: $ad");
throws(fn() => $s->book($big, '2026-11-04 10:00', ['name' => str_repeat('é', 201), 'email' => 'a@example.com'], [], $now), InvalidArgumentException::class, 'name too long');
throws(fn() => $s->book($big, '2026-11-04 10:00', ['name' => 'X', 'email' => str_repeat('a', 250) . '@example.com'], [], $now), InvalidArgumentException::class, 'email too long');
throws(fn() => $s->book($big, '2026-11-04 10:00', ['name' => 'X'], [], $now), InvalidArgumentException::class, 'missing email');
$eva = $s->book($big, '2026-11-04 10:00', ['name' => '  Kovács Éva  ', 'email' => ' eva@example.com '], [], $now);
$last = array_column($s->all(), null, 'id')[$eva];
check($last['name'] === 'Kovács Éva' && $last['email'] === 'eva@example.com', 'accented name kept, spaces trimmed');
$s->cancel($eva);
throws(fn() => $s->book($big, '2026-11-04 10:00', $me, null, $now), RuntimeException::class, 'no save on calendar error');
$s->reschedule($big, $id, '2026-11-05 10:00', [], $now);
check($s->all()[0]['start'] === '2026-11-05 10:00', 'moved');
throws(fn() => $s->reschedule($big, $id, '2026-11-06 10:00', [], new DateTimeImmutable('2026-11-05 09:00', $zone)), TooLate::class, 'late move refused with its own reason');
$s->cancel($id);
check(count($s->all()) === 1, 'cancel deletes');
throws(fn() => $s->cancel($id), OutOfBoundsException::class, 'unknown id');
check($s->purge($big, new DateTimeImmutable('2027-05-03 12:00', $zone), 180) === 1 && $s->all() === [], 'retention purge');

// Two parallel requests for the same time: exactly one booking, never two
$pfile = "$dir/parallel.json";
$at = microtime(true) + 1.0;
$procs = [];
for ($i = 0; $i < 8; $i++) {
    $procs[] = proc_open([PHP_BINARY, __DIR__ . '/book_once.php', $pfile, (string)$at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$out = [];
foreach ($procs as $i => $proc) { $out[] = stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]); proc_close($proc); }
sort($out);
check($out === ['booked', 'taken', 'taken', 'taken', 'taken', 'taken', 'taken', 'taken'] && count((new Store($pfile))->all()) === 1, 'parallel: one booking, ' . implode(',', $out));

// Guard: signed stamp, trap, daily limit; the key file is private
$g = new Guard($dir, 3, 7200, 2);
check((fileperms("$dir/foglalo.key") & 0777) === 0600, 'form key file private');
$stamp = $g->stamp($now);
check($g->check($stamp, $now->modify('+10 seconds')) === 'ok', 'stamp ok');
check($g->check($stamp, $now->modify('+1 second')) === 'fast', 'stamp too fast');
check($g->check($stamp, $now->modify('+3 hours')) === 'old', 'stamp too old');
check($g->check(substr($stamp, 0, -1) . (substr($stamp, -1) === 'a' ? 'b' : 'a'), $now) === 'bad' && $g->check(null, $now) === 'bad' && $g->check('1.x', $now) === 'bad', 'forged stamp');
check((new Guard($dir))->check($stamp, $now->modify('+10 seconds')) === 'ok', 'key is reused, not remade');
check(Guard::trapped(['website' => 'x']) && !Guard::trapped(['website' => '']) && !Guard::trapped([]), 'trap field');
check($g->allowed('1.2.3.4', 'a@example.com', $now), 'limit: fresh');
$g->count('1.2.3.4', 'a@example.com', $now);
$g->count('1.2.3.4', 'b@example.com', $now);
check(!$g->allowed('1.2.3.4', 'c@example.com', $now), 'limit per address');
check($g->allowed('9.9.9.9', 'A@Example.com', $now->modify('+1 hour')), 'other address, email counted once');
$g->count('9.9.9.9', 'a@example.com', $now);
check(!$g->allowed('8.8.8.8', 'a@example.com', $now), 'limit per email, case-insensitive');
check($g->allowed('1.2.3.4', 'a@example.com', $now->modify('+1 day')), 'limit resets next day');
check(!str_contains(file_get_contents("$dir/foglalo-limits.json"), '1.2.3.4') && !str_contains(file_get_contents("$dir/foglalo-limits.json"), 'example.com'), 'limits file holds no address');

// Calendar file: CRLF, UTC, escaped text, folded lines, UID is not the secret id
$ev = Ics::event(['id' => str_repeat('f', 32), 'start' => '2026-11-03 10:00'], $p, 'Ismerkedő beszélgetés, első kör; teszt', str_repeat('é', 60), 'Online');
check(str_contains($ev, "DTSTART:20261103T090000Z\r\n") && str_contains($ev, "DTEND:20261103T093000Z\r\n"), 'ics UTC times');
check(str_contains($ev, 'SUMMARY:Ismerkedő beszélgetés\, első kör\; teszt') && !str_contains($ev, str_repeat('f', 32)), 'ics escaping, UID not the id');
check(max(array_map('strlen', explode("\r\n", $ev))) <= 75 && mb_check_encoding($ev, 'UTF-8'), 'ics folded within 75 octets, valid UTF-8');
check(!str_contains(str_replace("\r\n", '', $ev), "\n"), 'ics uses CRLF only');

// Mailer: refuses plain SMTP to another host; talks SMTP to a local fake server
throws(fn() => new Mailer(['host' => 'mail.example.com', 'port' => 25, 'encryption' => 'none', 'from' => 'a@example.com']), RuntimeException::class, 'no plain SMTP to another host');
throws(fn() => new Mailer(['host' => '127.0.0.1', 'port' => 25, 'encryption' => 'tls', 'from' => 'a@example.com']), RuntimeException::class, 'unknown encryption');
$mport = freePort();
mkdir("$dir/mail");
$fake = startSmtp($mport, "$dir/mail");
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $mport); $i++) usleep(100000);
$m = new Mailer(['host' => '127.0.0.1', 'port' => $mport, 'encryption' => 'none', 'username' => 'u', 'password' => 'p', 'from' => 'booking@example.com', 'from_name' => 'Foglaló']);
$m->send('eva@example.com', 'Foglalás visszaigazolása: kedd 10:00', "Szia Éva!\n\nÁrvíztűrő tükörfúrógép.");
throws(fn() => $m->send("x@example.com\r\nBcc: y@example.com", 's', 't'), InvalidArgumentException::class, 'header injection in recipient');
proc_terminate($fake);
$eml = file_get_contents("$dir/mail/1.eml");
[$rcpt, $raw] = explode("\n", $eml, 2);
[$head, $body] = explode("\r\n\r\n", $raw, 2);
check($rcpt === '<eva@example.com>' && str_contains($head, "To: <eva@example.com>") && str_contains($head, 'Auto-Submitted: auto-generated'), 'mail envelope and headers');
check(mb_decode_mimeheader(preg_match('/^Subject: (.*(?:\r\n .*)*)/m', $head, $sm) ? str_replace("\r\n", '', $sm[1]) : '') === 'Foglalás visszaigazolása: kedd 10:00', 'subject encoded and readable');
check(base64_decode(str_replace("\r\n", '', $body)) === "Szia Éva!\r\n\r\nÁrvíztűrő tükörfúrógép.", 'body base64 UTF-8');
array_map('unlink', glob("$dir/mail/*"));
rmdir("$dir/mail");

// Texts: core plus per-slice files merged; a duplicate key is an error; both languages stay in step
$texts = Texts::load(__DIR__ . '/../src/texts');
check(array_diff_key($texts['hu'], $texts['en']) === [] && array_diff_key($texts['en'], $texts['hu']) === [], 'hu and en texts have the same keys');
mkdir("$dir/texts");
copy(__DIR__ . '/../src/texts/core.php', "$dir/texts/core.php");
file_put_contents("$dir/texts/s9.php", "<?php return ['hu' => ['s9_only' => 'x'], 'en' => ['s9_only' => 'y']];");
$merged = Texts::load("$dir/texts");
check($merged['hu']['s9_only'] === 'x' && $merged['en']['s9_only'] === 'y' && $merged['hu']['title'] === $texts['hu']['title'], 'slice texts file picked up');
file_put_contents("$dir/texts/dup.php", "<?php return ['hu' => ['title' => 'again']];");
throws(fn() => Texts::load("$dir/texts"), RuntimeException::class, 'duplicate text key fails');
array_map('unlink', glob("$dir/texts/*"));
rmdir("$dir/texts");

array_map('unlink', glob("$dir/*"));
rmdir($dir);
done();
