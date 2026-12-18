<?php
declare(strict_types=1);

/** The chosen time is no longer free (maps to HTTP 409). */
final class Taken extends DomainException {}

/** The booking starts too soon to be moved; cancelling still works. */
final class TooLate extends DomainException {}

/**
 * Bookings in one JSON file. Every change runs under one exclusive lock, so the free-time check and the write
 * cannot interleave (two parallel requests give one booking).
 * shortcut: one JSON file, fine for one provider and a few bookings a week; move to a database for many providers.
 */
final class Store
{
    public function __construct(private string $path) {}

    public function all(): array
    {
        return is_file($this->path) ? json_decode(file_get_contents($this->path), true, 512, JSON_THROW_ON_ERROR) : [];
    }

    /** The booking with this id; OutOfBoundsException when there is none. A block id is not a booking: visitor routes answer 404. */
    public function get(string $id, ?DateTimeImmutable $now = null): array
    {
        $rows = $this->all();
        $row = $rows[$this->find($rows, $id)];
        if (isset($row['block']) || ($now !== null && Policy::expired($row, $now))) throw new OutOfBoundsException('Booking not found.');
        return $row;
    }

    /**
     * Saves a booking and returns its id, which is also the secret of the manage link. With $holdMinutes (S3) the
     * booking is held until confirm() and counts as busy and against the caps meanwhile; it is ignored once expired.
     */
    public function book(Policy $policy, string $start, array $customer, ?array $busy, DateTimeImmutable $now, string $lang = 'hu', ?int $holdMinutes = null): string
    {
        $customer = self::customer($customer);
        return $this->locked(function (array &$rows) use ($policy, $start, $customer, $busy, $now, $lang, $holdMinutes) {
            if (!$policy->allowed($start, $busy, $now, $rows)) throw new Taken('Time not available.');
            $id = bin2hex(random_bytes(16));
            $rows[] = ['id' => $id, 'start' => $start, 'name' => $customer['name'], 'email' => $customer['email'], 'lang' => $lang, 'created' => $now->format('c')]
                + ($holdMinutes === null ? [] : ['state' => 'held', 'expires' => $now->modify("+$holdMinutes minutes")->format('c')]);
            return $id;
        });
    }

    public function reschedule(Policy $policy, string $id, string $start, ?array $busy, DateTimeImmutable $now): void
    {
        $this->locked(function (array &$rows) use ($policy, $id, $start, $busy, $now) {
            $i = $this->find($rows, $id);
            if (!$policy->canReschedule($rows[$i]['start'], $now)) throw new TooLate('Too close to the start to move.');
            if (!$policy->allowed($start, $busy, $now, $rows, $id)) throw new Taken('Time not available.');
            $rows[$i]['start'] = $start;
            unset($rows[$i]['outbox'], $rows[$i]['reminded']); // pending mails name the old time; the new "moved" mail and a new reminder replace them
        });
    }

    /** Blocks a local time range on one day ('Y-m-d H:i'); it counts as busy, never against the caps. Returns its id. */
    public function block(Policy $policy, string $start, string $end, string $note): string
    {
        $note = trim(preg_replace('/[\p{Cc}]/u', ' ', $note));
        if (mb_strlen($note) > 200) throw new InvalidArgumentException('Note too long.');
        try {
            if ($policy->local($end) <= $policy->local($start) || substr($start, 0, 10) !== substr($end, 0, 10)) throw new InvalidArgumentException('Invalid range.');
        } catch (RuntimeException) {
            throw new InvalidArgumentException('Invalid time.');
        }
        return $this->locked(function (array &$rows) use ($start, $end, $note) {
            $id = bin2hex(random_bytes(16));
            $rows[] = ['id' => $id, 'block' => true, 'start' => $start, 'end' => $end, 'note' => $note];
            return $id;
        });
    }

