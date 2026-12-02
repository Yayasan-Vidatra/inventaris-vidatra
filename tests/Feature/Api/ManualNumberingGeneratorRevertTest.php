<?php

namespace Tests\Feature\Api;

use App\Enums\MutationEventType;
use App\Models\Asset;
use App\Models\MutationLog;
use App\Services\Asset\AssetNumberConflictException;
use App\Services\Asset\AssetNumberGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithAssetFixtures;
use Tests\TestCase;

/**
 * Fase 2 — the automatic generator next to manual numbers (B.6) and reverting
 * mutations that involve numbers (B.8). The generator's basic MAX+1 / suffix /
 * padding behaviour is already covered by AssetNumberGeneratorTest.
 */
class ManualNumberingGeneratorRevertTest extends TestCase
{
    use InteractsWithAssetFixtures;
    use RefreshDatabase;

    private const CONFLICT_MESSAGE = 'Nomor aset tidak dapat dialokasikan karena bentrok dengan aset lain. Tidak ada perubahan yang disimpan — coba lagi.';

    private function generator(): AssetNumberGenerator
    {
        return app(AssetNumberGenerator::class);
    }

    private function manualAsset(string $code, array $overrides = []): Asset
    {
        $this->scope();

        return Asset::factory()->identity('ZL', 'ZC', '001', 'x', 2025)->manual($code)->create($overrides)->fresh();
    }

    /** Manual assets holding the automatic codes ZL.ZC.001.<seq>.<year> for every given sequence number. */
    private function occupyWithManualCodes(iterable $sequences, int $year): void
    {
        $this->scope();
        $now = now();
        $rows = [];
        foreach ($sequences as $n) {
            $rows[] = [
                'location_code' => 'ZL', 'category_code' => 'ZC', 'subcategory_code' => '001',
                'sequence_no' => null, 'asset_year' => $year,
                'numbering_method' => 'manual',
                'manual_code' => AssetNumberGenerator::assetCode('ZL', 'ZC', '001', AssetNumberGenerator::format($n), $year),
                'quantity' => 1, 'is_written_off' => 0, 'created_at' => $now, 'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('assets')->insert($chunk);
        }
    }

    /* ================================================================== B.6 generator */

    public function test_the_generator_skips_a_number_held_by_a_manual_asset(): void
    {
        $this->existingAsset('001', 2025);
        $this->manualAsset('ZL.ZC.001.002.2025');

        DB::transaction(function (): void {
            $this->assertSame('003', $this->generator()->next('ZL', 'ZC', '001', 2025));
        });
    }

    public function test_the_skip_is_per_full_code_so_another_year_keeps_the_number(): void
    {
        $this->existingAsset('001', 2025);
        $this->manualAsset('ZL.ZC.001.002.2025');

        DB::transaction(function (): void {
            $this->assertSame('002', $this->generator()->next('ZL', 'ZC', '001', 2024));
        });
    }

    public function test_manual_codes_never_raise_the_family_maximum(): void
    {
        $this->manualAsset('ZL.ZC.001.900.2025'); // sequence_no NULL — not part of MAX

        DB::transaction(function (): void {
            $this->assertSame('001', $this->generator()->next('ZL', 'ZC', '001', 2025));
        });
    }

    public function test_exactly_one_thousand_candidates_are_checked(): void
    {
        $this->assertSame(1000, AssetNumberGenerator::MAX_SKIPPED_CANDIDATES);

        // 999 taken: the 1000th candidate (sequence 1000) is still found
        $this->occupyWithManualCodes(range(1, 999), 2025);
        DB::transaction(function (): void {
            $this->assertSame('1000', $this->generator()->next('ZL', 'ZC', '001', 2025));
        });

        // the 1000th taken too: no 1001st candidate is tried
        $this->occupyWithManualCodes([1000], 2025);
        $this->expectException(AssetNumberConflictException::class);
        DB::transaction(fn () => $this->generator()->next('ZL', 'ZC', '001', 2025));
    }

    public function test_an_exhausted_generator_is_a_409_and_stores_nothing(): void
    {
        $this->occupyWithManualCodes(range(1, 1000), 2025);
        $before = Asset::withTrashed()->count();
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->validCreatePayload(['asset_year' => 2025]))
            ->assertStatus(409)
            ->assertJsonPath('message', self::CONFLICT_MESSAGE);

        $this->postJson('/api/assets/batch', $this->validCreatePayload(['asset_year' => 2025, 'count' => 2]))
            ->assertStatus(409)
            ->assertJsonPath('message', self::CONFLICT_MESSAGE);

        $this->assertSame($before, Asset::withTrashed()->count());
        $this->assertSame(0, MutationLog::count());
    }

