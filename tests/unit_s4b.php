<?php
declare(strict_types=1);
// S4b unit checks: the outbox in the store (queue, claim, requeue, drop rules), the job's time budget and stop on connection failure, reminder claiming, the reminder text.
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Job.php';

$dir = sys_get_temp_dir() . '/foglalo-s4b-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$config = ['data_file' => "$dir/bookings.json", 'busy_ical_url' => '', 'max_per_day' => 1, 'meeting_url' => 'https://meet.example.com/room', 'reminder_hours' => 24, 'advance_minutes' => 60]
    + json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$policy = new Policy($config);
$store = new Store($config['data_file']);
$at = fn(string $t) => new DateTimeImmutable($t, new DateTimeZone('Europe/Budapest'));
$now = $at('2026-03-02 08:00');
$who = ['name' => 'Teszt Elek', 'email' => 'elek@example.com'];
$mail = fn(string $kind = 'booked') => ['kind' => $kind, 'to' => 'elek@example.com', 'subject' => 'S', 'text' => 'T'];

check([Store::backoff(1), Store::backoff(2), Store::backoff(3), Store::backoff(4)] === [5, 15, 45, 135], 'backoff grows by three');
check(Job::mailAttempts([]) === 5 && Job::mailAttempts(['mail_attempts' => 0]) === 1, 'default 5 tries; never below 1');

// Queue: kept with the booking, first retry after the backoff, claimed once
$id = $store->book($policy, '2026-03-09 10:00', $who, [], $now, 'en');
check($store->queue($id, $mail(), $now, 3) === true && $store->queue($id, $mail(), $now, 1) === false, 'queued; max 1 means no retry');
throws(fn() => $store->queue(str_repeat('0', 32), $mail(), $now, 3), OutOfBoundsException::class, 'no booking, no queue');
check($store->claimMail($policy, $now->modify('+4 minutes')) === [], 'not due before the backoff');
$due = $store->claimMail($policy, $now->modify('+5 minutes'));
check(count($due) === 1 && $due[0]['id'] === $id && $due[0]['attempts'] === 1 && !isset($store->get($id)['outbox']), 'due after 5 minutes, taken out of the outbox');
check($store->claimMail($policy, $now->modify('+60 minutes')) === [], 'claimed but never put back (a crash): not handed out again');
check($store->requeueMail($due[0], $now->modify('+5 minutes'), 3, true) === false && $store->get($id)['outbox'][0]['attempts'] === 2, 'failure under the limit: back, try counted');
check($store->claimMail($policy, $now->modify('+19 minutes')) === [], 'backoff: 15 more minutes');
$due = $store->claimMail($policy, $now->modify('+20 minutes'));
check(count($due) === 1 && $store->requeueMail($due[0], $now, 3, true) === true && !isset($store->get($id)['outbox']), 'third failure: given up');

// Not tried (time budget, server down): back as it was, due on the next run, no try counted
$store->queue($id, $mail(), $now, 3);
$due = $store->claimMail($policy, $now->modify('+5 minutes'));
$store->requeueMail($due[0], $now->modify('+5 minutes'), 3, false);
$back = $store->get($id)['outbox'][0];
check($back['attempts'] === 1 && count($store->claimMail($policy, $now->modify('+6 minutes'))) === 1, 'not tried: same try count, due at once');

// A booking cancelled while its mail was claimed takes the mail with it
$gone = $store->book($policy, '2026-03-12 10:00', $who, [], $now, 'hu');
$store->queue($gone, $mail(), $now, 3);
$due = $store->claimMail($policy, $now->modify('+5 minutes'));
$store->cancel($gone);
check($store->requeueMail($due[0], $now, 3, true) === false && count(array_filter($store->all(), fn($r) => isset($r['outbox']))) === 0, 'cancelled meanwhile: nothing put back');

// Dropped, not sent: past booking; held booking (except the hold mail); move
$store->queue($id, $mail(), $now, 3);
check($store->claimMail($policy, $at('2026-03-09 10:00')) === [] && !isset($store->get($id)['outbox']), 'a mail for a booking that has started is dropped');
$store->queue($id, $mail(), $now, 3);
$store->reschedule($policy, $id, '2026-03-10 10:00', [], $now);
check(!isset($store->get($id)['outbox']), 'a move drops mails about the old time');
$held = $store->book($policy, '2026-03-11 10:00', $who, [], $now, 'hu', 30);
$store->queue($held, $mail('booked'), $now, 3);
$store->queue($held, $mail('hold'), $now, 3);
$due = $store->claimMail($policy, $now->modify('+10 minutes'));
check(count($due) === 1 && $due[0]['kind'] === 'hold', 'a held booking only gets its hold mail');
$store->confirm($held, $now->modify('+11 minutes'));
$store->queue($held, $mail('hold'), $now, 3);
check($store->claimMail($policy, $now->modify('+20 minutes')) === [], 'a hold mail for a confirmed booking is dropped');
$store->queue($held, $mail('moved'), $now, 3);
$store->cancel($held);
check($store->claimMail($policy, $now->modify('+20 minutes')) === [], 'a cancelled booking has nothing to send');

