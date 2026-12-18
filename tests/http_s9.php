<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// S9 HTTP checks: the privacy notice template is served, filled from the settings, linked from every page.

$dir = sys_get_temp_dir() . '/foglalo-s9http-' . bin2hex(random_bytes(4));
mkdir($dir);
$config = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$config['data_file'] = "$dir/bookings.json";
$config['provider_name'] = 'Példa Műhely <b>';
$config['contact_url'] = 'https://example.com/kapcsolat';
$config['retention_days'] = 42;
$config['backup_days'] = 5;
unset($config['smtp']);
file_put_contents("$dir/config.json", json_encode($config));
$port0 = freePort();
cleanupOnExit([serve("$dir/config.json", $port0)], $dir);

[$s, $h, $hu] = http('GET', '?a=privacy&lang=hu');
check($s === 200 && str_contains($hu, 'Adatkezelési tájékoztató') && str_contains($hu, 'Ez egy sablon, nem jogi tanács'), 'Hungarian notice, marked as a template');
check(str_contains($hu, 'Példa Műhely &lt;b&gt;') && !str_contains($hu, '<b>') && str_contains($hu, 'https://example.com/kapcsolat'), 'operator name (escaped) and contact come from the settings');
check(str_contains($hu, '42 nappal') && str_contains($hu, 'legfeljebb 5 napig'), 'retention and backup days come from the settings');
check(str_contains($hu, 'saját levelezőszerverén') && !str_contains($hu, 'emlékeztető levelet'), 'mail is the operator\'s own; no reminder sentence while reminders are off');
check(isset($h['content-security-policy']) && ($h['referrer-policy'] ?? '') === 'no-referrer', 'the usual security headers are on');

[$s, , $en] = http('GET', '?a=privacy&lang=en');
check($s === 200 && str_contains($en, 'Privacy notice') && str_contains($en, 'This is a template, not legal advice') && str_contains($en, '42 days') && str_contains($en, 'at most 5 days'), 'English notice, template mark, numbers');
check(str_contains($en, "operator's own mail server") || str_contains($en, 'operator&#039;s own mail server'), 'English: mail is the operator\'s own');

// Linked from the pages
foreach (['?lang=en', '?a=nothing&lang=en', '?a=details&start=2026-01-05+10:00&lang=en'] as $path) {
    [, , $page] = http('GET', $path);
    check(str_contains($page, '<a href="?a=privacy&amp;lang=en">Privacy</a>'), "footer link on $path");
}
[, , $page] = http('GET', '?lang=hu');
check(str_contains($page, '<a href="?a=privacy&amp;lang=hu">Adatkezelés</a>'), 'Hungarian footer link');

// Feed and meeting link: a sentence each, only when set
check(!str_contains($en, 'calendar feed') && !str_contains($en, 'video service'), 'no feed or video sentence while both are off');
$config['feed_token'] = str_repeat('f', 32);
$config['meeting_url'] = 'https://meet.example.com/room';
file_put_contents("$dir/config.json", json_encode($config));
[, , $on] = http('GET', '?a=privacy&lang=en');
check(str_contains($on, 'through a private calendar feed') && str_contains($on, 'on a video service, at this address: https://meet.example.com/room'), 'feed and video sentences with their settings');
[, , $onHu] = http('GET', '?a=privacy&lang=hu');
check(str_contains($onHu, 'privát naptárcsatornán') && str_contains($onHu, 'videós szolgáltatáson zajlik, ezen a címen: https://meet.example.com/room'), 'the same in Hungarian');
$config['feed_token'] = 'short';
$config['meeting_url'] = 'not a link';
file_put_contents("$dir/config.json", json_encode($config));
[, , $off] = http('GET', '?a=privacy&lang=en');
check(!str_contains($off, 'calendar feed') && !str_contains($off, 'video service'), 'a too-short token or a bad link adds nothing');

// The operator area links the notice too
[, , $admin] = http('GET', '?a=admin&lang=en');
check(str_contains($admin, '<a href="?a=privacy&amp;lang=en">Privacy</a>'), 'privacy link on the operator page');

// Without a contact address setting the owner's email is the contact
$config['contact_url'] = '';
file_put_contents("$dir/config.json", json_encode($config));
[, , $fallback] = http('GET', '?a=privacy&lang=en');
check(str_contains($fallback, 'Contact: owner@example.com'), 'the owner email is the contact when there is no contact page');

[$s, $h] = http('POST', '?a=privacy', ['x' => 'y']);
check($s === 405 && ($h['allow'] ?? '') === 'GET', 'the notice accepts GET only');
done('HTTP checks');
