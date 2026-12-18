<?php
declare(strict_types=1);

/**
 * Plain-text mail over SMTP, no dependencies. Encryption 'ssl' (implicit TLS, port 465) or 'starttls' (587), both with
 * certificate checks; 'none' only to this machine (the test server). Visitor text never goes into a header except the
 * bare address and the subject, which is MIME-encoded.
 */
final class Mailer
{
    public function __construct(private array $smtp)
    {
        foreach (['host', 'port', 'encryption', 'from'] as $k) if (empty($smtp[$k])) throw new RuntimeException("SMTP setting missing: $k");
        if (!in_array($smtp['encryption'], ['ssl', 'starttls', 'none'], true)) throw new RuntimeException('SMTP encryption must be ssl, starttls or none.');
        if ($smtp['encryption'] === 'none' && !in_array($smtp['host'], ['127.0.0.1', 'localhost', '::1'], true)) {
            throw new RuntimeException('Unencrypted SMTP is allowed only to this machine.');
        }
    }

    public function send(string $to, string $subject, string $text): void
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) throw new InvalidArgumentException('Bad recipient.');
        $s = $this->smtp;
        $tls = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $s['host']]]);
        $scheme = $s['encryption'] === 'ssl' ? 'ssl' : 'tcp';
        $c = @stream_socket_client("$scheme://{$s['host']}:{$s['port']}", $errno, $error, 15, STREAM_CLIENT_CONNECT, $tls);
        if (!$c) throw new RuntimeException("SMTP connect failed: $error");
        stream_set_timeout($c, 15);
        try {
            $this->expect($c, 220);
            $host = 'foglalo.local';
            $this->cmd($c, "EHLO $host", 250);
            if ($s['encryption'] === 'starttls') {
                $this->cmd($c, 'STARTTLS', 220);
                if (!stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('STARTTLS failed.');
                $this->cmd($c, "EHLO $host", 250);
            }
            if (!empty($s['username'])) {
                $this->cmd($c, 'AUTH LOGIN', 334);
                $this->cmd($c, base64_encode($s['username']), 334);
                $this->cmd($c, base64_encode($s['password'] ?? ''), 235);
            }
            $this->cmd($c, "MAIL FROM:<{$s['from']}>", 250);
            $this->cmd($c, "RCPT TO:<$to>", 250);
            $this->cmd($c, 'DATA', 354);
            $this->cmd($c, $this->message($to, $subject, $text) . "\r\n.", 250);
            $this->cmd($c, 'QUIT', 221);
        } finally {
            fclose($c);
        }
    }

    public function message(string $to, string $subject, string $text): string
    {
        $s = $this->smtp;
        $domain = substr(strrchr($s['from'], '@'), 1);
        $from = empty($s['from_name']) ? $s['from'] : mb_encode_mimeheader($s['from_name'], 'UTF-8', 'B') . " <{$s['from']}>";
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            "From: $from",
            "To: <$to>",
            'Subject: ' . mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n"),
            'Message-ID: <' . bin2hex(random_bytes(12)) . "@$domain>",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Auto-Submitted: auto-generated',
        ];
        return implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $text)), 76, "\r\n"));
    }

    private function cmd($c, string $line, int $code): void
    {
        fwrite($c, "$line\r\n");
        $this->expect($c, $code);
    }

    private function expect($c, int $code): void
    {
        do {
            $line = fgets($c, 1024);
            if ($line === false) throw new RuntimeException('SMTP connection closed.');
        } while (isset($line[3]) && $line[3] === '-');
        if ((int)substr($line, 0, 3) !== $code) throw new RuntimeException('SMTP said: ' . trim($line));
    }
}
