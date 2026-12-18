<?php
// Test helper: a tiny SMTP server on 127.0.0.1. Usage: php fake_smtp.php PORT DIR [fail]
// Saves each message's DATA as DIR/<n>.eml with the envelope recipient on the first line; "fail" answers 550 to RCPT.
[, $port, $dir] = $argv;
$fail = ($argv[3] ?? '') === 'fail';
$server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $error);
if (!$server) { fwrite(STDERR, $error); exit(1); }
$n = 0;
while ($c = @stream_socket_accept($server, 60)) {
    fwrite($c, "220 fake\r\n");
    $rcpt = '';
    while (($line = fgets($c)) !== false) {
        $cmd = strtoupper(substr(trim($line), 0, 4));
        if ($cmd === 'AUTH') { fwrite($c, "334 VXNlcm5hbWU6\r\n"); fgets($c); fwrite($c, "334 UGFzc3dvcmQ6\r\n"); fgets($c); fwrite($c, "235 ok\r\n"); }
        elseif ($cmd === 'EHLO') fwrite($c, "250-fake\r\n250 AUTH LOGIN\r\n");
        elseif ($cmd === 'MAIL') fwrite($c, "250 ok\r\n");
        elseif ($cmd === 'RCPT') { $rcpt = trim(substr($line, 8)); fwrite($c, $fail ? "550 no\r\n" : "250 ok\r\n"); }
        elseif ($cmd === 'DATA') {
            fwrite($c, "354 go\r\n");
            $data = '';
            while (($l = fgets($c)) !== false && $l !== ".\r\n") $data .= $l;
            file_put_contents("$dir/" . (++$n) . '.eml', "$rcpt\n$data");
            fwrite($c, "250 queued\r\n");
        } elseif ($cmd === 'QUIT') { fwrite($c, "221 bye\r\n"); break; }
        else fwrite($c, "250 ok\r\n");
    }
    fclose($c);
}
