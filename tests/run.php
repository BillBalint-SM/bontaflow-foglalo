<?php
declare(strict_types=1);
// Run: php tests/run.php — runs every unit_*.php and http_*.php file in this folder, one process each.
// Exits non-zero if any file fails. New slices add their own files; the core files and helper.php stay untouched.

$total = ['unit' => 0, 'http' => 0];
$failed = [];
foreach (['unit', 'http'] as $kind) {
    $files = glob(__DIR__ . "/{$kind}_*.php");
    sort($files);
    foreach ($files as $file) {
        $proc = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        if ($code === 0 && preg_match('/^PASS (\d+)/', $out, $m) === 1) {
            $total[$kind] += (int)$m[1];
            echo basename($file) . ': ' . trim($out) . "\n";
        } else {
            $failed[] = basename($file);
            echo basename($file) . ": FAILED (exit $code)\n" . trim($out . $err) . "\n";
        }
    }
}
echo "Total: {$total['unit']} unit checks, {$total['http']} HTTP checks\n";
if ($failed) { fwrite(STDERR, 'FAILED: ' . implode(', ', $failed) . "\n"); exit(1); }
echo "ALL PASS\n";
