<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// S3 HTTP checks: hold, confirm (POST only), expiry and the setting off.

$dir = sys_get_temp_dir() . '/foglalo-s3http-' . bin2hex(random_bytes(4));
mkdir($dir);
mkdir("$dir/mail");
mkdir("$dir/off");
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$mport = freePort();
$config['data_file'] = "$dir/bookings.json";
$config['max_per_day'] = 1;
$config['min_fill_seconds'] = 0;
$config['max_per_address_day'] = 9;
$config['owner_email'] = 'owner@example.com';
$config['feed_token'] = $token = bin2hex(random_bytes(20));
$config['smtp'] = ['host' => '127.0.0.1', 'port' => $mport, 'encryption' => 'none', 'from' => 'booking@example.com'];
$config['confirm_by_email'] = true;
$config['hold_minutes'] = 20;
file_put_contents("$dir/config.json", json_encode($config));
file_put_contents("$dir/off.json", json_encode(['data_file' => "$dir/off/bookings.json", 'confirm_by_email' => false] + $config));
$smtp = startSmtp($mport, "$dir/mail");
$port0 = freePort();
$offPort = freePort();
cleanupOnExit([serve("$dir/config.json", $port0), serve("$dir/off.json", $offPort), $smtp], $dir);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $mport); $i++) usleep(100000);

$free = fn(int $p) => preg_match_all('/href="\?a=details&amp;start=([^"&]+)/', http('GET', '', [], '', $p)[2], $m) ? array_map('rawurldecode', $m[1]) : [];
$book = function (int $p, string $start, string $name) {
    preg_match('/name="stamp" value="([^"]+)"/', http('GET', '?a=details&start=' . rawurlencode($start), [], '', $p)[2], $st);
    return http('POST', '?a=book', ['start' => $start, 'name' => $name, 'email' => 'elek@example.com', 'stamp' => $st[1]], '', $p);
};
$feed = fn() => http('GET', "?a=feed&token=$token")[2];
$rows = fn() => json_decode(file_get_contents("$dir/bookings.json"), true);

// Hold: the redirect carries no manage link, the mail does, the time is busy, the operator mails wait
$first = $free($port0)[0];
[$status, $headers] = $book($port0, $first, 'Teszt Elek');
check($status === 303 && !str_contains($headers['location'], 'id=') && str_contains($headers['location'], 'done=held'), 'redirect has no secret');
usleep(300000);
$sent = mails("$dir/mail");
preg_match('/id=([0-9a-f]{32})/', $sent[0][2] ?? '', $m);
$id = $m[1] ?? '';
check(count($sent) === 1 && trim($sent[0][0], '<>') === 'elek@example.com' && str_contains($sent[0][2], '20') && strlen($id) === 32, 'one mail, to the visitor, with the confirm link');
check($rows()[0]['state'] === 'held' && !in_array($first, $free($port0), true), 'stored as held and the time is taken');
check(str_contains(http('GET', '', [], '', $port0)[2], 'step--next') && str_contains(http('GET', '?a=week&done=held&lang=en')[2], 'we sent you an email'), 'notice and step path');
check(substr_count($feed(), 'BEGIN:VEVENT') === 0, 'a held booking is not in the feed');
$other = array_values(array_filter($free($port0), fn($s) => substr($s, 0, 10) === substr($first, 0, 10)));
check($other === [], 'the day cap counts the hold');

// Manage page: confirm button, POST only
[$status, , $body] = http('GET', "?a=manage&id=$id");
check($status === 200 && str_contains($body, 'method="post" action="?a=confirm&amp;id=' . $id) && !str_contains($body, 'a=ics') && !str_contains($body, 'a=move'), 'manage page of a hold shows the confirm button');
$before = file_get_contents("$dir/bookings.json");
$to = $free($port0)[0];
foreach ([['GET', "?a=ics&id=$id", []], ['GET', "?a=move&id=$id", []], ['POST', "?a=move&id=$id", ['start' => $to]]] as [$verb, $path, $form]) {
    [$status, $headers] = http($verb, $path, $form);
    check($status === 303 && str_contains($headers['location'] ?? '', "a=manage&id=$id"), "held: $verb $path goes to the manage page");
}
usleep(200000);
check(file_get_contents("$dir/bookings.json") === $before && count(mails("$dir/mail")) === 1, 'held: move and calendar file change nothing and send no mail');
check(http('GET', "?a=confirm&id=$id")[0] === 405 && $rows()[0]['state'] === 'held', 'a GET never confirms');
check(http('POST', '?a=confirm&id=' . str_repeat('0', 32))[0] === 404, 'unknown id');

