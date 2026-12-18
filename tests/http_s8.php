<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// S8 HTTP checks: the visitor's own time zone next to the operator's, and the fallback without it.

$dir = sys_get_temp_dir() . '/foglalo-s8http-' . bin2hex(random_bytes(4));
mkdir($dir);
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config['data_file'] = "$dir/bookings.json";
$config['min_fill_seconds'] = 0;
$config['max_per_address_day'] = 9;
unset($config['smtp']);
file_put_contents("$dir/config.json", json_encode($config));
$port0 = $port = freePort();
cleanupOnExit([serve("$dir/config.json", $port)], $dir);

$noScript = fn(string $html) => preg_replace('~<script[^>]*></script>~', '', $html);
$NY = 'America/New_York';

// Without a zone: as before, plus only the script tag
[$s, $h, $plain] = http('GET', '?lang=en');
check($s === 200, 'week without a zone');
check(str_contains($h['content-security-policy'], "script-src 'self'") && !str_contains($h['content-security-policy'], 'unsafe'), 'script source is self only');
check(!str_contains($plain, '<small>') && !str_contains($plain, 'tz=') && !str_contains($plain, 's8-mine') && !str_contains($plain, 'in your time"'), 'no second time without a zone');
check(preg_match_all('~<script~', $plain) === 1 && str_contains($plain, '<script src="zone.js" data-home="Europe/Budapest" data-ask="1"></script>'), 'one external script, asking for a zone');
[$s, , $js] = http('GET', 'zone.js');
check($s === 200 && str_contains($js, 'resolvedOptions'), 'the script is served');

// Unknown zone, or the operator's own: identical to the plain page (script tag aside)
foreach (['Mars/Base', '', 'Europe/Budapest', str_repeat('x', 300)] as $bad) {
    [$s, , $page] = http('GET', '?lang=en&tz=' . urlencode($bad));
    check($s === 200 && $noScript($page) === $noScript($plain), "zone '" . substr($bad, 0, 12) . "' changes nothing");
}
[, , $same] = http('GET', '?lang=en&tz=Europe/Berlin');
check(!str_contains($same, '<small>') && !str_contains($same, 'in your time"') && !str_contains($same, 'your own time zone'), 'a zone with the same clock time shows nothing extra');
check(str_contains($same, 'tz=Europe%2FBerlin'), 'a valid zone is still carried on in the links');
[$s, , $alias] = http('GET', '?lang=en&tz=Asia/Calcutta');
check($s === 200 && preg_match('~aria-label="[^"]*, 09:00, 13:30 in your time">09:00<small> \(13:30\)</small>~', $alias) === 1, 'an old zone name browsers still send (Asia/Calcutta) shows the second time');
[$s, , $arr] = http('GET', '?lang=en&tz[]=x');
check($s === 200 && $noScript($arr) === $noScript($plain), 'a non-text zone value is ignored');

// A different zone: both times on the week page
[$s, , $week] = http('GET', '?lang=en&tz=' . $NY);
check($s === 200 && str_contains($week, 'your own time zone (America/New_York)'), 'week explains the second time');
check(!str_contains($week, 'data-ask'), 'the script does not ask again');
check(preg_match('~<a class="slot" href="[^"]*tz=America%2FNew_York[^"]*" aria-label="[^"]*, (\d\d:\d\d), (\d\d:\d\d) in your time">\1<small> \(\2\)</small></a>~', $week, $m) === 1, 'slot shows both times and a spoken label');
check(preg_match('~href="([^"]+)" aria-label="[^"]*, 09:00, 0[345]:00 in your time"~', $week) === 1, 'the 09:00 slot reads as early morning in New York');
check(str_contains($week, 'tz=America%2FNew_York&amp;week=') || str_contains($week, 'week=') && str_contains($week, 'tz=America%2FNew_York'), 'navigation keeps the zone');
[, , $hu] = http('GET', '?tz=' . $NY, [], 'hu');
check(str_contains($hu, 'a te időzónádban van (America/New_York)'), 'Hungarian text');

