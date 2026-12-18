<?php
// Helper for the parallel test: waits for a shared start time, then tries one booking.
require __DIR__ . '/../src/Policy.php';
require __DIR__ . '/../src/Store.php';
[, $file, $at] = $argv;
$policy = new Policy(json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true));
time_sleep_until((float)$at);
try {
    (new Store($file))->book($policy, '2026-11-03 10:00', ['name' => 'Test', 'email' => 'test@example.com'], [],
        new DateTimeImmutable('2026-11-01 12:00', new DateTimeZone('Europe/Budapest')));
    echo 'booked';
} catch (Taken) {
    echo 'taken';
}
