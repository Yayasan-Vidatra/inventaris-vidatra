<?php

namespace App\Console\Commands;

use App\Support\LabelFontGlyphs;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Console\Command;

/**
 * Verifies (default) or regenerates (`--write`) resources/data/label-font-glyphs.json —
 * the characters a manual asset number may contain ({@see LabelFontGlyphs}) — from
 * the font file dompdf actually resolves for the label's manual-number font, with
 * this app's dompdf configuration (user fonts in `font_dir` included). Run it after
 * upgrading dompdf. Reads files only; no database access.
 */
class LabelFontGlyphsCommand extends Command
{
    protected $signature = 'inventory:label-font-glyphs
        {--write : rewrite the data file instead of only checking it}';

    protected $description = 'Check (or regenerate) the manual-number character list against the label font file';

    public function handle(): int
    {
        $resolved = Pdf::getDomPDF()->getFontMetrics()->getFont(LabelFontGlyphs::FONT_FAMILY, LabelFontGlyphs::FONT_SUBTYPE);
        $ttf = $resolved === null ? null : $resolved.'.ttf';

        if ($ttf === null || ! is_file($ttf)) {
            $this->error('dompdf does not resolve '.LabelFontGlyphs::FONT_FAMILY.' '.LabelFontGlyphs::FONT_SUBTYPE.' to a TrueType file.');

            return self::FAILURE;
        }

        $source = str_starts_with($ttf, base_path()) ? ltrim(substr($ttf, strlen(base_path())), '\\/') : $ttf;
        $expected = LabelFontGlyphs::dataFileContents($ttf, $source);
        $path = resource_path(LabelFontGlyphs::DATA_FILE);

        if ($this->option('write')) {
            file_put_contents($path, $expected);
            $this->info("Written {$path} from {$source}.");

            return self::SUCCESS;
        }

        if (! is_file($path) || file_get_contents($path) !== $expected) {
            $this->error("{$path} does not match {$source} — run with --write and review the diff.");

            return self::FAILURE;
        }

        $this->info("{$path} matches {$source}.");

        return self::SUCCESS;
    }
}
