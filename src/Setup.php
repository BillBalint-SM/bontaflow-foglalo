<?php
declare(strict_types=1);
require_once __DIR__ . '/BusyCalendar.php';
require_once __DIR__ . '/Demo.php';
require_once __DIR__ . '/Job.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/Texts.php';
require_once __DIR__ . '/Theme.php';

/**
 * The setup check (bin/setup.php and the operator page): runs every check and returns a list of
 * [level, text key, sprintf arguments]. Levels: ok, warn (worth fixing, does not fail), red (must fix), skip (could not
 * be checked, with the reason). Sentences live in src/texts/s6.php. Secrets (password, tokens, the iCal address) are
 * never put into an argument: only key names, lengths, host names and counts.
 * shortcut: a web server that answers 200 to any path (a catch-all) shows every data file as open; the operator then
 * checks the address by hand.
 */
final class Setup
{
    private const RANGES = [ // key => [min, max], whole numbers
        'duration_minutes' => [5, 480], 'slot_minutes' => [5, 480], 'buffer_minutes' => [0, 240], 'advance_minutes' => [0, 525600],
        'horizon_days' => [1, 365], 'reschedule_minutes' => [0, 525600], 'max_per_day' => [1, 100], 'max_per_week' => [1, 500],
        'retention_days' => [1, 3650], 'min_fill_seconds' => [0, 600], 'max_per_address_day' => [1, 1000],
    ];
    public const JOB_MAX_AGE = 900; // seconds: cron runs every 5 minutes

    /** @return list<array{string, string, array}> */
    public static function run(array $config, string $configPath, DateTimeImmutable $now): array
    {
        $out = [];
        foreach ([self::settings($config), self::folder($config), self::web($config, $configPath),
            self::demo($config), self::mail($config), self::calendar($config, $now), self::cron($config, $now), self::look($config)] as $part) array_push($out, ...$part);
        return $out;
    }

    public static function red(array $results): int
    {
        return count(array_filter($results, fn($r) => $r[0] === 'red'));
    }

    /** One plain sentence per result. @return list<array{string, string}> level, text */
    public static function lines(array $results, array $t): array
    {
        return array_map(fn($r) => [$r[0], vsprintf($t[$r[1]], $r[2])], $results);
    }

    /** The settings file path, the way the pages and the other commands find it. */
    public static function configPath(): string
    {
        return getenv('FOGLALO_CONFIG') ?: __DIR__ . '/../config.json';
    }

