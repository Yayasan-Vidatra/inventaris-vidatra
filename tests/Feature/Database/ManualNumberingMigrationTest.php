<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;

/**
 * Fase 2 — migration `2026_11_07_100000_add_numbering_method_to_assets_table`, up
 * and down for real against the isolated test database (enforced by
 * {@see TestCase}). Same approach as PtBadakNglAssetSourceMigrationTest /
 * AssetPhotoMigrationTest: no RefreshDatabase and no `migrate:fresh` — DDL commits
 * implicitly — only own rows under the codes `ZN` (location/category) / `903`
 * (subcategory), removed in tearDown, and the schema always left fully migrated.
 *
 * Covers the runbook §5 checks (columns, STORED GENERATED asset_code with CASE,
 * unique indexes, CHECK constraints), down() refusing while any manual asset
 * exists (soft-deleted included), and down() + up() restoring an identical schema
 * with every asset_code unchanged.
 */
class ManualNumberingMigrationTest extends TestCase
{
    use RollsBackMigrations;

    private const MIGRATION = '2026_11_07_100000_add_numbering_method_to_assets_table';

    private const LOC = 'ZN';

    private const CAT = 'ZN';

    private const SUB = '903';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate', ['--force' => true]);
        $this->deleteOwnRows();
        $this->seedOwnMasterData();
    }

    protected function tearDown(): void
    {
        $this->deleteOwnRows(); // first: an own manual row would block the rollback below
        Artisan::call('migrate', ['--force' => true]); // never leave the schema rolled back
        parent::tearDown();
    }

    /* ================================================================== up: runbook §5 */

    public function test_up_adds_numbering_method_and_manual_code_and_makes_sequence_nullable(): void
    {
        $method = $this->column('numbering_method');
        $this->assertSame("enum('automatic','manual')", strtolower($method['COLUMN_TYPE']));
        $this->assertSame('NO', $method['IS_NULLABLE']);
        $this->assertSame('automatic', trim((string) $method['COLUMN_DEFAULT'], "'"));

        $manual = $this->column('manual_code');
        $this->assertSame('varchar(40)', strtolower($manual['COLUMN_TYPE']));
        $this->assertSame('YES', $manual['IS_NULLABLE']);
        $this->assertSame($this->tableCollation(), $manual['COLLATION_NAME']);

        $this->assertSame('YES', $this->column('sequence_no')['IS_NULLABLE']);
    }

    public function test_up_makes_asset_code_a_stored_generated_case_expression(): void
    {
        $code = $this->column('asset_code');
        $this->assertStringContainsString('STORED GENERATED', strtoupper((string) $code['EXTRA']));

        $expression = strtolower(str_replace(['`', '\\'], '', (string) $code['GENERATION_EXPRESSION']));
        $this->assertStringContainsString('case when', $expression);
        $this->assertStringContainsString('manual_code', $expression);
        $this->assertStringContainsString('concat_ws', $expression);
        $this->assertSame($this->tableCollation(), $code['COLLATION_NAME']);
    }

    public function test_up_keeps_both_unique_indexes(): void
    {
        $this->assertSame(['asset_code'], $this->uniqueIndexColumns('uq_assets_asset_code'));
        $this->assertSame(
            ['location_code', 'category_code', 'subcategory_code', 'sequence_no', 'asset_year'],
            $this->uniqueIndexColumns('uq_assets_number'),
        );
    }

    public function test_up_installs_both_check_constraints(): void
    {
        $checks = collect(DB::select(
            'SELECT CONSTRAINT_NAME AS name FROM information_schema.TABLE_CONSTRAINTS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = ?',
            ['assets', 'CHECK'],
        ))->pluck('name')->all();

        $this->assertContains('chk_assets_numbering_consistent', $checks);
        $this->assertContains('chk_assets_sequence_no_not_empty', $checks);
    }

    public function test_the_check_constraints_are_enforced(): void
    {
        $numbering = 'chk_assets_numbering_consistent';
        $invalid = [ // case => [columns, the one constraint that rejects it]
            'automatic without sequence' => [['numbering_method' => 'automatic', 'sequence_no' => null, 'manual_code' => null], $numbering],
            'automatic with manual_code' => [['numbering_method' => 'automatic', 'sequence_no' => '001', 'manual_code' => 'X'], $numbering],
            'manual with sequence' => [['numbering_method' => 'manual', 'sequence_no' => '001', 'manual_code' => 'X'], $numbering],
            'manual with empty code' => [['numbering_method' => 'manual', 'sequence_no' => null, 'manual_code' => ''], $numbering],
            'manual without code' => [['numbering_method' => 'manual', 'sequence_no' => null, 'manual_code' => null], $numbering],
            'empty sequence' => [['numbering_method' => 'automatic', 'sequence_no' => '', 'manual_code' => null], 'chk_assets_sequence_no_not_empty'],
        ];

        foreach ($invalid as $case => [$columns, $constraint]) {
            try {
                DB::table('assets')->insert($this->assetRow($columns));
                $this->fail("{$case} was accepted");
            } catch (QueryException $e) {
                // CHECK violation: MySQL 3819 "Check constraint '<name>' is violated",
                // MariaDB 4025 "CONSTRAINT `<name>` failed for ..." — both name the constraint
                $this->assertContains($e->errorInfo[1] ?? null, [3819, 4025], "{$case}: ".$e->getMessage());
                $this->assertStringContainsString($constraint, $e->getMessage(), $case);
            }
        }
        $this->assertSame(0, DB::table('assets')->where('location_code', self::LOC)->count());
    }

    public function test_generated_codes_and_case_insensitive_uniqueness(): void
    {
        DB::table('assets')->insert($this->assetRow(['sequence_no' => '001']));
        DB::table('assets')->insert($this->assetRow(['numbering_method' => 'manual', 'sequence_no' => null, 'manual_code' => 'Hibah-1']));

        $this->assertEqualsCanonicalizing(
            ['ZN.ZN.903.001.2020', 'Hibah-1'],
            DB::table('assets')->where('location_code', self::LOC)->pluck('asset_code')->all(),
        );

        $this->expectException(QueryException::class);
        DB::table('assets')->insert($this->assetRow(['numbering_method' => 'manual', 'sequence_no' => null, 'manual_code' => 'HIBAH-1']));
    }

    /* ================================================================== down */

    public function test_down_refuses_while_a_manual_asset_exists(): void
    {
        DB::table('assets')->insert($this->assetRow(['numbering_method' => 'manual', 'sequence_no' => null, 'manual_code' => 'TOLAK-1']));

        $this->assertRollbackRefused('1 aset');
    }

    public function test_down_refuses_while_a_soft_deleted_manual_asset_exists(): void
    {
        DB::table('assets')->insert($this->assetRow([
            'numbering_method' => 'manual', 'sequence_no' => null, 'manual_code' => 'TOLAK-2', 'deleted_at' => now(),
        ]));

        $this->assertRollbackRefused('1 aset');
    }

    public function test_down_then_up_restores_an_identical_schema_and_every_asset_code(): void
    {
        DB::table('assets')->insert($this->assetRow(['sequence_no' => '001']));
        DB::table('assets')->insert($this->assetRow(['sequence_no' => '07A', 'asset_year' => 2019, 'deleted_at' => now()]));

        $this->rollbackMigrationsAfter(self::MIGRATION); // reference point: right after this migration
        $schema = $this->createTable();
        $codes = $this->ownCodes();

        $this->rollbackMigrationAndNewer(self::MIGRATION);

        // the original definition is back
        $this->assertFalse(Schema::hasColumn('assets', 'numbering_method'));
        $this->assertFalse(Schema::hasColumn('assets', 'manual_code'));
        $this->assertSame('NO', $this->column('sequence_no')['IS_NULLABLE']);
        $this->assertStringNotContainsString('case when', strtolower((string) $this->column('asset_code')['GENERATION_EXPRESSION']));
        $this->assertSame(['asset_code'], $this->uniqueIndexColumns('uq_assets_asset_code'));
        $this->assertSame($codes, $this->ownCodes());

        Artisan::call('migrate', ['--force' => true]);
        $this->rollbackMigrationsAfter(self::MIGRATION);

        $this->assertSame($schema, $this->createTable());
        $this->assertSame($codes, $this->ownCodes());
        $this->assertSame(0, DB::table('assets')->where('numbering_method', '<>', 'automatic')->where('location_code', self::LOC)->count());
    }

    /* ================================================================== helpers */

    private function assertRollbackRefused(string $countFragment): void
    {
        try {
            $this->rollbackMigrationAndNewer(self::MIGRATION);
            $this->fail('the rollback should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
            $this->assertStringContainsString($countFragment, $e->getMessage());
            $this->assertStringContainsString('penomoran manual', $e->getMessage());
        }

        // refused before any DDL
        $this->assertTrue(DB::table('migrations')->where('migration', self::MIGRATION)->exists());
        $this->assertTrue(Schema::hasColumn('assets', 'numbering_method'));
        $this->assertTrue(Schema::hasColumn('assets', 'manual_code'));
    }

    /** @return array<string, mixed> */
    private function column(string $name): array
    {
        $row = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', 'assets')
            ->where('COLUMN_NAME', $name)
            ->first();
        $this->assertNotNull($row, "assets.{$name} exists");

        return array_change_key_case((array) $row, CASE_UPPER);
    }

    private function tableCollation(): string
    {
        return (string) DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', 'assets')
            ->value('TABLE_COLLATION');
    }

    /** @return list<string> */
    private function uniqueIndexColumns(string $index): array
    {
        $rows = DB::select(
            'SELECT COLUMN_NAME AS col, NON_UNIQUE AS non_unique FROM information_schema.STATISTICS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
            ['assets', $index],
        );
        foreach ($rows as $row) {
            $this->assertSame(0, (int) $row->non_unique, "{$index} is unique");
        }

        return array_map(fn ($r) => (string) $r->col, $rows);
    }

    /** SHOW CREATE TABLE without the AUTO_INCREMENT counter (rows come and go). */
    private function createTable(): string
    {
        $create = (array) DB::selectOne('SHOW CREATE TABLE `assets`');

        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) array_values($create)[1]);
    }

    /** @return array<int, string> */
    private function ownCodes(): array
    {
        return DB::table('assets')->where('location_code', self::LOC)->orderBy('id')->pluck('asset_code', 'id')->all();
    }

    /** @param  array<string, mixed>  $overrides */
    private function assetRow(array $overrides = []): array
    {
        return array_merge([
            'location_code' => self::LOC, 'category_code' => self::CAT, 'subcategory_code' => self::SUB,
            'sequence_no' => '001', 'asset_year' => 2020, 'quantity' => 1, 'is_written_off' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ], $overrides);
    }

    private function seedOwnMasterData(): void
    {
        DB::table('locations')->insert(['code' => self::LOC, 'name' => 'Uji Penomoran', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('categories')->insert(['code' => self::CAT, 'name' => 'Uji Penomoran', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('subcategories')->insert(['category_code' => self::CAT, 'code' => self::SUB, 'name' => 'Uji Penomoran', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function deleteOwnRows(): void
    {
        DB::table('assets')->where('location_code', self::LOC)->delete();
        DB::table('subcategories')->where('category_code', self::CAT)->delete();
        DB::table('categories')->where('code', self::CAT)->delete();
        DB::table('locations')->where('code', self::LOC)->delete();
    }
}
