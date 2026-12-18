<?php
declare(strict_types=1);

require_once __DIR__ . '/BusyCalendar.php';
require_once __DIR__ . '/Policy.php';
require_once __DIR__ . '/Store.php';
require_once __DIR__ . '/Guard.php';
require_once __DIR__ . '/Demo.php';
require_once __DIR__ . '/Mailer.php';
require_once __DIR__ . '/Ics.php';
require_once __DIR__ . '/Notice.php';
require_once __DIR__ . '/Job.php';
require_once __DIR__ . '/Operator.php';
require_once __DIR__ . '/Texts.php';
require_once __DIR__ . '/Theme.php';

/**
 * The booking pages, server-rendered, no JavaScript, no cookies. A GET never changes data: the manage link is the
 * secret, and mail scanners open links. No CSRF token: nobody signs in, and every change needs the secret id.
 */
final class App
{
    private string $lang = 'hu';
    private array $t;
    private DateTimeImmutable $now;
    private ?DateTimeZone $mine = null; // the visitor's own zone (S8): optional, from the URL or form, never stored
    private bool $ask = false;         // a GET without a zone: the script may add one

    public function __construct(private array $config, private Policy $policy, private Store $store, private array $strings,
        private Guard $guard, private ?Mailer $mailer = null) {}

    /** Entry point for public/index.php. */
    public static function main(): void
    {
        try {
            $config = json_decode(file_get_contents(getenv('FOGLALO_CONFIG') ?: __DIR__ . '/../config.json'), true, 512, JSON_THROW_ON_ERROR);
            if ($bad = Demo::problems($config)) throw new RuntimeException('demo mode may not have these settings: ' . implode(', ', $bad));
            $guard = new Guard(dirname($config['data_file']), $config['min_fill_seconds'] ?? 3, 7200, $config['max_per_address_day'] ?? 3);
            $mailer = empty($config['smtp']) ? null : new Mailer($config['smtp']);
            if ($mailer && empty($config['base_url'])) throw new RuntimeException('base_url is needed for the links in mail.');
            $app = new self($config, new Policy($config), new Store($config['data_file']), Texts::override(Texts::load(__DIR__ . '/texts'), $config['texts'] ?? null), $guard, $mailer);
            [$status, $headers, $body] = $app->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_GET, $_POST,
                $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', new DateTimeImmutable('now'), $_SERVER['REMOTE_ADDR'] ?? '');
        } catch (Throwable $e) {
            error_log('foglalo: ' . $e->getMessage());
            [$status, $headers, $body] = [500, [], '<!DOCTYPE html><title>Error</title><p>Something went wrong. Please try again later.</p>'];
        }
        http_response_code($status);
        foreach ($headers + self::SECURITY as $name => $value) header("$name: $value");
        echo $body;
    }

