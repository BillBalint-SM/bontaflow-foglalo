<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
require __DIR__ . '/fixtures/setup/cases.php';
// S6 CLI checks: bin/setup.php as a process. Exit codes, plain lines, languages, the test mail, no secrets in the output.

$env = setup_env('s6cli');
$now = new DateTimeImmutable('2026-11-02T10:00:00+01:00');
$good = setup_good($env);
$setup = function (array $config, array $args = [], ?int $job = 120) use ($env, $now) {
    setup_job($config, $now, $job);
    file_put_contents("{$env['dir']}/config.json", json_encode($config));
    $p = proc_open([PHP_BINARY, __DIR__ . '/../bin/setup.php', "{$env['dir']}/config.json", '--now=' . $now->format('c'), ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [stream_get_contents($pipes[1]), stream_get_contents($pipes[2]), proc_close($p)];
};

[$out, , $code] = $setup($good);
check($code === 0 && str_contains($out, 'Minden rendben.') && !str_contains($out, '[Hiba]'), "correct set: exit 0, all green ($out)");
check(substr_count($out, "\n[Rendben]") + (str_starts_with($out, '[Rendben]') ? 1 : 0) === 6, 'six green lines');
foreach (['S3cretPass-Invented', $good['feed_token'], 'basic.ics'] as $secret) check(!str_contains($out, $secret), 'no secret in the output');
[$out, , $code] = $setup($good, ['--lang=en']);
check($code === 0 && str_contains($out, 'Everything is fine.') && str_contains($out, '[OK]'), 'English output');

foreach (setup_cases($env) as $name => [$set, $expect, $level, $job, $alsoRed]) {
    if ($name === 'dir_not_writable') continue; // covered in unit_s6 (needs a read-only folder and a non-root user)
    [$out, , $code] = $setup(setup_apply($good, $set), [], $job);
    $label = ['red' => '[Hiba]', 'warn' => '[Figyelem]', 'skip' => '[Kihagyva]'][$level];
    $want = $level === 'red' || $alsoRed ? 1 : 0;
    check($code === $want, "$name: exit code $want, got $code");
    check(str_contains($out, $label) && ($level !== 'red' || str_contains($out, 'javításra vár')), "$name: a $label line");
    foreach (['S3cretPass-Invented', 'basic.ics'] as $secret) check(!str_contains($out, $secret), "$name: no secret in the output");
}

// Test mail: to owner_email, or to the address given
[$out, , $code] = $setup($good, ['--mail']);
check($code === 0 && str_contains($out, 'A próbalevél elment'), "test mail sent: $out");
[$out, , $code] = $setup($good, ['--mail=someone@example.com']);
$sent = mails("{$env['dir']}/mail");
check(count($sent) === 2 && str_contains($sent[0][0], $good['owner_email']), 'first test mail went to owner_email: ' . json_encode($sent[0] ?? null));
check(str_contains($sent[1][0], 'someone@example.com') && $sent[1][1] === 'Foglaló próbalevél', 'second test mail went to the given address, Hungarian subject');
[$out, , $code] = $setup(setup_apply($good, ['smtp' => ['port' => $env['dead']] + $good['smtp']]), ['--mail']);
check($code === 1 && str_contains($out, 'A próbalevél nem ment el'), 'a failing test mail is red');

// Bad input
[, $err, $code] = $setup($good, ['--lang=xx']);
check($code === 2 && $err !== '', 'unknown language refused');
$p = proc_open([PHP_BINARY, __DIR__ . '/../bin/setup.php', "{$env['dir']}/missing.json"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
stream_get_contents($pipes[1]);
check(proc_close($p) === 2, 'a missing settings file gives exit 2');
done('CLI checks');
