<?php
declare(strict_types=1);
// S2 unit checks: texts, the feed and the meeting link in the calendar file. Run with the others: php tests/run.php
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Policy.php';
require __DIR__ . '/../src/Ics.php';

$texts = require __DIR__ . '/../src/texts/s2.php';
check(array_keys($texts['hu']) === array_keys($texts['en']) && count(array_filter(array_keys($texts['hu']), fn($k) => !str_starts_with($k, 's2_'))) === 0, 'same keys, prefixed s2_');
foreach (['hu', 'en'] as $l) check(substr_count($texts[$l]['s2_meeting'], '%s') === 1, "$l meeting text takes the link");

$p = new Policy(json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR));
$now = new DateTimeImmutable('2026-11-01 12:00', new DateTimeZone('Europe/Budapest'));
$url = 'https://meet.example.com/room?x=1,2;3';
$rows = [
    ['id' => 'a1', 'start' => '2026-11-03 10:00', 'name' => 'Kiss, Anna; "Jr"', 'email' => 'anna@example.com'],
    ['id' => 'b2', 'start' => '2026-11-03 11:00', 'name' => 'Past', 'email' => 'past@example.com', 'state' => 'held'],
    ['id' => 'c3', 'start' => '2026-10-20 10:00', 'name' => 'Old', 'email' => 'old@example.com'],
    ['id' => 'd4', 'block' => true, 'start' => '2026-11-03 14:00', 'end' => '2026-11-03 15:00', 'note' => 'Dentist'],
];
$feed = Ics::feed($rows, $p, $now, 'Intro', 'Online', $url);
check(substr_count($feed, 'BEGIN:VEVENT') === 1 && substr_count($feed, 'END:VEVENT') === 1, 'only the one coming confirmed booking');
check(!str_contains($feed, 'Past') && !str_contains($feed, 'Old') && !str_contains($feed, 'Dentist'), 'no held, past or block rows');
check(str_starts_with($feed, "BEGIN:VCALENDAR\r\n") && str_ends_with($feed, "END:VCALENDAR\r\n") && !preg_match('/(?<!\r)\n/', $feed), 'CRLF everywhere');
check(Ics::feed([], $p, $now, 'Intro', '', '') === Ics::feed([], $p, $now, 'Intro', '', '') && str_contains(Ics::feed([], $p, $now, 'Intro', '', ''), "VERSION:2.0\r\n"), 'empty feed is a valid calendar');
$unfolded = preg_replace('/\r\n /', '', $feed);
check(str_contains($unfolded, 'SUMMARY:Intro – Kiss\, Anna\; "Jr"') && str_contains($unfolded, 'anna@example.com'), 'name and email, escaped');
check(str_contains($unfolded, "LOCATION:Online\\, https://meet.example.com/room?x=1\\,2\\;3") && str_contains($unfolded, "\r\nURL:$url\r\n"), 'location and URL carry the link');
foreach (explode("\r\n", $feed) as $line) check(strlen($line) <= 75, 'folded to 75 octets');
$one = Ics::event($rows[0], $p, 'Intro', 'Dr. Szabo', 'Online', $url);
preg_match("/UID:(\\S+)\\r/", preg_replace("/\\r\\n /", "", $one), $a);
preg_match("/UID:(\\S+)\\r/", $unfolded, $b);
check($a[1] === $b[1] && preg_match('/^[0-9a-f]{64}@foglalo$/', $a[1]) === 1 && !str_contains($one, 'anna@example.com'), 'same hashed UID in file and feed; file has no email');
$none = Ics::event($rows[0], $p, 'Intro', 'Dr. Szabo', '');
check(!str_contains($none, 'URL:') && !str_contains($none, 'LOCATION:') && !str_contains($none, 'http'), 'no link, nothing about a link');
// A moved booking keeps its UID
$moved = Ics::feed([['start' => '2026-11-04 09:00'] + $rows[0]], $p, $now, 'Intro', '', '');
$moved = preg_replace("/\r\n /", "", $moved);
check(str_contains($moved, $a[1]) && str_contains($moved, 'DTSTART:20261104T080000Z'), 'moved booking: same UID, new time');
done();