    /** Sends one test mail; null when sent, else the reason. */
    public static function testMail(array $config, string $to, array $t): ?string
    {
        try {
            (new Mailer($config['smtp'] ?? []))->send($to, $t['s6_mail_subject'], $t['s6_mail_body']);
            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }

    // ---- checks ----

    private static function settings(array $c): array
    {
        $r = [];
        $bad = function (string $key, mixed ...$args) use (&$r) { $r[] = ['red', $key, $args]; };
        foreach (['provider_name', 'base_url', 'owner_email', 'timezone', 'data_file'] as $key) {
            if (!is_string($c[$key] ?? null) || trim($c[$key]) === '') $bad('s6_set_missing', $key);
        }
        foreach (['owner_email'] as $key) if (is_string($c[$key] ?? null) && $c[$key] !== '' && !filter_var($c[$key], FILTER_VALIDATE_EMAIL)) $bad('s6_set_email', $key);
        if (is_string($c['timezone'] ?? null) && $c['timezone'] !== '' && !in_array($c['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) $bad('s6_set_timezone');
        foreach (self::RANGES as $key => [$min, $max]) {
            if (isset($c[$key]) && (!is_int($c[$key]) || $c[$key] < $min || $c[$key] > $max)) $bad('s6_set_range', $key, $min, $max);
            elseif (!isset($c[$key]) && in_array($key, ['duration_minutes', 'slot_minutes', 'horizon_days'], true)) $bad('s6_set_missing', $key);
        }
        $time = fn($v) => is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) === 1;
        if (!$time($c['start_time'] ?? null) || !$time($c['end_time'] ?? null) || $c['start_time'] >= $c['end_time']) $bad('s6_set_times');
        $days = $c['weekdays'] ?? null;
        if (!is_array($days) || !$days || array_filter($days, fn($d) => !is_int($d) || $d < 1 || $d > 7)) $bad('s6_set_weekdays');
        $hash = $c['operator_password_hash'] ?? '';
        if (!is_string($hash) || $hash === '') $r[] = ['red', 's6_set_password', []];
        $token = $c['feed_token'] ?? '';
        if (!is_string($token) || $token === '') $r[] = ['warn', 's6_feed_off', []];
        elseif (strlen($token) < 32) $bad('s6_feed_short', strlen($token));
        $meeting = $c['meeting_url'] ?? '';
        if ($meeting !== '' && (!is_string($meeting) || !preg_match('#^https?://[^\s/]+#i', $meeting))) $bad('s6_meeting_bad');
        $base = $c['base_url'] ?? '';
        if (is_string($base) && $base !== '' && !self::secure($base)) $bad('s6_https');
        $url = $c['busy_ical_url'] ?? '';
        if ($url !== '' && (!is_string($url) || !preg_match('#^https?://[^\s/]+#i', $url))) $bad('s6_ical_scheme');
        $smtp = $c['smtp'] ?? null;
        if ((!is_array($smtp) || !$smtp) && !empty($c['confirm_by_email'])) $r[] = ['warn', 's6_confirm_no_smtp', []];
        if (!is_array($smtp) || !$smtp) {
            if (!Demo::on($c)) $bad('s6_smtp_missing'); // a demo sends no mail on purpose
        } else {
            foreach (['host', 'encryption', 'from'] as $key) if (!is_string($smtp[$key] ?? null) || $smtp[$key] === '') $bad('s6_smtp_key', "smtp.$key");
            if (!is_int($smtp['port'] ?? null) || $smtp['port'] < 1 || $smtp['port'] > 65535) $bad('s6_smtp_key', 'smtp.port');
            if (!in_array($smtp['encryption'] ?? null, ['ssl', 'starttls', 'none'], true)) $bad('s6_smtp_key', 'smtp.encryption');
            elseif ($smtp['encryption'] === 'none' && !in_array($smtp['host'] ?? '', ['127.0.0.1', 'localhost', '::1'], true)) $bad('s6_smtp_plain');
            if (is_string($smtp['from'] ?? null) && !filter_var($smtp['from'], FILTER_VALIDATE_EMAIL)) $bad('s6_smtp_key', 'smtp.from');
        }
        return $r ?: [['ok', 's6_settings_ok', []]];
    }

    private static function folder(array $c): array
    {
        if (!is_string($c['data_file'] ?? null) || $c['data_file'] === '') return [];
        $dir = dirname($c['data_file']);
        if (!is_dir($dir) || !is_writable($dir) || (is_file($c['data_file']) && !is_writable($c['data_file']))) return [['red', 's6_dir_bad', [$dir]]];
        $public = realpath(__DIR__ . '/../public');
        if ($public !== false && str_starts_with(realpath($dir) . '/', $public . '/')) return [['red', 's6_dir_public', [$dir]]];
        return [['ok', 's6_dir_ok', [$dir]]];
    }

    /** An HTTP request for the data and settings files must fail. */
    private static function web(array $c, string $configPath): array
    {
        $base = $c['base_url'] ?? '';
        if (!is_string($base) || !preg_match('#^https?://#i', $base)) return [];
        $base = rtrim($base, '/') . '/';
        $host = parse_url($base, PHP_URL_HOST);
        if (self::status($base) === 0) return [['skip', 's6_web_skip', [$host]]];
        // A host whose error page answers 200 to any address cannot be checked by name: say so instead of a false alarm.
        if (self::status($base . 'foglalo-check-' . bin2hex(random_bytes(6)) . '.json') === 200) return [['skip', 's6_web_catchall', [$base . rawurlencode(basename((string)($c['data_file'] ?? '')) ?: 'bookings.json')]]];
        $names = array_unique(array_filter([basename((string)($c['data_file'] ?? '')), basename($configPath), 'config.json', 'operator.json', 'job.json', 'busy_calendar.ics']));
        $open = array_filter($names, fn($n) => self::status($base . rawurlencode($n)) === 200);
        return $open ? array_map(fn($n) => ['red', 's6_web_open', [$n]], array_values($open)) : [['ok', 's6_web_ok', []]];
    }

    /** S10a: demo mode on is a notice; a demo with settings that would send or read outside is red. */
    private static function demo(array $c): array
    {
        if (!Demo::on($c)) return [];
        $bad = Demo::problems($c);
        return $bad ? [['red', 's10a_setup_bad', [implode(', ', $bad)]]] : [['warn', 's10a_setup_on', []]];
    }

    private static function mail(array $c): array
    {
        $smtp = $c['smtp'] ?? null;
        if (!is_array($smtp) || !$smtp) return [];
        try {
            new Mailer($smtp);
        } catch (RuntimeException) {
            return []; // the settings check already said what is wrong
        }
        $error = self::smtpLogin($smtp);
        return [$error === null ? ['ok', 's6_smtp_ok', [$smtp['host']]] : ['red', 's6_smtp_fail', [$smtp['host'], $error]]];
    }

    private static function calendar(array $c, DateTimeImmutable $now): array
    {
        $url = $c['busy_ical_url'] ?? '';
        if ($url === '') return [['skip', 's6_ical_none', []]];
        if (!is_string($url) || !preg_match('#^https?://#i', $url) || !is_string($c['timezone'] ?? null) || !in_array($c['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) return [];
        $host = parse_url($url, PHP_URL_HOST) ?: '?';
        // A throwaway copy, so a check never touches the real one (a page view must not change data).
        $tmp = sys_get_temp_dir() . '/foglalo-setup-' . bin2hex(random_bytes(4));
        mkdir($tmp, 0700);
        try {
            $zone = new DateTimeZone($c['timezone']);
            $cal = new BusyCalendar($url, "$tmp/copy.ics", $zone);
            if (!$cal->refresh($now)) return [['red', 's6_ical_bad', [$host]]];
            $days = (int)($c['horizon_days'] ?? 30);
            $busy = count(BusyCalendar::expand((string)file_get_contents("$tmp/copy.ics"), $zone, $now, $now->modify("+$days days")));
            $out = [['ok', 's6_ical_ok', [$host, $busy, $days]]];
            $meta = $cal->meta();
            if (($meta['skipped'] ?? 0) > 0) {
                $why = implode('; ', array_map(fn($k, $n) => "$k ×$n", array_keys($meta['reasons'] ?? []), $meta['reasons'] ?? []));
                $out[] = ['warn', 's6_ical_skipped', [(int)$meta['skipped'], $why]];
            }
            return $out;
        } finally {
            foreach (glob("$tmp/*") ?: [] as $f) unlink($f);
            rmdir($tmp);
        }
    }

    private static function cron(array $c, DateTimeImmutable $now): array
    {
        if (!is_string($c['data_file'] ?? null) || $c['data_file'] === '') return [];
        $last = Job::lastOk($c['data_file']);
        if ($last === null) return [['red', 's6_job_never', []]];
        $age = $now->getTimestamp() - $last;
        return $age > self::JOB_MAX_AGE ? [['red', 's6_job_old', [intdiv($age, 60)]]] : [['ok', 's6_job_ok', [max(0, intdiv($age, 60))]]];
    }

    private static function look(array $c): array
    {
        $out = [];
        foreach (Theme::problems($c) as $p) $out[] = ['warn', 's6_theme_problem', [$p]];
        foreach (Texts::problems(Texts::load(__DIR__ . '/texts'), $c['texts'] ?? null) as $p) $out[] = ['warn', 's6_texts_problem', [$p]];
        return $out;
    }

    // ---- helpers ----

    /** https, or plain http only to this machine (local tests and development). */
    private static function secure(string $url): bool
    {
        return preg_match('#^https://[^\s/]+#i', $url) === 1 || in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true) && str_starts_with(strtolower($url), 'http://');
    }

    /** HTTP status of a GET (no redirects), 0 when there is no answer. */
    private static function status(string $url): int
    {
        $context = stream_context_create(['http' => ['timeout' => 5, 'follow_location' => 0, 'ignore_errors' => true],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        if (@file_get_contents($url, false, $context, 0, 1) === false && empty($http_response_header)) return 0;
        return preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0] ?? '', $m) === 1 ? (int)$m[1] : 0;
    }

    /** Connects and signs in, then quits; null when it worked, else a short reason. Sends no mail. */
    private static function smtpLogin(array $s): ?string
    {
        $tls = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $s['host']]]);
        $c = @stream_socket_client(($s['encryption'] === 'ssl' ? 'ssl' : 'tcp') . "://{$s['host']}:{$s['port']}", $errno, $error, 15, STREAM_CLIENT_CONNECT, $tls);
        if (!$c) return "connect failed: $error";
        stream_set_timeout($c, 15);
        $talk = function (?string $line, int $code) use ($c) {
            if ($line !== null) fwrite($c, "$line\r\n");
            do {
                $reply = fgets($c, 1024);
                if ($reply === false) throw new RuntimeException('connection closed');
            } while (isset($reply[3]) && $reply[3] === '-');
            if ((int)substr($reply, 0, 3) !== $code) throw new RuntimeException('server said: ' . trim($reply));
        };
        try {
            $talk(null, 220);
            $talk('EHLO foglalo.local', 250);
            if ($s['encryption'] === 'starttls') {
                $talk('STARTTLS', 220);
                if (!stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('STARTTLS failed');
                $talk('EHLO foglalo.local', 250);
            }
            if (!empty($s['username'])) {
                $talk('AUTH LOGIN', 334);
                $talk(base64_encode($s['username']), 334);
                $talk(base64_encode($s['password'] ?? ''), 235);
            }
            $talk('QUIT', 221);
            return null;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        } finally {
            fclose($c);
        }
    }
}
