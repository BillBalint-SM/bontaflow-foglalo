<?php
declare(strict_types=1);
// Shared test helpers. Owned by the P0 prefactor: slices never edit this file (a helper need goes to the orchestrator).
// A test file requires this, calls check() and ends with done(). Run everything with: php tests/run.php

$checks = 0;
function check(bool $ok, string $what): void { global $checks; if (!$ok) { fwrite(STDERR, "FAIL: $what\n"); exit(1); } $checks++; }
function throws(callable $f, string $class, string $what): void { try { $f(); } catch (Throwable $e) { check($e instanceof $class, "$what (got " . $e::class . ')'); return; } check(false, $what); }
function done(string $label = 'checks'): void { global $checks; echo "PASS $checks $label\n"; }

/** A port the system says is free right now. */
function freePort(): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)substr(strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s); return $port; }

/** Starts PHP's built-in server on the public folder with the given config file; returns the process. */
function serve(string $config, int $port) {
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__ . '/../public'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['FOGLALO_CONFIG' => $config]);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
    return $server;
}

/** Starts the fake SMTP server saving mails into $mailDir; $fail makes it refuse every recipient. */
function startSmtp(int $port, string $mailDir, bool $fail = false) {
    return proc_open(array_filter([PHP_BINARY, __DIR__ . '/fake_smtp.php', (string)$port, $mailDir, $fail ? 'fail' : null]), [], $pipes);
}

/** Stops the processes and removes $dir on any exit: check() exits, and exit skips finally blocks. */
function cleanupOnExit(array $procs, string $dir): void {
    register_shutdown_function(function () use ($procs, $dir) {
        foreach ($procs as $proc) { proc_terminate($proc); proc_close($proc); }
        $rm = function (string $d) use (&$rm) { foreach (glob("$d/{,.}*[!.]*", GLOB_BRACE) ?: [] as $f) is_dir($f) ? $rm($f) : unlink($f); @rmdir($d); };
        $rm($dir);
    });
}

/** Decoded mails so far: [recipient, subject, body]. */
function mails(string $dir): array {
    $out = [];
    foreach (glob("$dir/*.eml") as $f) {
        [$rcpt, $raw] = explode("\n", file_get_contents($f), 2);
        [$head, $body] = explode("\r\n\r\n", $raw, 2);
        preg_match('/^Subject: (.*(?:\r\n .*)*)/m', $head, $m);
        $out[(int)basename($f)] = [$rcpt, mb_decode_mimeheader(str_replace("\r\n", '', $m[1])), base64_decode(str_replace("\r\n", '', $body))];
    }
    ksort($out);
    return array_values($out);
}

/** @return array{int, array<string,string>, string} status, lower-case headers, body. $port defaults to $GLOBALS['port0']. */
function http(string $method, string $path, array $form = [], string $lang = '', int $port = 0): array {
    $headers = $lang === '' ? '' : "Accept-Language: $lang\r\n";
    if ($form) $headers .= "Content-Type: application/x-www-form-urlencoded\r\n";
    $context = stream_context_create(['http' => ['method' => $method, 'header' => $headers, 'content' => http_build_query($form),
        'ignore_errors' => true, 'follow_location' => 0]]);
    $body = file_get_contents('http://127.0.0.1:' . ($port ?: $GLOBALS['port0']) . '/' . $path, false, $context);
    $status = (int)explode(' ', $http_response_header[0])[1];
    $out = [];
    foreach (array_slice($http_response_header, 1) as $line) { [$k, $v] = explode(':', $line, 2); $out[strtolower($k)] = trim($v); }
    return [$status, $out, $body];
}
