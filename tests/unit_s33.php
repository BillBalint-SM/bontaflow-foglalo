<?php
declare(strict_types=1);
// #33 checks: a queued mail names the start it was written for and is dropped (logged) once the booking moved;
// a failed put-back logs every claimed but unsent mail before the reminder step.
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Job.php';
require __DIR__ . '/../src/App.php';

$dir = sys_get_temp_dir() . '/foglalo-s33-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$logFile = "$dir/error.log";
ini_set('error_log', $logFile);
ini_set('display_errors', '0');
$logged = function () use ($logFile) { $t = is_file($logFile) ? file_get_contents($logFile) : ''; @unlink($logFile); return $t; };
$config = ['data_file' => "$dir/bookings.json", 'busy_ical_url' => '', 'advance_minutes' => 60, 'mail_attempts' => 3, 'reminder_hours' => 24]
    + json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$policy = new Policy($config);
$store = new Store($config['data_file']);
$at = fn(string $t) => new DateTimeImmutable($t, new DateTimeZone('Europe/Budapest'));
$now = $at('2026-03-02 08:00');
$who = ['name' => 'Teszt Elek', 'email' => 'elek@example.com'];
$mail = ['kind' => 'booked', 'to' => 'elek@example.com', 'subject' => 'S', 'text' => 'T'];

// The start is stamped when queued
$id = $store->book($policy, '2026-03-09 10:00', $who, [], $now, 'hu');
$store->queue($id, $mail, $now, 3);
check($store->get($id)['outbox'][0]['start'] === '2026-03-09 10:00', 'a queued mail carries the start it was written for');

// Moved while the mail was being sent: the failed mail is not put back
$due = $store->claimMail($policy, $now->modify('+5 minutes'));
$store->reschedule($policy, $id, '2026-03-10 10:00', [], $now);
check($store->requeueMail($due[0], $now, 3, true) === false && !isset($store->get($id)['outbox']), 'moved during the send: not put back');
check(str_contains($logged(), "dropped a 'booked' mail written for 2026-03-09 10:00: the booking moved to 2026-03-10 10:00"), 'the drop is logged');

// Written for an old start but queued after the move (two requests at once): claiming drops it
$store->queue($id, ['start' => '2026-03-09 10:00'] + $mail, $now, 3);
check($store->claimMail($policy, $now->modify('+5 minutes')) === [] && !isset($store->get($id)['outbox']), 'an old-start mail is dropped at claim');
check(str_contains($logged(), 'the booking moved to 2026-03-10 10:00'), 'that drop is logged too');
$store->queue($id, $mail, $now, 3);
check(count($store->claimMail($policy, $now->modify('+5 minutes'))) === 1 && $logged() === '', 'a mail for the current start still goes');

// Two requests at once (#33): while the page's "moved" mail is being sent, another request moves the booking again.
// A mail server that does that move on connect, then hangs up, makes it happen every time. The failed mail is queued
// with the time it names, so the job drops it instead of sending the old time later.
$m = $store->book($policy, '2026-03-16 10:00', $who, [], $now, 'en');
$movePort = freePort();
$code = 'require ' . var_export(realpath(__DIR__ . '/../src/Policy.php'), true) . '; require ' . var_export(realpath(__DIR__ . '/../src/Store.php'), true) . ';'
    . '$c = json_decode(' . var_export(json_encode($config), true) . ', true); $s = stream_socket_server("tcp://127.0.0.1:' . $movePort . '");'
    . 'while ($k = @stream_socket_accept($s, 30)) { if (($n = ($n ?? 0) + 1) === 2) (new Store($c["data_file"]))->reschedule(new Policy($c), ' . var_export($m, true) . ', "2026-03-18 10:00", [], new DateTimeImmutable("2026-03-02 08:00")); fclose($k); }';
$mover = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
register_shutdown_function(function () use ($mover) { proc_terminate($mover); proc_close($mover); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $movePort); $i++) usleep(100000); // the probe is connection 1
$smtp = ['host' => '127.0.0.1', 'port' => $movePort, 'encryption' => 'none', 'from' => 'booking@example.com'];
$app = new App(['smtp' => $smtp, 'owner_email' => ''] + $config, $policy, $store, Texts::load(__DIR__ . '/../src/texts'), new Guard($dir), new Mailer($smtp));
[$status] = $app->handle('POST', ['a' => 'move', 'id' => $m], ['start' => '2026-03-17 10:00'], '', $now);
$logged();
$row = $store->get($m);
check($status === 303 && $row['start'] === '2026-03-18 10:00' && $row['outbox'][0]['start'] === '2026-03-17 10:00', 'the failed "moved" mail keeps the time it names, not the newer one');
check($store->claimMail($policy, $now->modify('+5 minutes')) === [] && str_contains($logged(), "dropped a 'moved' mail written for 2026-03-17 10:00: the booking moved to 2026-03-18 10:00"), 'the job drops it with a log line');
$store->cancel($m);

// A reminder that could not be sent is kept with its start
$port = freePort(); // nothing listens: the connection fails
$jobConfig = ['smtp' => ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'from' => 'booking@example.com']] + $config;
$r = $store->book($policy, '2026-03-03 12:00', $who, [], $now, 'en');
(new Job($jobConfig))->run($at('2026-03-02 13:00'));
$logged();
check($store->get($r)['outbox'][0]['kind'] === 'reminder' && $store->get($r)['outbox'][0]['start'] === '2026-03-03 12:00', 'a kept reminder carries its start');
$store->cancel($r);

// Put-back fails (the bookings lock cannot be opened): the claimed mails are logged before the reminder step
$a = $store->book($policy, '2026-03-11 10:00', $who, [], $now, 'hu');
$b = $store->book($policy, '2026-03-12 10:00', $who, [], $now, 'hu');
$store->queue($a, $mail, $now, 3);
$store->queue($b, $mail, $now, 3);
$lock = "{$config['data_file']}.lock";
// A mail server that locks the store out as soon as the job connects, then hangs up.
$code = '$s = stream_socket_server("tcp://127.0.0.1:' . $port . '"); while ($c = @stream_socket_accept($s, 30)) { chmod(' . var_export($lock, true) . ', 0); fclose($c); }';
$server = proc_open([PHP_BINARY, '-r', $code], [], $pipes);
register_shutdown_function(function () use ($server, $lock) { proc_terminate($server); proc_close($server); @chmod($lock, 0600); });
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
for ($i = 0; $i < 50 && (fileperms($lock) & 0777) !== 0; $i++) { clearstatcache(); usleep(50000); } // the probe connection above locks it out too
chmod($lock, 0600);
[$ok, $log] = (new Job($jobConfig))->run($at('2026-03-02 09:00'));
chmod($lock, 0600);
$text = $logged();
$mailLine = array_values(array_filter($log, fn($l) => str_starts_with($l, 'mail:')))[0] ?? '';
$remindLine = array_values(array_filter($log, fn($l) => str_starts_with($l, 'reminders:')))[0] ?? '';
check(!$ok && str_contains($mailLine, 'mail: FAILED'), 'the failed put-back fails the mail step: ' . $mailLine);
check(str_contains($text, "lost a 'booked' mail for the booking at 2026-03-11 10:00") && str_contains($text, "lost a 'booked' mail for the booking at 2026-03-12 10:00"), "both claimed mails logged: $text");
check(str_contains($remindLine, 'reminders: skipped') && !str_contains($text, 'stopped with'), 'the reminder step starts with nothing left over: ' . $remindLine);
done();
