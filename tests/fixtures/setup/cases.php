<?php
declare(strict_types=1);
// Fixture settings for the setup check (S6): one correct set and one broken set per problem. Used by unit_s6, unit_s6_cli and
// http_s6. All values are invented. Requires tests/helper.php.

/**
 * A throwaway install: data folder, a web server whose folder is empty (the site), one whose folder is the data folder (a
 * mistake), one that answers 200 to every address (a host's own error page), a fixture calendar server, a fake SMTP server, a closed port. Cleaned up when the process ends.
 */
function setup_env(string $tag): array
{
    $dir = sys_get_temp_dir() . "/foglalo-$tag-" . bin2hex(random_bytes(4));
    foreach (['', '/data', '/site', '/mail', '/ro'] as $sub) mkdir($dir . $sub);
    file_put_contents("$dir/data/bookings.json", '[]');
    $env = ['dir' => $dir, 'smtp' => freePort(), 'cal' => freePort(), 'site' => freePort(), 'open' => freePort(), 'catchall' => freePort(), 'dead' => freePort()];
    $quiet = [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
    $procs = [startSmtp($env['smtp'], "$dir/mail")];
    $procs[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$env['cal']}", '-t', __DIR__ . '/../ical', __DIR__ . '/../ical/router.php'], $quiet, $pipes);
    $procs[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$env['site']}", '-t', "$dir/site"], $quiet, $pipes);
    $procs[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$env['open']}", '-t', "$dir/data"], $quiet, $pipes);
    $procs[] = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$env['catchall']}", '-t', "$dir/site", __DIR__ . '/catchall.php'], $quiet, $pipes);
    cleanupOnExit($procs, $dir);
    foreach (['smtp', 'cal', 'site', 'open', 'catchall'] as $k) for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $env[$k]); $i++) usleep(100000);
    return $env;
}

/** A correct set of settings: every check is green. The test writes job.json (see setup_job). */
function setup_good(array $env): array
{
    $example = json_decode(file_get_contents(__DIR__ . '/../../../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
    return [
        'data_file' => "{$env['dir']}/data/bookings.json",
        'base_url' => "http://127.0.0.1:{$env['site']}/",
        'operator_password_hash' => password_hash('correct horse battery staple', PASSWORD_DEFAULT),
        'feed_token' => str_repeat('0123456789abcdef', 3),
        'meeting_url' => 'https://meet.example.com/room-42',
        'busy_ical_url' => "http://127.0.0.1:{$env['cal']}/basic.ics",
        'smtp' => ['host' => '127.0.0.1', 'port' => $env['smtp'], 'encryption' => 'none', 'username' => 'booking@example.com',
            'password' => 'S3cretPass-Invented', 'from' => 'booking@example.com', 'from_name' => 'Foglaló'],
    ] + $example;
}

/** Writes (or removes, with null) the timed job's record, $secondsAgo before $now. */
function setup_job(array $config, DateTimeImmutable $now, ?int $secondsAgo): void
{
    $file = dirname($config['data_file']) . '/job.json';
    $secondsAgo === null ? @unlink($file) : file_put_contents($file, json_encode(['last_ok' => $now->getTimestamp() - $secondsAgo]));
}

/**
 * One broken set per problem: name => [settings to change (null removes the key), text key the check must report, its level,
 * seconds since the last good job run (default 120; null = never), other red keys this set must also give]. The check must
 * report that key at that level and no other red line.
 */
function setup_cases(array $env): array
{
    $c = fn(array $set, string $key, string $level = 'red', ?int $job = 120, array $alsoRed = []) => [$set, $key, $level, $job, $alsoRed];
    return [
        'no_password' => $c(['operator_password_hash' => ''], 's6_set_password'),
        'missing_name' => $c(['provider_name' => null], 's6_set_missing'),
        'bad_email' => $c(['owner_email' => 'not an address'], 's6_set_email'),
        'bad_timezone' => $c(['timezone' => 'Mars/Base'], 's6_set_timezone'),
        'range' => $c(['duration_minutes' => 3], 's6_set_range'),
        'times' => $c(['start_time' => '20:00', 'end_time' => '09:00'], 's6_set_times'),
        'weekdays' => $c(['weekdays' => [0, 8]], 's6_set_weekdays'),
        'feed_short' => $c(['feed_token' => 'abc'], 's6_feed_short'),
        'feed_off' => $c(['feed_token' => ''], 's6_feed_off', 'warn'),
        'meeting_bad' => $c(['meeting_url' => 'ftp://files.example.com/x'], 's6_meeting_bad'),
        'plain_http' => $c(['base_url' => "http://127.0.0.2:{$env['site']}/"], 's6_https'),
        'ical_scheme' => $c(['busy_ical_url' => 'webcal://calendar.example.com/x.ics'], 's6_ical_scheme'),
        'smtp_missing' => $c(['smtp' => null], 's6_smtp_missing'),
        'confirm_without_smtp' => $c(['confirm_by_email' => true, 'smtp' => null], 's6_confirm_no_smtp', 'warn', 120, ['s6_smtp_missing']),
        'smtp_key' => $c(['smtp' => ['host' => '', 'port' => 70000, 'encryption' => 'ssl', 'from' => 'booking@example.com']], 's6_smtp_key'),
        'smtp_plain' => $c(['smtp' => ['host' => 'mail.example.com', 'port' => 25, 'encryption' => 'none', 'from' => 'booking@example.com']], 's6_smtp_plain'),
        'smtp_down' => $c(['smtp' => ['port' => $env['dead']] + setup_good($env)['smtp']], 's6_smtp_fail'),
        'dir_not_writable' => $c(['data_file' => "{$env['dir']}/ro/bookings.json"], 's6_dir_bad'),
        'data_on_the_web' => $c(['base_url' => "http://127.0.0.1:{$env['open']}/"], 's6_web_open'),
        'catch_all_host' => $c(['base_url' => "http://127.0.0.1:{$env['catchall']}/"], 's6_web_catchall', 'skip'),
        'web_not_checked' => $c(['base_url' => "http://127.0.0.1:{$env['dead']}/"], 's6_web_skip', 'skip'),
        'ical_down' => $c(['busy_ical_url' => "http://127.0.0.1:{$env['dead']}/basic.ics"], 's6_ical_bad'),
        'ical_not_a_calendar' => $c(['busy_ical_url' => "http://127.0.0.1:{$env['cal']}/notical.txt"], 's6_ical_bad'),
        'ical_skipped_events' => $c(['busy_ical_url' => "http://127.0.0.1:{$env['cal']}/ignored.ics"], 's6_ical_skipped', 'warn'),
        'no_outside_calendar' => $c(['busy_ical_url' => ''], 's6_ical_none', 'skip'),
        'job_never' => $c([], 's6_job_never', 'red', null),
        'job_old' => $c([], 's6_job_old', 'red', 3600),
        'theme_problem' => $c(['theme' => ['nope' => 'x']], 's6_theme_problem', 'warn'),
        'texts_problem' => $c(['texts' => ['hu' => ['no_such_key' => 'x']]], 's6_texts_problem', 'warn'),
    ];
}

/** The settings of a case: the good set with the changes applied. */
function setup_apply(array $good, array $set): array
{
    foreach ($set as $k => $v) { if ($v === null) unset($good[$k]); else $good[$k] = $v; }
    return $good;
}
