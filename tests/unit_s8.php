<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// S8 unit checks: the texts file has the same keys in both languages, and the browser script stays small and inline-free.

$texts = require __DIR__ . '/../src/texts/s8.php';
check(array_keys($texts['hu']) === array_keys($texts['en']), 'HU and EN have the same keys');
check($texts['hu'] !== [] && count(array_filter(array_keys($texts['hu']), fn($k) => !str_starts_with($k, 's8_'))) === 0, 'every key is prefixed s8_');
foreach (['hu', 'en'] as $lang) foreach ($texts[$lang] as $key => $text) check(is_string($text) && $text !== '', "$lang $key is text");
check(substr_count($texts['hu']['s8_slot'], '%s') === 2 && substr_count($texts['en']['s8_slot'], '%s') === 2, 'slot label takes two values');
$js = file_get_contents(__DIR__ . '/../public/zone.js');
check(strlen($js) < 1500, 'the script is small');
check(!preg_match('/\b(fetch|XMLHttpRequest|localStorage|sessionStorage|document\.cookie|eval)\b/', $js), 'the script sends and stores nothing');
check(str_contains($js, 'dataset.ask'), 'the script acts only when the page asks for a zone');
done();
