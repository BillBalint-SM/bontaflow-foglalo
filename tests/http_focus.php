<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// #3 HTTP checks: the focus script is served on the pages that have the day row; only the form error carries id="form-error";
// the page title does not cut the notice at a number's dot. The focus itself is checked in a real browser (docs/slices/focus.md).

$dir = sys_get_temp_dir() . '/foglalo-focus-' . bin2hex(random_bytes(4));
mkdir($dir);
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config['data_file'] = "$dir/bookings.json";
$config['min_fill_seconds'] = 0;
$config['max_per_address_day'] = 1;
$config['max_per_day'] = 3;
$config['texts'] = ['en' => ['cancelled' => 'Cancelled: 21. March booking. Book again.']];
file_put_contents("$dir/config.json", json_encode($config));
$port0 = freePort();
cleanupOnExit([serve("$dir/config.json", $port0)], $dir);
$title = fn(string $html) => preg_match('~<title>(.*?)</title>~', $html, $m) ? html_entity_decode($m[1]) : '';

[, , $week] = http('GET', '?lang=en');
check(str_contains($week, '<script src="zone.js"'), 'the week page loads the script');
[$s, , $js] = http('GET', 'zone.js');
check($s === 200 && str_contains($js, "addEventListener('focusin'") && str_contains($js, 'scrollIntoView'), 'the script brings a focused time into view');
check(strpos($js, 'focusin') < strpos($js, 'if (!s || !s.dataset.ask) return;'), 'it runs before the script\'s early returns (also with a zone already set or none to ask)');

// The title keeps a date's or number's dot
[, , $cancelled] = http('GET', '?a=week&done=cancelled&lang=en');
check($title($cancelled) === 'Cancelled: 21. March booking. – Time – Book a time – Introductory conversation', 'title cut at the sentence end, not at "21.": ' . $title($cancelled));

// Only the form error has the id: the 422 form has it, the 429 page has not
preg_match('~href="\?a=details&amp;start=([^&"]+)~', $week, $m);
$start = urldecode($m[1]);
[, , $details] = http('GET', '?a=details&start=' . urlencode($start) . '&lang=en');
preg_match('~name="stamp" value="([^"]+)"~', $details, $st);
$form = ['start' => $start, 'stamp' => $st[1], 'website' => ''];
[$s, , $bad] = http('POST', '?a=book&lang=en', $form + ['name' => '', 'email' => 'x']);
check($s === 422 && substr_count($bad, 'id="form-error"') === 1, '422: the form error has the id');
[$s] = http('POST', '?a=book&lang=en', $form + ['name' => 'A B', 'email' => 'a@example.com']);
[$s2, , $limit] = http('POST', '?a=book&lang=en', $form + ['name' => 'A B', 'email' => 'a@example.com']);
check($s === 303 && $s2 === 429 && str_contains($limit, 'role="alert"') && !str_contains($limit, 'id="form-error"'), '429: an alert without the form-error id');
done('HTTP checks');
