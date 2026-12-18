<?php
declare(strict_types=1);

/**
 * The `theme` setting: a flat map of CSS token names (the custom properties in public/style.css, without `--`) to values,
 * plus `logo`. Served as a stylesheet by the `theme` route, so the content security policy stays strict (no inline styles).
 * Values are limited to a safe character set, so one cannot close the declaration or the rule.
 */
final class Theme
{
    private const COLORS = ['paper', 'white', 'ice', 'copper', 'teal', 'petrol', 'ink', 'night', 'tray', 'haze', 'muted', 'copper-deep', 'ice-edge', 'copper-edge'];
    private const FONTS = ['font', 'font-voice'];

    /** @return array<string,string> token => value, valid ones only */
    public static function tokens(array $config): array
    {
        $out = [];
        foreach (self::entries($config) as $key => $value) {
            if ($key !== 'logo' && self::valid($key, $value)) $out[$key] = $value;
        }
        return $out;
    }

    /** The logo file (relative to the public folder): the theme's, else the older top-level `logo` setting. */
    public static function logo(array $config): string
    {
        $logo = self::entries($config)['logo'] ?? null;
        return is_string($logo) && $logo !== '' ? $logo : (string)($config['logo'] ?? '');
    }

    /** Link to the theme stylesheet for the page head; empty without overrides, so the output stays as it was. */
    public static function head(array $config): string
    {
        return self::tokens($config) === [] ? '' : '<link rel="stylesheet" href="?a=theme">';
    }

    public static function css(array $config): string
    {
        $css = '';
        foreach (self::tokens($config) as $key => $value) $css .= "--$key: $value; ";
        return ":root { $css}\n";
    }

    /** Problems for the setup check: unknown keys and values that were left out. @return list<string> */
    public static function problems(array $config): array
    {
        $out = [];
        if (isset($config['theme']) && !is_array($config['theme'])) return ['theme: must be an object'];
        foreach (self::entries($config) as $key => $value) {
            if ($key === 'logo') { if (!is_string($value)) $out[] = 'theme.logo: must be a file name'; }
            elseif (!in_array($key, [...self::COLORS, ...self::FONTS], true)) $out[] = "theme.$key: unknown key";
            elseif ($key !== 'logo' && !self::valid($key, $value)) $out[] = "theme.$key: value not allowed";
        }
        return $out;
    }

    private static function entries(array $config): array
    {
        return is_array($config['theme'] ?? null) ? $config['theme'] : [];
    }

    /** Every "(" closes and none closes first, so a value cannot swallow the rest of the declaration. */
    private static function balanced(string $value): bool
    {
        $depth = 0;
        foreach (str_split($value) as $ch) {
            if ($ch === '(') $depth++;
            elseif ($ch === ')' && --$depth < 0) return false;
        }
        return $depth === 0;
    }

    private static function valid(string $key, mixed $value): bool
    {
        if (!is_string($value)) return false;
        if (in_array($key, self::COLORS, true)) return preg_match('~^[#\w ,.%()/-]{1,80}$~D', $value) === 1 && preg_match('~url\s*\(~i', $value) !== 1 && self::balanced($value);
        return in_array($key, self::FONTS, true) && preg_match('~^[\w ,"\'-]{1,120}$~D', $value) === 1
            && substr_count($value, '"') % 2 === 0 && substr_count($value, "'") % 2 === 0;
    }
}
