<?php
declare(strict_types=1);

/** The busy calendar could not be read: no time may count as free (HTTP 503). */
final class CalendarDown extends RuntimeException {}

/** Booking rules: which start times are free. Pure: no clock, storage or network. */
final class Policy
{
    private DateTimeZone $zone;

    public function __construct(public readonly array $rules)
    {
        $this->zone = new DateTimeZone($rules['timezone']);
    }

    /**
     * @param string $start local 'Y-m-d H:i'
     * @param ?array $busy periods ['start' => ..., 'end' => ...]; null means the calendar could not be read
     * @param array $booked existing bookings ['id' => ..., 'start' => local 'Y-m-d H:i']
     */
    public function allowed(string $start, ?array $busy, DateTimeImmutable $now, array $booked = [], ?string $exclude = null): bool
    {
        if ($busy === null) throw new CalendarDown('Busy calendar unavailable.');
        $r = $this->rules;
        $booked = $this->live($booked, $now);
        $from = $this->local($start);
        $to = $from->modify("+{$r['duration_minutes']} minutes");
        if (!in_array((int)$from->format('N'), $r['weekdays'], true)
            || $from->getTimestamp() < $now->getTimestamp() + $r['advance_minutes'] * 60
            || $from > $now->setTimezone($this->zone)->modify("+{$r['horizon_days']} days")
            || $from->format('H:i') < $r['start_time']
            || $this->offGrid($from)
            || $to->format('Y-m-d') !== $from->format('Y-m-d') || $to->format('H:i') > $r['end_time']
            || $this->capped($from->format('Y-m-d'), $booked, $exclude)) {
            return false;
        }
        $padFrom = $from->modify("-{$r['buffer_minutes']} minutes");
        $padTo = $to->modify("+{$r['buffer_minutes']} minutes");
        foreach (array_merge($busy, $this->periods($booked, $exclude)) as $period) {
            if (!isset($period['start'], $period['end'])) throw new RuntimeException('Invalid busy period.');
            $busyFrom = new DateTimeImmutable($period['start'], $this->zone);
            $busyTo = new DateTimeImmutable($period['end'], $this->zone);
            if ($busyTo <= $busyFrom) throw new RuntimeException('Invalid busy period.');
            if ($padFrom < $busyTo && $padTo > $busyFrom) return false;
        }
        return true;
    }

    /** Free start times ('H:i') on a local date; uses the same check as saving. */
    public function slots(string $date, ?array $busy, DateTimeImmutable $now, array $booked = [], ?string $exclude = null): array
    {
        $free = [];
        $end = $this->local("$date {$this->rules['end_time']}");
        for ($t = $this->local("$date {$this->rules['start_time']}"); $t < $end; $t = $t->modify("+{$this->rules['slot_minutes']} minutes")) {
            if ($this->allowed($t->format('Y-m-d H:i'), $busy, $now, $booked, $exclude)) $free[] = $t->format('H:i');
        }
        return $free;
    }

    /** The rows that still count: a held booking ('state' held, S3) past its 'expires' time is ignored; no 'state' means confirmed. */
    public function live(array $booked, DateTimeImmutable $now): array
    {
        return array_values(array_filter($booked, fn($row) => !self::expired($row, $now)));
    }

    public static function expired(array $row, DateTimeImmutable $now): bool
    {
        return ($row['state'] ?? 'confirmed') === 'held' && new DateTimeImmutable($row['expires']) <= $now;
    }

    /** True when the local date already holds max_per_day bookings or its ISO week max_per_week. */
    public function capped(string $date, array $booked, ?string $exclude = null): bool
    {
        [$monday, $nextMonday] = $this->week($date);
        $day = $week = 0;
        foreach ($booked as $row) {
            if ($row['id'] === $exclude || isset($row['block'])) continue;
            $d = substr($row['start'], 0, 10); // plain local dates, so the clock change cannot move a day or week
            if ($d >= $monday && $d < $nextMonday) $week++;
            if ($d === $date) $day++;
        }
        return $day >= $this->rules['max_per_day'] || $week >= $this->rules['max_per_week'];
    }

    /** [Monday, next Monday] of the ISO week of a local date. */
    public function week(string $date): array
    {
        $day = new DateTimeImmutable($date, $this->zone);
        $monday = $day->modify('-' . ((int)$day->format('N') - 1) . ' days');
        return [$monday->format('Y-m-d'), $monday->modify('+7 days')->format('Y-m-d')];
    }

    /**
     * Monday ('Y-m-d') of the week to show: the asked week, or the week of the first bookable day, kept between the
     * weeks of the earliest and the latest bookable start. A malformed $asked falls back to the first week.
     */
    public function weekOf(?string $asked, DateTimeImmutable $now): string
    {
        $local = $now->setTimezone($this->zone);
        $first = $this->week($local->modify("+{$this->rules['advance_minutes']} minutes")->format('Y-m-d'))[0];
        $last = $this->week($local->modify("+{$this->rules['horizon_days']} days")->format('Y-m-d'))[0];
        $day = is_string($asked) ? DateTimeImmutable::createFromFormat('!Y-m-d', $asked, $this->zone) : false;
        if (!$day || $day->format('Y-m-d') !== $asked) return $first;
        return max($first, min($last, $this->week($asked)[0]));
    }

    public function canReschedule(string $start, DateTimeImmutable $now): bool
    {
        return $this->local($start) >= $now->modify("+{$this->rules['reschedule_minutes']} minutes");
    }

    public function local(string $value): DateTimeImmutable
    {
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, $this->zone);
        if (!$time || $time->format('Y-m-d H:i') !== $value) throw new RuntimeException('Invalid time.');
        return $time;
    }

    /** True when the start is not on the slot grid (start_time plus whole slot_minutes steps). */
    private function offGrid(DateTimeImmutable $from): bool
    {
        [$h, $m] = array_map('intval', explode(':', $this->rules['start_time']));
        return ((int)$from->format('G') * 60 + (int)$from->format('i') - $h * 60 - $m) % $this->rules['slot_minutes'] !== 0;
    }

    /** Own bookings and operator blocks as busy periods, so the buffer also applies between two bookings. */
    private function periods(array $booked, ?string $exclude): array
    {
        $periods = [];
        foreach ($booked as $row) {
            if ($row['id'] === $exclude) continue;
            $from = $this->local($row['start']);
            $to = isset($row['block']) ? $this->local($row['end']) : $from->modify("+{$this->rules['duration_minutes']} minutes");
            $periods[] = ['start' => $from->format('c'), 'end' => $to->format('c')];
        }
        return $periods;
    }
}
