<?php

namespace App\Support;

use App\Services\Label\AssetLabelPdfService;
use FontLib\Font;
use FontLib\TrueType\File as TrueTypeFile;
use RuntimeException;

/**
 * Which characters a manual asset number may contain so that its printed label
 * shows exactly the stored number (audit F-06).
 *
 * Labels print a manual number in DejaVu Sans Mono Bold
 * ({@see \App\Services\Label\AssetLabelPdfService::MANUAL_CODE_FONT_FAMILY}).
 * dompdf has no per-glyph font fallback, so a character without a glyph in THAT
 * font file prints blank. The allowed set is therefore read from the actual
 * TrueType file dompdf uses — its `cmap` (code point → glyph) and `loca` (does
 * the glyph have an outline) tables, through php-font-lib, which dompdf already
 * depends on — never from guessed Unicode ranges.
 *
 * A code point is allowed only when ALL of these hold:
 *  1. the font maps it to a real glyph (glyph id ≠ 0, i.e. not `.notdef`);
 *  2. that glyph has an outline — except U+0020 SPACE, the one blank glyph
 *     allowed (no-break space, the U+2000–200A spaces, U+202F, U+205F, U+FFFC …
 *     are blank glyphs too and would print identical to a space);
 *  3. it is not a control / format / line or paragraph separator (Cc, Cf, Zl,
 *     Zp — already rejected with their own message), private-use (Co),
 *     surrogate (Cs) or unassigned (Cn) code point;
 *  4. it is not a combining mark (M*): a label prints one code point per cell,
 *     so a mark would sit alone in its own cell instead of on its letter
 *     (precomposed letters such as "é" are single code points and allowed);
 *  5. it is not strong right-to-left (Bidi_Class R / AL — e.g. the font's
 *     Arabic letters): dompdf does no bidi reordering or shaping, so the cells
 *     would print in the wrong reading order.
 *
 * The result is committed as {@see DATA_FILE} — the ONE list both the API
 * (StoreAssetRequest) and the form (resources/js/lib/numberingMethods.js) read,
 * so the two can never disagree. Regenerate / verify it after a dompdf upgrade
 * with `php artisan inventory:label-font-glyphs` (`--write` to rewrite).
 */
final class LabelFontGlyphs
{
    /** Relative to resource_path(); imported by the frontend as JSON. */
    public const DATA_FILE = 'data/label-font-glyphs.json';

    public const FONT_FAMILY = AssetLabelPdfService::MANUAL_CODE_FONT_FAMILY;

    public const FONT_SUBTYPE = 'bold';

    /** At most this many distinct unsupported characters are named in one message. */
    private const MESSAGE_MAX_CHARACTERS = 5;

    /** @var list<array{0: int, 1: int}>|null */
    private static ?array $ranges = null;

    /**
     * Allowed code points of a TrueType font file, as sorted inclusive ranges.
     *
     * @return list<array{0: int, 1: int}>
     */
    public static function rangesFromFontFile(string $ttfPath): array
    {
        $font = Font::load($ttfPath);
        if (! $font instanceof TrueTypeFile) {
            throw new RuntimeException("Not a TrueType font: {$ttfPath}");
        }

        try {
            $font->parse();
            $charMap = $font->getUnicodeCharMap() ?? [];
            $loca = $font->getData('loca');
        } finally {
            $font->close();
        }

        $allowed = [];
        foreach ($charMap as $codePoint => $glyphId) {
            $codePoint = (int) $codePoint;
            if ($glyphId === 0 || $codePoint > 0x10FFFF) {
                continue;
            }
            $hasOutline = isset($loca[$glyphId], $loca[$glyphId + 1]) && $loca[$glyphId + 1] > $loca[$glyphId];
            if (! $hasOutline && $codePoint !== 0x20) {
                continue;
            }
            if (! self::printableOnLabel($codePoint)) {
                continue;
            }
            $allowed[] = $codePoint;
        }

        sort($allowed);

        $ranges = [];
        foreach ($allowed as $codePoint) {
            $last = array_key_last($ranges);
            if ($last !== null && $ranges[$last][1] === $codePoint - 1) {
                $ranges[$last][1] = $codePoint;
            } else {
                $ranges[] = [$codePoint, $codePoint];
            }
        }

        return $ranges;
    }

