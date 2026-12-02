<?php

namespace Tests\Feature\Api;

use App\Enums\AssetSource;
use App\Enums\MutationEventType;
use App\Import\ImportManager;
use App\Models\Asset;
use App\Models\ImportRow;
use App\Models\MutationLog;
use App\Models\Room;
use App\Services\Excel\AssetSheetColumns;
use App\Services\Import\ImportTemplateService;
use App\Services\Report\ReportPdfService;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Concerns\InteractsWithAssetFixtures;
use Tests\Concerns\InteractsWithImportFixtures;
use Tests\Concerns\UsesMigratedTestDatabase;
use Tests\Feature\Database\PtBadakNglAssetSourceMigrationTest;
use Tests\TestCase;

/**
 * Sumber Aset — the seventh category `pt_badak_ngl` ("PT Badak NGL") through
 * every existing source path: create, batch create, update, batch edit, list
 * filter and sort, export, dashboard, report (JSON and PDF), the import template,
 * import parsing and the import preview correction. The generic per-source
 * behaviour stays covered by {@see Stage2AssetSourceTest} /
 * {@see Stage2ImportAssetSourceTest}; the migration by
 * {@see PtBadakNglAssetSourceMigrationTest}.
 */
class PtBadakNglAssetSourceTest extends TestCase
{
    use InteractsWithAssetFixtures;
    use InteractsWithImportFixtures;
    use UsesMigratedTestDatabase;

    private const VALUE = 'pt_badak_ngl';

    private const LABEL = 'PT Badak NGL';

    private function sourceOf(Asset $asset): string
    {
        return $asset->fresh()->asset_source->value;
    }

    /* ================================================================== write paths */

    public function test_create_stores_and_returns_pt_badak_ngl(): void
    {
        Sanctum::actingAs($this->operator());

        $id = $this->postJson('/api/assets', $this->validCreatePayload(['asset_source' => self::VALUE]))
            ->assertCreated()
            ->assertJsonPath('data.asset_source', self::VALUE)
            ->json('data.id');

        $this->assertSame(self::VALUE, Asset::findOrFail($id)->asset_source->value);
        $this->assertSame(AssetSource::PtBadakNgl, Asset::findOrFail($id)->asset_source);
        $this->getJson("/api/assets/{$id}")->assertOk()->assertJsonPath('data.asset_source', self::VALUE);
    }

    public function test_create_accepts_the_label_in_any_case_and_spacing(): void
    {
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->validCreatePayload(['asset_source' => '  pt BADAK   ngl ']))
            ->assertCreated()
            ->assertJsonPath('data.asset_source', self::VALUE);