// Reminders: within the window, confirmed only, once; none for a booking made inside the window
$r1 = $store->book($policy, '2026-03-16 10:00', $who, [], $now, 'en');
$near = $store->book($policy, '2026-03-17 10:00', $who, [], $at('2026-03-16 12:00'), 'hu');
$store->book($policy, '2026-03-18 10:00', $who, [], $now, 'hu', 30);
check($store->claimReminders($at('2026-03-15 09:59'), $policy, 24) === [], 'too early');
$got = $store->claimReminders($at('2026-03-16 09:00'), $policy, 24);
check(array_column($got, 'id') === [$r1], 'in the window: the booking made before it; not the one made inside it (just confirmed)');
check($store->claimReminders($at('2026-03-16 09:30'), $policy, 24) === [], 'once per booking');
check(array_column($store->claimReminders($at('2026-03-17 09:00'), $policy, 24), 'id') === [], 'the booking made inside the window gets none');
check(array_column($store->claimReminders($at('2026-03-18 09:00'), $policy, 24), 'id') === [], 'a held booking gets none');
check($store->claimReminders($at('2026-03-16 10:00'), $policy, 24) === [], 'none once started');
$store->reschedule($policy, $r1, '2026-03-23 10:00', [], $now);
check(!isset($store->get($r1)['reminded']), 'a move re-arms the reminder');

// The reminder text: booking's language, manage and meeting links
$strings = Texts::load(__DIR__ . '/../src/texts');
[$subject, $text] = Notice::reminder($config, $policy, $strings, $store->get($r1));
check(str_starts_with($subject, 'Reminder: ') && str_contains($text, 'Hello Teszt Elek,') && str_contains($text, 'A reminder of your upcoming booking'), 'English reminder');
check(str_contains($text, 'https://meet.example.com/room') && str_contains($text, "?a=manage&id=$r1&lang=en"), 'meeting and manage links');
$hu = Notice::reminder($config, $policy, $strings, ['lang' => 'hu'] + $store->get($r1))[0];
check(str_starts_with($hu, 'Emlékeztető: '), 'Hungarian reminder');
check(!str_contains(Notice::reminder(['meeting_url' => 'x'] + $config, $policy, $strings, $store->get($r1))[1], 'meet.example'), 'no meeting line without a valid link');

// The job's send loop: a time budget, and a stop at the first connection failure (nothing listens on $port)
$port = freePort();
$jobConfig = ['smtp' => ['host' => '127.0.0.1', 'port' => $port, 'encryption' => 'none', 'from' => 'booking@example.com'], 'mail_attempts' => 3] + $config;
$j1 = $store->book($policy, '2026-03-25 10:00', $who, [], $now, 'hu');
$j2 = $store->book($policy, '2026-03-26 10:00', $who, [], $now, 'hu');
$store->queue($j1, $mail(), $now, 3);
$store->queue($j2, $mail(), $now, 3);
$logFile = ini_set('error_log', '/dev/null'); // expected failure lines
[, $log] = (new Job($jobConfig, 0.0))->run($at('2026-03-02 09:00'));
check(str_contains(implode("\n", $log), 'mail: 0 sent, 0 to try again, 0 given up, 2 left for the next run'), 'budget used up: nothing tried, both put back: ' . implode(' | ', $log));
check($store->get($j1)['outbox'][0]['attempts'] === 1 && $store->get($j2)['outbox'][0]['attempts'] === 1, 'no try counted for mails left over');
$r = $store->book($policy, '2026-03-03 12:00', $who, [], $now, 'en');
[, $log] = (new Job($jobConfig))->run($at('2026-03-02 13:00'));
$text = implode("\n", $log);
ini_set('error_log', $logFile === false ? '' : $logFile);
check(str_contains($text, 'mail: 0 sent, 1 to try again, 0 given up, 1 left for the next run'), 'connection failure: one try, the rest left: ' . $text);
check(array_sum(array_map(fn($id) => $store->get($id)['outbox'][0]['attempts'], [$j1, $j2])) === 3, 'only the tried mail counts a try');
check(str_contains($text, 'reminders: skipped') && !isset($store->get($r)['reminded']), 'reminders wait for the next run');
done();