    /**
     * The committed data file's content for `$ttfPath` (deterministic: no timestamp).
     * `$sourceLabel` is the path recorded in the file (relative to the project).
     */
    public static function dataFileContents(string $ttfPath, string $sourceLabel): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $header = [
            'font' => self::FONT_FAMILY.' '.ucfirst(self::FONT_SUBTYPE),
            'source' => str_replace('\\', '/', $sourceLabel),
            'source_sha256' => hash_file('sha256', $ttfPath),
            'rule' => 'Code points the label font maps to a glyph with an outline (U+0020 the only blank one), '
                .'excluding Cc/Cf/Zl/Zp/Co/Cs/Cn, combining marks and strong right-to-left characters. '
                .'Inclusive [first, last] ranges. Generated by App\\Support\\LabelFontGlyphs — do not edit by hand.',
        ];

        $lines = [];
        foreach ($header as $key => $value) {
            $lines[] = '    '.json_encode($key, $flags).': '.json_encode($value, $flags).',';
        }
        // one range per line keeps the file short and its diffs readable
        $ranges = array_map(
            fn (array $r): string => '        ['.$r[0].', '.$r[1].']',
            self::rangesFromFontFile($ttfPath),
        );

        return "{\n".implode("\n", $lines)."\n    \"ranges\": [\n".implode(",\n", $ranges)."\n    ]\n}\n";
    }

    /** Rules 3–5 of the class docblock (independent of the font). */
    private static function printableOnLabel(int $codePoint): bool
    {
        $char = mb_chr($codePoint, 'UTF-8');
        if ($char === false) {
            return false;
        }

        return preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\p{Co}\p{Cs}\p{Cn}\p{M}]/u', $char) === 0
            && preg_match('/\p{Bidi_Class=R}|\p{Bidi_Class=AL}/u', $char) === 0;
    }

    /**
     * Distinct characters of `$value` that cannot be printed on a label, in order
     * of first appearance. Empty when every character is supported.
     *
     * @return list<string>
     */
    public static function unsupportedCharacters(string $value): array
    {
        $ranges = self::ranges();
        $unsupported = [];

        foreach (mb_str_split($value) as $char) {
            if (! isset($unsupported[$char]) && ! self::inRanges(mb_ord($char, 'UTF-8'), $ranges)) {
                $unsupported[$char] = true;
            }
        }

        return array_map('strval', array_keys($unsupported));
    }

    /**
     * The validation message, e.g. `… tidak didukung untuk pencetakan label: "字" (U+5B57).`
     * The form builds the identical text (numberingMethods.js).
     *
     * @param  list<string>  $characters
     */
    public static function message(array $characters): string
    {
        $named = array_map(
            fn (string $c): string => sprintf('"%s" (U+%04X)', $c, mb_ord($c, 'UTF-8')),
            array_slice($characters, 0, self::MESSAGE_MAX_CHARACTERS),
        );
        $more = count($characters) > self::MESSAGE_MAX_CHARACTERS ? ', …' : '';

        return 'Karakter berikut tidak didukung untuk pencetakan label (font label tidak memiliki hurufnya): '
            .implode(', ', $named).$more.'. Gunakan huruf Latin, angka, spasi, atau tanda baca yang dapat dicetak.';
    }

    /** @return list<array{0: int, 1: int}> */
    private static function ranges(): array
    {
        if (self::$ranges !== null) {
            return self::$ranges;
        }

        $path = resource_path(self::DATA_FILE);
        $data = json_decode((string) @file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['ranges']) || ! is_array($data['ranges']) || $data['ranges'] === []) {
            // fail closed: never accept numbers the label might misprint
            throw new RuntimeException("Label font glyph list missing or unreadable: {$path}");
        }

        return self::$ranges = array_map(fn (array $r): array => [(int) $r[0], (int) $r[1]], $data['ranges']);
    }

    /** @param  list<array{0: int, 1: int}>  $ranges  sorted, non-overlapping */
    private static function inRanges(int $codePoint, array $ranges): bool
    {
        $low = 0;
        $high = count($ranges) - 1;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            if ($codePoint < $ranges[$mid][0]) {
                $high = $mid - 1;
            } elseif ($codePoint > $ranges[$mid][1]) {
                $low = $mid + 1;
            } else {
                return true;
            }
        }

        return false;
    }
}