// Confirm: state changes, mails go out, feed lists it
[$status, $headers] = http('POST', "?a=confirm&id=$id");
usleep(300000);
$sent = mails("$dir/mail");
check($status === 303 && str_contains($headers['location'], 'done=confirmed') && $rows()[0]['state'] === 'confirmed' && !isset($rows()[0]['expires']), 'confirmed');
check(count($sent) === 3 && trim($sent[1][0], '<>') === 'elek@example.com' && trim($sent[2][0], '<>') === 'owner@example.com' && str_contains($sent[1][2], 'a=ics'), 'confirmation mails to visitor and owner');
check(substr_count($feed(), 'BEGIN:VEVENT') === 1, 'confirmed booking is in the feed');
[, , $body] = http('GET', "?a=manage&id=$id");
check(!str_contains($body, 'a=confirm') && str_contains($body, 'a=ics') && substr_count($body, 'class="step ') === 4, 'confirmed manage page: normal buttons, four steps');
http('POST', "?a=confirm&id=$id");
usleep(200000);
check(count(mails("$dir/mail")) === 3, 'a second confirm sends nothing');

// Expiry: an expired hold is free again and cannot be confirmed
$second = array_values(array_filter($free($port0), fn($s) => substr($s, 0, 10) !== substr($first, 0, 10)))[0];
$book($port0, $second, 'Masik Elek');
$rs = $rows();
$hold = $rs[1];
check($hold['state'] === 'held' && !in_array($second, $free($port0), true), 'second hold taken');
$rs[1]['expires'] = (new DateTimeImmutable('-1 minute'))->format('c');
file_put_contents("$dir/bookings.json", json_encode($rs));
check(in_array($second, $free($port0), true), 'expired hold frees the time at read');
check(http('POST', "?a=confirm&id={$hold['id']}")[0] === 404 && http('GET', "?a=manage&id={$hold['id']}")[0] === 404, 'expired hold: not found');
$job = proc_open([PHP_BINARY, __DIR__ . '/../bin/job.php', "$dir/config.json"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$out = stream_get_contents($pipes[1]);
$code = proc_close($job);
check(count($rows()) === 1 && str_contains($out, 'holds: released 1 expired hold'), 'the timed job deletes and logs it: ' . $out . " (exit $code)");

// Cancelling a hold: the visitor is told, the owner never heard of it
$before = count(mails("$dir/mail"));
$third = $free($port0)[0];
$book($port0, $third, 'Harmadik Elek');
usleep(300000);
$all = mails("$dir/mail");
preg_match('/id=([0-9a-f]{32})/', end($all)[2], $m);
check(http('POST', "?a=cancel&id={$m[1]}")[0] === 303, 'held booking cancelled');
usleep(300000);
$new = array_slice(mails("$dir/mail"), $before);
check(count($new) === 2 && array_map(fn($x) => trim($x[0], '<>'), $new) === ['elek@example.com', 'elek@example.com'], 'cancelling a hold mails only the visitor');

// Setting off: today's behaviour
$first = $free($offPort)[0];
[$status, $headers] = $book($offPort, $first, 'Off Elek');
preg_match('/id=([0-9a-f]{32})/', $headers['location'], $m);
$off = json_decode(file_get_contents("$dir/off/bookings.json"), true);
check($status === 303 && str_contains($headers['location'], 'a=manage') && !isset($off[0]['state']), 'off: straight to the manage page, no state');
[, , $body] = http('GET', "?a=manage&id={$m[1]}", [], '', $offPort);
check(str_contains($body, 'a=ics') && !str_contains($body, 'a=confirm') && substr_count($body, 'class="step ') === 3, 'off: normal manage page, three steps');
done('HTTP checks');
