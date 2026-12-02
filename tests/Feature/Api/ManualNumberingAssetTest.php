<?php

namespace Tests\Feature\Api;

use App\Enums\MutationEventType;
use App\Enums\NumberingMethod;
use App\Enums\UserRole;
use App\Http\Requests\Api\StoreAssetRequest;
use App\Models\Asset;
use App\Models\MutationLog;
use App\Models\User;
use App\Services\Asset\AssetWriteService;
use App\Support\LabelFontGlyphs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithAssetFixtures;
use Tests\TestCase;

/**
 * Fase 2 — metode penomoran manual through the asset API: create (B.3), the
 * manual_code rules (B.4), global uniqueness without disclosure (B.5), editing a
 * manual number and the per-field 422 for automatic collisions (B.7), and batch
 * create staying automatic-only (B.9). Generator, revert, import, export and labels
 * have their own ManualNumbering*Test files.
 */
class ManualNumberingAssetTest extends TestCase
{
    use InteractsWithAssetFixtures;
    use RefreshDatabase;

    private const FORBIDDEN_MESSAGE = 'Nomor aset manual tidak boleh berisi karakter kontrol atau karakter tak terlihat (mis. baris baru, tab, penanda arah teks, spasi lebar-nol).';

    private const TAKEN_MESSAGE = 'Nomor aset ini sudah digunakan oleh aset lain (termasuk aset di Trash).';

    private function manualPayload(string $code, array $overrides = []): array
    {
        return $this->validCreatePayload(array_merge(['numbering_method' => 'manual', 'manual_code' => $code], $overrides));
    }

    private function manualAsset(string $code, array $overrides = []): Asset
    {
        $this->scope();

        return Asset::factory()
            ->identity('ZL', 'ZC', '001', 'x', 2025)
            ->manual($code)
            ->create($overrides)
            ->fresh();
    }

    /* ================================================================== B.3 create */

    public function test_manual_asset_is_created_with_its_own_number(): void
    {
        Sanctum::actingAs($actor = $this->operator());

        $response = $this->postJson('/api/assets', $this->manualPayload('HIBAH/PTB-001'))->assertCreated();

        $response->assertJsonPath('data.numbering_method', 'manual');
        $response->assertJsonPath('data.manual_code', 'HIBAH/PTB-001');
        $response->assertJsonPath('data.asset_code', 'HIBAH/PTB-001');

        $asset = Asset::findOrFail($response->json('data.id'));
        $this->assertSame(NumberingMethod::Manual, $asset->numbering_method);
        $this->assertSame('HIBAH/PTB-001', $asset->asset_code);
        $this->assertNull($asset->sequence_no);

        $log = MutationLog::query()->where('asset_id', $asset->id)->sole();
        $this->assertSame(MutationEventType::Create, $log->event_type);
        $this->assertSame($actor->id, $log->performed_by);
        $this->assertSame('manual', $log->after_snapshot['numbering_method']);
        $this->assertSame('HIBAH/PTB-001', $log->after_snapshot['manual_code']);
    }

    public function test_numbering_method_defaults_to_automatic_and_manual_code_is_then_prohibited(): void
    {
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->validCreatePayload())
            ->assertCreated()
            ->assertJsonPath('data.numbering_method', 'automatic')
            ->assertJsonPath('data.manual_code', null);