// Details: both times, the zone rides in the form, booking works and nothing about the zone is stored
preg_match('~href="(\?a=details[^"]+)"~', $week, $link);
$detailsUrl = html_entity_decode($link[1]);
[$s, , $details] = http('GET', $detailsUrl);
check($s === 200 && str_contains($details, 'In your time: ') && str_contains($details, '(America/New_York)'), 'details show both times');
check(str_contains($details, '<input type="hidden" name="tz" value="America/New_York">'), 'details carry the zone in the form');
[$s, , $plainDetails] = http('GET', preg_replace('/&tz=[^&]*/', '', $detailsUrl));
check($s === 200 && !str_contains($plainDetails, 'name="tz"') && !str_contains($plainDetails, 'In your time'), 'details without a zone as before');
preg_match('~name="start" value="([^"]+)"~', $details, $start);
preg_match('~name="stamp" value="([^"]+)"~', $details, $stamp);
$form = ['start' => $start[1], 'stamp' => $stamp[1], 'website' => '', 'name' => 'Ada Visitor', 'email' => 'ada@example.com', 'tz' => $NY];
[$s, , $bad] = http('POST', '?a=book&lang=en', ['email' => 'not-an-address'] + $form);
check($s === 422 && str_contains($bad, 'name="tz" value="America/New_York"') && str_contains($bad, 'In your time'), 'a rejected form keeps the zone');
[$s, $h] = http('POST', '?a=book&lang=en', $form);
check($s === 303 && str_contains($h['location'], 'tz=America%2FNew_York') && str_contains($h['location'], 'a=manage'), 'booking redirects to manage with the zone');
$data = file_get_contents("$dir/bookings.json");
check(str_contains($data, 'ada@example.com') && !str_contains($data, 'New_York') && !str_contains($data, 'tz'), 'the zone is never stored');
[$s, , $manage] = http('GET', $h['location']);
check($s === 200 && str_contains($manage, 'In your time: ') && str_contains($manage, '<script src="zone.js"'), 'manage shows both times');
[, , $manageBase] = http('GET', preg_replace('/&?tz=[^&]*/', '', $h['location']));
check(!str_contains($manageBase, 'In your time') && str_contains($manageBase, 'data-ask="1"'), 'manage without a zone as before');

// Booking without any zone field still works (the value is never required)
preg_match_all('~start=(\d{4}-\d{2}-\d{2})%20(\d{2})%3A(\d{2})~', $plain, $all, PREG_SET_ORDER);
$other = array_values(array_filter($all, fn($m) => $m[1] !== substr($start[1], 0, 10)));
check($other !== [], 'a free time on another day');
$start2 = "{$other[0][1]} {$other[0][2]}:{$other[0][3]}";
[$s, , $d2] = http('GET', '?a=details&lang=en&start=' . urlencode($start2));
check($s === 200 && preg_match('~name="stamp" value="([^"]+)"~', $d2, $st2) === 1, 'details without a zone');
[$s, $h] = http('POST', '?a=book&lang=en', ['start' => $start2, 'stamp' => $st2[1], 'website' => '', 'name' => 'Bo', 'email' => 'bo@example.com']);
check($s === 303 && !str_contains($h['location'], 'tz='), 'booking without a zone works');

// Reschedule view keeps the zone and the buttons say both times
preg_match('~a=manage&amp;id=([^&"]+)|id=([A-Za-z0-9_-]+)~', $manage, $idm);
[$s, , $move] = http('GET', '?a=move&lang=en&tz=' . $NY . '&id=' . ($idm[1] ?: $idm[2]));
check($s === 200 && str_contains($move, '<input type="hidden" name="tz" value="America/New_York">') && str_contains($move, ' in your time">'), 'move view carries the zone and both times');
done('HTTP checks');