    public function test_automatic_create_through_the_api_skips_a_manual_number(): void
    {
        $this->existingAsset('001', 2025);
        $this->manualAsset('ZL.ZC.001.002.2025');
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->validCreatePayload(['asset_year' => 2025]))
            ->assertCreated()
            ->assertJsonPath('data.asset_code', 'ZL.ZC.001.003.2025');
    }

    /* ================================================================== B.8 revert */

    public function test_reverting_a_manual_code_correction_restores_the_old_number(): void
    {
        $asset = $this->manualAsset('LAMA-1');
        Sanctum::actingAs($this->operator());
        $this->putJson("/api/assets/{$asset->id}", ['manual_code' => 'BARU-1'])->assertOk();
        $log = MutationLog::query()->where('asset_id', $asset->id)->latest('id')->firstOrFail();

        $this->postJson("/api/mutations/{$log->id}/revert")->assertOk();

        $asset->refresh();
        $this->assertSame('LAMA-1', $asset->asset_code);
        $this->assertSame('manual', $asset->numbering_method->value);
        $this->assertNull($asset->sequence_no);
    }

    public function test_reverting_to_a_manual_code_that_is_now_taken_is_a_409(): void
    {
        $asset = $this->manualAsset('LAMA-2');
        Sanctum::actingAs($this->operator());
        $this->putJson("/api/assets/{$asset->id}", ['manual_code' => 'BARU-2'])->assertOk();
        $log = MutationLog::query()->where('asset_id', $asset->id)->latest('id')->firstOrFail();
        $taker = $this->manualAsset('LAMA-2');
        $logsBefore = MutationLog::count();

        $body = $this->postJson("/api/mutations/{$log->id}/revert")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Revert tidak dapat dilakukan: nomor aset LAMA-2 yang akan dipulihkan sudah digunakan oleh aset lain (termasuk aset di Trash).')
            ->getContent();

        $this->assertStringNotContainsString('"id":'.$taker->id, $body);
        $this->assertSame('BARU-2', $asset->fresh()->asset_code);
        $this->assertSame($logsBefore, MutationLog::count());
    }

    public function test_reverting_an_automatic_reclassification_to_a_number_now_held_by_a_manual_asset_is_a_409(): void
    {
        $asset = $this->existingAsset('010', 2021);
        Sanctum::actingAs($this->operator());
        $this->putJson("/api/assets/{$asset->id}", ['asset_year' => 2022])->assertOk();
        $log = MutationLog::query()->where('asset_id', $asset->id)->latest('id')->firstOrFail();
        $this->manualAsset('ZL.ZC.001.010.2021'); // the number the revert would restore

        $this->postJson("/api/mutations/{$log->id}/revert")
            ->assertStatus(409)
            ->assertJsonPath('message', 'Revert tidak dapat dilakukan: nomor aset ZL.ZC.001.010.2021 yang akan dipulihkan sudah digunakan oleh aset lain (termasuk aset di Trash).');

        $this->assertSame('ZL.ZC.001.010.2022', $asset->fresh()->asset_code);
    }

    public function test_reverting_never_changes_the_numbering_method(): void
    {
        $asset = $this->manualAsset('METODE-1');
        Sanctum::actingAs($this->operator());
        $this->putJson("/api/assets/{$asset->id}", ['notes' => 'ubah catatan'])->assertOk();
        $log = MutationLog::query()->where('asset_id', $asset->id)->latest('id')->firstOrFail();
        $this->assertSame(MutationEventType::Edit, $log->event_type);

        $this->postJson("/api/mutations/{$log->id}/revert")->assertOk();

        $asset->refresh();
        $this->assertSame('manual', $asset->numbering_method->value);
        $this->assertSame('METODE-1', $asset->asset_code);
        $this->assertNull($asset->notes);
    }
}