        $this->postJson('/api/assets', $this->validCreatePayload(['asset_source' => 'PT. Badak NGL']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('asset_source');
    }

    public function test_batch_create_applies_pt_badak_ngl_to_every_asset(): void
    {
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets/batch', $this->validCreatePayload(['asset_source' => self::LABEL, 'count' => 2]))
            ->assertCreated();

        $this->assertSame([self::VALUE], Asset::query()->pluck('asset_source')->map->value->unique()->values()->all());
        $this->assertSame(2, Asset::query()->count());
    }

    public function test_update_changes_the_source_to_pt_badak_ngl_and_records_it(): void
    {
        $asset = $this->existingAsset('001', overrides: ['asset_source' => 'yayasan']);
        Sanctum::actingAs($this->operator());

        $this->patchJson("/api/assets/{$asset->id}", ['asset_source' => self::LABEL])
            ->assertOk()
            ->assertJsonPath('data.asset_source', self::VALUE);

        $this->assertSame(self::VALUE, $this->sourceOf($asset));
        $log = MutationLog::query()->where('asset_id', $asset->id)->latest('id')->firstOrFail();
        $this->assertSame(MutationEventType::Edit, $log->event_type);
        $this->assertSame('yayasan', $log->before_snapshot['asset_source']);
        $this->assertSame(self::VALUE, $log->after_snapshot['asset_source']);
    }

    public function test_batch_edit_sets_pt_badak_ngl(): void
    {
        $a = $this->existingAsset('001', overrides: ['asset_source' => 'bosda']);
        $b = $this->existingAsset('002', overrides: ['asset_source' => 'belum_diberi_keterangan']);
        Sanctum::actingAs($this->operator());

        $this->patchJson('/api/assets/batch', ['asset_ids' => [$a->id, $b->id], 'changes' => ['asset_source' => self::VALUE]])
            ->assertOk()
            ->assertJsonPath('updated', 2);

        $this->assertSame(self::VALUE, $this->sourceOf($a));
        $this->assertSame(self::VALUE, $this->sourceOf($b));
        $log = MutationLog::query()->where('asset_id', $a->id)->latest('id')->firstOrFail();
        $this->assertSame(MutationEventType::BatchEdit, $log->event_type);
        $this->assertSame(self::VALUE, $log->after_snapshot['asset_source']);
    }

    /* ================================================================== read paths */

    public function test_list_filter_accepts_pt_badak_ngl_by_value_and_label(): void
    {
        $badak = $this->existingAsset('001', overrides: ['asset_source' => self::VALUE]);
        $this->existingAsset('002', overrides: ['asset_source' => 'yayasan']);
        Sanctum::actingAs($this->viewer());

        $this->assertSame([$badak->id], $this->getJson('/api/assets?asset_source[]=pt_badak_ngl')->assertOk()->json('data.*.id'));
        $this->assertSame([$badak->id], $this->getJson('/api/assets?asset_source[]='.rawurlencode('PT Badak NGL'))->assertOk()->json('data.*.id'));
    }

    public function test_sort_by_source_puts_pt_badak_ngl_after_the_original_six(): void
    {
        $this->existingAsset('001', overrides: ['asset_source' => self::VALUE]);
        $this->existingAsset('002', overrides: ['asset_source' => 'belum_diberi_keterangan']);
        $this->existingAsset('003', overrides: ['asset_source' => 'bosda']);
        Sanctum::actingAs($this->viewer());

        $sources = $this->getJson('/api/assets?sort=asset_source&direction=asc')->assertOk()->json('data.*.asset_source');

        $this->assertSame(['bosda', 'belum_diberi_keterangan', self::VALUE], $sources);
    }

    public function test_dashboard_has_a_pt_badak_ngl_bucket(): void
    {
        $this->existingAsset('001', overrides: ['asset_source' => self::VALUE]);
        $this->existingAsset('002', overrides: ['asset_source' => self::VALUE])->delete(); // trashed: not counted
        $this->existingAsset('003', overrides: ['asset_source' => 'bosp']);
        Sanctum::actingAs($this->viewer());

        $bySource = $this->getJson('/api/dashboard')->assertOk()->json('data.by_source');

        $this->assertSame(AssetSource::values(), array_column($bySource, 'value'));
        $this->assertSame(['value' => self::VALUE, 'label' => self::LABEL, 'asset_count' => 1], $bySource[6]);
    }

    public function test_report_has_a_pt_badak_ngl_bucket_and_filter(): void
    {
        $this->existingAsset('001', overrides: ['asset_source' => self::VALUE]);
        $this->existingAsset('002', overrides: ['asset_source' => 'yayasan']);
        Sanctum::actingAs($this->operator());

        $all = $this->getJson('/api/reports/inventory')->assertOk()->json('data');
        $this->assertSame(['value' => self::VALUE, 'label' => self::LABEL, 'asset_count' => 1], $all['by_source'][6]);

        $filtered = $this->getJson('/api/reports/inventory?asset_source[]=pt_badak_ngl')->assertOk()->json('data');
        $this->assertSame(1, $filtered['summary']['total_assets']);
        $this->assertSame(1, $filtered['by_source'][6]['asset_count']);
    }

    public function test_report_pdf_colours_cover_every_source(): void
    {
        $this->assertSame(AssetSource::values(), array_keys(ReportPdfService::SOURCE_COLORS));
        $this->assertSame('#7d2278', ReportPdfService::SOURCE_COLORS[self::VALUE]);
    }

    public function test_report_pdf_renders_the_pt_badak_ngl_bucket_and_filter_caption(): void
    {
        $viewData = null;
        View::composer('reports.inventory-pdf', function ($view) use (&$viewData): void {
            $viewData = $view->getData();
        });
        $this->existingAsset('001', overrides: ['asset_source' => self::VALUE]);
        $this->existingAsset('002', overrides: ['asset_source' => 'bosda']);
        Sanctum::actingAs($this->operator());

        $this->get('/api/reports/inventory/pdf?asset_source[]=pt_badak_ngl')->assertOk();

        $this->assertNotNull($viewData, 'The PDF view was not rendered.');
        $badak = collect($viewData['sources'])->firstWhere('label', self::LABEL);
        $this->assertNotNull($badak);
        $this->assertSame(1, $badak['value']);
        $this->assertSame('#7d2278', $badak['color']);
        $this->assertContains('Sumber: '.self::LABEL, $viewData['caption']['used']);
    }

    /* ================================================================== export */

    public function test_export_writes_the_subheader_and_the_pt_badak_ngl_label(): void
    {
        $this->existingAsset('001', overrides: ['asset_source' => self::VALUE]);
        Sanctum::actingAs($this->operator());

        $content = $this->get('/api/assets/export?asset_source[]=pt_badak_ngl')->assertOk()->getContent();
        $sheet = $this->workbook($content)->getActiveSheet();

        $this->assertSame('SUMBER', $sheet->getCell('U6')->getValue());
        $this->assertSame(AssetSheetColumns::SOURCE_SUBHEADER, $sheet->getCell('U7')->getValue());
        $this->assertSame(
            'BOSDA / BOSP / BOSTK / Yayasan / Lainnya / Belum diberi keterangan / PT Badak NGL',
            AssetSheetColumns::SOURCE_SUBHEADER,
        );
        $this->assertSame(self::LABEL, $sheet->getCell('U8')->getValue());
        $this->assertSame('001', $sheet->getCell('E8')->getValue());
    }

    /* ================================================================== import */

    public function test_the_import_template_lists_and_describes_pt_badak_ngl(): void
    {
        $this->scope('01', '02', '001');
        $spreadsheet = app(ImportTemplateService::class)->generate('02');
        $data = $spreadsheet->getSheetByName('DATA') ?? $spreadsheet->getSheet(0);

        $this->assertSame(AssetSheetColumns::SOURCE_SUBHEADER, $data->getCell('U7')->getValue());
        $this->assertStringContainsString(self::LABEL, (string) $data->getCell('U8')->getDataValidation()->getFormula1());

        $referensi = $spreadsheet->getSheetByName('REFERENSI');
        $description = null;
        foreach ($referensi->getRowIterator() as $r) {
            $i = $r->getRowIndex();
            if ($referensi->getCell("A{$i}")->getValue() === self::LABEL) {
                $description = $referensi->getCell("B{$i}")->getValue();
            }
        }
        $this->assertSame('Aset yang berasal dari PT Badak NGL.', $description);

        $panduan = $spreadsheet->getSheetByName('PANDUAN');
        $text = '';
        foreach ($panduan->getRowIterator() as $r) {
            $i = $r->getRowIndex();
            $text .= $panduan->getCell("A{$i}")->getValue().' '.$panduan->getCell("B{$i}")->getValue()."\n";
        }
        $this->assertStringContainsString('atau PT Badak NGL', $text);
    }

    public function test_an_imported_pt_badak_ngl_value_is_recognised_and_promoted(): void
    {
        $batchId = $this->stage([
            $this->validImportRowCells(['E' => '651', 'U' => 'PT Badak NGL']),
            $this->validImportRowCells(['E' => '652', 'U' => ' pt_badak_ngl ']),
        ]);

        foreach ([0, 1] as $i) {
            $row = $this->rowOf($batchId, $i);
            $this->assertSame('valid', $row->validation_status);
            $this->assertSame(self::VALUE, $row->raw_payload['parsed']['asset_source']);
        }

        Sanctum::actingAs($this->operator());
        $this->getJson("/api/imports/{$batchId}/rows")->assertOk()
            ->assertJsonPath('data.0.asset_source', self::VALUE)
            ->assertJsonPath('data.0.asset_source_label', self::LABEL)
            ->assertJsonPath('data.0.asset_source_status', 'recognized');

        $this->postJson("/api/imports/{$batchId}/promote")->assertOk();
        $this->assertSame(self::VALUE, Asset::query()->where('sequence_no', '651')->firstOrFail()->asset_source->value);
        $this->assertSame(self::VALUE, Asset::query()->where('sequence_no', '652')->firstOrFail()->asset_source->value);
    }

    public function test_the_import_preview_can_correct_a_row_to_pt_badak_ngl(): void
    {
        $batchId = $this->stage([$this->validImportRowCells(['E' => '661', 'U' => 'Badak'])]);
        $row = $this->rowOf($batchId);
        $this->assertSame('warning', $row->validation_status, '"Badak" alone is not guessed');
        Sanctum::actingAs($this->operator());

        $this->postJson("/api/imports/{$batchId}/asset-sources/resolve", ['row_ids' => [$row->id], 'asset_source' => self::LABEL])
            ->assertOk()
            ->assertJsonPath('data.asset_source', self::VALUE);

        $this->assertSame(self::VALUE, $row->fresh()->asset_source_override->value);
        $this->getJson("/api/imports/{$batchId}/rows")->assertOk()
            ->assertJsonPath('data.0.asset_source_label', self::LABEL)
            ->assertJsonPath('data.0.asset_source_status', 'corrected');

        $this->postJson("/api/imports/{$batchId}/promote")->assertOk();
        $this->assertSame(self::VALUE, Asset::query()->where('sequence_no', '661')->firstOrFail()->asset_source->value);
    }

    /* ================================================================== helpers */

    /** Stages rows for location 01 / category 02 / subcategory 001 (room KEUANGAN exists). */
    private function stage(array $rows): int
    {
        $this->scope('01', '02', '001');
        if (! Room::query()->where('location_code', '01')->where('name', 'KEUANGAN')->exists()) {
            $this->room('01', ['name' => 'KEUANGAN']);
        }
        $upload = $this->makeImportUpload('02', $rows, withSourceColumn: true);

        return app(ImportManager::class)->stageFile($upload->getPathname())['batch_id'];
    }

    private function rowOf(int $batchId, int $index = 0): ImportRow
    {
        return ImportRow::query()->where('import_batch_id', $batchId)->orderBy('row_number')->skip($index)->firstOrFail();
    }

    private function workbook(string $content): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'badak-export-');
        @unlink($path); // tempnam()'s placeholder — only its unique name is used
        $path .= '.xlsx';

        try {
            file_put_contents($path, $content);

            return IOFactory::load($path);
        } finally {
            @unlink($path);
        }
    }
}
