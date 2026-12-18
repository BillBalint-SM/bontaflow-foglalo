<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
require __DIR__ . '/fixtures/setup/cases.php';
// S6 HTTP checks: the setup check inside the operator area (signed-in only), a correct and a broken set, the test mail button.

$env = setup_env('s6http');
$now = new DateTimeImmutable('now'); // the page uses the real clock, so the fixture calendar is only checked for being readable
$password = 'correct horse battery staple';
$good = setup_good($env);
setup_job($good, $now, 120);
file_put_contents("{$env['dir']}/good.json", json_encode($good));
// The broken install: no password-visible problems except these three (a short token, a plain-http address, a dead calendar).
$broken = setup_apply($good, ['feed_token' => 'abc', 'base_url' => "http://127.0.0.2:{$env['site']}/", 'busy_ical_url' => "http://127.0.0.1:{$env['dead']}/x.ics"]);
file_put_contents("{$env['dir']}/broken.json", json_encode($broken));
$goodPort = freePort();
$brokenPort = freePort();
cleanupOnExit([serve("{$env['dir']}/good.json", $goodPort), serve("{$env['dir']}/broken.json", $brokenPort)], $env['dir']);

function op(int $port, string $method, string $path, array $form = [], string $cookie = ''): array {
    $headers = ($cookie === '' ? '' : "Cookie: $cookie\r\n") . ($form ? "Content-Type: application/x-www-form-urlencoded\r\n" : '');
    $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'content' => http_build_query($form), 'ignore_errors' => true, 'follow_location' => 0]]);
    $body = file_get_contents("http://127.0.0.1:$port/$path", false, $context);
    $out = [];
    foreach (array_slice($http_response_header, 1) as $line) { [$k, $v] = explode(':', $line, 2); $out[strtolower($k)] = trim($v); }
    return [(int)explode(' ', $http_response_header[0])[1], $out, $body];
}
function signIn(int $port, string $password): string {
    [, , $page] = op($port, 'GET', '?a=admin');
    preg_match('/name="token" value="([^"]+)"/', $page, $m);
    [, $headers] = op($port, 'POST', '?a=admin', ['do' => 'login', 'token' => $m[1], 'password' => $password]);
    return explode(';', $headers['set-cookie'])[0];
}
$csrf = function (string $body): string { preg_match('/name="csrf" value="([0-9a-f]+)"/', $body, $m); return $m[1] ?? ''; };

// Not signed in: the sign-in page, nothing from the check
[$status, , $body] = op($goodPort, 'GET', '?a=admin&view=setup');
check($status === 200 && str_contains($body, 'type="password"') && !str_contains($body, 'class="setup'), 'setup view needs a sign-in');

// Correct set: all green, Hungarian and English; the list page links to it
$cookie = signIn($goodPort, $password);
[, , $list] = op($goodPort, 'GET', '?a=admin', [], $cookie);
check(str_contains($list, 'view=setup') && str_contains($list, 'Beállítás-ellenőrzés'), 'the operator page links to the setup check');
[$status, $headers, $body] = op($goodPort, 'GET', '?a=admin&view=setup', [], $cookie);
check($status === 200 && ($headers['cache-control'] ?? '') === 'no-store', 'setup page answers 200, no-store');
check(str_contains($body, 'Minden rendben.') && !str_contains($body, 'setup--red') && substr_count($body, 'setup--ok') === 6, 'correct set: all green, six lines');
foreach (['S3cretPass-Invented', $good['feed_token'], 'basic.ics'] as $secret) check(!str_contains($body, $secret), 'no secret on the page');
check(str_contains(op($goodPort, 'GET', '?a=admin&view=setup&lang=en', [], $cookie)[2], 'Everything is fine.'), 'English page');
check(!is_file("{$env['dir']}/data/busy_calendar.ics"), 'viewing the page leaves no calendar copy and changes no data');

// Test mail: only with the form token, to owner_email
[$status] = op($goodPort, 'POST', '?a=admin&view=setup', ['do' => 'testmail'], $cookie);
check($status === 403 && mails("{$env['dir']}/mail") === [], 'test mail without the form token refused');
[$status, , $body] = op($goodPort, 'POST', '?a=admin&view=setup', ['do' => 'testmail', 'csrf' => $csrf($body)], $cookie);
$sent = mails("{$env['dir']}/mail");
check($status === 200 && str_contains($body, 'A próbalevél elment') && count($sent) === 1 && str_contains($sent[0][0], $good['owner_email']), 'test mail sent to owner_email');

// Broken set: each problem as one sentence with its fix, exit-equivalent: a red count
$cookie = signIn($brokenPort, $password);
[$status, , $body] = op($brokenPort, 'GET', '?a=admin&view=setup', [], $cookie);
check($status === 200 && substr_count($body, 'setup--red') === 3 && str_contains($body, '3 hiba javításra vár.'), 'three red lines for three problems');
check(str_contains($body, 'legalább 32') && str_contains($body, 'https://') && str_contains($body, '127.0.0.1'), 'feed token, https and calendar sentences with their fixes');
check(!str_contains($body, 'basic.ics') && !str_contains($body, '/x.ics'), 'the calendar address is not printed in full');
[, , $en] = op($brokenPort, 'GET', '?a=admin&view=setup&lang=en', [], $cookie);
check(str_contains($en, '3 problem(s) still to fix.') && str_contains($en, 'at least 32 are needed'), 'English sentences');
done('HTTP checks');
