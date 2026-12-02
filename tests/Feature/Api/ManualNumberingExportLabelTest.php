<?php

namespace Tests\Feature\Api;

use App\Models\Asset;
use App\Services\Label\AssetLabelPdfService;
use App\Support\LabelFontGlyphs;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Concerns\InteractsWithAssetFixtures;
use Tests\TestCase;

/**
 * Fase 2 — manual numbers in the export (B.11: W/X columns, sequence sort with
 * manual assets last in list AND export), on labels (B.12: short and 40-character
 * numbers in every size; automatic layout unchanged — its geometry is covered in
 * detail by AssetLabelLayoutTest) and the label glyph list (B.13: the checked-in
 * JSON is exactly what the dompdf font produces, and the form reads the same file).
 */
class ManualNumberingExportLabelTest extends TestCase
{
    use InteractsWithAssetFixtures;
    use RefreshDatabase;

    private const FORTY = 'HIBAH/PT-BADAK/2026/LAB-KOMPUTER/0001-AB'; // 40 code points

    private function manualAsset(string $code): Asset
    {
        $this->scope();

        return Asset::factory()->identity('ZL', 'ZC', '001', 'x', 2025)->manual($code)->create()->fresh();
    }

    private function exportSheet(string $content): Worksheet
    {
        $path = tempnam(sys_get_temp_dir(), 'export-test-');
        @unlink($path);
        $path .= '.xlsx';
        try {
            file_put_contents($path, $content);
            $book = IOFactory::load($path);
        } finally {
            @unlink($path);
        }

        return $book->getSheet(0);
    }

    /** @return list<string> W (NOMOR ASET) of the data rows, in sheet order */
    private function exportedCodes(Worksheet $sheet): array
    {
        $codes = [];
        for ($row = 8; $row <= $sheet->getHighestDataRow(); $row++) {
            $codes[] = (string) $sheet->getCell("W{$row}")->getValue();
        }

        return $codes;
    }

    /* ================================================================== B.11 export */

    public function test_export_fills_nomor_aset_and_metode_penomoran(): void
    {
        $automatic = $this->existingAsset('001', 2025);
        $manual = $this->manualAsset('HIBAH-007');
        Sanctum::actingAs($this->operator());

        $sheet = $this->exportSheet($this->get('/api/assets/export?sort=asset_code')->assertOk()->getContent());

        $this->assertSame('NOMOR ASET', $sheet->getCell('W6')->getValue());
        $this->assertSame('METODE PENOMORAN', $sheet->getCell('X6')->getValue());

        $rows = [];
        for ($row = 8; $row <= $sheet->getHighestDataRow(); $row++) {
            $rows[(string) $sheet->getCell("W{$row}")->getValue()] = [
                'E' => (string) $sheet->getCell("E{$row}")->getValue(),
                'X' => (string) $sheet->getCell("X{$row}")->getValue(),
            ];
        }
        $this->assertSame(['E' => '001', 'X' => 'Otomatis (Yayasan)'], $rows[$automatic->asset_code]);
        $this->assertSame(['E' => '', 'X' => 'Manual'], $rows[$manual->asset_code]);
    }

    /** @return array<string, array{string}> */
    public static function directions(): array
    {
        return ['ascending' => ['asc'], 'descending' => ['desc']];
    }

    #[DataProvider('directions')]
    public function test_sequence_sort_puts_manual_assets_last_in_list_and_export(string $direction): void
    {
        $m1 = $this->manualAsset('MANUAL-B');
        $this->existingAsset('002', 2025);
        $m2 = $this->manualAsset('MANUAL-A');
        $this->existingAsset('001', 2025);
        $this->existingAsset('003', 2025);
        Sanctum::actingAs($this->operator());

        $automatic = ['ZL.ZC.001.001.2025', 'ZL.ZC.001.002.2025', 'ZL.ZC.001.003.2025'];
        if ($direction === 'desc') {
            $automatic = array_reverse($automatic);
        }
        $expected = [...$automatic, $m1->asset_code, $m2->asset_code]; // manual: last, by id

        $list = $this->getJson("/api/assets?sort=sequence_no&direction={$direction}&per_page=100")->assertOk();
        $this->assertSame($expected, array_column($list->json('data'), 'asset_code'));

        $export = $this->get("/api/assets/export?sort=sequence_no&direction={$direction}")->assertOk();
        $this->assertSame($expected, $this->exportedCodes($this->exportSheet($export->getContent())));
    }

    /* ================================================================== B.12 labels */

    /** @return array<string, array{string, string}> */
    public static function manualLabels(): array
    {
        $cases = [];
        foreach (AssetLabelPdfService::SIZES as $size) {
            $cases["short {$size}"] = ['A-1', $size];
            $cases["40 characters {$size}"] = [self::FORTY, $size];
        }

        return $cases;
    }

