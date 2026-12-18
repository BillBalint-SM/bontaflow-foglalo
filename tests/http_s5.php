<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// Slice S5 HTTP checks: the operator area over HTTP (sign-in, lockout, CSRF, cookie flags, list, cancel, block, unblock).

$dir = sys_get_temp_dir() . '/foglalo-s5http-' . bin2hex(random_bytes(4));
mkdir($dir);
mkdir("$dir/mail");
mkdir("$dir/lock");
mkdir("$dir/bare");
$password = 'correct horse battery staple';
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$mport = freePort();
$config['data_file'] = "$dir/bookings.json";
$config['max_per_day'] = 2;
$config['min_fill_seconds'] = 0;
$config['max_per_address_day'] = 9;
$config['smtp'] = ['host' => '127.0.0.1', 'port' => $mport, 'encryption' => 'none', 'from' => 'booking@example.com', 'from_name' => 'Foglaló'];
$config['operator_password_hash'] = password_hash($password, PASSWORD_DEFAULT);
file_put_contents("$dir/config.json", json_encode($config));
// A second install for the lockout test (own state), and one without a password set.
file_put_contents("$dir/lock.json", json_encode(['data_file' => "$dir/lock/bookings.json"] + $config));
file_put_contents("$dir/bare.json", json_encode(['data_file' => "$dir/bare/bookings.json", 'operator_password_hash' => ''] + $config));
$smtp = startSmtp($mport, "$dir/mail");
$port = freePort();
$lockPort = freePort();
$barePort = freePort();
$servers = [serve("$dir/config.json", $port), serve("$dir/lock.json", $lockPort), serve("$dir/bare.json", $barePort)];
cleanupOnExit([...$servers, $smtp], $dir);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $mport); $i++) usleep(100000);

/** Like http(), with a cookie and extra headers; Set-Cookie comes back as a header too. */
function op(int $port, string $method, string $path, array $form = [], string $cookie = '', string $extra = ''): array {
    $headers = ($cookie === '' ? '' : "Cookie: $cookie\r\n") . $extra . ($form ? "Content-Type: application/x-www-form-urlencoded\r\n" : '');
    $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'content' => http_build_query($form), 'ignore_errors' => true, 'follow_location' => 0]]);
    $body = file_get_contents("http://127.0.0.1:$port/$path", false, $context);
    $out = [];
    foreach (array_slice($http_response_header, 1) as $line) { [$k, $v] = explode(':', $line, 2); $out[strtolower($k)] = trim($v); }
    return [(int)explode(' ', $http_response_header[0])[1], $out, $body];
}
function token(string $body): string { preg_match('/name="token" value="([^"]+)"/', $body, $m); return $m[1] ?? ''; }
function csrf(string $body): string { preg_match('/name="csrf" value="([0-9a-f]+)"/', $body, $m); return $m[1] ?? ''; }
function login(int $port, string $password, string $extra = ''): array {
    [, , $page] = op($port, 'GET', '?a=admin');
    return op($port, 'POST', '?a=admin', ['do' => 'login', 'token' => token($page), 'password' => $password], '', $extra);
}
$cookieOf = fn(string $setCookie) => explode(';', $setCookie)[0];

