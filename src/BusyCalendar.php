<?php
declare(strict_types=1);

/**
 * Busy times from any calendar's secret iCal address (RFC 5545 subset, written from the RFC).
 * Fails closed: periods() answers null when there is no copy or the copy is older than the maximum age.
 * shortcut: WKST is always Monday and RRULE parts beyond FREQ/INTERVAL/COUNT/UNTIL/BYDAY/BYMONTHDAY(monthly) skip the
 * event with a log line; extend expand() when a real calendar needs more.
 */
final class BusyCalendar
{
    private const DAYS = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];
    private const MAX_BYTES = 8_000_000;

    /** Windows names Outlook sends in TZID, mapped to IANA names. */
    private const WINDOWS = [
        'UTC' => 'UTC', 'GMT Standard Time' => 'Europe/London', 'Greenwich Standard Time' => 'Atlantic/Reykjavik',
        'W. Europe Standard Time' => 'Europe/Berlin', 'Central Europe Standard Time' => 'Europe/Budapest',
        'Central European Standard Time' => 'Europe/Warsaw', 'Romance Standard Time' => 'Europe/Paris',
        'E. Europe Standard Time' => 'Europe/Chisinau', 'FLE Standard Time' => 'Europe/Kiev', 'GTB Standard Time' => 'Europe/Bucharest',
        'Turkey Standard Time' => 'Europe/Istanbul', 'Russian Standard Time' => 'Europe/Moscow',
        'Eastern Standard Time' => 'America/New_York', 'Central Standard Time' => 'America/Chicago',
        'Mountain Standard Time' => 'America/Denver', 'US Mountain Standard Time' => 'America/Phoenix',
        'Pacific Standard Time' => 'America/Los_Angeles', 'Alaskan Standard Time' => 'America/Anchorage',
        'Hawaiian Standard Time' => 'Pacific/Honolulu', 'Atlantic Standard Time' => 'America/Halifax',
        'Canada Central Standard Time' => 'America/Regina', 'Central America Standard Time' => 'America/Guatemala',
        'Mexico Standard Time' => 'America/Mexico_City', 'SA Pacific Standard Time' => 'America/Bogota',
        'E. South America Standard Time' => 'America/Sao_Paulo', 'Argentina Standard Time' => 'America/Argentina/Buenos_Aires',
        'South Africa Standard Time' => 'Africa/Johannesburg', 'West Africa Standard Time' => 'Africa/Lagos',
        'Egypt Standard Time' => 'Africa/Cairo', 'Israel Standard Time' => 'Asia/Jerusalem', 'Arab Standard Time' => 'Asia/Riyadh',
        'Arabian Standard Time' => 'Asia/Dubai', 'Pakistan Standard Time' => 'Asia/Karachi', 'India Standard Time' => 'Asia/Kolkata',
        'SE Asia Standard Time' => 'Asia/Bangkok', 'China Standard Time' => 'Asia/Shanghai', 'Singapore Standard Time' => 'Asia/Singapore',
        'Tokyo Standard Time' => 'Asia/Tokyo', 'Korea Standard Time' => 'Asia/Seoul', 'W. Australia Standard Time' => 'Australia/Perth',
        'Cen. Australia Standard Time' => 'Australia/Adelaide', 'AUS Eastern Standard Time' => 'Australia/Sydney',
        'New Zealand Standard Time' => 'Pacific/Auckland',
    ];

    public function __construct(private string $url, private string $cacheFile, private DateTimeZone $zone,
        private int $refreshMinutes = 5, private int $maxAgeMinutes = 30, private int $timeoutSeconds = 10) {}

    /** Busy periods [['start' => ISO, 'end' => ISO]] overlapping $from..$to; null when the calendar is unavailable. */
    public function periods(DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $now): ?array
    {
        $age = is_file($this->cacheFile) ? $now->getTimestamp() - filemtime($this->cacheFile) : null;
        $tried = $this->meta()['attempt'] ?? null;
        // One fetch attempt a minute at most, so a silent address does not make every page wait for the timeout.
        if (($age === null || $age >= $this->refreshMinutes * 60) && ($tried === null || $now->getTimestamp() - $tried >= 60 || $tried > $now->getTimestamp())) {
            if ($this->refresh($now)) $age = 0;
        }
        if ($age === null || $age > $this->maxAgeMinutes * 60) return null;
        try {
            return self::expand(file_get_contents($this->cacheFile), $this->zone, $from, $to);
        } catch (Throwable $e) {
            error_log('foglalo: busy calendar copy unreadable: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * What the last fetch left next to the copy: 'attempt' (Unix time of the last try, success or failure), and from
     * the last good copy 'skipped' (events it could not read) and 'reasons' (reason => count, no event details).
     */
    public function meta(): array
    {
        $json = is_file($this->cacheFile . '.json') ? json_decode((string)file_get_contents($this->cacheFile . '.json'), true) : null;
        return is_array($json) ? $json : [];
    }

    /** Fetches the address and replaces the copy; a failure keeps the old copy. */
    public function refresh(?DateTimeImmutable $now = null): bool
    {
        $meta = ['attempt' => ($now ?? new DateTimeImmutable('now'))->getTimestamp()] + $this->meta();
        $ok = $this->fetch($meta);
        $this->write($this->cacheFile . '.json', json_encode($meta));
        return $ok;
    }

    private function fetch(array &$meta): bool
    {
        if (!preg_match('#^https?://#i', $this->url)) { error_log('foglalo: busy_ical_url must start with http:// or https://'); return false; }
        $context = stream_context_create(['http' => ['timeout' => $this->timeoutSeconds, 'follow_location' => 1, 'max_redirects' => 3,
            'ignore_errors' => true, 'header' => "Accept: text/calendar\r\n"], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $body = @file_get_contents($this->url, false, $context, 0, self::MAX_BYTES);
        $status = 0; // after redirects the headers of every hop are listed: the last status line is the answer
        foreach ($http_response_header ?? [] as $line) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) $status = (int)$m[1];
        if ($body === false || $status !== 200) { error_log("foglalo: busy calendar fetch failed (HTTP $status)"); return false; }
        try {
            $reasons = [];
            self::expand($body, $this->zone, new DateTimeImmutable('now'), new DateTimeImmutable('now'), $reasons); // must be iCal at all
        } catch (Throwable $e) {
            error_log('foglalo: busy calendar fetch ignored: ' . $e->getMessage());
            return false;
        }
        if (!$this->write($this->cacheFile, $body)) return false;
        $meta['skipped'] = count($reasons);
        $meta['reasons'] = array_count_values($reasons);
        return true;
    }

    /** Atomic write, readable by the owner only. */
    private function write(string $path, string $data): bool
    {
        $tmp = $path . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $data) !== false && chmod($tmp, 0600) && rename($tmp, $path)) return true;
        @unlink($tmp);
        error_log("foglalo: busy calendar file not written: " . basename($path));
        return false;
    }

    /**
     * @param string[] $reasons gets one reason per event that could not be read and was skipped
     * @return array[] periods overlapping $from..$to, ISO 8601 with offset
     * @throws RuntimeException when the text is not an iCal file
     */
    public static function expand(string $ics, DateTimeZone $default, DateTimeImmutable $from, DateTimeImmutable $to, array &$reasons = []): array
    {
        $events = self::events($ics);
        $skipped = []; // UID => RECURRENCE-ID instants replaced or cancelled by an override
        $parsed = [];
        foreach ($events as $props) {
            try {
                $ev = self::event($props, $default);
                $parsed[] = $ev;
                if ($ev['rid'] !== null) $skipped[$ev['uid']][$ev['rid']] = true;
            } catch (Throwable $e) {
                $reasons[] = $e->getMessage();
                error_log('foglalo: busy calendar event skipped: ' . $e->getMessage());
            }
        }
        $out = [];
        foreach ($parsed as $ev) {
            if ($ev['skip']) continue;
            try {
                foreach (self::occurrences($ev, $to) as $start) {
                    if ($ev['rid'] === null && isset($skipped[$ev['uid']][$start->getTimestamp()])) continue;
                    if (in_array($start->getTimestamp(), $ev['exdates'], true)) continue;
                    $end = $ev['allDay'] ? $start->modify("+{$ev['days']} days") : $start->modify("+{$ev['seconds']} seconds");
                    if ($end > $start && $end > $from && $start < $to) $out[] = ['start' => $start->format('c'), 'end' => $end->format('c')];
                }
            } catch (Throwable $e) {
                $reasons[] = $e->getMessage();
                error_log('foglalo: busy calendar event skipped: ' . $e->getMessage());
            }
        }
        return $out;
    }

    /** VEVENT property lists: name => [[params, value], ...]. */
    private static function events(string $ics): array
    {
        $lines = preg_split('/\r\n|\n|\r/', preg_replace('/(\r\n|\n|\r)[ \t]/', '', $ics));
        if (!in_array('BEGIN:VCALENDAR', array_map('trim', $lines), true) || !in_array('END:VCALENDAR', array_map('trim', $lines), true)) {
            throw new RuntimeException('Not an iCal file.');
        }
        $events = [];
        $current = null;
        $depth = 0; // nested components (VALARM) inside an event
        foreach ($lines as $line) {
            $line = rtrim($line);
            if (strncasecmp($line, 'BEGIN:', 6) === 0) {
                if ($current !== null) $depth++;
                elseif (strcasecmp($line, 'BEGIN:VEVENT') === 0) $current = [];
                continue;
            }
            if (strncasecmp($line, 'END:', 4) === 0) {
                if ($current === null) continue;
                if ($depth > 0) $depth--;
                else { $events[] = $current; $current = null; }
                continue;
            }
            if ($current === null || $depth > 0) continue;
            if (!preg_match('/^([A-Za-z0-9-]+)((?:;[^:;="]+=(?:"[^"]*"|[^:;"]*))*):(.*)$/s', $line, $m)) continue;
            preg_match_all('/;([^=]+)=("[^"]*"|[^;]*)/', $m[2], $pm, PREG_SET_ORDER);
            $params = [];
            foreach ($pm as $p) $params[strtoupper($p[1])] = trim($p[2], '"');
            $current[strtoupper($m[1])][] = [$params, trim($m[3])];
        }
        return $events;
    }

    private static function event(array $p, DateTimeZone $default): array
    {
        $first = fn(string $name) => $p[$name][0] ?? null;
        $uid = $first('UID')[1] ?? '';
        if (!isset($p['DTSTART'])) throw new RuntimeException('no DTSTART');
        [$start, $allDay] = self::time($first('DTSTART'), $default);
        if ($end = $first('DTEND')) [$end] = self::time($end, $start->getTimezone());
        elseif ($d = $first('DURATION')) $end = $start->modify('+' . self::duration($d[1]) . ' seconds');
        else $end = $allDay ? $start->modify('+1 day') : $start;
        $zone = $start->getTimezone();
        $times = fn(string $name) => array_merge(...array_map(fn($x) => array_map(
            fn($v) => self::time([$x[0], $v], $zone)[0]->getTimestamp(), array_filter(explode(',', $x[1]))), $p[$name] ?? [[]]));
        $rid = $first('RECURRENCE-ID');
        return [
            'uid' => $uid, 'start' => $start, 'allDay' => $allDay, 'rule' => $first('RRULE')[1] ?? null,
            'seconds' => $end->getTimestamp() - $start->getTimestamp(), 'days' => (int)$start->diff($end)->days,
            'exdates' => isset($p['EXDATE']) ? $times('EXDATE') : [],
            'rid' => $rid ? self::time($rid, $zone)[0]->getTimestamp() : null,
            'skip' => strtoupper($first('STATUS')[1] ?? '') === 'CANCELLED' || strtoupper($first('TRANSP')[1] ?? '') === 'TRANSPARENT',
        ];
    }

    /** @return array{DateTimeImmutable, bool} the instant and whether it is a date without time */
    private static function time(array $prop, DateTimeZone $default): array
    {
        [$params, $value] = $prop;
        $value = trim($value);
        if (($params['VALUE'] ?? '') === 'DATE' || preg_match('/^\d{8}$/', $value)) {
            $dt = DateTimeImmutable::createFromFormat('!Ymd', $value, $default);
            $allDay = true;
        } elseif (preg_match('/^\d{8}T\d{6}Z$/', $value)) {
            $dt = DateTimeImmutable::createFromFormat('!Ymd\THis', substr($value, 0, -1), new DateTimeZone('UTC'));
            $allDay = false;
        } elseif (preg_match('/^\d{8}T\d{6}$/', $value)) {
            $dt = DateTimeImmutable::createFromFormat('!Ymd\THis', $value, isset($params['TZID']) ? self::zone($params['TZID']) : $default);
            $allDay = false;
        } else {
            $dt = false;
        }
        if ($dt === false) throw new RuntimeException('unreadable time');
        return [$dt, $allDay];
    }

    private static function zone(string $name): DateTimeZone
    {
        $name = self::WINDOWS[$name] ?? $name;
        foreach ([$name, preg_replace('#^.*?([A-Za-z_]+/[A-Za-z_0-9+-]+)$#', '$1', $name)] as $try) { // also "/vendor/2005/Europe/Berlin"
            try { return new DateTimeZone($try); } catch (Throwable) {}
        }
        throw new RuntimeException("unknown time zone '" . substr($name, 0, 60) . "'");
    }

    private static function duration(string $v): int
    {
        if (!preg_match('/^([+-])?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $v, $m)) throw new RuntimeException('unreadable duration');
        $s = (int)($m[2] ?? 0) * 604800 + (int)($m[3] ?? 0) * 86400 + (int)($m[4] ?? 0) * 3600 + (int)($m[5] ?? 0) * 60 + (int)($m[6] ?? 0);
        return ($m[1] ?? '') === '-' ? -$s : $s;
    }

    /** Starting instants of one event (the first one, or the RRULE series) that begin before $limit. */
    private static function occurrences(array $ev, DateTimeImmutable $limit): Generator
    {
        $s = $ev['start'];
        if ($ev['rule'] === null) { yield $s; return; }
        $rule = [];
        foreach (explode(';', $ev['rule']) as $part) {
            [$k, $v] = array_pad(explode('=', $part, 2), 2, '');
            $rule[strtoupper($k)] = $v;
        }
        $freq = $rule['FREQ'] ?? '';
        $interval = max(1, (int)($rule['INTERVAL'] ?? 1));
        $count = isset($rule['COUNT']) ? (int)$rule['COUNT'] : null;
        $unsupported = array_diff(array_keys($rule), ['FREQ', 'INTERVAL', 'COUNT', 'UNTIL', 'BYDAY', 'WKST', 'BYMONTHDAY']);
        if (!in_array($freq, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true) || $unsupported
            || (isset($rule['BYMONTHDAY']) && $freq !== 'MONTHLY') || (isset($rule['BYDAY']) && $freq === 'YEARLY')) {
            $what = $unsupported ? implode(',', $unsupported) : 'FREQ=' . $freq . (isset($rule['BYDAY']) ? ' with BYDAY' : (isset($rule['BYMONTHDAY']) ? ' with BYMONTHDAY' : ''));
            throw new RuntimeException('unsupported RRULE ' . substr($what, 0, 60));
        }
        $byday = [];
        foreach (array_filter(explode(',', $rule['BYDAY'] ?? '')) as $d) {
            if (!preg_match('/^([+-]?\d{1,2})?(MO|TU|WE|TH|FR|SA|SU)$/', trim($d), $m) || ($m[1] !== '' && $freq !== 'MONTHLY')) throw new RuntimeException('unsupported BYDAY value');
            $byday[] = [$m[1] === '' ? null : (int)$m[1], self::DAYS[$m[2]]];
        }
        $until = null;
        if (isset($rule['UNTIL'])) {
            [$u, $untilDate] = self::time([[], $rule['UNTIL']], $s->getTimezone());
            $until = $untilDate ? $u->modify('+1 day')->getTimestamp() - 1 : $u->getTimestamp(); // a date means the whole day
        }
        $time = [(int)$s->format('H'), (int)$s->format('i'), (int)$s->format('s')];
        $day0 = $s->setTime(0, 0);
        $n = 0;
        foreach (self::dates($freq, $interval, $byday, $rule['BYMONTHDAY'] ?? '', $day0, $limit) as $date) {
            $occ = $date->setTime(...$time);
            if (($until !== null && $occ->getTimestamp() > $until) || $occ >= $limit) return;
            if ($date < $day0) continue;
            if ($count !== null && ++$n > $count) return;
            yield $occ;
        }
    }

    /** Candidate days of a rule in ascending order, from the series start up to the limit. */
    private static function dates(string $freq, int $interval, array $byday, string $monthdays, DateTimeImmutable $day0, DateTimeImmutable $limit): Generator
    {
        $dow = (int)$day0->format('N');
        for ($k = 0; $k < 100000; $k++) {
            switch ($freq) {
                case 'DAILY':
                    $first = $day0->modify('+' . $k * $interval . ' days');
                    $cands = !$byday || in_array((int)$first->format('N'), array_column($byday, 1), true) ? [$first] : [];
                    break;
                case 'WEEKLY':
                    $first = $day0->modify('-' . ($dow - 1) . ' days')->modify('+' . $k * $interval . ' weeks');
                    $days = $byday ? array_unique(array_column($byday, 1)) : [$dow];
                    sort($days);
                    $cands = array_map(fn($d) => $first->modify('+' . ($d - 1) . ' days'), $days);
                    break;
                case 'MONTHLY':
                    $first = $day0->modify('first day of this month')->modify('+' . $k * $interval . ' months');
                    $len = (int)$first->format('t');
                    $nums = [];
                    if ($byday) {
                        foreach ($byday as [$ord, $wd]) {
                            $all = [];
                            for ($d = 1; $d <= $len; $d++) if ((int)$first->modify('+' . ($d - 1) . ' days')->format('N') === $wd) $all[] = $d;
                            if ($ord === null) $nums = array_merge($nums, $all);
                            elseif (($pick = $ord > 0 ? ($all[$ord - 1] ?? null) : ($all[count($all) + $ord] ?? null)) !== null) $nums[] = $pick;
                        }
                    } elseif ($monthdays !== '') {
                        foreach (explode(',', $monthdays) as $md) { $md = (int)$md; $nums[] = $md > 0 ? $md : $len + 1 + $md; }
                    } else {
                        $nums[] = (int)$day0->format('j');
                    }
                    $nums = array_unique(array_filter($nums, fn($d) => $d >= 1 && $d <= $len));
                    sort($nums);
                    $cands = array_map(fn($d) => $first->modify('+' . ($d - 1) . ' days'), $nums);
                    break;
                default: // YEARLY
                    $year = (int)$day0->format('Y') + $k * $interval;
                    $first = $day0->setDate($year, 1, 1);
                    $cands = checkdate((int)$day0->format('n'), (int)$day0->format('j'), $year) ? [$day0->setDate($year, (int)$day0->format('n'), (int)$day0->format('j'))] : [];
            }
            if ($first >= $limit) return;
            yield from $cands;
        }
    }
}
