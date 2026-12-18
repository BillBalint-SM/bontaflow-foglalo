<?php
declare(strict_types=1);

/**
 * Keeps simple bots out without a third party: a hidden trap field, a signed form stamp (too fast or too old is refused,
 * the form comes back with the input kept) and a daily limit per network address and per email address.
 * shortcut: stops scripted bots, not a person or a replayed stamp; holding a slot until the email is confirmed is the
 * stronger fix (the `confirm_by_email` setting).
 */
final class Guard
{
    private string $key;

    /** $dir holds the key and the daily counters; keep it outside the web root, next to the bookings file. */
    public function __construct(private string $dir, private int $minSeconds = 3, private int $maxSeconds = 7200, private int $perDay = 3)
    {
        $file = "$dir/foglalo.key";
        if (!is_file($file)) {
            $tmp = "$file." . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, bin2hex(random_bytes(32))) === false || !chmod($tmp, 0600) || !rename($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException('Cannot create the form key.');
            }
        }
        $this->key = trim((string)file_get_contents($file));
        if (strlen($this->key) < 64) throw new RuntimeException('Form key is broken.');
    }

    public function stamp(DateTimeImmutable $now): string
    {
        $t = (string)$now->getTimestamp();
        return $t . '.' . hash_hmac('sha256', "stamp|$t", $this->key);
    }

    /** 'ok', 'fast', 'old' or 'bad'. */
    public function check(mixed $stamp, DateTimeImmutable $now): string
    {
        if (!is_string($stamp) || !preg_match('/^(\d{1,12})\.([0-9a-f]{64})$/', $stamp, $m)
            || !hash_equals(hash_hmac('sha256', "stamp|$m[1]", $this->key), $m[2])) return 'bad';
        $age = $now->getTimestamp() - (int)$m[1];
        return $age < $this->minSeconds ? 'fast' : ($age > $this->maxSeconds ? 'old' : 'ok');
    }

    public static function trapped(array $post): bool
    {
        return ($post['website'] ?? '') !== '';
    }

    /** True while both the address and the email have sent fewer than the daily limit today. */
    public function allowed(string $ip, string $email, DateTimeImmutable $now): bool
    {
        $counts = $this->counts($now);
        foreach ($this->keys($ip, $email) as $k) if (($counts[$k] ?? 0) >= $this->perDay) return false;
        return true;
    }

    /** Counts one booking or move for the address and the email; cancelling never gives it back. */
    public function count(string $ip, string $email, DateTimeImmutable $now): void
    {
        $file = "$this->dir/foglalo-limits.json";
        $lock = fopen("$file.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock the limits.');
        try {
            $counts = $this->counts($now);
            foreach ($this->keys($ip, $email) as $k) $counts[$k] = ($counts[$k] ?? 0) + 1;
            $tmp = "$file." . bin2hex(random_bytes(4));
            file_put_contents($tmp, json_encode(['day' => $this->day($now), 'counts' => $counts]));
            chmod($tmp, 0600);
            rename($tmp, $file);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Today's counters only; yesterday's are dropped. Keys are keyed hashes, so the file holds no address. */
    private function counts(DateTimeImmutable $now): array
    {
        $file = "$this->dir/foglalo-limits.json";
        $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        return is_array($data) && ($data['day'] ?? '') === $this->day($now) ? $data['counts'] : [];
    }

    private function keys(string $ip, string $email): array
    {
        return [hash_hmac('sha256', "ip|$ip", $this->key), hash_hmac('sha256', 'mail|' . strtolower(trim($email)), $this->key)];
    }

    private function day(DateTimeImmutable $now): string
    {
        return $now->format('Y-m-d');
    }
}
