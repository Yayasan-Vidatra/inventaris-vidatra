<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\Asset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithAssetFixtures;
use Tests\TestCase;

/**
 * `number_status[]` — nomor sementara (a provisional number from a room census, marked in
 * `notes`) versus nomor tetap, on every endpoint that shares AssetIndexRequest.
 */
class AssetNumberStatusFilterTest extends TestCase
{
    use InteractsWithAssetFixtures;
    use RefreshDatabase;

    private Asset $temporary;

    private Asset $noted;

    private Asset $plain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporary = $this->existingAsset('001', overrides: ['notes' => Asset::TEMPORARY_NUMBER_NOTE.' - sensus ruangan']);
        // the marker only counts at the start of the notes
        $this->noted = $this->existingAsset('002', overrides: ['notes' => 'Dulu bernomor sementara']);
        $this->plain = $this->existingAsset('003', overrides: ['notes' => null]);

        Sanctum::actingAs(User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]));
    }

    /** @return list<int> */
    private function ids(string $query): array
    {
        return collect($this->getJson("/api/assets?{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    }

    public function test_temporary_and_permanent_split_the_list(): void
    {
        $all = [$this->temporary->id, $this->noted->id, $this->plain->id];

        $this->assertSame([$this->temporary->id], $this->ids('number_status[]=temporary'));
        $this->assertSame([$this->noted->id, $this->plain->id], $this->ids('number_status[]=permanent'));
        $this->assertSame($all, $this->ids('number_status[]=temporary&number_status[]=permanent'));
        $this->assertSame($all, $this->ids(''));
    }

    public function test_it_combines_with_other_filters(): void
    {
        $this->temporary->update(['is_written_off' => true]);

        $this->assertSame([], $this->ids('number_status[]=temporary&is_written_off[]=0'));
        $this->assertSame([$this->temporary->id], $this->ids('number_status[]=temporary&is_written_off[]=1'));
    }

    public function test_unknown_and_duplicate_values_are_422(): void
    {
        $this->getJson('/api/assets?number_status[]=maybe')->assertStatus(422)->assertJsonValidationErrors('number_status');
        $this->getJson('/api/assets?number_status[]=temporary&number_status[]=temporary')
            ->assertStatus(422)->assertJsonValidationErrors('number_status');
    }

    public function test_the_resource_flags_a_temporary_number(): void
    {
        $this->getJson("/api/assets/{$this->temporary->id}")->assertOk()->assertJsonPath('data.has_temporary_number', true);
        $this->getJson("/api/assets/{$this->noted->id}")->assertOk()->assertJsonPath('data.has_temporary_number', false);
        $this->getJson("/api/assets/{$this->plain->id}")->assertOk()->assertJsonPath('data.has_temporary_number', false);
    }

    public function test_the_report_honours_the_filter(): void
    {
        $this->getJson('/api/reports/inventory?number_status[]=temporary')
            ->assertOk()->assertJsonPath('data.summary.total_assets', 1);
    }
}
