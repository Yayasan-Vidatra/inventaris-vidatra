<?php

namespace Tests\Feature\Api;

use App\Import\ImportManager;
use App\Import\Parsing\RowParser;
use App\Import\Promotion\AssetPromoter;
use App\Models\Asset;
use App\Models\ImportRow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Concerns\InteractsWithAssetFixtures;
use Tests\Concerns\InteractsWithImportFixtures;
use Tests\TestCase;

/**
 * Fase 2 — imports stay automatic-only next to manual numbers (B.10): a number held
 * by a manual asset is refused at staging, an exported manual row is reported as
 * such, the duplicate count matches the preview filter, and a unique collision
 * during promotion is explained without raw SQL or asset ids.
 */
class ManualNumberingImportTest extends TestCase
{
    use InteractsWithAssetFixtures;
    use InteractsWithImportFixtures;
    use RefreshDatabase;

    private function prepareScope(): void
    {
        $this->scope('01', '02', '001');
        $this->room('01', ['name' => 'KEUANGAN']);
    }

    private function stageRows(array $rows, ?callable $editSheet = null): int
    {
        $this->prepareScope();
        $upload = $this->makeImportUpload('02', $rows);

        if ($editSheet !== null) {
            $book = IOFactory::load($upload->getPathname());
            $editSheet($book->getActiveSheet());
            (new Xlsx($book))->save($upload->getPathname());
            $book->disconnectWorksheets();
        }

        return app(ImportManager::class)->stageFile($upload->getPathname())['batch_id'];
    }

    private function manualAsset(string $code): Asset
    {
        $this->scope('01', '02', '001');

        return Asset::factory()->identity('01', '02', '001', 'x', 2020)->manual($code)->create()->fresh();
    }

    /** @return list<string> */
    private function codesOf(ImportRow $row): array
    {
        return array_column($row->validation_messages ?? [], 'code');
    }

    /* ================================================================== staging */

    public function test_a_number_held_by_a_manual_asset_is_refused_at_staging(): void
    {
        $manual = $this->manualAsset('01.02.001.701.2020');

        $batchId = $this->stageRows([$this->validImportRowCells(['E' => '701', 'F' => '2020'])]);

        $row = ImportRow::where('import_batch_id', $batchId)->sole();
        $this->assertSame('error', $row->validation_status);
        $this->assertContains('code_taken_by_manual', $this->codesOf($row));
        $this->assertNull($row->duplicate_of_asset_id); // no id disclosed
        $message = collect($row->validation_messages)->firstWhere('code', 'code_taken_by_manual')['message'];
        $this->assertSame('asset number [01.02.001.701.2020] is already used by a manually numbered asset', $message);
        $this->assertStringNotContainsString('id '.$manual->id, $message);
    }

    public function test_the_manual_collision_is_case_insensitive(): void
    {
        $this->manualAsset('01.02.001.70A.2020');

        $batchId = $this->stageRows([$this->validImportRowCells(['E' => '70a', 'F' => '2020'])]);

        $this->assertContains('code_taken_by_manual', $this->codesOf(ImportRow::where('import_batch_id', $batchId)->sole()));
    }

    public function test_an_exported_manual_row_is_reported_as_manual_not_as_a_missing_sequence(): void
    {
        $batchId = $this->stageRows(
            [
                $this->validImportRowCells(['E' => '', 'W' => 'HIBAH-01', 'X' => 'Manual']),
                $this->validImportRowCells(['E' => '', 'W' => 'HIBAH-02', 'X' => 'manual']),
            ],
            function ($sheet): void {
                $sheet->setCellValue('W6', 'NOMOR ASET');
                $sheet->setCellValue('X6', 'METODE PENOMORAN');
            },
        );

        foreach (ImportRow::where('import_batch_id', $batchId)->orderBy('row_number')->get() as $row) {
            $this->assertSame('error', $row->validation_status);
            $codes = $this->codesOf($row);
            $this->assertContains(RowParser::MANUAL_NUMBERED_ROW, $codes);
            $this->assertNotContains('missing_sequence', $codes);
        }
    }

    public function test_without_the_export_header_an_empty_sequence_stays_missing_sequence(): void
    {
        $batchId = $this->stageRows([$this->validImportRowCells(['E' => '', 'W' => 'HIBAH-03', 'X' => 'Manual'])]);

        $codes = $this->codesOf(ImportRow::where('import_batch_id', $batchId)->sole());
        $this->assertContains('missing_sequence', $codes);
        $this->assertNotContains(RowParser::MANUAL_NUMBERED_ROW, $codes);
    }

