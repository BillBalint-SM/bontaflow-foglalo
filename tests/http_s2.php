<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// S2 HTTP checks: the private feed (token, moved and cancelled bookings) and the meeting link in mails and files.

$dir = sys_get_temp_dir() . '/foglalo-s2http-' . bin2hex(random_bytes(4));
mkdir($dir);
mkdir("$dir/mail");
$token = bin2hex(random_bytes(20));
$meet = 'https://meet.example.com/room-42';
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$mport = freePort();
$config['data_file'] = "$dir/bookings.json";
$config['max_per_day'] = 2;
$config['min_fill_seconds'] = 0;
$config['max_per_address_day'] = 9;
$config['base_url'] = 'https://booking.example.com/';
$config['owner_email'] = 'owner@example.com';
$config['smtp'] = ['host' => '127.0.0.1', 'port' => $mport, 'encryption' => 'none', 'from' => 'booking@example.com', 'from_name' => 'Foglaló'];
$config['feed_token'] = $token;
$config['meeting_url'] = $meet;
file_put_contents("$dir/config.json", json_encode($config));
mkdir("$dir/plain");
file_put_contents("$dir/plain.json", json_encode(['data_file' => "$dir/plain/bookings.json", 'meeting_url' => '', 'feed_token' => 'short', 'smtp' => ['port' => $mport] + $config['smtp']] + $config));
$smtp = startSmtp($mport, "$dir/mail");
$port0 = freePort();
$plainPort = freePort();
cleanupOnExit([serve("$dir/config.json", $port0), serve("$dir/plain.json", $plainPort), $smtp], $dir);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $mport); $i++) usleep(100000);

// Feed access: wrong, missing and too-short tokens are plain 404s
check(http('GET', '?a=feed')[0] === 404 && http('GET', '?a=feed&token=' . strrev($token))[0] === 404 && http('GET', '?a=feed&token[]=x')[0] === 404, 'missing or wrong token: 404');
check(http('GET', '?a=feed&token=short', [], '', $plainPort)[0] === 404 && http('GET', '?a=feed&token=', [], '', $plainPort)[0] === 404, 'feed off without a long token');
[$status, $headers, $body] = http('GET', "?a=feed&token=$token");
check($status === 200 && str_starts_with($headers['content-type'] ?? '', 'text/calendar') && ($headers['cache-control'] ?? '') === 'no-store' && str_contains($body, 'BEGIN:VCALENDAR') && !str_contains($body, 'BEGIN:VEVENT'), 'empty feed is valid');

// Book through the form: mails carry the link, the feed lists the booking
$free = fn() => preg_match_all('/href="\?a=details&amp;start=([^"&]+)/', http('GET', '')[2], $m) ? array_map('rawurldecode', $m[1]) : [];
$first = $free()[0];
preg_match('/name="stamp" value="([^"]+)"/', http('GET', '?a=details&start=' . rawurlencode($first))[2], $st);
[, $headers] = http('POST', '?a=book', ['start' => $first, 'name' => 'Teszt Elek', 'email' => 'elek@example.com', 'stamp' => $st[1]]);
preg_match('/id=([0-9a-f]{32})/', $headers['location'], $id);
$id = $id[1];
usleep(300000);
$sent = mails("$dir/mail");
check(count($sent) === 2 && str_contains($sent[0][2], $meet) && str_contains($sent[1][2], $meet), 'visitor and owner mail carry the meeting link');
$file = http('GET', "?a=ics&id=$id")[2];
check(str_contains($file, "URL:$meet") && str_contains($file, 'LOCATION:') && !str_contains($file, $id) && !str_contains($file, 'elek@example.com') && !str_contains($file, 'a=manage'), 'file has the link, no manage link, no email');
$feed = fn() => preg_replace('/\r\n /', '', http('GET', "?a=feed&token=$token")[2]);
$uid = fn(string $ics) => preg_match("/UID:(\\S+)\r/", preg_replace("/\r\n /", "", $ics), $u) ? $u[1] : '';
$f = $feed();
check(substr_count($f, 'BEGIN:VEVENT') === 1 && str_contains($f, 'elek@example.com') && str_contains($f, 'Teszt Elek') && str_contains($f, "URL:$meet") && $uid($f) === $uid($file), 'feed lists the booking with the file\'s UID');
check(!str_contains($f, $id), 'feed never contains the manage secret');

// Moved: same UID, new time. Blocks and past rows are not listed.
$rows = json_decode(file_get_contents("$dir/bookings.json"), true);
$rows[] = ['id' => str_repeat('b', 32), 'block' => true, 'start' => substr($first, 0, 10) . ' 16:00', 'end' => substr($first, 0, 10) . ' 17:00', 'note' => 'Dentist'];
$rows[] = ['id' => str_repeat('c', 32), 'start' => '2020-01-06 10:00', 'name' => 'Ancient', 'email' => 'old@example.com'];
file_put_contents("$dir/bookings.json", json_encode($rows));
$f = $feed();
check(substr_count($f, 'BEGIN:VEVENT') === 1 && !str_contains($f, 'Dentist') && !str_contains($f, 'Ancient'), 'no block, no past booking');
$times = $free();
$target = end($times);
[$status] = http('POST', "?a=move&id=$id", ['start' => $target]);
$after = $feed();
$local = new DateTimeImmutable($target, new DateTimeZone($config['timezone']));
check($status === 303 && $uid($after) === $uid($f) && str_contains($after, 'DTSTART:' . $local->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z')), 'moved booking: same event, new time');

// Cancelled: gone from the feed
http('POST', "?a=cancel&id=$id");
check(substr_count($feed(), 'BEGIN:VEVENT') === 0, 'cancelled booking leaves the feed');

// Empty meeting_url: nothing about a link anywhere
preg_match('/name="stamp" value="([^"]+)"/', http('GET', '?a=details&start=' . rawurlencode($first), [], '', $plainPort)[2], $st);
[, $headers] = http('POST', '?a=book', ['start' => $first, 'name' => 'Plain', 'email' => 'plain@example.com', 'stamp' => $st[1]], '', $plainPort);
preg_match('/id=([0-9a-f]{32})/', $headers['location'], $pid);
usleep(300000);
$sent = mails("$dir/mail");
$plainMails = array_slice($sent, -2);
check(!str_contains($plainMails[0][2] . $plainMails[1][2], 'meet.example.com') && !str_contains($plainMails[0][2], 'Csatlakozás'), 'no link, no line in the mails');
$file = http('GET', "?a=ics&id={$pid[1]}", [], '', $plainPort)[2];
check(!str_contains($file, 'URL:') && !str_contains($file, 'meet.example.com'), 'no link in the file');
done('HTTP checks');
