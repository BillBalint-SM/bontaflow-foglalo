<?php
declare(strict_types=1);
require_once __DIR__ . '/Policy.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/BusyCalendar.php';
require_once __DIR__ . '/Demo.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/Notice.php';
require_once __DIR__ . '/Texts.php';

/**
 * The timed job (run by bin/job.php from cron): purge old bookings, a dated backup once a day, refresh the calendar copy.
 * Purge and backup run under the store's lock, the same one the pages take. A failing action does not stop the others.
 * With smtp set (S4b) it also sends failed mails again and the reminders.
 * Records the time of the last fully successful run in job.json next to the bookings file (read by the setup check, S6).
 */
final class Job
{
    public const RECORD = 'job.json';

    private bool $smtpDown = false; // a connection failure in this run: no more sending until the next run
    private array $claimed = [];    // taken out of the outbox, not yet sent or put back: lost if the process dies now
    private ?array $holding = null; // the claimed mail being sent or put back right now

    /** @param float $budget seconds the mail and reminder steps may each spend sending (S4b), so a slow server cannot stall cron */
    public function __construct(private array $config, private float $budget = 60.0) {}

    /** @return array{bool, string[]} all actions ok, one log line per action */
    public function run(DateTimeImmutable $now): array
    {
        $file = $this->config['data_file'];
        $store = new Store($file);
        $ok = true;
        $log = [];
        if ($bad = Demo::problems($this->config)) return [false, ['demo: FAILED demo mode may not have these settings: ' . implode(', ', $bad)]];
        $actions = Demo::on($this->config) ? ['demo' => fn() => Demo::reset($this->config, $store, $now)] : [];
        $actions += [
            'purge' => function () use ($store, $now) {
                $n = $store->purge(new Policy($this->config), $now, (int)($this->config['retention_days'] ?? 180));
                return "removed $n old booking(s)";
            },
            'backup' => fn() => $this->backup($store, $now),
            'refresh' => fn() => $this->refresh($now),
        ];
        if ($this->config['confirm_by_email'] ?? false) $actions['holds'] = fn() => 'released ' . $store->releaseExpired($now) . ' expired hold(s)';
        if (!empty($this->config['smtp'])) {
            register_shutdown_function(fn() => ($n = count(array_filter([$this->holding, ...$this->claimed]))) && error_log("foglalo: the job stopped with $n claimed mail(s) unsent; they are lost"));
            $actions['mail'] = fn() => $this->unsentLogged(fn() => $this->retryMail($store, $now));
            if (self::reminderHours($this->config) > 0) $actions['reminders'] = fn() => $this->unsentLogged(fn() => $this->remind($store, $now));
        }
        foreach ($actions as $name => $action) {
            try {
                $log[] = "$name: " . $action();
            } catch (Throwable $e) {
                $ok = false;
                $log[] = "$name: FAILED " . $e->getMessage();
            }
        }
        if ($ok) {
            try {
                $this->record($now);
            } catch (Throwable $e) {
                $ok = false;
                $log[] = 'record: FAILED ' . $e->getMessage();
            }
        }
        return [$ok, $log];
    }

    /** Unix time of the last fully successful run, or null when there was none. */
    public static function lastOk(string $dataFile): ?int
    {
        $path = dirname($dataFile) . '/' . self::RECORD;
        $json = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
        return is_array($json) && is_int($json['last_ok'] ?? null) ? $json['last_ok'] : null;
    }

    private function backup(Store $store, DateTimeImmutable $now): string
    {
        $keep = (int)($this->config['backup_days'] ?? 7);
        $file = $this->config['data_file'];
        if (Demo::on($this->config)) return 'off (demo: nothing to keep)';
        if ($keep < 1) return 'off (backup_days is 0)';
        if (!is_file($file)) return 'skipped (no bookings file yet)';
        $dest = $file . '.backup-' . $now->setTimezone(new DateTimeZone($this->config['timezone']))->format('Y-m-d');
        $done = is_file($dest);
        if (!$done) $store->backup($dest);
        $old = glob($file . '.backup-????-??-??') ?: [];
        rsort($old); // the date is in the name, so name order is date order
        foreach (array_slice($old, $keep) as $f) @unlink($f); // another job run may delete the same file at the same time
        return ($done ? 'already done today' : 'written ' . basename($dest)) . ', ' . min(count($old), $keep) . ' kept';
    }

    /** Total tries per mail, the first one included (setting mail_attempts, default 5). */
    public static function mailAttempts(array $config): int
    {
        return max(1, (int)($config['mail_attempts'] ?? 5));
    }

    private static function reminderHours(array $config): int
    {
        return max(0, (int)($config['reminder_hours'] ?? 0));
    }

