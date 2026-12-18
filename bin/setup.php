<?php
declare(strict_types=1);
// The setup check: php bin/setup.php [path/to/config.json] [--lang=hu|en] [--mail[=address]] [--now=2026-01-05T10:00:00+01:00]
// Prints one line per check and exits 1 while anything is red (2 when the settings file cannot be read).
// --mail sends a test mail (to owner_email, or to the address given). --now fixes the clock (for tests).
require __DIR__ . '/../src/Setup.php';

$now = new DateTimeImmutable('now');
$path = null;
$lang = 'hu';
$mail = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--now=')) {
        try { $now = new DateTimeImmutable(substr($arg, 6)); } catch (Exception) { fwrite(STDERR, "Bad --now value.\n"); exit(2); }
    } elseif (str_starts_with($arg, '--lang=')) {
        $lang = substr($arg, 7);
    } elseif ($arg === '--mail' || str_starts_with($arg, '--mail=')) {
        $mail = substr($arg, 7);
    } else {
        $path = $arg;
    }
}
$path ??= Setup::configPath();
$config = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;
if (!is_array($config)) { fwrite(STDERR, "Cannot read the settings file: $path\n"); exit(2); }
$texts = Texts::override(Texts::load(__DIR__ . '/../src/texts'), $config['texts'] ?? null);
if (!isset($texts[$lang])) { fwrite(STDERR, "Unknown language: $lang\n"); exit(2); }
$t = $texts[$lang];

$results = Setup::run($config, $path, $now);
if ($mail !== null) {
    $to = $mail === '' ? (string)($config['owner_email'] ?? '') : $mail;
    $error = empty($config['smtp']) ? null : Setup::testMail($config, $to, $t);
    $results[] = empty($config['smtp']) ? ['red', 's6_test_no_smtp', []] : ($error === null ? ['ok', 's6_test_sent', []] : ['red', 's6_test_failed', [$error]]);
}
foreach (Setup::lines($results, $t) as [$level, $text]) echo '[' . $t["s6_level_$level"] . '] ' . $text . "\n";
$red = Setup::red($results);
echo "\n" . ($red === 0 ? $t['s6_green'] : sprintf($t['s6_not_green'], $red)) . "\n";
exit($red === 0 ? 0 : 1);