        $this->postJson('/api/assets', $this->validCreatePayload(['manual_code' => 'X-1']))
            ->assertStatus(422)
            ->assertJsonPath('errors.manual_code.0', 'Nomor aset manual hanya diisi bila metode penomoran Manual.');
    }

    public function test_manual_requires_a_code(): void
    {
        Sanctum::actingAs($this->operator());

        foreach ([null, '', '   '] as $blank) {
            $this->postJson('/api/assets', $this->manualPayload('x', ['manual_code' => $blank]))
                ->assertStatus(422)
                ->assertJsonPath('errors.manual_code.0', 'Nomor aset manual wajib diisi.');
        }
        $this->assertSame(0, Asset::count());
    }

    /* ================================================================== B.4 manual_code rules */

    public function test_code_is_trimmed_before_it_is_stored(): void
    {
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->manualPayload("  \u{00A0}INV-7 \t"))
            ->assertCreated()
            ->assertJsonPath('data.manual_code', 'INV-7');
    }

    public function test_forty_code_points_are_accepted_even_when_multibyte(): void
    {
        Sanctum::actingAs($this->operator());
        $code = str_repeat('é', 40); // 80 bytes, 40 code points

        $this->postJson('/api/assets', $this->manualPayload($code))
            ->assertCreated()
            ->assertJsonPath('data.asset_code', $code);
    }

    public function test_forty_one_code_points_are_rejected(): void
    {
        Sanctum::actingAs($this->operator());

        foreach ([str_repeat('A', 41), str_repeat('é', 41)] as $code) {
            $this->postJson('/api/assets', $this->manualPayload($code))
                ->assertStatus(422)
                ->assertJsonPath('errors.manual_code.0', 'Nomor aset manual maksimal 40 karakter.');
        }
    }

    /** @return array<string, array{string}> */
    public static function invisibleCharacters(): array
    {
        return [
            'tab inside' => ["A\tB"],
            'newline inside' => ["A\nB"],
            'DEL' => ["A\u{007F}B"],
            'C1 control' => ["A\u{0085}B"],
            'zero width space' => ["A\u{200B}B"],
            'zero width joiner' => ["A\u{200D}B"],
            'soft hyphen' => ["A\u{00AD}B"],
            'right-to-left override' => ["A\u{202E}B"],
            'left-to-right isolate' => ["A\u{2066}B"],
            'right-to-left mark' => ["A\u{200F}B"],
            'byte order mark' => ["A\u{FEFF}B"],
            'line separator' => ["A\u{2028}B"],
            'paragraph separator' => ["A\u{2029}B"],
        ];
    }

    #[DataProvider('invisibleCharacters')]
    public function test_control_format_and_bidi_characters_are_rejected(string $code): void
    {
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->manualPayload($code))
            ->assertStatus(422)
            ->assertJsonPath('errors.manual_code.0', self::FORBIDDEN_MESSAGE);
    }

    /** @return array<string, array{string, string}> */
    public static function unprintableCharacters(): array
    {
        return [
            'CJK' => ['A-中', '中'],
            'emoji' => ['A-😀', '😀'],
            'Hebrew' => ['A-א', 'א'],
            'Thai' => ['A-ก', 'ก'],
            'Arabic' => ['A-ب', 'ب'],
            'combining acute (decomposed é)' => ["e\u{0301}", "\u{0301}"],
        ];
    }

    #[DataProvider('unprintableCharacters')]
    public function test_characters_without_a_label_glyph_are_rejected_and_named(string $code, string $offending): void
    {
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->manualPayload($code))
            ->assertStatus(422)
            ->assertJsonPath('errors.manual_code.0', LabelFontGlyphs::message([$offending]));
    }

    public function test_precomposed_accented_and_other_printable_characters_are_accepted(): void
    {
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->manualPayload('Café-ß-Ж-€ 1/2'))
            ->assertCreated()
            ->assertJsonPath('data.asset_code', 'Café-ß-Ж-€ 1/2');
    }

    public function test_the_unsupported_character_message_names_at_most_five_characters(): void
    {
        Sanctum::actingAs($this->operator());

        $message = $this->postJson('/api/assets', $this->manualPayload('中文字体测试'))
            ->assertStatus(422)
            ->json('errors.manual_code.0');

        $this->assertSame(LabelFontGlyphs::message(['中', '文', '字', '体', '测', '试']), $message);
        $this->assertStringContainsString('…', $message);
        $this->assertStringNotContainsString('试', $message);
    }

    /* ================================================================== B.5 global uniqueness, no disclosure */

    public function test_a_code_equal_to_an_existing_automatic_number_is_rejected(): void
    {
        $existing = $this->existingAsset('001', 2020);
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->manualPayload($existing->asset_code))
            ->assertStatus(422)
            ->assertJsonPath('errors.manual_code.0', self::TAKEN_MESSAGE);
    }

    public function test_a_code_held_by_a_trashed_asset_is_rejected(): void
    {
        $trashed = $this->existingAsset('002', 2020);
        $trashed->delete();
        $trashedManual = $this->manualAsset('OLD-77');
        $trashedManual->delete();
        Sanctum::actingAs($this->operator());

        foreach ([$trashed->asset_code, 'OLD-77'] as $code) {
            $this->postJson('/api/assets', $this->manualPayload($code))
                ->assertStatus(422)
                ->assertJsonPath('errors.manual_code.0', self::TAKEN_MESSAGE);
        }
    }

    public function test_uniqueness_is_case_insensitive(): void
    {
        $this->manualAsset('INV-ABC');
        Sanctum::actingAs($this->operator());

        $this->postJson('/api/assets', $this->manualPayload('inv-abc'))
            ->assertStatus(422)
            ->assertJsonPath('errors.manual_code.0', self::TAKEN_MESSAGE);
    }

    public function test_a_collision_with_another_locations_asset_discloses_nothing_about_it(): void
    {
        $foreign = $this->existingAsset('009', 2020, [
            'brand_model' => 'RAHASIA-MEREK', 'serial_no' => 'SN-RAHASIA', 'notes' => 'catatan rahasia',
        ], 'ZQ');
        $this->scope('ZL');
        $unitAdmin = User::factory()->create(['role' => UserRole::UnitAdmin, 'location_code' => 'ZL', 'is_active' => true]);
        Sanctum::actingAs($unitAdmin);

        $body = $this->postJson('/api/assets', $this->manualPayload($foreign->asset_code))
            ->assertStatus(422)
            ->assertJsonPath('errors.manual_code.0', self::TAKEN_MESSAGE)
            ->getContent();

        foreach (['"id":'.$foreign->id, 'RAHASIA', 'catatan rahasia', 'ZQ', 'Lokasi ZQ'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
    }

    public function test_a_unique_violation_under_a_race_becomes_the_same_422(): void
    {
        $this->manualAsset('RACE-1');
        $data = $this->manualPayload('RACE-1'); // bypasses the request's unique rule, as a race would

        try {
            app(AssetWriteService::class)->create($data, $this->operator());
            $this->fail('the duplicate manual code was stored');
        } catch (ValidationException $e) {
            $this->assertSame(['manual_code' => [self::TAKEN_MESSAGE]], $e->errors());
        }
        $this->assertSame(1, Asset::withTrashed()->where('asset_code', 'RACE-1')->count());
    }

    /* ================================================================== B.7 edit */

    public function test_a_manual_number_can_be_corrected(): void
    {
        $asset = $this->manualAsset('SALAH-01');
        Sanctum::actingAs($this->operator());

        $this->putJson("/api/assets/{$asset->id}", ['manual_code' => ' BENAR-01 '])
            ->assertOk()
            ->assertJsonPath('data.asset_code', 'BENAR-01');

        $log = MutationLog::query()->where('asset_id', $asset->id)->latest('id')->firstOrFail();
        $this->assertSame(MutationEventType::Edit, $log->event_type);
        $this->assertSame('SALAH-01', $log->before_snapshot['manual_code']);
        $this->assertSame('BENAR-01', $log->after_snapshot['manual_code']);
    }

    public function test_correcting_to_a_taken_number_is_a_422_on_manual_code_only(): void
    {
        $this->existingAsset('003', 2020);
        $asset = $this->manualAsset('MINE-1');
        Sanctum::actingAs($this->operator());

        $response = $this->putJson("/api/assets/{$asset->id}", ['manual_code' => 'ZL.ZC.001.003.2020', 'notes' => 'x'])
            ->assertStatus(422);

        $this->assertSame(['manual_code'], array_keys($response->json('errors')));
        $this->assertSame('MINE-1', $asset->fresh()->asset_code);
    }

    public function test_keeping_its_own_number_is_not_a_collision(): void
    {
        $asset = $this->manualAsset('SAME-1');
        Sanctum::actingAs($this->operator());

        $this->putJson("/api/assets/{$asset->id}", ['manual_code' => 'same-1', 'notes' => 'baru'])->assertOk();
    }

    public function test_numbering_method_can_never_change_and_automatic_assets_take_no_manual_code(): void
    {
        $automatic = $this->existingAsset('004', 2020);
        $manual = $this->manualAsset('M-4');
        Sanctum::actingAs($this->operator());

        $this->putJson("/api/assets/{$manual->id}", ['numbering_method' => 'automatic'])
            ->assertStatus(422)
            ->assertJsonPath('errors.numbering_method.0', 'Metode penomoran tidak dapat diubah setelah aset dibuat.');
        $this->putJson("/api/assets/{$automatic->id}", ['manual_code' => 'X-9'])
            ->assertStatus(422)
            ->assertJsonPath('errors.manual_code.0', 'Aset ini memakai penomoran otomatis; nomornya tidak dapat diisi manual.');
    }

    public function test_an_automatic_reclassification_collision_names_only_the_changed_fields(): void
    {
        $this->existingAsset('005', 2020);
        $this->scope('ZM');
        $this->existingAsset('005', 2021, [], 'ZM');
        $asset = $this->existingAsset('005', 2021);
        Sanctum::actingAs($this->operator());

        $yearOnly = $this->putJson("/api/assets/{$asset->id}", ['asset_year' => 2020])->assertStatus(422);
        $this->assertSame(['asset_year'], array_keys($yearOnly->json('errors')));
        $this->assertSame('Tahun ini menghasilkan nomor aset yang sudah digunakan aset lain (termasuk aset di Trash).', $yearOnly->json('errors.asset_year.0'));

        $locationOnly = $this->putJson("/api/assets/{$asset->id}", ['location_code' => 'ZM', 'room_id' => null])->assertStatus(422);
        $this->assertSame(['location_code'], array_keys($locationOnly->json('errors')));

        $this->assertSame('ZL.ZC.001.005.2021', $asset->fresh()->asset_code);
    }

    public function test_an_automatic_number_colliding_with_a_manual_code_is_also_a_field_422(): void
    {
        $this->manualAsset('ZL.ZC.001.006.2020');
        $asset = $this->existingAsset('006', 2021);
        Sanctum::actingAs($this->operator());

        $response = $this->putJson("/api/assets/{$asset->id}", ['asset_year' => 2020])->assertStatus(422);
        $this->assertSame(['asset_year'], array_keys($response->json('errors')));
    }

    public function test_code_correction_together_with_a_room_move_is_recorded_as_move_room(): void
    {
        $from = $this->room('ZL', ['name' => 'Ruang Asal']);
        $to = $this->room('ZL', ['name' => 'Ruang Tujuan']);
        $asset = $this->manualAsset('PINDAH-1', ['room_id' => $from->id]);
        Sanctum::actingAs($this->operator());

        $this->putJson("/api/assets/{$asset->id}", [
            'manual_code' => 'PINDAH-2', 'room_id' => $to->id, 'mutation_note' => 'pindah + koreksi',
        ])->assertOk();

        $log = MutationLog::query()->where('asset_id', $asset->id)->latest('id')->firstOrFail();
        $this->assertSame(MutationEventType::MoveRoom, $log->event_type);
        $this->assertSame('PINDAH-1', $log->before_snapshot['manual_code']);
        $this->assertSame('PINDAH-2', $log->after_snapshot['manual_code']);
        $this->assertSame($to->id, $log->after_snapshot['room_id']);
        $this->assertSame(1, MutationLog::query()->where('asset_id', $asset->id)->count());
    }

    /* ================================================================== B.9 batch create */

    public function test_batch_create_accepts_automatic_numbering_only(): void
    {
        Sanctum::actingAs($this->operator());
        $message = 'Penomoran manual hanya untuk satu aset. Atur Jumlah Unit menjadi 1.';

        $this->postJson('/api/assets/batch', $this->validCreatePayload(['count' => 2, 'numbering_method' => 'manual', 'manual_code' => 'B-1']))
            ->assertStatus(422)
            ->assertJsonPath('errors.numbering_method.0', $message)
            ->assertJsonPath('errors.manual_code.0', $message);

        $this->assertSame(0, Asset::count());

        $this->postJson('/api/assets/batch', $this->validCreatePayload(['count' => 2, 'numbering_method' => 'automatic']))
            ->assertCreated();
        $this->assertSame(2, Asset::where('numbering_method', NumberingMethod::Automatic->value)->count());
    }

    public function test_the_service_refuses_a_manual_batch_even_without_the_request(): void
    {
        $this->scope();

        $this->expectException(\LogicException::class);
        app(AssetWriteService::class)->createBatch(
            $this->manualPayload('B-2'),
            2,
            $this->operator(),
        );
    }

    public function test_the_manual_code_limit_constant_matches_the_documented_forty(): void
    {
        $this->assertSame(40, StoreAssetRequest::MANUAL_CODE_MAX);
    }
}
