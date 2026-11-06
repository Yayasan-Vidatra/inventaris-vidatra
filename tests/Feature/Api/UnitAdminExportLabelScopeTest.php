<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\User;
use App\Support\PermissionRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Concerns\InteractsWithAssetFixtures;
use Tests\TestCase;

/**
 * unit_admin holds `assets.export` and `assets.printLabel`, limited to its own
 * location: export through FiltersAssets' LocationScope WHERE, labels through
 * AssetLabelController's per-asset LocationScope check. Roles that already had
 * both abilities keep them; viewer still has neither.
 */
class UnitAdminExportLabelScopeTest extends TestCase
{
    use InteractsWithAssetFixtures;
    use RefreshDatabase;

    private function unitAdmin(string $locationCode): User
    {
        $this->scope($locationCode);

        return User::factory()->create([
            'role' => UserRole::UnitAdmin,
            'location_code' => $locationCode,
            'is_active' => true,
        ]);
    }

    private function assetIn(string $locationCode, string $seq = '001'): Asset
    {
        return $this->existingAsset($seq, 2020, [], $locationCode);
    }

    private function exportedRowCount(string $content): int
    {
        $path = tempnam(sys_get_temp_dir(), 'export-test-');
        @unlink($path);
        $path .= '.xlsx';

        try {
            file_put_contents($path, $content);
            /** @var Spreadsheet $spreadsheet */
            $spreadsheet = IOFactory::load($path);
        } finally {
            @unlink($path);
        }

        // data rows start at row 8 on every category sheet (AssetExportTest); an
        // empty result is a single 'DATA' sheet holding only a message in A1
        $rows = 0;
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            if ($sheet->getTitle() === 'DATA') {
                continue;
            }
            $rows += max(0, $sheet->getHighestDataRow() - 7);
        }

