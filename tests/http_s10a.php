<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Job.php';
// S10a HTTP checks: the demo notice on every visitor and operator page, no mail leaves, refused settings stop the pages.

$dir = sys_get_temp_dir() . '/foglalo-s10ahttp-' . bin2hex(random_bytes(4));
mkdir($dir);
mkdir("$dir/mail");
$config = json_decode(file_get_contents(__DIR__ . '/../config.demo.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config['data_file'] = "$dir/bookings.json";
$config['min_fill_seconds'] = 0;
$config['operator_password_hash'] = password_hash('demo-password-1', PASSWORD_DEFAULT);
file_put_contents("$dir/config.json", json_encode($config));
$smtpPort = freePort();
$port0 = freePort();
cleanupOnExit([serve("$dir/config.json", $port0), startSmtp($smtpPort, "$dir/mail")], $dir);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $smtpPort); $i++) usleep(100000);

// Seed the way the timed job does, then look at every kind of page
(new Job($config))->run(new DateTimeImmutable('now'));
[$s, , $week] = http('GET', '?lang=en');
check($s === 200 && str_contains($week, 'This is a demo you can try') && str_contains($week, 'sends no mail to anyone'), 'the English notice is on the week page');
[, , $hu] = http('GET', '?lang=hu');
check(str_contains($hu, 'kipróbálható demó') && str_contains($hu, 'nem küld senkinek'), 'the Hungarian notice is on the week page');
preg_match('~a=details&amp;start=([^&"]+)~', $week, $m);
$start = urldecode($m[1] ?? '');
foreach (["?a=details&start=" . urlencode($start) . '&lang=en', '?a=privacy&lang=en', '?a=nothing&lang=en', '?a=manage&id=' . str_repeat('0', 32) . '&lang=en', '?a=admin&lang=en'] as $path) {
    [, , $page] = http('GET', $path);
    check(str_contains($page, 'This is a demo you can try'), "notice on $path");
}

// A booking works, and no mail goes anywhere (the fake mail server stays empty)
[, , $form] = http('GET', '?a=details&start=' . urlencode($start) . '&lang=en');
preg_match('~name="stamp" value="([^"]+)"~', $form, $st);
[$s, $h] = http('POST', '?a=book&lang=en', ['stamp' => $st[1], 'start' => $start, 'name' => 'Demo Visitor', 'email' => 'visitor@example.com', 'website' => '']);
check($s === 303 && str_contains($h['location'], 'done=booked') && !str_contains($h['location'], 'mail=0'), 'a booking is made without a mail notice');
usleep(300000);
check(glob("$dir/mail/*.eml") === [], 'no mail reached the mail server');

// Settings that would reach outside stop every page (a plain 500), and mail still goes nowhere
$config['smtp'] = ['host' => '127.0.0.1', 'port' => $smtpPort, 'encryption' => 'none', 'from' => 'booking@example.com'];
$config['feed_token'] = str_repeat('f', 32);
file_put_contents("$dir/config.json", json_encode($config));
[$s, , $body] = http('GET', '?lang=en');
check($s === 500 && !str_contains($body, 'smtp') && !str_contains($body, 'feed_token'), 'demo with smtp and a feed token: a plain 500, no details');
[$s] = http('GET', '?a=feed&token=' . str_repeat('f', 32));
check($s === 500, 'the feed is not served either');
check(glob("$dir/mail/*.eml") === [], 'still no mail');

// Not a demo: no notice
unset($config['smtp']);
$config['feed_token'] = '';
$config['demo'] = false;
file_put_contents("$dir/config.json", json_encode($config));
[, , $plain] = http('GET', '?lang=en');
check(!str_contains($plain, 'demo you can try'), 'no notice when demo is off');
done('HTTP checks');