try {
    // Not set up: a clear page, no sign-in
    [$status, , $body] = op($barePort, 'GET', '?a=admin');
    check($status === 503 && str_contains($body, 'php bin/password.php') && !str_contains($body, 'type="password"'), 'no password set: setup hint, no form');

    // The visitor pages stay without cookies, even next to the operator area
    [$status, $headers] = op($port, 'GET', '');
    check($status === 200 && !isset($headers['set-cookie']), 'visitor week page sets no cookie');

    // Sign-in page, wrong password, bad form token
    [$status, $headers, $page] = op($port, 'GET', '?a=admin');
    check($status === 200 && str_contains($page, 'type="password"') && token($page) !== '' && ($headers['cache-control'] ?? '') === 'no-store', 'sign-in page with form token');
    check(str_contains($page, 'style.css') && str_contains($page, 'class="night"') && str_contains($page, '<html lang="hu"'), 'sign-in page in the CubeFlow look, Hungarian');
    check(str_contains(op($port, 'GET', '?a=admin&lang=en')[2], 'Sign in'), 'English sign-in page');
    [$status, $headers, $body] = op($port, 'POST', '?a=admin', ['do' => 'login', 'token' => token($page), 'password' => 'wrong']);
    check($status === 401 && !isset($headers['set-cookie']) && str_contains($body, 'Hibás jelszó') && str_contains($body, 'role="alert"'), 'wrong password refused, no cookie');
    [$status, $headers] = op($port, 'POST', '?a=admin', ['do' => 'login', 'token' => 'x.y', 'password' => $password]);
    check($status === 403 && !isset($headers['set-cookie']), 'sign-in without a valid form token refused');
    [$status] = op($port, 'POST', '?a=admin', ['do' => 'login', 'password' => $password]);
    check($status === 403, 'sign-in without any form token refused');

    // Sign-in: cookie flags
    [$status, $headers] = login($port, $password);
    $set = $headers['set-cookie'] ?? '';
    check($status === 303 && ($headers['location'] ?? '') === '?a=admin&lang=hu', 'sign-in redirects to the list');
    check(str_contains($set, 'HttpOnly') && str_contains($set, 'SameSite=Strict') && !str_contains($set, 'Secure') && str_contains($set, 'Path=/'), 'cookie: HttpOnly, SameSite=Strict, not Secure over plain HTTP');
    $cookie = $cookieOf($set);
    [, $headers] = login($port, $password, "X-Forwarded-Proto: https\r\n");
    check(str_contains($headers['set-cookie'] ?? '', '; Secure'), 'cookie is Secure over HTTPS');

    // A booking to list, cancel; a free time to block
    [, , $week] = op($port, 'GET', '');
    preg_match_all('/href="\?a=details&amp;start=(\d{4}-\d{2}-\d{2}%20\d{2}%3A\d{2})/', $week, $m);
    $times = array_map('rawurldecode', $m[1]);
    $first = $times[0];
    $blockDay = substr(end($times), 0, 10);
    $blockFrom = substr(end($times), 11, 5);
    $blockTo = (new DateTimeImmutable("2000-01-01 $blockFrom"))->modify('+30 minutes')->format('H:i');
    [, , $form] = op($port, 'GET', '?a=details&start=' . rawurlencode($first));
    preg_match('/name="stamp" value="([^"]+)"/', $form, $st);
    [$status, $headers] = op($port, 'POST', '?a=book', ['start' => $first, 'name' => 'Teszt Elek', 'email' => 'elek@example.com', 'stamp' => $st[1]]);
    check($status === 303 && count(mails("$dir/mail")) >= 1, 'a visitor booking exists');
    $mailsBefore = count(mails("$dir/mail"));

    // The list
    [$status, , $list] = op($port, 'GET', '?a=admin', [], $cookie);
    check($status === 200 && str_contains($list, 'Teszt Elek') && str_contains($list, 'elek@example.com') && csrf($list) !== '', 'list shows the booking with a CSRF token');
    check(substr_count($list, 'name="csrf"') === substr_count($list, '<form'), 'every form on the list carries the CSRF token');
    check(str_contains(op($port, 'GET', '?a=admin&lang=en', [], $cookie)[2], 'Today and coming bookings'), 'English list');
    check(!str_contains(op($port, 'GET', '?a=admin', [], 'foglalo_operator=' . str_repeat('a', 64))[2], 'Teszt Elek'), 'unknown session cookie sees no list');
    $token = csrf($list);
    preg_match('/name="id" value="([0-9a-f]{32})"/', $list, $idm);
    $id = $idm[1];

    // CSRF refusals: nothing changes
    [$status] = op($port, 'POST', '?a=admin', ['do' => 'cancel', 'id' => $id], $cookie);
    check($status === 403, 'cancel without CSRF token refused');
    [$status] = op($port, 'POST', '?a=admin', ['do' => 'cancel', 'id' => $id, 'csrf' => str_repeat('0', 32)], $cookie);
    check($status === 403, 'cancel with a wrong CSRF token refused');
    [$status] = op($port, 'POST', '?a=admin', ['do' => 'cancel', 'id' => $id, 'csrf' => $token]);
    check($status === 403, 'cancel without a session refused');
    [$status] = op($port, 'POST', '?a=admin', ['do' => 'block', 'date' => $blockDay, 'from' => $blockFrom, 'to' => $blockTo, 'csrf' => $token]);
    check($status === 403, 'block without a session refused');
    check(count(json_decode(file_get_contents("$dir/bookings.json"), true)) === 1 && count(mails("$dir/mail")) === $mailsBefore, 'refused requests changed nothing');
    check(op($port, 'GET', '?a=admin&do=cancel&id=' . $id, [], $cookie)[0] === 200 && count(json_decode(file_get_contents("$dir/bookings.json"), true)) === 1, 'a GET never cancels');

    // Block: busy on the visitor pages
    $free = fn() => op($port, 'GET', '?a=details&start=' . rawurlencode("$blockDay $blockFrom"))[0];
    check($free() === 200, 'time is free before the block');
    [$status, $headers] = op($port, 'POST', '?a=admin', ['do' => 'block', 'date' => $blockDay, 'from' => $blockFrom, 'to' => $blockTo, 'note' => 'Dentist', 'csrf' => $token], $cookie);
    check($status === 303 && str_contains($headers['location'] ?? '', 'done=blocked'), 'block saved');
    check($free() === 409 && !str_contains(op($port, 'GET', '')[2], rawurlencode("$blockDay $blockFrom")), 'blocked time is busy on the visitor pages');
    [, , $list] = op($port, 'GET', '?a=admin', [], $cookie);
    check(str_contains($list, 'Dentist'), 'the block is listed');
    [$status, , $body] = op($port, 'POST', '?a=admin', ['do' => 'block', 'date' => $blockDay, 'from' => $blockTo, 'to' => $blockFrom, 'csrf' => $token], $cookie);
    check($status === 422 && str_contains($body, 'role="alert"'), 'a block that ends before it starts is refused');
    preg_match_all('/name="id" value="([0-9a-f]{32})"/', $list, $ids);
    $blockId = array_values(array_diff($ids[1], [$id]))[0];

    // A block id is not a booking: every visitor route answers 404 and the block stays
    foreach (['GET ?a=manage', 'GET ?a=ics', 'GET ?a=move', 'POST ?a=move', 'POST ?a=cancel'] as $route) {
        [$method, $path] = explode(' ', $route);
        $status = op($port, $method, "$path&id=$blockId", $method === 'POST' ? ['start' => $first] : [])[0];
        check($status === 404, "$route with a block id answers 404 (got $status)");
    }
    check(count(json_decode(file_get_contents("$dir/bookings.json"), true)) === 2 && $free() === 409, 'the block stays after the visitor routes');

    // Unblock frees the time; unblock never deletes a booking
    [$status] = op($port, 'POST', '?a=admin', ['do' => 'unblock', 'id' => $id, 'csrf' => $token], $cookie);
    check($status === 400 && count(json_decode(file_get_contents("$dir/bookings.json"), true)) === 2, 'unblock cannot remove a booking');
    [$status] = op($port, 'POST', '?a=admin', ['do' => 'unblock', 'id' => $blockId, 'csrf' => $token], $cookie);
    check($status === 303 && $free() === 200, 'removing the block frees the time');

    // Cancel mails the visitor like a visitor cancel
    [$status, $headers] = op($port, 'POST', '?a=admin', ['do' => 'cancel', 'id' => $id, 'csrf' => $token], $cookie);
    check($status === 303 && json_decode(file_get_contents("$dir/bookings.json"), true) === [], 'cancel removes the booking');
    $sent = array_slice(mails("$dir/mail"), $mailsBefore);
    check(count($sent) === 2 && str_contains($sent[0][0], "elek@example.com") && str_contains($sent[0][1], 'Lemondtad'), 'the visitor gets the cancel mail');

    // Sign out ends the session
    [$status, $headers] = op($port, 'POST', '?a=admin', ['do' => 'logout', 'csrf' => $token], $cookie);
    check($status === 303 && str_contains($headers['set-cookie'] ?? '', 'Max-Age=0'), 'sign-out clears the cookie');
    check(str_contains(op($port, 'GET', '?a=admin', [], $cookie)[2], 'type="password"'), 'the old cookie no longer signs in');

    // Lockout: five wrong passwords, then even the right one is refused
    for ($i = 0; $i < 5; $i++) check(login($lockPort, 'wrong')[0] === 401, "wrong password $i");
    [$status, $headers, $body] = login($lockPort, 'wrong');
    check($status === 429 && isset($headers['retry-after']) && str_contains($body, 'Túl sok'), 'locked out after repeated failures');
    [$status, $headers] = login($lockPort, $password);
    check($status === 429 && !isset($headers['set-cookie']), 'the right password is refused while locked');
    check(login($port, $password)[0] === 303, 'the lockout is per install, not shared');
    check((fileperms("$dir/operator.json") & 0777) === 0600 && !str_contains(file_get_contents("$dir/operator.json"), $password), 'state file private, no password in it');

    // Password command: only the hash is stored
    file_put_contents("$dir/cli.json", json_encode(['provider_name' => 'X']));
    $run = fn(string $in) => (function () use ($dir, $in) {
        $proc = proc_open([PHP_BINARY, __DIR__ . '/../bin/password.php', "$dir/cli.json"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        fwrite($pipes[0], $in); fclose($pipes[0]);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
        return proc_close($proc);
    })();
    check($run("short\n") === 1 && !isset(json_decode(file_get_contents("$dir/cli.json"), true)['operator_password_hash']), 'a short password is refused');
    check($run("a long enough password\n") === 0, 'the password command succeeds');
    $saved = json_decode(file_get_contents("$dir/cli.json"), true);
    check(password_verify('a long enough password', $saved['operator_password_hash']) && !str_contains(file_get_contents("$dir/cli.json"), 'long enough') && $saved['provider_name'] === 'X', 'only the hash is stored, other settings kept');
    done('HTTP checks');
} finally {
}
