<?php
declare(strict_types=1);
// S10a unit checks: demo settings rules, the seed, the daily reset by the timed job, no mail, the setup check lines.
require __DIR__ . '/helper.php';
require __DIR__ . '/../src/Job.php';
require __DIR__ . '/../src/Setup.php';

$dir = sys_get_temp_dir() . '/foglalo-s10a-' . bin2hex(random_bytes(4));
mkdir($dir);
cleanupOnExit([], $dir);
$config = ['demo' => true, 'data_file' => "$dir/bookings.json", 'smtp' => null, 'feed_token' => '', 'busy_ical_url' => ''] + json_decode(file_get_contents(__DIR__ . '/../config.demo.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config['data_file'] = "$dir/bookings.json";
$policy = new Policy($config);
$store = new Store($config['data_file']);
$at = fn(string $t) => new DateTimeImmutable($t, new DateTimeZone('Europe/Budapest'));

// The example demo settings are a valid demo; the three outside-facing settings are refused
check(Demo::on($config) && Demo::problems($config) === [], 'the example demo settings are allowed');
check(!Demo::on(['demo' => 'yes']) && !Demo::on([]) && Demo::problems(['smtp' => ['host' => 'x']]) === [], 'demo is on only for the boolean true; other settings are not judged without it');
check(Demo::problems(['smtp' => ['host' => 'x'], 'feed_token' => str_repeat('a', 32), 'busy_ical_url' => 'https://example.com/a.ics'] + $config) === ['smtp', 'feed_token', 'busy_ical_url'], 'smtp, feed_token and busy_ical_url are refused');

// The seed: invented rows only, bookable, no clash, one block
$now = $at('2026-03-02 08:00');
$seed = Demo::seed($policy, $now);
$bookings = array_filter($seed, fn($r) => !isset($r['block']));
check(count($bookings) >= 4 && count(array_filter($seed, fn($r) => isset($r['block']))) === 1, 'a handful of bookings and one block');
check(count(array_filter($bookings, fn($r) => !str_ends_with($r['email'], '@example.com'))) === 0, 'only invented example.com addresses');
$rows = [];
$clash = false;
foreach ($bookings as $r) { if (!in_array(substr($r['start'], 11), $policy->slots(substr($r['start'], 0, 10), [], $now, $rows), true)) $clash = true; $rows[] = $r; }
check(!$clash, 'every seeded time was a free time at the moment it was added');

// The job: demo action first, once a day; wipes visitor data, operator state, counters and backups
$store->book($policy, '2026-03-09 10:00', ['name' => 'Valódi Vendég', 'email' => 'real@visitor.example'], [], $now);
foreach (['operator.json', 'foglalo-limits.json', 'bookings.json.backup-2026-03-01'] as $f) file_put_contents("$dir/$f", '{}');
[$ok, $log] = (new Job($config))->run($now);
check($ok && str_starts_with($log[0], 'demo: reset to ') && str_contains($log[2], 'backup: off (demo'), 'the job resets first and makes no backup: ' . implode(' | ', $log));
check(!str_contains(file_get_contents($config['data_file']), 'visitor.example') && count($store->all()) === count($seed), 'the visitor booking is gone, the seed is in');
check(!is_file("$dir/operator.json") && !is_file("$dir/foglalo-limits.json") && !is_file("$dir/bookings.json.backup-2026-03-01"), 'sign-in state, counters and old backups are gone');
$store->book($policy, '2026-03-30 10:00', ['name' => 'Másik Vendég', 'email' => 'again@visitor.example'], [], $now);
[, $log] = (new Job($config))->run($now->modify('+3 hours'));
check($log[0] === 'demo: already done today' && str_contains(file_get_contents($config['data_file']), 'again@visitor.example'), 'a second run the same day leaves the data alone');
[, $log] = (new Job($config))->run($now->modify('+1 day'));
check(str_starts_with($log[0], 'demo: reset to ') && !str_contains(file_get_contents($config['data_file']), 'visitor.example'), 'the next day it resets again');

// A demo with outside-facing settings: the job refuses before touching anything
$before = file_get_contents($config['data_file']);
[$ok, $log] = (new Job(['feed_token' => str_repeat('a', 32)] + $config))->run($now->modify('+2 days'));
check(!$ok && count($log) === 1 && str_contains($log[0], 'feed_token') && file_get_contents($config['data_file']) === $before, 'the job refuses a demo with a feed token and changes nothing');

// Without demo the job has no demo action and keeps its backup
[, $log] = (new Job(['demo' => false, 'backup_days' => 7] + $config))->run($now);
check(!str_contains(implode("\n", $log), 'demo:') && str_contains($log[1], 'backup: written'), 'demo off: no demo action, backups work');

// Setup check lines: a notice for a clean demo, red for a bad one
$texts = Texts::load(__DIR__ . '/../src/texts');
$lines = Setup::lines(Setup::run($config, "$dir/config.json", $now), $texts['en']);
check(count(array_filter($lines, fn($l) => $l[0] === 'warn' && str_contains($l[1], 'Demo mode is on'))) === 1, 'a clean demo shows one notice line');
$bad = Setup::run(['feed_token' => str_repeat('a', 32)] + $config, "$dir/config.json", $now);
check(in_array(['red', 's10a_setup_bad', ['feed_token']], $bad, true), 'a demo with a feed token is red');
check(!str_contains(implode("\n", array_map(fn($l) => $l[1], Setup::lines($bad, $texts['hu']))), str_repeat('a', 32)), 'no secret value in the line');
check(!in_array(['red', 's6_smtp_missing', []], Setup::run($config, "$dir/config.json", $now), true), 'a demo is not red for having no smtp');
check(in_array(['red', 's6_smtp_missing', []], Setup::run(['demo' => false] + $config, "$dir/config.json", $now), true), 'the same settings without demo are');
check(array_keys($texts['hu']) === array_keys($texts['en']) && isset($texts['hu']['s10a_notice']), 'texts in both languages');
done();