    #[DataProvider('manualLabels')]
    public function test_manual_labels_render_in_every_size(string $code, string $size): void
    {
        $this->assertSame(40, mb_strlen(self::FORTY));
        $asset = $this->manualAsset($code);
        Sanctum::actingAs($this->operator());

        $response = $this->get("/api/assets/{$asset->id}/label?size={$size}")->assertOk();
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertSame(1, preg_match_all('#/Type\s*/Page[^s]#', $pdf), 'exactly one page');

        $service = app(AssetLabelPdfService::class);
        $layout = (new ReflectionMethod($service, 'labelLayout'))->invoke($service, $size);
        $label = (new ReflectionMethod($service, 'buildLabel'))->invoke($service, $asset, $layout);

        // every character printed exactly once, in order, never truncated
        $this->assertSame(mb_str_split($code), array_merge(...array_column($label['rows'], 'cells')));
        $this->assertLessThanOrEqual(4, count($label['rows']));
        $this->assertGreaterThan(0, $label['cellFontSizePt']);
        foreach ($label['rows'] as $row) {
            $this->assertLessThanOrEqual($layout['codeWidthMm'] + 0.001, $row['leftOffsetMm'] + $row['widthMm']);
        }
        $this->assertLessThanOrEqual($layout['codeHeightMm'] + 0.001, $label['rowHeightMm'] * count($label['rows']));
    }

    public function test_a_longer_manual_code_never_gets_a_bigger_font(): void
    {
        $service = app(AssetLabelPdfService::class);
        $layout = (new ReflectionMethod($service, 'labelLayout'))->invoke($service, 'small');
        $build = new ReflectionMethod($service, 'buildLabel');

        $short = $build->invoke($service, $this->manualAsset('A-1'), $layout);
        $long = $build->invoke($service, $this->manualAsset(self::FORTY), $layout);

        $this->assertGreaterThanOrEqual($long['cellFontSizePt'], $short['cellFontSizePt']);
        $this->assertGreaterThan(1, count($long['rows']), 'a 40-character number wraps');
    }

    public function test_manual_dots_are_printed_as_typed_while_automatic_codes_keep_dashes(): void
    {
        $service = app(AssetLabelPdfService::class);

        $this->assertSame(mb_str_split('A.B.1'), $service->codeCells($this->manualAsset('A.B.1')));
        $automatic = $this->existingAsset('001', 2025);
        $this->assertSame(str_split('ZL-ZC-001-001-2025'), $service->codeCells($automatic));
    }

    public function test_automatic_labels_keep_the_single_row_layout(): void
    {
        $service = app(AssetLabelPdfService::class);
        $automatic = $this->existingAsset('001', 2025);

        foreach (AssetLabelPdfService::SIZES as $size) {
            $layout = (new ReflectionMethod($service, 'labelLayout'))->invoke($service, $size);
            $label = (new ReflectionMethod($service, 'buildLabel'))->invoke($service, $automatic, $layout);

            $this->assertArrayNotHasKey('rows', $label, "automatic {$size} label has no manual row layout");
            $this->assertSame(str_split('ZL-ZC-001-001-2025'), $label['cells']);
        }
    }

    /* ================================================================== B.13 glyph list */

    public function test_the_glyph_list_matches_the_font_dompdf_uses(): void
    {
        $resolved = Pdf::getDomPDF()->getFontMetrics()->getFont(LabelFontGlyphs::FONT_FAMILY, LabelFontGlyphs::FONT_SUBTYPE);
        $this->assertNotNull($resolved, 'dompdf resolves the label font');
        $ttf = $resolved.'.ttf';
        $this->assertFileExists($ttf);

        $data = json_decode((string) file_get_contents(resource_path(LabelFontGlyphs::DATA_FILE)), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(hash_file('sha256', $ttf), $data['source_sha256'], 'the JSON was generated from this exact font file');
        $this->assertSame(LabelFontGlyphs::rangesFromFontFile($ttf), $data['ranges'], 'the ranges are what the font produces now');

        $exit = Artisan::call('inventory:label-font-glyphs'); // check only, never --write
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('matches', $output);
    }

    public function test_the_form_reads_the_same_glyph_file_and_forbidden_class_as_the_backend(): void
    {
        $js = (string) file_get_contents(resource_path('js/lib/numberingMethods.js'));

        $this->assertStringContainsString("from '../../data/label-font-glyphs.json'", $js);
        $this->assertStringContainsString('export const MANUAL_CODE_FORBIDDEN = '.\App\Http\Requests\Api\StoreAssetRequest::MANUAL_CODE_FORBIDDEN_PATTERN.';', $js);
        $this->assertStringContainsString('export const MANUAL_CODE_MAX = '.\App\Http\Requests\Api\StoreAssetRequest::MANUAL_CODE_MAX.';', $js);
    }
}
