<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// Polish (#22) HTTP checks: week heading order, the second-zone style, held bookings in the operator list, meeting link check.

$dir = sys_get_temp_dir() . '/foglalo-polishhttp-' . bin2hex(random_bytes(4));
mkdir($dir);
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config['data_file'] = "$dir/bookings.json";
$config['min_fill_seconds'] = 0;
$config['feed_token'] = str_repeat('f', 40);
$config['meeting_url'] = 'https://meet.example.com/a"b';
$password = 'correct horse battery staple';
$config['operator_password_hash'] = password_hash($password, PASSWORD_DEFAULT);
unset($config['smtp']);
file_put_contents("$dir/config.json", json_encode($config));
file_put_contents($config['data_file'], json_encode([
    ['id' => str_repeat('a', 32), 'start' => '2099-01-05 09:00', 'name' => 'Held Person', 'email' => 'h@example.com', 'lang' => 'en', 'created' => '2099-01-01T00:00:00+00:00', 'state' => 'held', 'expires' => '2099-12-31T00:00:00+00:00'],
    ['id' => str_repeat('b', 32), 'start' => '2099-01-06 09:00', 'name' => 'Firm Person', 'email' => 'f@example.com', 'lang' => 'en', 'created' => '2099-01-01T00:00:00+00:00'],
]));
$port0 = $port = freePort();
cleanupOnExit([serve("$dir/config.json", $port)], $dir);

[$s, , $week] = http('GET', '?lang=en&tz=America/New_York');
check($s === 200, 'week page');
preg_match_all('~<h([1-6])~', $week, $m);
$levels = $m[1];
$ok = $levels !== [] && $levels[0] === '1';
foreach ($levels as $i => $l) if ($i > 0 && (int)$l > (int)$levels[$i - 1] + 1) $ok = false;
check($ok, 'no skipped heading level on the week page (' . implode('', $levels) . ')');
check(str_contains($week, '<small> (') && str_contains(file_get_contents(__DIR__ . '/../public/style.css'), '.slot small'), 'second-zone time has its own style');

// A link with a quote is ignored (calendar file and feed), never written into them
[$s, , $feed] = http('GET', '?a=feed&token=' . str_repeat('f', 40));
check($s === 200 && !str_contains($feed, 'meet.example.com'), 'meeting_url with a quote is ignored');

// Operator list marks the held booking only
$ctx = fn(string $m, string $path, array $form = [], string $cookie = '') => (function () use ($m, $path, $form, $cookie, $port) {
    $h = ($cookie === '' ? '' : "Cookie: $cookie\r\n") . ($form ? "Content-Type: application/x-www-form-urlencoded\r\n" : '');
    $body = file_get_contents("http://127.0.0.1:$port/$path", false, stream_context_create(['http' => ['method' => $m, 'header' => $h, 'content' => http_build_query($form), 'ignore_errors' => true, 'follow_location' => 0]]));
    return [$http_response_header, $body];
})();
[, $page] = $ctx('GET', '?a=admin');
preg_match('/name="token" value="([^"]+)"/', $page, $tk);
[$hdr] = $ctx('POST', '?a=admin', ['do' => 'login', 'token' => $tk[1], 'password' => $password]);
$cookie = '';
foreach ($hdr as $line) if (stripos($line, 'Set-Cookie:') === 0) $cookie = explode(';', trim(substr($line, 11)))[0];
check($cookie !== '', 'signed in');
[, $list] = $ctx('GET', '?a=admin&lang=en', [], $cookie);
check(str_contains($list, 'Held Person') && str_contains($list, 'Firm Person'), 'both bookings listed');
check(substr_count($list, 'class="held"') === 1 && str_contains($list, 'Awaiting confirmation'), 'only the held booking is marked');
check(strpos($list, 'Awaiting confirmation') > strpos($list, 'Held Person') && strpos($list, 'Awaiting confirmation') < strpos($list, 'Firm Person'), 'the mark sits on the held booking');
done();
