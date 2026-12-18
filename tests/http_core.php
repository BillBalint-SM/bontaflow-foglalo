<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// Core HTTP checks. Run with the others: php tests/run.php — starts PHP's built-in server on a throwaway config and walks the pages over HTTP.


$dir = sys_get_temp_dir() . '/foglalo-http-' . bin2hex(random_bytes(4));
mkdir($dir);
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config['data_file'] = "$dir/bookings.json";
$config['max_per_day'] = 2; // room to move a booking on the same day
$config['min_fill_seconds'] = 0;
$config['max_per_address_day'] = 3;
$config['base_url'] = 'https://booking.example.com/';
$config['owner_email'] = 'owner@example.com';
$mport = freePort();
$mport2 = freePort();
$config['smtp'] = ['host' => '127.0.0.1', 'port' => $mport, 'encryption' => 'none', 'from' => 'booking@example.com', 'from_name' => 'Foglaló'];
file_put_contents("$dir/config.json", json_encode($config));
$down = ['busy_ical_url' => 'http://127.0.0.1:9/unreachable.ics'] + $config; // no copy and no answer: fails closed
file_put_contents("$dir/down.json", json_encode($down));
mkdir("$dir/fail");
$failing = ['data_file' => "$dir/fail/bookings.json", 'smtp' => ['port' => $mport2] + $config['smtp']] + $config;
file_put_contents("$dir/fail.json", json_encode($failing));
mkdir("$dir/mail");
mkdir("$dir/mail2");
$smtp = startSmtp($mport, "$dir/mail");
$smtpFail = startSmtp($mport2, "$dir/mail2", true);
$port = freePort();
$downPort = freePort();
$failPort = freePort();
$server = serve("$dir/config.json", $port);
$downServer = serve("$dir/down.json", $downPort);
$failServer = serve("$dir/fail.json", $failPort);
cleanupOnExit([$server, $downServer, $failServer, $smtp, $smtpFail], $dir);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $mport); $i++) usleep(100000);

$port0 = $port;

