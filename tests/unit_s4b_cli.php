<?php
declare(strict_types=1);
// S4b CLI checks: bin/job.php with a fixed clock (--now) and the fake SMTP server (refusing, then accepting):
// retry with backoff, give-up, never twice, no mail for cancelled / past / held bookings, the reminder once.
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Job.php';

$dir = sys_get_temp_dir() . '/foglalo-s4bcli-' . bin2hex(random_bytes(4));
mkdir($dir);
$gen = 0; // the fake server numbers its files from 1 on every start, so each start gets its own folder
$port = freePort();
$smtp = null;
cleanupOnExit([], $dir); // the SMTP process is stopped below and by the end of this script
register_shutdown_function(function () use (&$smtp) { if ($smtp) { proc_terminate($smtp); proc_close($smtp); } });
$setSmtp = function (?bool $fail) use (&$smtp, &$gen, $port, $dir) {
    if ($smtp) { proc_terminate($smtp); proc_close($smtp); $smtp = null; usleep(200000); }
    if ($fail === null) return;
    mkdir("$dir/mail" . ++$gen);
    $smtp = startSmtp($port, "$dir/mail$gen", $fail);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
};

$data = "$dir/bookings.json";
$config = ['data_file' => $data, 'busy_ical_url' => '', 'mail_attempts' => 3, 'reminder_hours' => 24, 'advance_minutes' => 60, 'meeting_url' => 'https://meet.example.com/room',
    'smtp' => ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'from' => 'booking@example.com']]
    + json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
