<?php
declare(strict_types=1);
require_once __DIR__ . '/Policy.php';

/** Mail content built outside the pages (S4b: the reminder the timed job sends). */
final class Notice
{
    /** The video-room link of any vendor; anything that is not an http(s) link is ignored, so a typo never reaches a mail header. */
    public static function meeting(array $config): string
    {
        $url = $config['meeting_url'] ?? '';
        return is_string($url) && preg_match('~^https?://[^\s\x00-\x1f"<>]+$~iD', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
    }

    /** The visitor's reminder in the booking's language, with the meeting and manage links. @return array{string, string} subject, text */
    public static function reminder(array $config, Policy $policy, array $strings, array $booking): array
    {
        $lang = in_array($booking['lang'] ?? 'hu', ['hu', 'en'], true) ? ($booking['lang'] ?? 'hu') : 'hu';
        $t = $strings[$lang];
        $d = new DateTimeImmutable(substr($booking['start'], 0, 10));
        $when = sprintf($t['date'], (int)$d->format('Y'), $t['months'][(int)$d->format('n') - 1], (int)$d->format('j'), $t['days'][(int)$d->format('N') - 1]) . ' ' . substr($booking['start'], 11, 5);
        $manage = rtrim($config['base_url'], '/') . '/?' . http_build_query(['a' => 'manage', 'id' => $booking['id'], 'lang' => $lang], '', '&', PHP_QUERY_RFC3986);
        $where = ($config['location'][$lang] ?? '') !== '' ? ' · ' . $config['location'][$lang] : '';
        $lines = [sprintf($t['mail_hello'], $booking['name']), '', $t['s4b_mail_reminder'], $config['service_name'][$lang] . ", $when (" . $policy->rules['timezone'] . ')',
            sprintf($t['length'], $policy->rules['duration_minutes']) . ' · ' . $config['provider_name'] . $where, ''];
        if (self::meeting($config) !== '') array_push($lines, sprintf($t['s2_meeting'], self::meeting($config)), '');
        array_push($lines, $t['mail_manage'], $manage, '', '-- ', $t['mail_auto']);
        return [sprintf($t['s4b_reminder_subject'], $when), implode("\n", $lines)];
    }
}
