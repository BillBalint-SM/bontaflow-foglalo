<?php
declare(strict_types=1);
// Sets the operator password: php bin/password.php [path/to/config.json]
// Reads the password from the terminal (or from the first line of stdin when piped), stores only its hash in the settings.

$path = $argv[1] ?? getenv('FOGLALO_CONFIG') ?: __DIR__ . '/../config.json';
$config = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
if (!is_array($config)) { fwrite(STDERR, "Cannot read the settings file: $path\n"); exit(1); }

$tty = function_exists('posix_isatty') && posix_isatty(STDIN);
$ask = function (string $prompt) use ($tty): string {
    fwrite(STDERR, $prompt);
    if ($tty) system('stty -echo');
    $line = rtrim((string)fgets(STDIN), "\r\n");
    if ($tty) { system('stty echo'); fwrite(STDERR, "\n"); }
    return $line;
};
$password = $ask('New operator password (at least 12 characters): ');
if ($tty && $ask('Again: ') !== $password) { fwrite(STDERR, "The two passwords differ.\n"); exit(1); }
if (mb_strlen($password) < 12) { fwrite(STDERR, "Too short: use at least 12 characters.\n"); exit(1); }

$config['operator_password_hash'] = password_hash($password, PASSWORD_DEFAULT);
$tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
if (file_put_contents($tmp, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n") === false
    || !chmod($tmp, fileperms($path) & 0777) || !rename($tmp, $path)) { @unlink($tmp); fwrite(STDERR, "Cannot save the settings file.\n"); exit(1); }
fwrite(STDERR, "Password hash saved in $path\n");
