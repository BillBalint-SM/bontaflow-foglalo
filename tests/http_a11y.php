<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// #40 HTTP checks: names that carry the day, page titles that say the page and the result, the 422 notice tied to its
// fields, the held step, and operator buttons named after their booking.

$dir = sys_get_temp_dir() . '/foglalo-a11y-' . bin2hex(random_bytes(4));
mkdir($dir);
mkdir("$dir/hold");
$password = 'correct horse battery staple';
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config['data_file'] = "$dir/bookings.json";
$config['min_fill_seconds'] = 0;
$config['max_per_address_day'] = 9;
$config['max_per_day'] = 3;
$config['operator_password_hash'] = password_hash($password, PASSWORD_DEFAULT);
file_put_contents("$dir/config.json", json_encode($config));
$mport = freePort();
$hold = ['data_file' => "$dir/hold/bookings.json", 'confirm_by_email' => true, 'smtp' => ['host' => '127.0.0.1', 'port' => $mport, 'encryption' => 'none', 'from' => 'booking@example.com']] + $config;
file_put_contents("$dir/hold.json", json_encode($hold));
$port0 = freePort();
$holdPort = freePort();
mkdir("$dir/mail");
cleanupOnExit([serve("$dir/config.json", $port0), serve("$dir/hold.json", $holdPort), startSmtp($mport, "$dir/mail")], $dir);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $mport); $i++) usleep(100000);
$title = fn(string $html) => preg_match('~<title>(.*?)</title>~', $html, $m) ? html_entity_decode($m[1]) : '';
$base = 'Book a time – Introductory conversation';

// 1. Every time carries its day
[, , $week] = http('GET', '?lang=en');
preg_match_all('~<a class="slot" href="[^"]*" aria-label="([^"]+)">(\d\d:\d\d)</a>~', $week, $m, PREG_SET_ORDER);
check(count($m) > 5 && count(array_filter($m, fn($x) => preg_match('~^\w+, \d+ \w+, ' . $x[2] . '$~', $x[1]) === 1)) === count($m), 'each time link is named with its day: ' . ($m[0][1] ?? ''));
check(count(array_unique(array_column($m, 1))) === count($m), 'no two time links share a name');
preg_match('~href="\?a=details&amp;start=([^&"]+)~', $week, $first);
$start = urldecode($first[1]);
[, , $weekHu] = http('GET', '?lang=hu');
check(preg_match('~<a class="slot" href="[^"]*" aria-label="\p{L}+, \p{L}+\.? \d+\., \d\d:\d\d">~u', $weekHu) === 1, 'Hungarian names carry the day too');

// 3. Titles
check($title($week) === "Time – $base", 'week title names the step: ' . $title($week));
[, , $details] = http('GET', '?a=details&start=' . urlencode($start) . '&lang=en');
check($title($details) === "Your details – $base", 'details title');
[, , $nf] = http('GET', '?a=nothing&lang=en');
check($title($nf) === "There is no such booking. – $base", 'a missing page says so in its title: ' . $title($nf));

// 4. A wrong booking form: the notice is tied to the fields
[$s, , $bad] = http('POST', '?a=book&lang=en', ['start' => $start, 'name' => '', 'email' => 'x', 'stamp' => $details && preg_match('~name="stamp" value="([^"]+)"~', $details, $st) ? $st[1] : '', 'website' => '']);
check($s === 422 && substr_count($bad, 'aria-invalid="true"') === 2 && substr_count($bad, 'aria-describedby="form-error"') === 2 && str_contains($bad, 'id="form-error" role="alert"'), '422: both fields invalid and tied to the alert');
check(substr_count($bad, ' autofocus') === 1 && preg_match('~<input name="name"[^>]*autofocus~', $bad) === 1, '422: focus goes to the first field');
check(str_ends_with($title($bad), " – Your details – $base") && !str_starts_with($title($bad), 'Your details'), '422 title has the result, then the step: ' . $title($bad));
check(!str_contains($details, 'aria-invalid') && !str_contains($details, 'autofocus'), 'a fresh form has neither');

// Result after a booking: the title says so
[$s, $h] = http('POST', '?a=book&lang=en', ['start' => $start, 'name' => 'Teszt Elek', 'email' => 'elek@example.com', 'stamp' => (preg_match('~name="stamp" value="([^"]+)"~', $details, $st) ? $st[1] : ''), 'website' => '']);
[, , $manage] = http('GET', $h['location']);
check(str_starts_with($title($manage), 'You are booked.') && str_contains($title($manage), ' – Your booking – '), 'manage page after booking: result and page in the title: ' . $title($manage));

// 5. A held booking: the step list marks the confirmation step
[, , $hd] = http('GET', '?a=details&start=' . urlencode($start) . '&lang=en', [], '', $holdPort);
preg_match('~name="stamp" value="([^"]+)"~', $hd, $st);
[$s, $h] = http('POST', '?a=book&lang=en', ['start' => $start, 'name' => 'Held Person', 'email' => 'held@example.com', 'stamp' => $st[1], 'website' => ''], '', $holdPort);
[, , $held] = http('GET', $h['location'], [], '', $holdPort);
check(str_contains($h['location'], 'done=held') && preg_match('~step--now" aria-current="step"><span class="step__n">3</span>~', $held) === 1 && preg_match('~step--done"><span class="step__n">1</span>~', $held) === 1, 'held page: step 3 is current, step 1 is done');

// 2. Operator buttons name their booking
function op(int $port, string $method, string $path, array $form = [], string $cookie = ''): array {
    $headers = ($cookie === '' ? '' : "Cookie: $cookie\r\n") . ($form ? "Content-Type: application/x-www-form-urlencoded\r\n" : '');
    $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'content' => http_build_query($form), 'ignore_errors' => true, 'follow_location' => 0]]);
    $body = file_get_contents("http://127.0.0.1:$port/$path", false, $context);
    $out = [];
    foreach (array_slice($http_response_header, 1) as $line) { [$k, $v] = explode(':', $line, 2); $out[strtolower($k)] = trim($v); }
    return [(int)explode(' ', $http_response_header[0])[1], $out, $body];
}
[, , $page] = op($port0, 'GET', '?a=admin&lang=en');
preg_match('/name="token" value="([^"]+)"/', $page, $tk);
[, $hdr] = op($port0, 'POST', '?a=admin&lang=en', ['do' => 'login', 'token' => $tk[1], 'password' => $password]);
$cookie = explode(';', $hdr['set-cookie'] ?? '')[0];
[, , $list] = op($port0, 'GET', '?a=admin&lang=en', [], $cookie);
check(preg_match('~<button class="btn btn--line" aria-label="Cancel: Teszt Elek, [^"]+">Cancel</button>~', $list) === 1, 'operator cancel button names the booking');
preg_match('/name="csrf" value="([0-9a-f]+)"/', $list, $cs);
$day = substr($start, 0, 10);
op($port0, 'POST', '?a=admin&lang=en', ['do' => 'block', 'csrf' => $cs[1], 'date' => $day, 'from' => '16:00', 'to' => '17:00', 'note' => 'Lunch'], $cookie);
[, , $list] = op($port0, 'GET', '?a=admin&lang=en', [], $cookie);
check(preg_match('~aria-label="Unblock: [^"]*16:00–17:00">Unblock</button>~', $list) === 1, 'operator unblock button names the block: ' . (preg_match('~aria-label="(Unblock[^"]*)"~', $list, $u) ? $u[1] : 'none'));
done('HTTP checks');