    /* ================================================================== duplicate counts */

    public function test_duplicate_rows_count_matches_the_preview_filter(): void
    {
        $this->existingAsset('722', 2020, [], '01', '02', '001');
        $this->manualAsset('01.02.001.723.2020');

        $batchId = $this->stageRows([
            $this->validImportRowCells(['E' => '720']),
            $this->validImportRowCells(['E' => '721']),
            $this->validImportRowCells(['E' => '721']), // in-batch duplicate
            $this->validImportRowCells(['E' => '722']), // existing automatic asset
            $this->validImportRowCells(['E' => '723']), // number held by a manual asset
        ]);
        Sanctum::actingAs($this->operator());

        $report = $this->getJson("/api/imports/{$batchId}/report")->assertOk();
        $preview = $this->getJson("/api/imports/{$batchId}/rows?status=duplicate")->assertOk();

        $this->assertSame(3, $report->json('data.duplicates.rows'));
        $this->assertSame(3, $preview->json('meta.total'));
        $this->assertSame([3, 4, 5], array_map(fn ($r) => $r['row_number'] - 7, $preview->json('data')));

        $manualEntry = collect($report->json('data.duplicates.existing'))->firstWhere('reason', 'code_taken_by_manual');
        $this->assertNotNull($manualEntry);
        $this->assertNull($manualEntry['existing_asset_id']);

        Artisan::call('inventory:report', ['--batch' => [$batchId]]);
        $this->assertStringContainsString('rows flagged as duplicate (preview filter): 3', Artisan::output());
    }

    /* ================================================================== promotion */

    public function test_a_number_taken_by_a_manual_asset_after_staging_is_refused_at_promotion(): void
    {
        $batchId = $this->stageRows([$this->validImportRowCells(['E' => '730'])]);
        $this->manualAsset('01.02.001.730.2020'); // created between staging and promotion

        $result = app(AssetPromoter::class)->promoteBatch($batchId);

        $this->assertSame(0, $result['promoted']);
        $this->assertSame(AssetPromoter::CODE_TAKEN_BY_MANUAL, $result['errors'][0]['message']);
        $this->assertSame(0, Asset::where('sequence_no', '730')->count());
    }

    public function test_a_unique_collision_during_the_insert_is_explained_without_sql_or_ids(): void
    {
        $batchId = $this->stageRows([$this->validImportRowCells(['E' => '740'])]);

        // simulate a concurrent writer: the conflicting manual asset is inserted right
        // right before the promoter's INSERT executes, i.e. after every pre-insert check
        $this->scope('01', '02', '001');
        $inserted = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$inserted): void {
            if ($inserted || ! str_starts_with($query, 'insert into `assets`')) {
                return;
            }
            $inserted = true;
            DB::table('assets')->insert([
                'location_code' => '01', 'category_code' => '02', 'subcategory_code' => '001',
                'sequence_no' => null, 'asset_year' => 2020, 'numbering_method' => 'manual',
                'manual_code' => '01.02.001.740.2020', 'quantity' => 1, 'is_written_off' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        Sanctum::actingAs($this->operator());

        $response = $this->postJson("/api/imports/{$batchId}/promote")->assertOk();

        $this->assertTrue($inserted, 'the simulated concurrent insert ran');
        $response->assertJsonPath('promotion.promoted', 0);
        $message = $response->json('promotion.errors.0.message');
        // the savepoint rollback also removes the simulated row, so the re-check names the generic cause
        $this->assertSame(AssetPromoter::NUMBER_TAKEN_CONCURRENTLY, $message);

        $stored = json_encode(ImportRow::where('import_batch_id', $batchId)->sole()->validation_messages);
        foreach ([$message, $stored, $response->getContent()] as $text) {
            $this->assertStringNotContainsString('SQLSTATE', $text);
            $this->assertStringNotContainsString('Duplicate entry', $text);
            $this->assertStringNotContainsString('uq_assets', $text);
        }
        $this->assertStringContainsString('promotion failed: '.AssetPromoter::NUMBER_TAKEN_CONCURRENTLY, $stored);
    }

    public function test_promoted_rows_are_always_automatic(): void
    {
        $batchId = $this->stageRows([$this->validImportRowCells(['E' => '750'])]);

        app(AssetPromoter::class)->promoteBatch($batchId);

        $asset = Asset::where('sequence_no', '750')->sole();
        $this->assertSame('automatic', $asset->numbering_method->value);
        $this->assertNull($asset->manual_code);
        $this->assertSame('01.02.001.750.2020', $asset->fresh()->asset_code);
    }
}