try {
    // Week view: Hungarian by default, security headers, free times as links (a GET never books)
    [$status, $headers, $body] = http('GET', '');
    check($status === 200 && str_contains($body, '<html lang="hu"') && str_contains($body, 'Válassz egy szabad időpontot'), 'week page in Hungarian');
    check(str_contains($headers['content-security-policy'] ?? '', "default-src 'none'") && ($headers['referrer-policy'] ?? '') === 'no-referrer', 'security headers');
    check(preg_match_all('/href="\?a=details&amp;start=(\d{4}-\d{2}-\d{2}%20\d{2}%3A\d{2})/', $body, $m) > 0, 'free times listed');
    $first = rawurldecode($m[1][0]);
        check(http('GET', '', [], 'en-GB,en;q=0.9')[2] !== '' && str_contains(http('GET', '', [], 'en-GB')[2], 'Pick a free time.'), 'English from Accept-Language');
    check(str_contains(http('GET', '?lang=en')[2], '<html lang="en"'), 'English from ?lang=');
    check(http('GET', '?week=nonsense')[0] === 200, 'malformed week falls back');
    check(http('HEAD', '')[0] === 200, 'HEAD answers like GET');
    check(json_decode(@file_get_contents("$dir/bookings.json") ?: '[]', true) === [], 'viewing books nothing');

    // Details form, wrong input kept with 422, then a booking and a 303 to its manage page
    [$status, $headers, $body] = http('GET', '?a=details&start=' . rawurlencode($first));
    check($status === 200 && str_contains($body, 'name="email"') && ($headers['cache-control'] ?? '') === 'no-store', 'details form');
    check(preg_match('/name="stamp" value="([^"]+)"/', $body, $st) === 1 && str_contains($body, 'name="website"'), 'form carries stamp and trap');
    $stamp = $st[1];
    [$status, , $body] = http('POST', '?a=book', ['start' => $first, 'name' => 'Teszt Elek', 'email' => 'nope', 'stamp' => $stamp]);
    check($status === 422 && str_contains($body, 'value="Teszt Elek"') && str_contains($body, 'role="alert"'), 'invalid email keeps input');
    [$status, , $body] = http('POST', '?a=book', ['start' => $first, 'name' => 'Teszt Elek', 'email' => 'elek@example.com']);
    check($status === 422 && str_contains($body, 'biztonsági ellenőrzés') && str_contains($body, 'value="elek@example.com"') && str_contains($body, 'name="stamp"'), 'missing stamp: form back with input and a fresh stamp');
    [$status] = http('POST', '?a=book', ['start' => $first, 'name' => 'Bot', 'email' => 'bot@example.com', 'stamp' => $stamp, 'website' => 'http://spam']);
    check($status === 422 && !file_exists("$dir/bookings.json"), 'trap field filled: nothing booked');
    [$status, $headers] = http('POST', '?a=book', ['start' => $first, 'name' => 'Teszt Elek', 'email' => 'elek@example.com', 'stamp' => $stamp]);
    check($status === 303 && preg_match('/a=manage&id=([0-9a-f]{32})/', $headers['location'] ?? '', $id) === 1, 'booked, redirected to manage');
    $id = $id[1];
    [$status, $headers, $body] = http('GET', "?a=manage&id=$id&done=booked");
    check($status === 200 && str_contains($body, 'Lefoglaltad.') && str_contains($body, 'Teszt Elek') && ($headers['x-robots-tag'] ?? '') === 'noindex', 'manage page');
    check(($headers['content-type'] ?? '') === 'text/html; charset=utf-8', 'page is HTML');
    usleep(200000);
    $sent = mails("$dir/mail");
    check(count($sent) === 2 && $sent[0][0] === '<elek@example.com>' && str_starts_with($sent[0][1], 'Foglalás visszaigazolása:'), 'visitor mail sent');
    check(str_contains($sent[0][2], "https://booking.example.com/?a=manage&id=$id&lang=hu") && str_contains($sent[0][2], 'Szia Teszt Elek!') && str_contains($sent[0][2], '?a=ics&id='), 'visitor mail has manage and calendar links from base_url');
    check($sent[1][0] === '<owner@example.com>' && str_starts_with($sent[1][1], 'Új foglalás:') && str_contains($sent[1][2], 'elek@example.com'), 'owner mail sent');
    [$status, $headers, $body] = http('GET', "?a=ics&id=$id");
    check($status === 200 && str_starts_with($headers['content-type'] ?? '', 'text/calendar') && str_contains($body, 'BEGIN:VEVENT') && !str_contains($body, $id), 'calendar file served, without the secret id');

    // Same time again: 409 with fresh times, not an error page; a <script> name is escaped
    [$status, , $body] = http('POST', '?a=book', ['start' => $first, 'name' => 'X', 'email' => 'x@example.com', 'stamp' => $stamp]);
    check($status === 409 && str_contains($body, 'közben valaki lefoglalta') && str_contains($body, 'a=details'), 'taken time gives 409 with times');
    [$status, , $body] = http('POST', '?a=book', ['start' => 'garbage', 'name' => '<script>', 'email' => 'x@example.com', 'stamp' => $stamp]);
    check($status === 409 && !str_contains($body, '<script>'), 'garbage start refused, nothing unescaped');

    // GET never changes data; unknown ids look the same
    check(http('GET', "?a=cancel&id=$id")[0] === 405 && count(json_decode(file_get_contents("$dir/bookings.json"), true)) === 1, 'GET cancel refused');
    check(http('GET', '?a=manage&id=' . str_repeat('0', 32))[0] === 404 && http('GET', '?a=manage&id=x')[0] === 404, 'unknown id 404');

    // Move: the page lists times as POST forms; moving redirects back to manage
    [$status, , $body] = http('GET', "?a=move&id=$id");
    check($status === 200 && preg_match_all('/name="start" value="([^"]+)"/', $body, $mv) > 0, 'move page');
    $target = end($mv[1]);
    [$status, $headers] = http('POST', "?a=move&id=$id", ['start' => $target]);
    check($status === 303 && str_contains($headers['location'] ?? '', 'done=moved'), 'moved');
    check(str_contains(http('GET', "?a=manage&id=$id")[2], substr($target, 11, 5)), 'manage shows new time');
    usleep(200000);
    $sent = mails("$dir/mail");
    check(count($sent) === 4 && str_starts_with($sent[2][1], 'Áthelyezted a foglalást:') && str_starts_with($sent[3][1], 'Áthelyezett foglalás:'), 'move mails to visitor and owner');

    // Cancel, then the id is gone
    [$status, $headers] = http('POST', "?a=cancel&id=$id");
    check($status === 303 && str_contains($headers['location'] ?? '', 'done=cancelled'), 'cancelled');
    check(http('GET', "?a=manage&id=$id")[0] === 404, 'cancelled booking gone');
    usleep(200000);
    $sent = mails("$dir/mail");
    check(count($sent) === 6 && str_starts_with($sent[4][1], 'Lemondtad a foglalást:') && str_contains($sent[4][2], '?a=week') && !str_contains($sent[4][2], $id), 'cancel mail without the dead manage link');

    // Daily limit per address: the 3 actions above (book, move) used 2 of 3; the next booking passes, the one after is refused
    $free = fn() => preg_match_all('/href="\?a=details&amp;start=([^"&]+)/', http('GET', '')[2], $mm) ? array_map('rawurldecode', $mm[1]) : [];
    [$status] = http('POST', '?a=book', ['start' => $free()[0], 'name' => 'Teszt Elek', 'email' => 'elek2@example.com', 'stamp' => $stamp]);
    check($status === 303, 'third action today allowed');
    [$status, , $body] = http('POST', '?a=book', ['start' => $free()[0], 'name' => 'Teszt Elek', 'email' => 'elek3@example.com', 'stamp' => $stamp]);
    check($status === 429 && str_contains($body, 'Erről a címről ma már'), 'fourth action from the same address refused');

    // Mail server refusing: the booking stays, the page says the mail did not go
    [$status, , $body] = http('GET', '?a=details&start=' . rawurlencode($first), [], '', $failPort);
    preg_match('/name="stamp" value="([^"]+)"/', $body, $st2);
    [$status, $headers] = http('POST', '?a=book', ['start' => $first, 'name' => 'Teszt Elek', 'email' => 'elek@example.com', 'stamp' => $st2[1]], '', $failPort);
    check($status === 303 && str_contains($headers['location'] ?? '', 'mail=0'), 'failed mail keeps the booking');
    check(str_contains(http('GET', ltrim($headers['location'], '/'), [], '', $failPort)[2], 'nem tudtuk elküldeni'), 'page tells the mail did not go');

    // Calendar not readable: 503, no free time shown
    [$status, $headers, $body] = http('GET', '', [], '', $downPort);
    check($status === 503 && !str_contains($body, 'a=details') && isset($headers['retry-after']), 'calendar down shows no times');
} finally {
    // cleanup runs in the shutdown function above
}
done('HTTP checks');
