<?php
declare(strict_types=1);

/** One calendar event (RFC 5545). The UID is a hash, never the booking id, which is the manage secret. */
final class Ics
{
    /** The per-booking file for the visitor: no name, no email, no manage link. $meeting is the operator's video-room link or ''. */
    public static function event(array $booking, Policy $policy, string $title, string $description, string $location, string $meeting = ''): string
    {
        return self::calendar([self::vevent($booking, $policy, $title, $description, $location, $meeting)]);
    }

    /**
     * The operator's feed: coming confirmed bookings, never blocks, with name and email (the feed is private).
     * Same UIDs as event(), so a moved booking updates the same event in the calendar app.
     */
    public static function feed(array $rows, Policy $policy, DateTimeImmutable $now, string $title, string $location, string $meeting = ''): string
    {
        $events = [];
        foreach ($rows as $row) {
            if (isset($row['block']) || ($row['state'] ?? 'confirmed') !== 'confirmed') continue;
            $end = $policy->local($row['start'])->modify("+{$policy->rules['duration_minutes']} minutes");
            if ($end <= $now) continue;
            $events[] = self::vevent($row, $policy, $title . ' – ' . $row['name'], $row['name'] . ' <' . $row['email'] . '>', $location, $meeting);
        }
        return self::calendar($events);
    }

    private static function calendar(array $events): string
    {
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//BontaFlow//Foglalo//HU', 'CALSCALE:GREGORIAN'];
        foreach ($events as $event) array_push($lines, ...$event);
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    private static function vevent(array $booking, Policy $policy, string $title, string $description, string $location, string $meeting): array
    {
        $from = $policy->local($booking['start'])->setTimezone(new DateTimeZone('UTC'));
        $stamp = time();
        $to = $from->modify("+{$policy->rules['duration_minutes']} minutes");
        if ($meeting !== '') $description .= "\n" . $meeting;
        $lines = [
            'BEGIN:VEVENT',
            'UID:' . hash('sha256', 'uid|' . $booking['id']) . '@foglalo',
            'DTSTAMP:' . gmdate('Ymd\THis\Z', $stamp),
            'LAST-MODIFIED:' . gmdate('Ymd\THis\Z', $stamp),
            'SEQUENCE:' . $stamp, // shortcut: no stored revision, so the export time stands in; a later file always wins, until 2038
            'DTSTART:' . $from->format('Ymd\THis\Z'),
            'DTEND:' . $to->format('Ymd\THis\Z'),
            'SUMMARY:' . self::text($title),
            'DESCRIPTION:' . self::text($description),
        ];
        $where = implode(', ', array_filter([$location, $meeting], fn($v) => $v !== ''));
        if ($where !== '') $lines[] = 'LOCATION:' . self::text($where);
        if ($meeting !== '') $lines[] = 'URL:' . $meeting; // a URI value: no text escaping
        $lines[] = 'END:VEVENT';
        return $lines;
    }

    private static function text(string $value): string
    {
        return str_replace(["\\", ';', ',', "\r\n", "\n"], ["\\\\", '\;', '\,', '\n', '\n'], $value);
    }

    /** Lines longer than 75 octets continue on the next line after a space, never inside a UTF-8 character. */
    private static function fold(string $line): string
    {
        $out = '';
        $len = 0;
        foreach (mb_str_split($line) as $ch) {
            if ($len + strlen($ch) > 75) { $out .= "\r\n "; $len = 1; }
            $out .= $ch;
            $len += strlen($ch);
        }
        return $out;
    }
}
