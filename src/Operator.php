<?php
declare(strict_types=1);
require_once __DIR__ . '/Setup.php';

/**
 * The operator area (?a=admin): one password (hash in the settings), a server-side session behind an HttpOnly,
 * SameSite=Strict cookie, a CSRF token in every form, a lockout after repeated failed sign-ins. Lists today's and
 * coming bookings, cancels one (mailing the visitor through $cancel), blocks and unblocks times.
 * State (sessions, failed sign-ins) lives in operator.json next to the bookings file.
 * shortcut: the lockout counts failures for the whole area, not per address (shared hosts hide the real address);
 * an attacker can keep the operator out while they keep guessing; move to per-address counters if that matters.
 */
final class Operator
{
    private const COOKIE = 'foglalo_operator';
    private const SESSION_SECONDS = 28800;
    private const FAIL_LIMIT = 5;
    private const LOCK_SECONDS = 900;

    private DateTimeImmutable $now;

    public function __construct(private array $config, private Policy $policy, private Store $store, private array $t,
        private string $lang, private Closure $cancel) {}

    /** @return array{int, array<string,string>, string} status, extra headers, HTML */
    public function handle(string $method, array $post, array $cookies, DateTimeImmutable $now, bool $secure, ?string $done = null): array
    {
        $this->now = $now;
        $private = ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];
        $hash = $this->config['operator_password_hash'] ?? '';
        if (!is_string($hash) || $hash === '') return [503, $private, $this->frame($this->t['s5_not_set'], '', true)];
        $cookie = is_string($cookies[self::COOKIE] ?? null) ? $cookies[self::COOKIE] : '';
        $csrf = $this->csrf($cookie, $now);
        if ($method === 'GET') {
            if ($csrf !== null && ($_GET['view'] ?? '') === 'setup') return [200, $private, $this->setup($csrf, null)]; // S6: the route list is the app's, so the view is picked here
            $notice = $done === null ? null : ($this->t['s5_done_' . $done] ?? null);
            return $csrf === null ? [200, $private, $this->login(null)] : [200, $private, $this->lists($csrf, $notice)];
        }
        $do = is_string($post['do'] ?? null) ? $post['do'] : '';
        if ($do === 'login') return $this->signIn($post, $hash, $now, $secure, $private);
        if ($csrf === null || !is_string($post['csrf'] ?? null) || !hash_equals($csrf, $post['csrf'])) {
            return [403, $private, $csrf === null ? $this->login($this->t['s5_csrf'], true) : $this->lists($csrf, $this->t['s5_csrf'], true)];
        }
        if ($do === 'logout') {
            $this->state(function (array &$s) use ($cookie) { unset($s['sessions'][hash('sha256', $cookie)]); });
            return $this->back($private + ['Set-Cookie' => $this->cookie('', 0, $secure)], 'out');
        }
        if ($do === 'testmail') {
            $error = empty($this->config['smtp']) ? null : Setup::testMail($this->config, (string)($this->config['owner_email'] ?? ''), $this->t);
            $notice = empty($this->config['smtp']) ? $this->t['s6_test_no_smtp'] : ($error === null ? $this->t['s6_test_sent'] : sprintf($this->t['s6_test_failed'], $error));
            return [200, $private, $this->setup($csrf, $notice, empty($this->config['smtp']) || $error !== null)];
        }
        $id = is_string($post['id'] ?? null) ? $post['id'] : '';
        try {
            if ($do === 'cancel' && $this->isBooking($id)) {
                ($this->cancel)($id);
                return $this->back($private, 'cancelled');
            }
            if ($do === 'unblock' && !$this->isBooking($id)) {
                $this->store->cancel($id);
                return $this->back($private, 'unblocked');
            }
            if ($do === 'block') {
                $date = is_string($post['date'] ?? null) ? $post['date'] : '';
                $this->store->block($this->policy, "$date " . ($post['from'] ?? ''), "$date " . ($post['to'] ?? ''), is_string($post['note'] ?? null) ? $post['note'] : '');
                return $this->back($private, 'blocked');
            }
        } catch (OutOfBoundsException) {
            return $this->back($private, null);
        } catch (InvalidArgumentException|RuntimeException|TypeError) {
            return [422, $private, $this->lists($csrf, $this->t['s5_invalid_block'], true)];
        }
        return [400, $private, $this->frame($this->t['error'], '')];
    }

    private function signIn(array $post, string $hash, DateTimeImmutable $now, bool $secure, array $private): array
    {
        if (!$this->loginTokenOk($post['token'] ?? null, $hash, $now)) return [403, $private, $this->login($this->t['s5_csrf'], true)];
        $password = is_string($post['password'] ?? null) ? $post['password'] : '';
        $session = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(16));
        $result = $this->state(function (array &$s) use ($password, $hash, $now, $session, $csrf) {
            $t = $now->getTimestamp();
            $s['fails'] = array_values(array_filter($s['fails'] ?? [], fn($f) => $f > $t - self::LOCK_SECONDS));
            $s['sessions'] = array_filter($s['sessions'] ?? [], fn($x) => $x['exp'] > $t);
            if (count($s['fails']) >= self::FAIL_LIMIT) return 'locked';
            if (!password_verify($password, $hash)) { $s['fails'][] = $t; return 'wrong'; }
            $s['fails'] = [];
            $s['sessions'][hash('sha256', $session)] = ['exp' => $t + self::SESSION_SECONDS, 'csrf' => $csrf];
            return 'ok';
        });
        if ($result === 'locked') return [429, $private + ['Retry-After' => (string)self::LOCK_SECONDS], $this->login($this->t['s5_locked'], true)];
        if ($result === 'wrong') return [401, $private, $this->login($this->t['s5_wrong'], true)];
        return $this->back($private + ['Set-Cookie' => $this->cookie($session, self::SESSION_SECONDS, $secure)], null);
    }

    /** The CSRF token of a live session, or null when the cookie is missing, unknown or expired. */
    private function csrf(string $cookie, DateTimeImmutable $now): ?string
    {
        if (!preg_match('/^[0-9a-f]{64}$/', $cookie)) return null;
        $s = $this->state(fn(array &$s) => $s['sessions'][hash('sha256', $cookie)] ?? null, false);
        return $s !== null && $s['exp'] > $now->getTimestamp() ? $s['csrf'] : null;
    }

    /** The sign-in form has no session yet, so its token is signed with the password hash and expires after two hours. */
    private function loginToken(string $hash, DateTimeImmutable $now): string
    {
        $t = (string)$now->getTimestamp();
        return $t . '.' . hash_hmac('sha256', "login|$t", $hash);
    }

    private function loginTokenOk(mixed $token, string $hash, DateTimeImmutable $now): bool
    {
        if (!is_string($token) || !preg_match('/^(\d{1,12})\.([0-9a-f]{64})$/', $token, $m)) return false;
        $age = $now->getTimestamp() - (int)$m[1];
        return $age >= 0 && $age <= 7200 && hash_equals(hash_hmac('sha256', "login|$m[1]", $hash), $m[2]);
    }

    /** Searches bookings and blocks alike (the store's get() hides blocks from the visitor routes). */
    private function isBooking(string $id): bool
    {
        foreach ($this->store->all() as $row) if (hash_equals($row['id'], $id)) return empty($row['block']);
        throw new OutOfBoundsException('Not found.');
    }

    private function cookie(string $value, int $seconds, bool $secure): string
    {
        return self::COOKIE . "=$value; Path=/; Max-Age=$seconds; HttpOnly; SameSite=Strict" . ($secure ? '; Secure' : '');
    }

    private function back(array $headers, ?string $done): array
    {
        return [303, $headers + ['Location' => '?' . http_build_query(['a' => 'admin', 'lang' => $this->lang] + ($done === null ? [] : ['done' => $done]))], ''];
    }

    /** Reads the state under a lock; with $write the change is saved (temp file and rename). */
    private function state(callable $change, bool $write = true): mixed
    {
        $file = dirname($this->config['data_file']) . '/operator.json';
        $lock = fopen("$file.lock", 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Cannot lock operator state.');
        try {
            $s = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
            $s = is_array($s) ? $s : [];
            $result = $change($s);
            if ($write) {
                $tmp = "$file." . bin2hex(random_bytes(4)) . '.tmp';
                if (file_put_contents($tmp, json_encode($s)) === false || !chmod($tmp, 0600) || !rename($tmp, $file)) {
                    @unlink($tmp);
                    throw new RuntimeException('Cannot save operator state.');
                }
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    // ---- views ----

    private function login(?string $error, bool $alert = false): string
    {
        $hash = $this->config['operator_password_hash'];
        $form = '<div class="sheet"><h2>' . $this->h($this->t['s5_sign_in']) . '</h2>'
            . '<form method="post" action="' . $this->url([]) . '"><input type="hidden" name="do" value="login">'
            . '<input type="hidden" name="token" value="' . $this->loginToken($hash, $this->now) . '">'
            . '<label>' . $this->h($this->t['s5_password']) . '<input name="password" type="password" required autocomplete="current-password"></label>'
            . '<button>' . $this->h($this->t['s5_sign_in']) . '</button></form></div>';
        return $this->frame($error, $form, $alert);
    }

    private function lists(string $csrf, ?string $notice, bool $alert = false): string
    {
        $today = $this->now->setTimezone(new DateTimeZone($this->policy->rules['timezone']))->format('Y-m-d');
        $rows = array_filter($this->store->all(), fn($r) => substr($r['start'], 0, 10) >= $today);
        usort($rows, fn($a, $b) => strcmp($a['start'], $b['start']));
        $post = fn(string $do, string $id, string $label, string $class, string $about) => '<form method="post" action="' . $this->url([]) . '">'
            . '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="id" value="' . $this->h($id) . '">'
            . '<button class="btn ' . $class . '" aria-label="' . $this->h(sprintf($this->t['a11y_button_for'], $label, $about)) . '">' . $this->h($label) . '</button></form>';
        $bookings = $blocks = '';
        foreach ($rows as $r) {
            if (empty($r['block'])) {
                $bookings .= '<div class="ticket"><p class="ticket__when">' . $this->h($this->when($r['start'])) . '</p><p>' . $this->h($r['name']) . ' · ' . $this->h($r['email']) . '</p>'
                    . (($r['state'] ?? 'confirmed') === 'held' ? '<p class="held">' . $this->h($this->t['polish_held']) . '</p>' : '')
                    . '<div class="actions">' . $post('cancel', $r['id'], $this->t['s5_cancel'], 'btn--line', $r['name'] . ', ' . $this->when($r['start'])) . '</div></div>';
            } else {
                $blocks .= '<div class="ticket"><p class="ticket__when">' . $this->h($this->when($r['start']) . '–' . substr($r['end'], 11, 5)) . '</p>'
                    . ($r['note'] === '' ? '' : '<p>' . $this->h($r['note']) . '</p>')
                    . '<div class="actions">' . $post('unblock', $r['id'], $this->t['s5_unblock'], 'btn--line', $this->when($r['start']) . '–' . substr($r['end'], 11, 5)) . '</div></div>';
            }
        }
        $form = '<div class="sheet"><h2>' . $this->h($this->t['s5_block_title']) . '</h2><form method="post" action="' . $this->url([]) . '">'
            . '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="do" value="block">'
            . '<label>' . $this->h($this->t['s5_date']) . '<input name="date" type="date" required value="' . $today . '"></label>'
            . '<label>' . $this->h($this->t['s5_from']) . '<input name="from" type="time" required></label>'
            . '<label>' . $this->h($this->t['s5_to']) . '<input name="to" type="time" required></label>'
            . '<label>' . $this->h($this->t['s5_note']) . '<input name="note" maxlength="200"></label>'
            . '<button>' . $this->h($this->t['s5_block']) . '</button></form></div>';
        $out = '<p><a href="' . $this->url(['view' => 'setup']) . '">' . $this->h($this->t['s6_link']) . '</a></p>'
            . '<form method="post" action="' . $this->url([]) . '"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="do" value="logout">'
            . '<button class="btn btn--line">' . $this->h($this->t['s5_sign_out']) . '</button></form>';
        $body = '<h2>' . $this->h($this->t['s5_bookings']) . '</h2>' . ($bookings ?: '<p class="empty">' . $this->h($this->t['s5_none']) . '</p>')
            . '<h2>' . $this->h($this->t['s5_blocks']) . '</h2>' . ($blocks ?: '<p class="empty">' . $this->h($this->t['s5_no_blocks']) . '</p>') . $form . $out;
        return $this->frame($notice, $body, $alert);
    }

    /** The setup check (S6): every check as one line, and a button for a test mail to the operator's own address. */
    private function setup(string $csrf, ?string $notice, bool $alert = false): string
    {
        $results = Setup::run($this->config, Setup::configPath(), $this->now);
        $red = Setup::red($results);
        $items = '';
        foreach (Setup::lines($results, $this->t) as [$level, $text]) {
            $items .= '<li class="setup setup--' . $level . '"><strong>' . $this->h($this->t["s6_level_$level"]) . '</strong> ' . $this->h($text) . '</li>';
        }
        $body = '<h2>' . $this->h($this->t['s6_title']) . '</h2><p role="status">' . $this->h($red === 0 ? $this->t['s6_green'] : sprintf($this->t['s6_not_green'], $red)) . '</p><ul>' . $items . '</ul>'
            . '<form method="post" action="' . $this->url(['view' => 'setup']) . '"><input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="do" value="testmail">'
            . '<button class="btn btn--line">' . $this->h($this->t['s6_test_mail']) . '</button></form>'
            . '<p><a href="' . $this->url([]) . '">' . $this->h($this->t['s6_back']) . '</a></p>';
        return $this->frame($notice, $body, $alert);
    }

    /** The page frame in the same look as the visitor pages (their own frame is private to the App). */
    private function frame(?string $notice, string $body, bool $alert = false): string
    {
        $other = $this->lang === 'hu' ? 'en' : 'hu';
        $message = ($notice === null ? '' : '<p class="notice" role="' . ($alert ? 'alert' : 'status') . '">' . $this->h($notice) . '</p>')
            . (Demo::on($this->config) ? '<p class="notice" role="note">' . $this->h($this->t['s10a_notice']) . '</p>' : '');
        $logo = Theme::logo($this->config) === '' ? '' : '<img class="logo" src="' . $this->h(Theme::logo($this->config)) . '" alt="' . $this->h($this->config['provider_name']) . '">';
        return '<!DOCTYPE html><html lang="' . $this->lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . $this->h($this->t['s5_title']) . '</title><link rel="stylesheet" href="style.css">' . Theme::head($this->config) . '</head><body>'
            . '<header class="night"><div class="wrap night__bar">' . $logo . '<a class="lang" href="' . $this->url([], $other) . '" lang="' . $other . '">' . $this->h($this->t['lang_other']) . '</a></div>'
            . '<div class="wrap night__title"><p class="kicker">' . $this->h($this->config['provider_name']) . '</p><h1>' . $this->h($this->t['s5_title']) . '</h1></div>'
            . '<div class="arc" aria-hidden="true"></div></header><main class="wrap paper">' . $message . $body . '</main>'
            . '<footer class="wrap"><a href="?a=privacy&amp;lang=' . $this->lang . '">' . $this->h($this->t['s9_link']) . '</a></footer></body></html>';
    }

    private function url(array $query, ?string $lang = null): string
    {
        return $this->h('?' . http_build_query(['a' => 'admin', 'lang' => $lang ?? $this->lang] + $query));
    }

    private function when(string $start): string
    {
        $d = new DateTimeImmutable(substr($start, 0, 10));
        return sprintf($this->t['date'], (int)$d->format('Y'), $this->t['months'][(int)$d->format('n') - 1], (int)$d->format('j'), $this->t['days'][(int)$d->format('N') - 1]) . ' ' . substr($start, 11, 5);
    }

    private function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