    private const SECURITY = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Content-Security-Policy' => "default-src 'none'; style-src 'self'; font-src 'self'; script-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
    ];

    /** @return array{int, array<string,string>, string} status, extra headers, HTML */
    public function handle(string $method, array $get, array $post, string $acceptLanguage, DateTimeImmutable $now, string $ip = ''): array
    {
        $this->lang = in_array($get['lang'] ?? null, ['hu', 'en'], true) ? $get['lang']
            : (str_starts_with(strtolower($acceptLanguage), 'en') ? 'en' : 'hu');
        $this->t = $this->strings[$this->lang];
        $this->now = $now;
        $tz = $post['tz'] ?? $get['tz'] ?? null;
        $this->mine = is_string($tz) && in_array($tz, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) && $tz !== $this->policy->rules['timezone'] ? new DateTimeZone($tz) : null;
        $this->ask = $method === 'GET' && $tz === null;
        $method = $method === 'HEAD' ? 'GET' : $method; // PHP drops the body of a HEAD answer itself
        $action = is_string($get['a'] ?? null) ? $get['a'] : 'week';
        $id = is_string($get['id'] ?? null) ? $get['id'] : '';
        $private = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];
        $allowed = [ // one route per line, alphabetical: slices add theirs at their own place
            'admin' => 'GET|POST',
            'book' => 'POST',
            'cancel' => 'POST',
            'confirm' => 'POST',
            'details' => 'GET',
            'feed' => 'GET',
            'ics' => 'GET',
            'manage' => 'GET',
            'move' => 'GET|POST',
            'privacy' => 'GET',
            'theme' => 'GET',
            'week' => 'GET',
        ];
        if (!isset($allowed[$action])) return [404, $private, $this->page($this->t['not_found'], '')];
        if (!in_array($method, explode('|', $allowed[$action]), true)) return [405, ['Allow' => $allowed[$action]] + $private, $this->page($this->t['error'], '')];

        try {
            return match ($action) {
                'admin' => (new Operator($this->config, $this->policy, $this->store, $this->t, $this->lang, fn(string $id) => $this->cancel($id)))->handle($method, $post, $_COOKIE, $now, ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https', is_string($get['done'] ?? null) ? $get['done'] : null),
                'book' => $this->book($post, $now, $ip),
                'cancel' => $this->cancel($id),
                'confirm' => $this->confirm($id, $now),
                'details' => [200, $private, $this->details($this->start($get), '', '', null, $now)],
                'feed' => $this->feed($get),
                'ics' => $this->held($id) ?? $this->ics($this->booking($id)),
                'manage' => [200, $private, $this->manage($this->booking($id), $this->notice($get))],
                'move' => $this->held($id) ?? ($method === 'GET' ? $this->movePage($id, $get, $now) : $this->move($id, $post, $now, $ip)),
                'privacy' => [200, [], $this->privacy()],
                'theme' => [200, ['Content-Type' => 'text/css; charset=utf-8', 'Cache-Control' => 'no-cache'], Theme::css($this->config)],
                'week' => [200, [], $this->week($get, $now, null, $this->notice($get))],
            };
        } catch (Taken) {
            $start = $post['start'] ?? $get['start'] ?? '';
            $around = $get + ['week' => is_string($start) ? substr($start, 0, 10) : ''];
            return [409, $private, $this->week($around, $now, $action === 'move' ? $id : null, $this->t['taken'])];
        } catch (TooLate) {
            return [409, $private, $this->manage($this->booking($id), $this->t['too_late'])];
        } catch (OutOfBoundsException) {
            return [404, $private, $this->page($this->t['not_found'], $this->newLink())];
        } catch (CalendarDown) {
            return [503, $private + ['Retry-After' => '300'], $this->page($this->t['calendar_down'], '')];
        }
    }

    private function book(array $post, DateTimeImmutable $now, string $ip): array
    {
        $start = $this->start($post);
        $name = is_string($post['name'] ?? null) ? $post['name'] : '';
        $email = is_string($post['email'] ?? null) ? $post['email'] : '';
        $again = fn(string $why) => [422, ['Cache-Control' => 'no-store'], $this->details($start, $name, $email, $this->t[$why], $now, $why === 'invalid' ? ['name', 'email'] : [])];
        if (Guard::trapped($post)) return $again('invalid');
        if ($this->guard->check($post['stamp'] ?? null, $now) !== 'ok') return $again('stamp');
        if (!$this->guard->allowed($ip, $email, $now)) return [429, ['Cache-Control' => 'no-store'], $this->page($this->t['limit'], $this->newLink(), [], true)];
        try {
            $id = $this->store->book($this->policy, $start, ['name' => $name, 'email' => $email], $this->busy(), $now, $this->lang, $this->holdMinutes());
        } catch (InvalidArgumentException) {
            return $again('invalid');
        }
        $this->guard->count($ip, $email, $now);
        if ($this->holdMinutes() !== null) {
            // The manage link (the confirm button) goes only into the mail: a bot must not reach it from the redirect.
            $sent = $this->mail('hold', $this->booking($id));
            return $this->redirect(['a' => 'week', 'done' => 'held'] + ($sent ? [] : ['mail' => '0']));
        }
        $sent = $this->mail('booked', $this->booking($id));
        return $this->redirect(['a' => 'manage', 'id' => $id, 'done' => 'booked'] + ($sent ? [] : ['mail' => '0']));
    }

    /** Minutes a new booking is held; null when confirm_by_email is off. It needs mail, else nobody could be asked. */
    private function holdMinutes(): ?int
    {
        return ($this->config['confirm_by_email'] ?? false) && $this->mailer !== null ? max(1, (int)($this->config['hold_minutes'] ?? 30)) : null;
    }

    /** A held booking can only be confirmed or cancelled: its calendar file and move answer with its manage page. */
    private function held(string $id): ?array
    {
        return ($this->booking($id)['state'] ?? 'confirmed') === 'held' ? $this->redirect(['a' => 'manage', 'id' => $id]) : null;
    }

    private function booking(string $id): array
    {
        return $this->store->get($id, $this->now);
    }

    /** POST only: mail scanners open links, so a GET never confirms. */
    private function confirm(string $id, DateTimeImmutable $now): array
    {
        $changed = $this->store->confirm($id, $now);
        $sent = !$changed || $this->mail('booked', $this->booking($id));
        return $this->redirect(['a' => 'manage', 'id' => $id, 'done' => 'confirmed'] + ($sent ? [] : ['mail' => '0']));
    }

    private function movePage(string $id, array $get, DateTimeImmutable $now): array
    {
        $booking = $this->booking($id);
        if (!$this->policy->canReschedule($booking['start'], $now)) throw new TooLate();
        return [200, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'], $this->week($get, $now, $id, null)];
    }

    private function move(string $id, array $post, DateTimeImmutable $now, string $ip): array
    {
        $booking = $this->booking($id);
        if (!$this->guard->allowed($ip, $booking['email'], $now)) return [429, ['Cache-Control' => 'no-store'], $this->page($this->t['limit'], '', [], true)];
        $this->store->reschedule($this->policy, $id, $this->start($post), $this->busy(), $now);
        $this->guard->count($ip, $booking['email'], $now);
        $sent = $this->mail('moved', $this->booking($id));
        return $this->redirect(['a' => 'manage', 'id' => $id, 'done' => 'moved'] + ($sent ? [] : ['mail' => '0']));
    }

    private function cancel(string $id): array
    {
        $booking = $this->booking($id);
        $this->store->cancel($id);
        $this->mail('cancelled', $booking);
        return $this->redirect(['a' => 'week', 'done' => 'cancelled']);
    }

    private function ics(array $booking): array
    {
        $c = $this->config;
        $body = Ics::event($booking, $this->policy, $c['service_name'][$this->lang], $c['provider_name'], $c['location'][$this->lang] ?? '', $this->meeting());
        return [200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'attachment; filename="foglalas.ics"',
            'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'], $body];
    }

    /** The operator's private feed. A missing, short or wrong token is a plain 404, the same as any unknown page. */
    private function feed(array $get): array
    {
        $want = $this->config['feed_token'] ?? '';
        $token = $get['token'] ?? '';
        if (!is_string($want) || strlen($want) < 32 || !is_string($token) || !hash_equals($want, $token)) throw new OutOfBoundsException('No feed.');
        $c = $this->config;
        $body = Ics::feed($this->store->all(), $this->policy, $this->now, $c['service_name'][$this->lang], $c['location'][$this->lang] ?? '', $this->meeting());
        return [200, ['Content-Type' => 'text/calendar; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'], $body];
    }

    /** The video-room link of any vendor; anything that is not an http(s) link is ignored, so a typo never reaches a mail header. */
    private function meeting(): string
    {
        return Notice::meeting($this->config);
    }

    /**
     * Mails the visitor (in the booking's language) and the owner, after the booking lock is released. A failed send
     * never undoes the booking: it is logged, and the page tells the visitor. Returns false when the visitor's mail failed.
     */
    private function mail(string $kind, array $booking): bool
    {
        if ($this->mailer === null) return true;
        $c = $this->config;
        $lang = in_array($booking['lang'] ?? 'hu', ['hu', 'en'], true) ? ($booking['lang'] ?? 'hu') : 'hu';
        $t = $this->strings[$lang];
        $p = $kind === 'hold' ? 's3_' : ''; // the confirm mail has its own texts
        $base = rtrim($c['base_url'], '/') . '/';
        $link = fn(array $q) => $base . '?' . http_build_query($q + ['lang' => $lang], '', '&', PHP_QUERY_RFC3986);
        $when = $this->when($booking['start'], $t);
        $service = $c['service_name'][$lang];
        $lines = [sprintf($t['mail_hello'], $booking['name']), '', $t["{$p}mail_$kind"], "$service, $when (" . $this->policy->rules['timezone'] . ')',
            sprintf($t['length'], $this->policy->rules['duration_minutes']) . ' · ' . $c['provider_name'] . (($c['location'][$lang] ?? '') !== '' ? ' · ' . $c['location'][$lang] : ''), ''];
        if ($kind !== 'cancelled' && $kind !== 'hold' && $this->meeting() !== '') array_push($lines, sprintf($t['s2_meeting'], $this->meeting()), '');
        if ($kind === 'hold') {
            array_push($lines, sprintf($t['s3_mail_open'], $this->holdMinutes()), $link(['a' => 'manage', 'id' => $booking['id']]));
        } elseif ($kind === 'cancelled') {
            array_push($lines, $t['mail_new'], $link(['a' => 'week']));
        } else {
            array_push($lines, $t['mail_manage'], $link(['a' => 'manage', 'id' => $booking['id']]), '', $t['mail_ics'], $link(['a' => 'ics', 'id' => $booking['id']]));
        }
        array_push($lines, '', '-- ', $t['mail_auto']);
        $ok = true;
        $subject = sprintf($t["{$p}mail_{$kind}_subject"], $when);
        try {
            $this->mailer->send($booking['email'], $subject, implode("\n", $lines));
        } catch (Throwable $e) {
            error_log('foglalo: visitor mail failed: ' . $e->getMessage());
            $ok = false;
            $this->retry($kind, $booking, $booking['email'], $subject, implode("\n", $lines));
        }
        if (!empty($c['owner_email']) && ($booking['state'] ?? 'confirmed') !== 'held') { // the owner hears of a booking only once it is confirmed
            $o = $this->strings['hu'];
            $owner = implode("\n", [$o["owner_$kind"] . ': ' . $this->when($booking['start'], $o), $booking['name'] . ' <' . $booking['email'] . '>',
                ...($kind !== 'cancelled' && $this->meeting() !== '' ? [sprintf($o['s2_meeting'], $this->meeting())] : []),
                $link(['a' => 'manage', 'id' => $booking['id']])]);
            $subject = $o["owner_$kind"] . ': ' . $this->when($booking['start'], $o);
            try {
                $this->mailer->send($c['owner_email'], $subject, $owner);
            } catch (Throwable $e) {
                error_log('foglalo: owner mail failed: ' . $e->getMessage());
                $this->retry($kind, $booking, $c['owner_email'], $subject, $owner);
            }
        }
        return $ok;
    }

    /** S4b: keeps a failed mail for the timed job to send again. A cancelled booking has no row to keep it in, so that mail is not retried. */
    private function retry(string $kind, array $booking, string $to, string $subject, string $text): void
    {
        if ($kind === 'cancelled') return;
        try {
            $this->store->queue($booking['id'], ['kind' => $kind, 'start' => $booking['start'], 'to' => $to, 'subject' => $subject, 'text' => $text], $this->now, Job::mailAttempts($this->config));
        } catch (Throwable $e) {
            error_log('foglalo: mail could not be queued: ' . $e->getMessage());
        }
    }

    /** Busy periods of the owner's calendar; null when it cannot be read. */
    private function busy(): ?array
    {
        $c = $this->config;
        // Old setting kept working: no busy_ical_url key means busy_calendar "none" or fail closed.
        if (!array_key_exists('busy_ical_url', $c)) return ($c['busy_calendar'] ?? null) === 'none' ? [] : null;
        if ($c['busy_ical_url'] === '') return [];
        try {
            $calendar = new BusyCalendar((string)$c['busy_ical_url'], dirname($c['data_file']) . '/busy_calendar.ics', new DateTimeZone($c['timezone']),
                (int)($c['busy_refresh_minutes'] ?? 5), (int)($c['busy_max_age_minutes'] ?? 30));
            return $calendar->periods($this->now->modify('-1 day'), $this->now->modify('+' . ((int)($c['horizon_days'] ?? 30) + 2) . ' days'), $this->now);
        } catch (Throwable $e) {
            error_log('foglalo: busy calendar: ' . $e->getMessage());
            return null;
        }
    }

    /** A start time from user input, strictly 'Y-m-d H:i'; anything else can never be free. */
    private function start(array $input): string
    {
        $start = $input['start'] ?? '';
        if (!is_string($start) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $start)) throw new Taken();
        try {
            $this->policy->local($start);
        } catch (RuntimeException) {
            throw new Taken();
        }
        return $start;
    }

    private function notice(array $get): ?string
    {
        $done = ['booked' => $this->t['booked'], 'moved' => $this->t['moved'], 'cancelled' => $this->t['cancelled'], 'held' => $this->t['s3_held'], 'confirmed' => $this->t['s3_confirmed']][$get['done'] ?? ''] ?? null;
        return $done !== null && ($get['mail'] ?? '') === '0' ? $done . ' ' . $this->t['mail_failed'] : $done;
    }

    // ---- views ----

    private function week(array $get, DateTimeImmutable $now, ?string $moving, ?string $notice): string
    {
        $booked = $this->store->all();
        $busy = $this->busy();
        $monday = is_string($get['week'] ?? null) ? $this->policy->weekOf($get['week'], $now) : $this->firstOpenWeek($busy, $now, $booked, $moving);
        $base = $moving === null ? ['a' => 'week'] : ['a' => 'move', 'id' => $moving];
        $days = '';
        $any = $twoZones = false;
        for ($i = 0; $i < 7; $i++) {
            $date = (new DateTimeImmutable($monday))->modify("+$i days")->format('Y-m-d');
            if (!in_array($i + 1, $this->policy->rules['weekdays'], true)) continue;
            $slots = $this->policy->slots($date, $busy, $now, $booked, $moving);
            $any = $any || $slots !== [];
            foreach ($slots as $time) $twoZones = $twoZones || $this->also("$date $time") !== null;
            $items = '';
            foreach ($slots as $time) {
                $items .= $moving === null
                    ? '<li><a class="slot" href="' . $this->url(['a' => 'details', 'start' => "$date $time"]) . '"' . $this->slotLabel("$date $time") . '>' . $time . $this->alsoSmall("$date $time") . '</a></li>'
                    : '<li><form method="post" action="' . $this->url(['a' => 'move', 'id' => $moving]) . '"><input type="hidden" name="start" value="' . "$date $time" . '">' . $this->tzField() . '<button class="slot"' . $this->slotLabel("$date $time") . '>' . $time . $this->alsoSmall("$date $time") . '</button></form></li>';
            }
            $days .= '<section class="day"><h3>' . $this->h($this->dayHead($date)) . '</h3>'
                . ($items === '' ? '<p class="empty">' . $this->h($this->t['day_empty']) . '</p>' : '<ul class="slots">' . $items . '</ul>') . '</section>';
        }
        $first = $this->policy->weekOf(null, $now);
        $prev = (new DateTimeImmutable($monday))->modify('-7 days')->format('Y-m-d');
        $next = (new DateTimeImmutable($monday))->modify('+7 days')->format('Y-m-d');
        $hasNext = $this->policy->weekOf($next, $now) === $next;
        $nav = '<nav class="weeknav" aria-label="' . $this->h($this->t['pick']) . '">'
            . ($monday > $first ? '<a href="' . $this->url($base + ['week' => $prev]) . '">← ' . $this->h($this->t['prev']) . '</a>' : '<span></span>')
            . ($hasNext ? '<a href="' . $this->url($base + ['week' => $next]) . '">' . $this->h($this->t['next']) . ' →</a>' : '<span></span>')
            . '</nav>';
        $full = $any ? '' : '<p class="notice">' . $this->h($this->t['week_full']) . '</p>';
        $contact = isset($this->config['contact_url']) ? '<p><a href="' . $this->h($this->config['contact_url']) . '">' . $this->h($this->t['contact']) . '</a></p>' : '';
        $intro = '<p>' . $this->h($this->t[$moving === null ? 'pick' : 'move_pick']) . ' ' . $this->h(sprintf($this->t['zone'], $this->policy->rules['timezone'])) . '</p>'
            . (!$twoZones ? '' : '<p>' . $this->h(sprintf($this->t['s8_intro'], $this->mine->getName())) . '</p>');
        $times = '<div class="times">' . $intro . $nav . $full . '<h2 class="sr-only">' . $this->h($this->t['days_label']) . '</h2><div class="week" role="group" aria-label="' . $this->h($this->t['days_label']) . '">' . $days . '</div>' . $contact . '</div>';
        return $this->page($notice, '<div class="split">' . $times . $this->summary() . '</div>' . $this->script(), $moving === null ? [] : ['a' => 'move', 'id' => $moving], false, ($get['done'] ?? '') === 'held' && $this->holdMinutes() !== null ? 3 : 1);
    }

    /** Without an asked week, open on the first week that has a free time (else the first week). */
    private function firstOpenWeek(?array $busy, DateTimeImmutable $now, array $booked, ?string $moving): string
    {
        $first = $monday = $this->policy->weekOf(null, $now);
        do {
            for ($i = 0; $i < 7; $i++) {
                $date = (new DateTimeImmutable($monday))->modify("+$i days")->format('Y-m-d');
                if ($this->policy->slots($date, $busy, $now, $booked, $moving) !== []) return $monday;
            }
            $next = (new DateTimeImmutable($monday))->modify('+7 days')->format('Y-m-d');
        } while (($monday = $this->policy->weekOf($next, $now)) === $next);
        return $first;
    }

    /** @param list<string> $invalid the fields the error is about: marked invalid and tied to the notice; focus moves to the form after an error */
    private function details(string $start, string $name, string $email, ?string $error, DateTimeImmutable $now, array $invalid = []): string
    {
        $field = fn(string $f) => (in_array($f, $invalid, true) ? ' aria-invalid="true" aria-describedby="form-error"' : '') . ($error !== null && ($invalid === [] ? $f === 'name' : $f === $invalid[0]) ? ' autofocus' : '');
        if (!$this->policy->allowed($start, $this->busy(), $now, $this->store->all())) throw new Taken();
        $body = '<div class="split"><div class="sheet"><h2>' . $this->h($this->t['details']) . '</h2>'
            . '<p class="chosen">' . $this->h($this->t['chosen']) . ' <strong>' . $this->h($this->when($start)) . '</strong>' . $this->alsoLine($start) . '</p>'
            . '<form method="post" action="' . $this->url(['a' => 'book']) . '">'
            . '<input type="hidden" name="start" value="' . $this->h($start) . '">' . $this->tzField()
            . '<input type="hidden" name="stamp" value="' . $this->guard->stamp($now) . '">'
            . '<label class="trap" aria-hidden="true">' . $this->h($this->t['trap']) . '<input name="website" tabindex="-1" autocomplete="off"></label>'
            . '<label>' . $this->h($this->t['name']) . '<input name="name"' . $field('name') . ' required maxlength="200" autocomplete="name" value="' . $this->h($name) . '"></label>'
            . '<label>' . $this->h($this->t['email']) . '<input name="email" type="email"' . $field('email') . ' required maxlength="254" autocomplete="email" value="' . $this->h($email) . '"></label>'
            . '<button>' . $this->h($this->t['book']) . '</button></form>'
            . '<p><a href="' . $this->url(['a' => 'week', 'week' => substr($start, 0, 10)]) . '">' . $this->h($this->t['back']) . '</a></p></div>' . $this->summary() . '</div>' . $this->script();
        return $this->page($error, $body, ['a' => 'details', 'start' => $start], $error !== null, 2);
    }

    private function manage(array $booking, ?string $notice): string
    {
        $id = $booking['id'];
        $held = ($booking['state'] ?? 'confirmed') === 'held';
        $body = '<div class="ticket"><h2>' . $this->h($this->t['yours']) . '</h2>'
            . '<p class="ticket__when">' . $this->h($this->when($booking['start'])) . '</p>' . ($this->alsoLine($booking['start']) === '' ? '' : '<p>' . ltrim($this->alsoLine($booking['start'])) . '</p>')
            . '<p>' . $this->h($booking['name']) . ' · ' . $this->h($booking['email']) . '</p>'
            . '<p class="muted">' . $this->h($this->t['keep_link']) . '</p>'
            . ($held ? '<p>' . $this->h($this->t['s3_hold_note']) . '</p><form method="post" action="' . $this->url(['a' => 'confirm', 'id' => $id]) . '"><button class="btn btn--copper">' . $this->h($this->t['s3_confirm']) . '</button></form>' : '')
            . '<div class="actions">' . ($held ? '' : '<a class="btn btn--copper" href="' . $this->url(['a' => 'ics', 'id' => $id]) . '">' . $this->h($this->t['ics']) . '</a>'
            . '<a class="btn btn--petrol" href="' . $this->url(['a' => 'move', 'id' => $id]) . '">' . $this->h($this->t['move']) . '</a>')
            . '<form method="post" action="' . $this->url(['a' => 'cancel', 'id' => $id]) . '">'
            . '<button class="btn btn--line" aria-describedby="cancel-note">' . $this->h($this->t['cancel']) . '</button></form></div>'
            . '<p class="muted" id="cancel-note">' . $this->h($this->t['cancel_sure']) . '</p></div>' . $this->script();
        return $this->page($notice, $body, ['a' => 'manage', 'id' => $id], false, $this->holdMinutes() === null ? 3 : ($held ? 3 : 4), $this->t['yours']);
    }

    /** S9: the privacy notice template, filled from the settings. */
    private function privacy(): string
    {
        $c = $this->config;
        $t = $this->t;
        $contact = ($c['contact_url'] ?? '') !== '' ? $c['contact_url'] : ($c['owner_email'] ?? '');
        $hours = max(0, (int)($c['reminder_hours'] ?? 0));
        $body = '<h2>' . $this->h($t['s9_title']) . '</h2><p class="notice">' . $this->h($t['s9_template']) . '</p>'
            . '<p>' . $this->h(sprintf($t['s9_controller'], $c['provider_name'], $contact)) . '</p>';
        $sections = [
            ['what', $t['s9_what']],
            ['why', $t['s9_why'] . ($hours > 0 && $this->mailer !== null ? sprintf($t['s9_remind'], $hours) : '')
                . (is_string($c['feed_token'] ?? null) && strlen($c['feed_token']) >= 32 ? $t['s9_feed'] : '') // the feed works only with such a token
                . ($this->meeting() !== '' ? sprintf($t['s9_meeting'], $this->meeting()) : '')],
            ['mail', $t['s9_mail']],
            ['keep', sprintf($t['s9_keep'], (int)($c['retention_days'] ?? 180), max(0, (int)($c['backup_days'] ?? 7)))],
            ['spam', $t['s9_spam']],
            ['cookies', $t['s9_cookies']],
            ['rights', $t['s9_rights']],
        ];
        foreach ($sections as [$k, $text]) $body .= '<h3>' . $this->h($t["s9_{$k}_h"]) . '</h3><p>' . $this->h($text) . '</p>';
        return $this->page(null, $body . $this->newLink(), [], false, 0, $t['s9_title']);
    }

    /** The whole HTML page; $here keeps the place for the language switch; $step 1-3 marks the step path. */
    private function page(?string $notice, string $body, array $here = [], bool $alert = false, int $step = 0, ?string $name = null): string
    {
        $c = $this->config;
        $other = $this->lang === 'hu' ? 'en' : 'hu';
        $switch = '<a class="lang" href="' . $this->url($here, $other) . '" lang="' . $other . '">' . $this->h($this->t['lang_other']) . '</a>';
        $logo = Theme::logo($c) === '' ? '' : '<img class="logo" src="' . $this->h(Theme::logo($c)) . '" alt="' . $this->h($c['provider_name']) . '">';
        $steps = '';
        $labels = $this->t['steps'];
        if ($this->holdMinutes() !== null) array_splice($labels, 2, 0, [$this->t['s3_step']]);
        // The title says which page this is (a dot after a digit is a date or number, not a sentence end) and, after a post, how it went (the first sentence of the notice).
        $result = $notice !== null && preg_match('/^.*?(?<!\d)[.!?](?=\s|$)|^.+$/su', $notice, $first) ? $first[0] : null;
        $title = implode(' – ', array_filter([$result, $name ?? ($step > 0 ? $labels[$step - 1] : null), $this->t['title'] . ' – ' . $c['service_name'][$this->lang]]));
        if ($step > 0) {
            foreach ($labels as $i => $label) {
                $state = $i + 1 < $step ? 'done' : ($i + 1 === $step ? 'now' : 'next');
                $steps .= '<li class="step step--' . $state . '"' . ($state === 'now' ? ' aria-current="step"' : '') . '><span class="step__n">' . ($i + 1) . '</span>' . $this->h($label) . '</li>';
            }
            $steps = '<ol class="steps" aria-label="' . $this->h($this->t['step_label']) . '">' . $steps . '</ol>';
        }
        $message = ($notice === null ? '' : '<p class="notice"' . ($alert && ($here['a'] ?? '') === 'details' ? ' id="form-error"' : '') . ' role="' . ($alert ? 'alert' : 'status') . '">' . $this->h($notice) . '</p>')
            . (Demo::on($c) ? '<p class="notice" role="note">' . $this->h($this->t['s10a_notice']) . '</p>' : '');
        return '<!DOCTYPE html><html lang="' . $this->lang . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $this->h($title) . '</title>'
            . '<link rel="stylesheet" href="style.css">' . Theme::head($c) . '</head><body>'
            . '<header class="night"><div class="wrap night__bar">' . $logo . $switch . '</div>'
            . '<div class="wrap night__title"><p class="kicker">' . $this->h($this->t['title']) . '</p><h1>' . $this->h($c['service_name'][$this->lang]) . '</h1>'
            . '<p class="haze">' . $this->h($this->t['with']) . ' ' . $this->h($c['provider_name']) . ' · ' . $this->h(sprintf($this->t['length'], $this->policy->rules['duration_minutes'])) . '</p>'
            . $steps . '</div><div class="arc" aria-hidden="true"></div></header>'
            . '<main class="wrap paper">' . $message . $body . '</main>'
            . '<footer class="wrap"><a href="' . $this->url(['a' => 'privacy']) . '">' . $this->h($this->t['s9_link']) . '</a></footer></body></html>';
    }

    /** The card beside the times: who, how long, where, which zone, what comes next. */
    private function summary(): string
    {
        $c = $this->config;
        $rows = [
            [$this->t['sum_with'], $c['provider_name']],
            [$this->t['sum_length'], sprintf($this->t['length'], $this->policy->rules['duration_minutes'])],
            [$this->t['sum_where'], $c['location'][$this->lang] ?? ''],
            [$this->t['sum_zone'], $this->policy->rules['timezone']],
            [$this->t['sum_next'], $this->t['sum_next_text']],
        ];
        $dl = '';
        foreach ($rows as [$k, $v]) if ($v !== '') $dl .= '<dt>' . $this->h($k) . '</dt><dd>' . $this->h($v) . '</dd>';
        return '<aside class="summary"><h2>' . $this->h($this->t['sum_title']) . '</h2><dl>' . $dl . '</dl></aside>';
    }

    private function newLink(): string
    {
        return '<p><a href="' . $this->url(['a' => 'week']) . '">' . $this->h($this->t['new_booking']) . '</a></p>';
    }

    private function redirect(array $query): array
    {
        return [303, ['Location' => $this->url($query, null, false), 'Cache-Control' => 'no-store'], ''];
    }

    private function url(array $query, ?string $lang = null, bool $escape = true): string
    {
        $url = '?' . http_build_query($query + ['lang' => $lang ?? $this->lang] + ($this->mine === null ? [] : ['tz' => $this->mine->getName()]), '', '&', PHP_QUERY_RFC3986);
        return $escape ? $this->h($url) : $url;
    }

    // ---- S8: the visitor's own zone, shown next to the operator's when the two differ ----

    /** The time in the visitor's zone ("08:00", or "08:00 (hétfő)" on another day); null when there is none or it is the same. */
    private function also(string $start): ?string
    {
        if ($this->mine === null) return null;
        $home = $this->policy->local($start);
        $mine = $home->setTimezone($this->mine);
        if ($mine->getOffset() === $home->getOffset()) return null;
        return $mine->format('H:i') . ($mine->format('Y-m-d') === $home->format('Y-m-d') ? '' : ' (' . $this->t['days'][(int)$mine->format('N') - 1] . ')');
    }

    private function alsoSmall(string $start): string
    {
        $also = $this->also($start);
        return $also === null ? '' : '<small> (' . $this->h($also) . ')</small>';
    }

    /** "Monday, Dec 21": the heading of a day, also the day part of a time's name. */
    private function dayHead(string $date): string
    {
        $d = new DateTimeImmutable($date);
        return sprintf($this->t['day_head'], $this->t['days'][(int)$d->format('N') - 1], $this->t['months_short'][(int)$d->format('n') - 1], (int)$d->format('j'));
    }

    /** The accessible name of a time: the day and the time (and the visitor's own time), so a list of times is not twenty "09:00". */
    private function slotLabel(string $start): string
    {
        $also = $this->also($start);
        $name = $this->dayHead(substr($start, 0, 10)) . ', ' . substr($start, 11, 5);
        return ' aria-label="' . $this->h($also === null ? $name : sprintf($this->t['s8_slot'], $name, $also)) . '"';
    }

    private function alsoLine(string $start): string
    {
        $also = $this->also($start);
        return $also === null ? '' : ' <span class="s8-mine">' . $this->h(sprintf($this->t['s8_line'], $also, $this->mine->getName())) . '</span>';
    }

    private function tzField(): string
    {
        return $this->mine === null ? '' : '<input type="hidden" name="tz" value="' . $this->h($this->mine->getName()) . '">';
    }

    /** The one script of the pages: on a GET without a zone it adds the browser's zone to the address. */
    private function script(): string
    {
        return '<script src="zone.js" data-home="' . $this->h($this->policy->rules['timezone']) . '"' . ($this->ask ? ' data-ask="1"' : '') . '></script>';
    }

    private function when(string $start, ?array $t = null): string
    {
        return $this->date(substr($start, 0, 10), $t) . ' ' . substr($start, 11, 5);
    }

    private function date(string $date, ?array $t = null): string
    {
        $t ??= $this->t;
        $d = new DateTimeImmutable($date);
        return sprintf($t['date'], (int)$d->format('Y'), $t['months'][(int)$d->format('n') - 1], (int)$d->format('j'), $t['days'][(int)$d->format('N') - 1]);
    }

    private function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