file_put_contents("$dir/config.json", json_encode($config));
$policy = new Policy($config);
$store = new Store($data);
$zone = new DateTimeZone('Europe/Budapest');
$t0 = new DateTimeImmutable('2026-03-02 08:00', $zone);
$who = ['name' => 'Teszt Elek', 'email' => 'elek@example.com'];
$mail = ['kind' => 'booked', 'to' => 'elek@example.com', 'subject' => 'Q', 'text' => 'T'];
$job = function (string $now) use ($dir) {
    $p = proc_open([PHP_BINARY, __DIR__ . '/../bin/job.php', "$dir/config.json", '--now=' . (new DateTimeImmutable($now, new DateTimeZone('Europe/Budapest')))->format('c')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [stream_get_contents($pipes[1]), stream_get_contents($pipes[2]), proc_close($p)];
};
$all = function () use ($dir) { $out = []; foreach (glob("$dir/mail*") as $d) array_push($out, ...mails($d)); return $out; };
$count = fn() => count($all());

// Retry: refused twice (backoff 5, then 15 minutes), then given up with the last failure logged
$a = $store->book($policy, '2026-03-09 10:00', $who, [], $t0, 'en');
$store->queue($a, $mail, $t0, 3);
$setSmtp(true);
[$out, $err, $code] = $job('2026-03-02 08:03');
check($code === 0 && str_contains($out, 'mail: 0 sent, 0 to try again, 0 given up') && $count() === 0, "not due yet, nothing tried: $out");
[$out, $err, $code] = $job('2026-03-02 08:06');
check($code === 0 && str_contains($out, 'mail: 0 sent, 1 to try again, 0 given up') && $err === '', "first retry refused, kept: $out $err");
[$out, $err] = $job('2026-03-02 08:10');
check(str_contains($out, '0 to try again, 0 given up') && $store->get($a)['outbox'][0]['attempts'] === 2, 'backoff: not tried again after 4 minutes');
[$out, $err, $code] = $job('2026-03-02 08:25');
check($code === 0 && str_contains($out, '0 sent, 0 to try again, 1 given up') && str_contains($err, "gave up on a 'booked' mail after 3 tries") && str_contains($err, 'SMTP said: 550'), "given up, last failure logged: $err");
check(!isset($store->get($a)['outbox']) && $count() === 0, 'outbox emptied after the give-up; nothing was delivered');

// Refused once, then the server accepts: the kept mail goes out on the later run
$store->queue($a, $mail, $t0, 3);
[$out] = $job('2026-03-02 08:06');
check(str_contains($out, '1 to try again') && $store->get($a)['outbox'][0]['attempts'] === 2, 'refused: requeued with the try counted');
$setSmtp(false);
[$out] = $job('2026-03-02 08:22');
check(str_contains($out, 'mail: 1 sent') && $count() === 1 && !isset($store->get($a)['outbox']), 'delivered on the later run and cleared');
$count0 = $count();
$job('2026-03-02 09:30');
check($count() === $count0, 'not sent again');

// Accepting server: one mail goes out once, never again
$store->queue($a, $mail, $t0, 3);
[$out] = $job('2026-03-02 08:06');
check(str_contains($out, 'mail: 1 sent') && $count() === 2 && !isset($store->get($a)['outbox']), 'sent and cleared');
[$out] = $job('2026-03-02 09:00');
check($count() === 2, 'never sent twice');

// No mail for cancelled, started or held bookings
$b = $store->book($policy, '2026-03-10 10:00', $who, [], $t0, 'hu');
$c = $store->book($policy, '2026-03-11 10:00', $who, [], $t0, 'hu', 30);
$store->queue($b, $mail, $t0, 3);
$store->queue($c, $mail, $t0, 3);
$store->cancel($b);
$store->queue($a, $mail, $t0, 3);
[$out] = $job('2026-03-09 11:00'); // $a has started; $c's hold has run out and is released first
check($count() === 2 && str_contains($out, 'mail: 0 sent'), 'no mail for a cancelled, past or expired booking');
check(!isset($store->get($a)['outbox']), 'the stale mail is dropped');

// Reminder: once, in the booking's language, with the manage and meeting links; none for a cancelled booking
$store->cancel($a);
$r = $store->book($policy, '2026-03-16 10:00', $who, [], $t0, 'en');
$x = $store->book($policy, '2026-03-17 10:00', $who, [], $t0, 'hu');
$store->cancel($x);
$before = $count();
[$out] = $job('2026-03-15 09:00');
check(str_contains($out, 'reminders: 0 sent') && $count() === $before, 'too early: no reminder');
[$out, $err, $code] = $job('2026-03-16 09:00');
$m = $all();
check($code === 0 && str_contains($out, 'reminders: 1 sent') && $count() === $before + 1, "one reminder: $out");
[$rcpt, $subject, $body] = end($m);
check($rcpt === '<elek@example.com>' && str_starts_with($subject, 'Reminder: ') && str_contains($body, 'https://meet.example.com/room')
    && str_contains($body, "a=manage&id=$r&lang=en"), 'English reminder with meeting and manage links');
$job('2026-03-16 09:05');
check($count() === $before + 1, 'the reminder is sent only once');

// A refused reminder is kept in the outbox and goes out on a later run, still once
$r2 = $store->book($policy, '2026-03-23 10:00', $who, [], $t0, 'hu');
$setSmtp(true);
[$out, $err] = $job('2026-03-23 09:00');
check(str_contains($out, 'reminders: 0 sent, 1 kept') && $store->get($r2)['outbox'][0]['kind'] === 'reminder', "refused reminder queued: $out");
$setSmtp(false);
$before = $count();
$job('2026-03-23 09:10');
$job('2026-03-23 09:20');
check($count() === $before + 1 && !isset($store->get($r2)['outbox']), 'the queued reminder is delivered once');
check(str_starts_with($all()[$count() - 1][1], 'Emlékeztető: '), 'Hungarian reminder for a Hungarian booking');

// Reminders off
file_put_contents("$dir/config.json", json_encode(['reminder_hours' => 0] + $config));
$r3 = $store->book($policy, '2026-03-30 10:00', $who, [], $t0, 'en');
$before = $count();
[$out] = $job('2026-03-30 09:00');
check($count() === $before && !str_contains($out, 'reminders'), 'reminder_hours 0: no reminder action');
done('CLI checks');
