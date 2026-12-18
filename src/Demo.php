<?php
declare(strict_types=1);
require_once __DIR__ . '/Policy.php';
require_once __DIR__ . '/Store.php';

/**
 * Demo mode (S10a): the `demo` setting turns a Foglaló into a public try-out with invented data. It sends no mail, may
 * not read or publish anything outside (no smtp, feed_token or busy_ical_url), shows a notice on every page, and the
 * timed job puts a fixed set of invented bookings back once a day, wiping everything visitors entered.
 */
final class Demo
{
    public const RECORD = 'demo.json'; // next to the bookings file: {"reset": "Y-m-d"} of the last reset
    private const NAMES = [['Minta Anna', 'anna@example.com', 'hu'], ['Példa Béla', 'bela@example.com', 'en'], ['Teszt Cecília', 'cecilia@example.com', 'hu'],
        ['Próba Dénes', 'denes@example.com', 'en'], ['Kamu Emese', 'emese@example.com', 'hu']];

    public static function on(array $config): bool
    {
        return ($config['demo'] ?? false) === true;
    }

    /** Settings a demo must not have, because they would send or read something outside. @return list<string> key names */
    public static function problems(array $config): array
    {
        if (!self::on($config)) return [];
        return array_values(array_filter(['smtp', 'feed_token', 'busy_ical_url'], fn($k) => !empty($config[$k])));
    }

    /** Invented bookings on the next few bookable days, plus one block as the "busy calendar". */
    public static function seed(Policy $policy, DateTimeImmutable $now): array
    {
        $rows = [];
        $zone = new DateTimeZone($policy->rules['timezone']);
        $day = $now->setTimezone($zone)->setTime(0, 0);
        $blocked = false;
        for ($i = 0; $i < 21 && count($rows) < 6; $i++, $day = $day->modify('+1 day')) {
            $slots = $policy->slots($day->format('Y-m-d'), [], $now, $rows);
            if (count($slots) < 4) continue;
            if (count($rows) === 2 && !$blocked) { // the second bookable day has a block
                $rows[] = ['id' => bin2hex(random_bytes(16)), 'block' => true, 'start' => $day->format('Y-m-d') . ' 12:00', 'end' => $day->format('Y-m-d') . ' 13:00', 'note' => 'Demo'];
                $blocked = true;
                continue;
            }
            [$name, $email, $lang] = self::NAMES[count($rows) % count(self::NAMES)];
            $rows[] = ['id' => bin2hex(random_bytes(16)), 'start' => $day->format('Y-m-d') . ' ' . $slots[intdiv(count($slots), 3)], 'name' => $name,
                'email' => $email, 'lang' => $lang, 'created' => $now->format('c')];
        }
        return $rows;
    }

    /**
     * Once per local day: replaces every booking with the seed and removes what else visitors or the operator caused
     * (sign-in state, the anti-spam counters, backup copies). @return string one log line
     */
    public static function reset(array $config, Store $store, DateTimeImmutable $now): string
    {
        $policy = new Policy($config);
        $dir = dirname($config['data_file']);
        $today = $now->setTimezone(new DateTimeZone($config['timezone']))->format('Y-m-d');
        $path = "$dir/" . self::RECORD;
        $last = is_file($path) ? (json_decode((string)file_get_contents($path), true)['reset'] ?? null) : null;
        if ($last === $today) return 'already done today';
        $rows = self::seed($policy, $now);
        $store->reset($rows);
        foreach (['operator.json', 'foglalo-limits.json'] as $f) @unlink("$dir/$f");
        foreach (glob($config['data_file'] . '.backup-*') ?: [] as $f) @unlink($f);
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode(['reset' => $today])) === false || !chmod($tmp, 0600) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('cannot write ' . self::RECORD);
        }
        return 'reset to ' . count($rows) . ' invented row(s)';
    }
}