        return $rows;
    }

    /* ================================================================== abilities */

    /**
     * The product's explicit unit_admin ability set, written out by hand (not
     * read back from PermissionRegistry): the 15 abilities it held at 50d67ae
     * plus exactly `assets.export` and `assets.printLabel`. Any other ability
     * added to or removed from unit_admin fails this test. Order is not part
     * of the contract, so both sides are sorted.
     */
    private const EXPECTED_UNIT_ADMIN_ABILITIES = [
        // held before this change
        'assets.view', 'assets.create', 'assets.edit', 'assets.batchEdit', 'assets.delete',
        'assets.writeOff', 'assets.restore', 'assets.revert', 'assets.moveRoom',
        'assets.import', 'assets.report',
        'dashboard.view', 'rooms.view', 'rooms.manage',
        'roomAliases.resolve',
        // added by this change, own location only
        'assets.export', 'assets.printLabel',
    ];

    public function test_unit_admin_holds_exactly_the_expected_abilities(): void
    {
        $expected = self::EXPECTED_UNIT_ADMIN_ABILITIES;
        $actual = PermissionRegistry::abilitiesForRole(UserRole::UnitAdmin);
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual);
        $this->assertCount(count($actual), array_unique($actual), 'no duplicate abilities');
    }

    /** The same exact set is what `/api/me` hands the frontend for a unit_admin. */
    public function test_me_exposes_exactly_the_expected_unit_admin_abilities(): void
    {
        Sanctum::actingAs($this->unitAdmin('02'));

        $expected = self::EXPECTED_UNIT_ADMIN_ABILITIES;
        $actual = $this->getJson('/api/me')->assertOk()->json('data.abilities');
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual);
    }

    public function test_other_roles_keep_their_export_and_label_abilities(): void
    {
        foreach ([UserRole::SuperAdmin, UserRole::Admin, UserRole::Operator] as $role) {
            $this->assertTrue(PermissionRegistry::has($role, 'assets.export'), $role->value);
            $this->assertTrue(PermissionRegistry::has($role, 'assets.printLabel'), $role->value);
        }
        $this->assertFalse(PermissionRegistry::has(UserRole::Viewer, 'assets.export'));
        $this->assertFalse(PermissionRegistry::has(UserRole::Viewer, 'assets.printLabel'));
    }

    /* ================================================================== export */

    public function test_unit_admin_export_contains_only_its_own_location(): void
    {
        $this->assetIn('02', '001');
        $this->assetIn('02', '002');
        $this->assetIn('03', '001');
        $this->assetIn('04', '001');
        Sanctum::actingAs($this->unitAdmin('02'));

        $response = $this->get('/api/assets/export')->assertOk();

        $this->assertSame(2, $this->exportedRowCount($response->getContent()));
    }

    public function test_unit_admin_cannot_widen_export_with_a_location_filter(): void
    {
        $this->assetIn('02');
        $this->assetIn('03');
        Sanctum::actingAs($this->unitAdmin('02'));

        $response = $this->get('/api/assets/export?location_code[]=03')->assertOk();

        $this->assertSame(0, $this->exportedRowCount($response->getContent()));
    }

    public function test_global_export_is_unchanged_for_operator(): void
    {
        $this->assetIn('02');
        $this->assetIn('03');
        Sanctum::actingAs($this->operator());

        $response = $this->get('/api/assets/export')->assertOk();

        $this->assertSame(2, $this->exportedRowCount($response->getContent()));
    }

    public function test_viewer_is_still_denied_export(): void
    {
        Sanctum::actingAs($this->viewer());

        $this->getJson('/api/assets/export')->assertForbidden();
    }

    /* ================================================================== single label */

    public function test_unit_admin_can_print_a_label_for_an_own_location_asset(): void
    {
        $asset = $this->assetIn('02');
        Sanctum::actingAs($this->unitAdmin('02'));

        $response = $this->get("/api/assets/{$asset->id}/label")->assertOk();
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_unit_admin_gets_404_for_another_locations_asset_label(): void
    {
        $foreign = $this->assetIn('03');
        $this->unitAdmin('03'); // makes location 03 exist
        Sanctum::actingAs($this->unitAdmin('02'));

        $this->getJson("/api/assets/{$foreign->id}/label")->assertNotFound();
        $this->assertDatabaseMissing('asset_public_tokens', ['asset_id' => $foreign->id]);
    }

    /* ================================================================== batch label */

    public function test_unit_admin_can_print_batch_labels_for_own_location_assets(): void
    {
        $a = $this->assetIn('02', '001');
        $b = $this->assetIn('02', '002');
        Sanctum::actingAs($this->unitAdmin('02'));

        $this->post('/api/assets/batch/label', ['asset_ids' => [$a->id, $b->id]])->assertOk();
        $this->post('/api/assets/batch/label', ['asset_ids' => [$a->id, $b->id], 'mode' => 'individual'])->assertOk();
    }

    public function test_one_foreign_asset_rejects_the_whole_batch_label_request(): void
    {
        $own = $this->assetIn('02');
        $foreign = $this->assetIn('03');
        Sanctum::actingAs($this->unitAdmin('02'));

        $this->postJson('/api/assets/batch/label', ['asset_ids' => [$own->id, $foreign->id]])->assertForbidden();
        $this->postJson('/api/assets/batch/label', ['asset_ids' => [$foreign->id], 'mode' => 'individual'])->assertForbidden();

        // rejected before rendering — no public QR token was created for either asset
        $this->assertDatabaseCount('asset_public_tokens', 0);
    }

    public function test_operator_still_prints_labels_across_locations(): void
    {
        $a = $this->assetIn('02');
        $b = $this->assetIn('03');
        Sanctum::actingAs($this->operator());

        $this->get("/api/assets/{$b->id}/label")->assertOk();
        $this->post('/api/assets/batch/label', ['asset_ids' => [$a->id, $b->id]])->assertOk();
    }

    public function test_viewer_and_guest_are_still_denied_labels(): void
    {
        $asset = $this->assetIn('02');

        $this->getJson("/api/assets/{$asset->id}/label")->assertUnauthorized();
        $this->postJson('/api/assets/batch/label', ['asset_ids' => [$asset->id]])->assertUnauthorized();

        Sanctum::actingAs($this->viewer());
        $this->getJson("/api/assets/{$asset->id}/label")->assertForbidden();
        $this->postJson('/api/assets/batch/label', ['asset_ids' => [$asset->id]])->assertForbidden();
    }
}