    /** Confirms a held booking; true when it changed, false when it was already confirmed. An expired hold is not found. */
    public function confirm(string $id, DateTimeImmutable $now): bool
    {
        return $this->locked(function (array &$rows) use ($id, $now) {
            $i = $this->find($rows, $id);
            if (isset($rows[$i]['block']) || Policy::expired($rows[$i], $now)) throw new OutOfBoundsException('Booking not found.');
            if (($rows[$i]['state'] ?? 'confirmed') === 'confirmed') return false;
            $rows[$i]['state'] = 'confirmed';
            unset($rows[$i]['expires']);
            return true;
        });
    }

    /** Minutes to wait before the next try of a mail that has failed $attempts times: 5, 15, 45, 135 ... */
    public static function backoff(int $attempts): int
    {
        return 5 * 3 ** max(0, $attempts - 1);
    }

    /** S4b: keeps a mail that failed once (visitor or owner) with its booking; false when the booking is gone or $max leaves no retry. */
    public function queue(string $id, array $mail, DateTimeImmutable $now, int $max): bool
    {
        if ($max < 2) return false;
        return $this->locked(function (array &$rows) use ($id, $mail, $now) {
            $i = $this->find($rows, $id);
            if (isset($rows[$i]['block'])) return false;
            $rows[$i]['outbox'][] = ['attempts' => 1, 'next' => $now->modify('+' . self::backoff(1) . ' minutes')->format('c'), 'start' => $mail['start'] ?? $rows[$i]['start']] + $mail;
            return true;
        });
    }

    /**
     * S4b: takes the queued mails that are due out of the outbox, so a second job run cannot send them too; the caller
     * puts back the ones that were not sent (requeueMail). Mails that no longer make sense are dropped: the booking is
     * past, or an expired hold, or a hold mail for a booking that is confirmed now, or any other mail for one still held.
     * @return list<array> the mails with the booking id as 'id'
     */
    public function claimMail(Policy $policy, DateTimeImmutable $now): array
    {
        return $this->locked(function (array &$rows) use ($policy, $now) {
            $due = [];
            foreach ($rows as &$row) {
                if (empty($row['outbox'])) continue;
                $dead = isset($row['block']) || Policy::expired($row, $now) || $policy->local($row['start']) <= $now;
                $held = ($row['state'] ?? 'confirmed') === 'held';
                $keep = [];
                foreach ($row['outbox'] as $m) {
                    if ($dead || ($m['kind'] === 'hold') !== $held || self::moved($m, $row)) continue;
                    if (new DateTimeImmutable($m['next']) > $now) $keep[] = $m;
                    else $due[] = ['id' => $row['id']] + $m;
                }
                if ($keep) $row['outbox'] = $keep;
                else unset($row['outbox']);
            }
            unset($row);
            return $due;
        });
    }

    /**
     * S4b: puts a claimed mail back. $tried: it was sent and failed, so the try counts and the next one waits the backoff;
     * after $max tries it is dropped instead (true then). Not tried: back as it was, due again on the next run.
     * A booking that is gone meanwhile (cancelled) takes its mail with it.
     */
    public function requeueMail(array $mail, DateTimeImmutable $now, int $max, bool $tried): bool
    {
        $id = $mail['id'];
        unset($mail['id']);
        if ($tried && ++$mail['attempts'] >= $max) return true;
        if ($tried) $mail['next'] = $now->modify('+' . self::backoff($mail['attempts']) . ' minutes')->format('c');
        $this->locked(function (array &$rows) use ($id, $mail) {
            foreach ($rows as &$row) if (hash_equals($row['id'], $id) && !isset($row['block']) && !self::moved($mail, $row)) $row['outbox'][] = $mail;
            unset($row);
        });
        return false;
    }

    /** #33: a mail written for another start than the booking has now names a wrong time; it is dropped, with a log line. */
    private static function moved(array $mail, array $row): bool
    {
        if (!isset($mail['start']) || $mail['start'] === $row['start']) return false;
        error_log("foglalo: dropped a '{$mail['kind']}' mail written for {$mail['start']}: the booking moved to {$row['start']}");
        return true;
    }

