<?php
declare(strict_types=1);
require __DIR__ . '/helper.php';
// Slice S7 HTTP checks: theme stylesheet, logo and text overrides on visitor and operator pages; no overrides, no change.

$dir = sys_get_temp_dir() . '/foglalo-s7-' . bin2hex(random_bytes(4));
mkdir($dir);
$base = json_decode(file_get_contents(__DIR__ . '/../config.example.json'), true, 512, JSON_THROW_ON_ERROR);
$base['min_fill_seconds'] = 0;
$servers = [];
$ports = [];
foreach (['plain' => [], 'empty' => ['theme' => new stdClass(), 'texts' => new stdClass()], 'themed' => [
    'theme' => ['paper' => '#fff8f0', 'copper' => '#336699', 'font' => 'Georgia, serif', 'logo' => 'brand.svg'],
    'texts' => ['hu' => ['sum_title' => 'Amit tudni érdemes', 's5_title' => 'Belső oldal'], 'en' => ['sum_title' => 'Good to know']],
]] as $name => $extra) {
    mkdir("$dir/$name");
    file_put_contents("$dir/$name/config.json", json_encode(['data_file' => "$dir/$name/bookings.json"] + $extra + $base));
    $ports[$name] = freePort();
    $servers[] = serve("$dir/$name/config.json", $ports[$name]);
}
cleanupOnExit($servers, $dir);
$get = fn(string $name, string $path, string $lang = '') => http('GET', $path, [], $lang, $ports[$name]);

try {
    // No overrides: the pages are the same as with empty settings, and carry no theme link
    foreach (['', '?lang=en', '?a=admin', '?a=nonsense'] as $path) {
        [$s1, , $b1] = $get('plain', $path);
        [$s2, , $b2] = $get('empty', $path);
        check($s1 === $s2 && $b1 === $b2 && !str_contains($b1, 'a=theme'), "no overrides, same output for '$path'");
    }
    [$status, $headers, $css] = $get('plain', '?a=theme');
    check($status === 200 && str_contains($headers['content-type'], 'text/css') && trim($css) === ':root { }', 'empty theme stylesheet');

    // Themed: colour token, font and logo reach the stylesheet and the pages
    [$status, $headers, $css] = $get('themed', '?a=theme');
    check($status === 200 && str_contains($headers['content-type'], 'text/css') && str_contains($css, '--paper: #fff8f0;') && str_contains($css, '--copper: #336699;') && str_contains($css, '--font: Georgia, serif;'), 'overridden tokens in the stylesheet');
    check(!str_contains($css, '--ink') && str_contains($headers['content-security-policy'] ?? '', "style-src 'self'"), 'other tokens stay default, policy stays strict');
    [, , $page] = $get('themed', '');
    check(str_contains($page, '<link rel="stylesheet" href="?a=theme">') && str_contains($page, 'src="brand.svg"') && !str_contains($page, '<style') && !str_contains($page, 'style="'), 'visitor page: theme link and logo, no inline style');
    check(strpos($page, 'href="style.css"') < strpos($page, 'a=theme'), 'theme comes after the default stylesheet');

    // Text overrides: per language, on the summary card, and on the operator page (503: no password set)
    check(str_contains($page, 'Amit tudni érdemes') && !str_contains($page, 'A beszélgetésről'), 'Hungarian text overridden');
    check(str_contains($get('themed', '?lang=en')[2], 'Good to know'), 'English text overridden');
    [$status, , $admin] = $get('themed', '?a=admin');
    check($status === 503 && str_contains($admin, 'Belső oldal') && str_contains($admin, 'a=theme') && str_contains($admin, 'src="brand.svg"'), 'operator page: text, theme link and logo');
    check(http('POST', '?a=theme', ['x' => '1'], '', $ports['themed'])[0] === 405, 'theme route is GET only');
} finally {
}
done('HTTP checks');