    private function retryMail(Store $store, DateTimeImmutable $now): string
    {
        $mailer = new Mailer($this->config['smtp']);
        $max = self::mailAttempts($this->config);
        $this->claimed = $store->claimMail(new Policy($this->config), $now);
        [$sent, $later, $gaveUp, $left] = [0, 0, 0, 0];
        $until = microtime(true) + $this->budget;
        while ($m = array_shift($this->claimed)) {
            $this->holding = $m;
            if ($this->smtpDown || microtime(true) >= $until) {
                $store->requeueMail($m, $now, $max, false);
                $left++;
                continue;
            }
            try {
                $mailer->send($m['to'], $m['subject'], $m['text']);
                $this->holding = null;
                $sent++;
            } catch (Throwable $e) {
                $this->smtpDown = self::down($e);
                if ($store->requeueMail($m, $now, $max, true)) {
                    $gaveUp++;
                    error_log("foglalo: gave up on a '{$m['kind']}' mail after $max tries; last failure: " . $e->getMessage());
                } else {
                    $later++;
                }
            }
        }
        $this->holding = null;
        return "$sent sent, $later to try again, $gaveUp given up" . ($left ? ", $left left for the next run" : '');
    }

    private function remind(Store $store, DateTimeImmutable $now): string
    {
        if ($this->smtpDown) return 'skipped (the mail server cannot be reached)';
        $mailer = new Mailer($this->config['smtp']);
        $policy = new Policy($this->config);
        $max = self::mailAttempts($this->config);
        $strings = Texts::override(Texts::load(__DIR__ . '/texts'), $this->config['texts'] ?? null);
        [$sent, $queued] = [0, 0];
        $until = microtime(true) + $this->budget;
        // Marked as reminded when claimed; one not sent goes to the outbox (try 0 or 1), so it is still sent once.
        $this->claimed = array_map(function (array $booking) use ($policy, $strings, $now) {
            [$subject, $text] = Notice::reminder($this->config, $policy, $strings, $booking);
            return ['id' => $booking['id'], 'kind' => 'reminder', 'to' => $booking['email'], 'subject' => $subject, 'text' => $text, 'start' => $booking['start'], 'attempts' => 0, 'next' => $now->format('c')];
        }, $store->claimReminders($now, $policy, self::reminderHours($this->config)));
        while ($m = array_shift($this->claimed)) {
            $this->holding = $m;
            if ($this->smtpDown || microtime(true) >= $until) {
                $store->requeueMail($m, $now, $max, false);
                $queued++;
                continue;
            }
            try {
                $mailer->send($m['to'], $m['subject'], $m['text']);
                $this->holding = null;
                $sent++;
            } catch (Throwable $e) {
                $this->smtpDown = self::down($e);
                error_log('foglalo: reminder failed: ' . $e->getMessage());
                $queued += (int)!$store->requeueMail($m, $now, $max, true);
            }
        }
        $this->holding = null;
        return "$sent sent, $queued kept for another try";
    }

    /**
     * #33: when a step fails midway (the store cannot be locked or written to put a mail back), the mail in hand and
     * the claimed ones after it are logged one by one before the next step starts, then forgotten: nothing goes silently.
     */
    private function unsentLogged(callable $step): string
    {
        try {
            return $step();
        } catch (Throwable $e) {
            foreach (array_filter([$this->holding, ...$this->claimed]) as $m) {
                error_log("foglalo: lost a '{$m['kind']}' mail for the booking at " . ($m['start'] ?? '?') . ' (' . $e->getMessage() . ')');
            }
            [$this->holding, $this->claimed] = [null, []];
            throw $e;
        }
    }

    /** The server cannot be reached or stopped answering: every other send in this run would wait for the same timeout. */
    private static function down(Throwable $e): bool
    {
        return str_starts_with($e->getMessage(), 'SMTP connect failed') || str_starts_with($e->getMessage(), 'SMTP connection closed');
    }

    private function refresh(DateTimeImmutable $now): string
    {
        $c = $this->config;
        if (($c['busy_ical_url'] ?? '') === '') return 'skipped (no outside calendar)';
        $calendar = new BusyCalendar((string)$c['busy_ical_url'], dirname($c['data_file']) . '/busy_calendar.ics', new DateTimeZone($c['timezone']));
        if (!$calendar->refresh($now)) throw new RuntimeException('the calendar address could not be read; the old copy is kept');
        return 'calendar copy refreshed';
    }

    private function record(DateTimeImmutable $now): void
    {
        $path = dirname($this->config['data_file']) . '/' . self::RECORD;
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, json_encode(['last_ok' => $now->getTimestamp()])) === false || !chmod($tmp, 0600) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('cannot write ' . self::RECORD);
        }
    }
}