    /**
     * S4b: confirmed bookings that start within $hours and have not had their reminder; each is marked (once per booking,
     * also when the send fails: the failed mail goes to the outbox). A booking made inside that window was just
     * confirmed to the visitor, so it gets none. @return list<array>
     */
    public function claimReminders(DateTimeImmutable $now, Policy $policy, int $hours): array
    {
        return $this->locked(function (array &$rows) use ($now, $policy, $hours) {
            $due = [];
            foreach ($rows as &$row) {
                if (isset($row['block']) || isset($row['reminded']) || ($row['state'] ?? 'confirmed') === 'held') continue;
                $start = $policy->local($row['start']);
                if ($start <= $now || $start > $now->modify("+$hours hours")) continue;
                if (isset($row['created']) && new DateTimeImmutable($row['created']) > $start->modify("-$hours hours")) continue;
                $row['reminded'] = $now->format('c');
                $due[] = $row;
            }
            unset($row);
            return $due;
        });
    }

    /** Deletes expired holds; returns how many. */
    public function releaseExpired(DateTimeImmutable $now): int
    {
        return $this->locked(function (array &$rows) use ($now) {
            $keep = array_values(array_filter($rows, fn($row) => !Policy::expired($row, $now)));
            $gone = count($rows) - count($keep);
            $rows = $keep;
            return $gone;
        });
    }

    /** Cancel deletes the booking, so it frees its day and week at once. */
    public function cancel(string $id): void
    {
        $this->locked(function (array &$rows) use ($id) { array_splice($rows, $this->find($rows, $id), 1); });
    }

    /** Deletes bookings that ended more than $days ago; returns how many. */
    public function purge(Policy $policy, DateTimeImmutable $now, int $days): int
    {
        return $this->locked(function (array &$rows) use ($policy, $now, $days) {
            $limit = $now->modify("-$days days");
            $keep = array_values(array_filter($rows, fn($row) => isset($row['block']) ? $policy->local($row['end']) >= $limit
                : $policy->local($row['start'])->modify("+{$policy->rules['duration_minutes']} minutes") >= $limit));
            $gone = count($rows) - count($keep);
            $rows = $keep;
            return $gone;
        });
    }

    /** S10a (demo): replaces every row, under the lock. */
    public function reset(array $rows): void
    {
        $this->locked(function (array &$all) use ($rows) { $all = $rows; });
    }

    /** Writes a copy of the bookings (blocks included) to $dest under the lock, atomically, mode 0600. */
    public function backup(string $dest): void
    {
        $this->locked(function (array &$rows) use ($dest) {
            $tmp = $dest . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false
                || !chmod($tmp, 0600) || !rename($tmp, $dest)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot write the backup.');
            }
        });
    }

    /** Trust boundary: trimmed name without control characters, at most 200 characters; a valid email of at most 254. */
    private static function customer(array $customer): array
    {
        $name = $customer['name'] ?? null;
        $email = $customer['email'] ?? null;
        if (!is_string($name) || !is_string($email)) throw new InvalidArgumentException('Missing name or email.');
        $name = trim($name);
        $email = trim($email);
        // No links in a name: it is repeated in the owner's mail, which must not carry someone's advert.
        if ($name === '' || mb_strlen($name) > 200 || preg_match('/[\p{Cc}]|:\/\/|www\./iu', $name) !== 0) throw new InvalidArgumentException('Invalid name.');
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Invalid email.');
        return ['name' => $name, 'email' => $email];
    }

    private function find(array $rows, string $id): int
    {
        foreach ($rows as $i => $row) if (hash_equals($row['id'], $id)) return $i;
        throw new OutOfBoundsException('Booking not found.');
    }

    /** Runs $change under the lock; writes through a temp file and rename, so a crash never leaves half a file. */
    private function locked(callable $change): mixed
    {
        $lock = fopen($this->path . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock bookings.');
        try {
            $rows = $this->all();
            $result = $change($rows);
            $tmp = $this->path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) === false
                || !chmod($tmp, 0600) || !rename($tmp, $this->path)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot save bookings.');
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
