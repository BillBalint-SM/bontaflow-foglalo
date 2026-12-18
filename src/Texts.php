<?php
declare(strict_types=1);

/** Loads the page texts: core.php plus every other file in the same folder, one per slice. */
final class Texts
{
    /** @return array<string, array<string, mixed>> language => key => text; a key defined twice is an error. */
    public static function load(string $dir): array
    {
        $files = glob("$dir/*.php");
        sort($files);
        $files = [...array_filter($files, fn($f) => basename($f) === 'core.php'), ...array_filter($files, fn($f) => basename($f) !== 'core.php')];
        $texts = [];
        foreach ($files as $file) {
            foreach (require $file as $lang => $keys) {
                foreach ($keys as $key => $text) {
                    if (isset($texts[$lang]) && array_key_exists($key, $texts[$lang])) throw new RuntimeException("Duplicate text key '$key' ($lang) in " . basename($file));
                    $texts[$lang][$key] = $text;
                }
            }
        }
        return $texts;
    }

    /** Applies the `texts` setting (language => key => text) over the loaded texts; entries listed by problems() are skipped. */
    public static function override(array $texts, mixed $over): array
    {
        $bad = array_map(fn($p) => explode(':', $p)[0], self::problems($texts, $over));
        foreach (is_array($over) ? $over : [] as $lang => $keys) {
            foreach (isset($texts[$lang]) && is_array($keys) ? $keys : [] as $key => $text) {
                if (!in_array("$lang.$key", $bad, true)) $texts[$lang][$key] = $text;
            }
        }
        return $texts;
    }

    /** For the setup check: unknown languages and keys, and values of another type or list length. @return list<string> "lang.key: why" */
    public static function problems(array $texts, mixed $over): array
    {
        if ($over === null || $over === []) return [];
        if (!is_array($over)) return ['texts: must be an object'];
        $out = [];
        foreach ($over as $lang => $keys) {
            if (!isset($texts[$lang])) { $out[] = "texts.$lang: unknown language"; continue; }
            foreach (is_array($keys) ? $keys : [] as $key => $text) {
                $old = $texts[$lang][$key] ?? null;
                if ($old === null) $out[] = "$lang.$key: unknown key";
                elseif (gettype($old) !== gettype($text) || (is_array($old) && !self::sameShape($old, $text))) $out[] = "$lang.$key: wrong type or length";
            }
        }
        return $out;
    }

    /** Same length and, element by element, the same type as the built-in list. */
    private static function sameShape(array $old, array $new): bool
    {
        if (count($old) !== count($new)) return false;
        foreach (array_values($new) as $i => $v) if (gettype($v) !== gettype(array_values($old)[$i])) return false;
        return true;
    }
}
