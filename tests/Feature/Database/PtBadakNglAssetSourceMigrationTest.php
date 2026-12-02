<?php

namespace Tests\Feature\Database;

use App\Import\Promotion\AssetPromoter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Tests\Concerns\RollsBackMigrations;
use Tests\TestCase;

/**
 * Sumber Aset — `2026_11_06_100000_add_pt_badak_ngl_to_asset_source`, run up and
 * down for real against the isolated test database `inventaris_vidatra_test`.
 *
 * Two independent database guards: {@see TestCase::refreshApplication()} refuses
 * to boot unless the CONFIGURED database is the test database, and setUp() here
 * additionally requires the LIVE connection (`SELECT DATABASE()`) to be exactly
 * that database before any schema operation. tearDown() touches the database only
 * when that live check passed.
 *
 * Same approach as {@see Stage2AssetSourceMigrationTest}: no RefreshDatabase and
 * no `migrate:fresh` (DDL commits implicitly, so it cannot run inside a test
 * transaction). Tests only touch their own rows — codes `ZB` (location/category)
 * / `902` (subcategory) and import batches named {@see self::BATCH_FILE} — and
 * tearDown() removes them, puts both columns back into the canonical definition
 * matching whether the migration is recorded, and finishes with `migrate`, so the
 * schema is always left fully migrated, even after a failure.
 *
 * Tests that exercise one direction in a specific column state call the
 * migration's up()/down() directly (the instance loaded once with Laravel's
 * public Filesystem::getRequire(), see {@see self::migration()}); tests about
 * the recorded migration go through Artisan. The tearDown recovery never uses
 * that instance.
 */
class PtBadakNglAssetSourceMigrationTest extends TestCase
{
    use RollsBackMigrations;

    public const TEST_DATABASE = 'inventaris_vidatra_test';

    private const MIGRATION = '2026_11_06_100000_add_pt_badak_ngl_to_asset_source';

    private const MIGRATION_FILE = self::MIGRATION.'.php';

    private const LOC = 'ZB';

    private const CAT = 'ZB';

    private const SUB = '902';

    private const BATCH_FILE = 'pt-badak-ngl-migration-test.xlsx';

    private const OLD_VALUES = "'bosda','bosp','bostk','yayasan','lainnya','belum_diberi_keterangan'";

    private const NEW_VALUES = "'bosda','bosp','bostk','yayasan','lainnya','belum_diberi_keterangan','pt_badak_ngl'";

    private const OLD_TYPE = 'enum('.self::OLD_VALUES.')';

    private const NEW_TYPE = 'enum('.self::NEW_VALUES.')';

    private const ASSETS = 'assets.asset_source';

    private const OVERRIDE = 'import_rows.asset_source_override';

    /** The canonical (Tahap 2) attributes of each column, apart from the type. */
    private const SUFFIX = [
        self::ASSETS => "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'belum_diberi_keterangan'",
        self::OVERRIDE => 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL',
    ];

    /** Column attributes that must survive the migration in both directions (everything but the type). */
    private const PRESERVED_ATTRIBUTES = [
        'ORDINAL_POSITION', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'CHARACTER_SET_NAME',
        'COLLATION_NAME', 'COLUMN_KEY', 'EXTRA', 'COLUMN_COMMENT',
    ];

    /** Loaded once per process by {@see self::migration()}. */
    private static ?Migration $migrationInstance = null;

    private bool $liveDatabaseVerified = false;

    /** @var list<string> */
    private array $alterStatements = [];

    protected function setUp(): void
    {
        parent::setUp();

        // R4 — the live connection, not only the configuration, before ANY schema operation
        self::requireTestDatabase(DB::selectOne('SELECT DATABASE() AS db')->db ?? null);
        $this->liveDatabaseVerified = true;

        Artisan::call('migrate', ['--force' => true]);
        $this->deleteOwnRows();
    }

    protected function tearDown(): void
    {
        if ($this->liveDatabaseVerified) {
            $this->deleteOwnRows(); // first: our pt_badak_ngl rows would block a later rollback
            $this->restoreCanonicalColumns();
            Artisan::call('migrate', ['--force' => true]); // never leave the schema rolled back
        }

        parent::tearDown();
    }

    /** R4 — exact match only; anything else (another DB, null, different case) is refused. */
    public static function requireTestDatabase(?string $actual): void
    {
        if ($actual !== self::TEST_DATABASE) {
            throw new RuntimeException(
                'REFUSING TO RUN MIGRATION TEST: live connection is on ['.var_export($actual, true)
                .'], expected ['.self::TEST_DATABASE.'].'
            );
        }
    }

    /* ================================================================== R4 — live database guard */

    public function test_the_live_connection_is_the_test_database(): void
    {
        $this->assertSame(self::TEST_DATABASE, DB::selectOne('SELECT DATABASE() AS db')->db);
    }

    /** @return array<string, array{?string}> */
    public static function foreignDatabaseProvider(): array
    {
        return [
            'development database' => ['inventaris_vidatra'],
            'e2e database' => ['inventaris_vidatra_e2e'],
            'no database selected' => [null],
            'different case' => ['INVENTARIS_VIDATRA_TEST'],
            'trailing space' => ['inventaris_vidatra_test '],
        ];
    }

    #[DataProvider('foreignDatabaseProvider')]
    public function test_the_live_database_guard_refuses_any_other_database(?string $database): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REFUSING TO RUN MIGRATION TEST');

        self::requireTestDatabase($database);
    }

    /* ================================================================== up */

    public function test_up_appends_pt_badak_ngl_as_the_seventh_value_of_both_columns(): void
    {
        $this->assertSame(self::NEW_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame(self::NEW_TYPE, $this->column('import_rows', 'asset_source_override')['COLUMN_TYPE']);

        $this->rollbackThisMigration();

        $this->assertSame(self::OLD_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame(self::OLD_TYPE, $this->column('import_rows', 'asset_source_override')['COLUMN_TYPE']);
    }

    public function test_every_other_column_attribute_is_preserved_in_both_directions(): void
    {
        // compare against the schema right after THIS migration: newer migrations (Fase 2
        // adds columns before asset_source) are rolled back with it and would shift
        // ORDINAL_POSITION for reasons unrelated to this migration
        $this->rollbackMigrationsAfter(self::MIGRATION);
        $migrated = [
            'assets' => $this->preserved('assets', 'asset_source'),
            'import_rows' => $this->preserved('import_rows', 'asset_source_override'),
        ];

        // the definitions the Tahap 2 migrations created, stated explicitly
        $this->assertSame('NO', $migrated['assets']['IS_NULLABLE']);
        $this->assertSame('belum_diberi_keterangan', $migrated['assets']['COLUMN_DEFAULT']);
        $this->assertSame('utf8mb4', $migrated['assets']['CHARACTER_SET_NAME']);
        $this->assertSame('utf8mb4_unicode_ci', $migrated['assets']['COLLATION_NAME']);
        $this->assertSame('YES', $migrated['import_rows']['IS_NULLABLE']);
        $this->assertNull($migrated['import_rows']['COLUMN_DEFAULT']);
        $this->assertSame('utf8mb4', $migrated['import_rows']['CHARACTER_SET_NAME']);
        $this->assertSame('utf8mb4_unicode_ci', $migrated['import_rows']['COLLATION_NAME']);
        // column order: still right after funding_source / condition_parsed
        $this->assertSame($this->column('assets', 'funding_source')['ORDINAL_POSITION'] + 1, $migrated['assets']['ORDINAL_POSITION']);
        $this->assertSame($this->column('import_rows', 'condition_parsed')['ORDINAL_POSITION'] + 1, $migrated['import_rows']['ORDINAL_POSITION']);

        $this->rollbackThisMigration();
        $this->assertSame($migrated['assets'], $this->preserved('assets', 'asset_source'));
        $this->assertSame($migrated['import_rows'], $this->preserved('import_rows', 'asset_source_override'));
        $this->assertTrue($this->hasIndex('assets', 'ix_assets_asset_source'));

        Artisan::call('migrate', ['--force' => true]);
        $this->rollbackMigrationsAfter(self::MIGRATION); // same reference point as the snapshot
        $this->assertSame($migrated['assets'], $this->preserved('assets', 'asset_source'));
        $this->assertSame($migrated['import_rows'], $this->preserved('import_rows', 'asset_source_override'));
        $this->assertTrue($this->hasIndex('assets', 'ix_assets_asset_source'));
    }

    public function test_existing_values_are_untouched_and_the_new_value_is_storable(): void
    {
        $this->rollbackThisMigration();
        $this->seedMasterData();
        $old = ['bosda', 'bosp', 'bostk', 'yayasan', 'lainnya', 'belum_diberi_keterangan'];
        foreach ($old as $i => $source) {
            DB::table('assets')->insert($this->assetRow('98'.$i, $source, trashed: $i === 2));
        }
        $before = $this->ownAssets();

        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame($before, $this->ownAssets(), 'no existing row is rewritten by up()');
        $this->assertSame($old, array_column($this->ownAssets(), 'asset_source'));

        DB::table('assets')->insert($this->assetRow('9890', 'pt_badak_ngl'));
        $this->assertSame('pt_badak_ngl', DB::table('assets')->where('location_code', self::LOC)->where('sequence_no', '9890')->value('asset_source'));

        // the default is still belum_diberi_keterangan, and unknown values are still rejected
        $row = $this->assetRow('9891', 'bosda');
        unset($row['asset_source']);
        DB::table('assets')->insert($row);
        $this->assertSame('belum_diberi_keterangan', DB::table('assets')->where('location_code', self::LOC)->where('sequence_no', '9891')->value('asset_source'));

        $this->expectException(QueryException::class);
        DB::table('assets')->where('location_code', self::LOC)->where('sequence_no', '9891')->update(['asset_source' => 'apbd']);
    }

    /* ================================================================== R1 — down() refuses while in use */

    public function test_down_is_refused_while_an_active_asset_uses_pt_badak_ngl(): void
    {
        $this->seedMasterData();
        DB::table('assets')->insert($this->assetRow('9801', 'pt_badak_ngl'));

        $this->assertRollbackRefused();
        $this->assertSame('pt_badak_ngl', DB::table('assets')->where('location_code', self::LOC)->where('sequence_no', '9801')->value('asset_source'));
    }

    public function test_down_is_refused_while_a_soft_deleted_asset_uses_pt_badak_ngl(): void
    {
        $this->seedMasterData();
        DB::table('assets')->insert($this->assetRow('9801', 'pt_badak_ngl', trashed: true));

        $this->assertRollbackRefused();
        $row = DB::table('assets')->where('location_code', self::LOC)->where('sequence_no', '9801')->first();
        $this->assertSame('pt_badak_ngl', $row->asset_source);
        $this->assertNotNull($row->deleted_at, 'still soft-deleted, never restored or remapped');
    }

    /** @return array<string, array{string, string}> */
    public static function promotableStateProvider(): array
    {
        $cases = [];
        foreach (['validated', 'partially_imported', 'imported'] as $batchStatus) {
            foreach (['valid', 'warning'] as $rowStatus) {
                $cases["batch {$batchStatus}, row {$rowStatus}"] = [$batchStatus, $rowStatus];
            }
        }

        return $cases;
    }

    #[DataProvider('promotableStateProvider')]
    public function test_down_is_refused_while_a_promotable_row_parsed_pt_badak_ngl(string $batchStatus, string $rowStatus): void
    {
        $batchId = $this->importBatch($batchStatus);
        $this->importRow($batchId, 1, parsedSource: 'pt_badak_ngl', status: $rowStatus);
        $before = $this->ownImportRows();

        $this->assertRollbackRefused('1 baris impor yang masih dapat dipromosikan');
        $this->assertSame($before, $this->ownImportRows(), 'raw_payload, override and status are never rewritten');
    }

    #[DataProvider('promotableStateProvider')]
    public function test_down_is_refused_while_a_promotable_row_has_a_pt_badak_ngl_override(string $batchStatus, string $rowStatus): void
    {
        $batchId = $this->importBatch($batchStatus);
        $this->importRow($batchId, 1, parsedSource: null, status: $rowStatus, override: 'pt_badak_ngl');

        $this->assertRollbackRefused('1 koreksi sumber baris impor');
        $this->assertSame('pt_badak_ngl', DB::table('import_rows')->where('import_batch_id', $batchId)->value('asset_source_override'));
    }

    public function test_down_is_refused_for_a_row_whose_promotion_failed_because_it_stays_promotable(): void
    {
        // AssetPromoter::recordPromotionError() appends a message but keeps the status
        $batchId = $this->importBatch('validated');
        $this->importRow($batchId, 1, parsedSource: 'pt_badak_ngl', status: 'warning', messages: [
            ['code' => 'promotion_failed', 'severity' => 'error', 'field' => null, 'message' => 'promotion failed: x'],
        ]);

        $this->assertRollbackRefused('1 baris impor yang masih dapat dipromosikan');
    }

    public function test_an_override_stored_on_a_promoted_or_error_row_still_blocks_because_the_enum_holds_it(): void
    {
        // the value lives in the ENUM column itself: dropping it from the ENUM
        // would change the stored override, which this migration never does
        $this->seedMasterData();
        $assetId = DB::table('assets')->insertGetId($this->assetRow('9801', 'bosp'));
        $batchId = $this->importBatch('imported');
        $this->importRow($batchId, 1, parsedSource: 'bosp', status: 'valid', override: 'pt_badak_ngl', promotedAssetId: $assetId);
        $this->importRow($batchId, 2, parsedSource: null, status: 'error', override: 'pt_badak_ngl');

        $this->assertRollbackRefused('2 koreksi sumber baris impor');
    }

    /** @return array<string, array{string, string, bool}> */
    public static function nonPromotableStateProvider(): array
    {
        return [
            'promoted row (archived raw_payload only)' => ['imported', 'valid', true],
            'error row in a validated batch' => ['validated', 'error', false],
            'pending row in a validated batch' => ['validated', 'pending', false],
            'valid row in a failed batch' => ['failed', 'valid', false],
            'warning row in a rolled_back batch' => ['rolled_back', 'warning', false],
            'valid row in an uploaded batch' => ['uploaded', 'valid', false],
            'valid row in a validating batch' => ['validating', 'valid', false],
        ];
    }

    #[DataProvider('nonPromotableStateProvider')]
    public function test_a_row_that_can_no_longer_be_promoted_does_not_block_the_rollback(string $batchStatus, string $rowStatus, bool $promoted): void
    {
        $this->seedMasterData();
        $assetId = $promoted ? DB::table('assets')->insertGetId($this->assetRow('9801', 'bosp')) : null;
        $batchId = $this->importBatch($batchStatus);
        $this->importRow($batchId, 1, parsedSource: 'pt_badak_ngl', status: $rowStatus, promotedAssetId: $assetId);
        $before = $this->ownImportRows();

        $this->rollbackThisMigration();

        $this->assertSame(self::OLD_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame(self::OLD_TYPE, $this->column('import_rows', 'asset_source_override')['COLUMN_TYPE']);
        $this->assertSame($before, $this->ownImportRows(), 'raw_payload, status, override and promotion are untouched');
    }

    public function test_rows_the_guard_ignores_are_rejected_by_the_promoter_itself(): void
    {
        // cross-check of the guard's predicate against AssetPromoter::promoteBatch()
        $this->seedMasterData();
        $failed = $this->importBatch('failed');
        $this->importRow($failed, 1, parsedSource: 'pt_badak_ngl', status: 'valid');

        try {
            app(AssetPromoter::class)->promoteBatch($failed);
            $this->fail('a failed batch must not be promotable');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('validate it before promotion', $e->getMessage());
        }

        $assetId = DB::table('assets')->insertGetId($this->assetRow('9801', 'bosp'));
        $validated = $this->importBatch('validated');
        $this->importRow($validated, 1, parsedSource: 'pt_badak_ngl', status: 'error');
        $this->importRow($validated, 2, parsedSource: 'pt_badak_ngl', status: 'pending');
        $this->importRow($validated, 3, parsedSource: 'pt_badak_ngl', status: 'valid', promotedAssetId: $assetId);

        $result = app(AssetPromoter::class)->promoteBatch($validated);

        $this->assertSame(0, $result['promoted']);
        $this->assertSame(1, $result['skipped_already']);
        $this->assertSame(0, DB::table('assets')->where('asset_source', 'pt_badak_ngl')->count());
    }

    public function test_down_succeeds_without_pt_badak_ngl_data_and_keeps_the_other_values(): void
    {
        $this->seedMasterData();
        DB::table('assets')->insert([$this->assetRow('9801', 'bosda'), $this->assetRow('9802', 'yayasan', trashed: true)]);
        $batchId = $this->importBatch('validated');
        $this->importRow($batchId, 1, parsedSource: 'bosp', status: 'warning', override: 'bosp');
        $before = $this->ownAssets();

        $this->rollbackThisMigration();

        $this->assertSame(self::OLD_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame($before, $this->ownAssets());
        $this->assertSame('bosp', DB::table('import_rows')->where('import_batch_id', $batchId)->value('asset_source_override'));

        Artisan::call('migrate', ['--force' => true]);
        $this->assertSame(self::NEW_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame($before, $this->ownAssets());
    }

    /* ================================================================== R2 — attribute drift guard */

    /** @return array<string, array{string, string}> */
    public static function driftProvider(): array
    {
        return [
            'assets: other default' => [self::ASSETS, 'ENUM('.self::NEW_VALUES.") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bosda'"],
            'assets: nullable' => [self::ASSETS, 'ENUM('.self::NEW_VALUES.") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT 'belum_diberi_keterangan'"],
            'assets: other collation' => [self::ASSETS, 'ENUM('.self::NEW_VALUES.") CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'belum_diberi_keterangan'"],
            'assets: other charset' => [self::ASSETS, 'ENUM('.self::NEW_VALUES.") CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL DEFAULT 'belum_diberi_keterangan'"],
            'assets: unknown type' => [self::ASSETS, 'ENUM('.self::NEW_VALUES.",'apbd') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'belum_diberi_keterangan'"],
            'override: literal default' => [self::OVERRIDE, 'ENUM('.self::NEW_VALUES.") CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT 'bosda'"],
            'override: other collation' => [self::OVERRIDE, 'ENUM('.self::NEW_VALUES.') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL'],
        ];
    }

    #[DataProvider('driftProvider')]
    public function test_both_directions_refuse_on_drift_before_any_ddl(string $key, string $driftedDefinition): void
    {
        $this->setDefinition($key, $driftedDefinition);
        $drifted = $this->snapshotBothColumns();
        $this->recordAlters();

        foreach (['up', 'down'] as $direction) {
            try {
                $this->migration()->{$direction}();
                $this->fail("{$direction}() should have refused the drifted schema");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('schema drift, nothing was changed', $e->getMessage());
                $this->assertStringContainsString($key, $e->getMessage());
            }
        }

        $this->assertSame([], $this->alterStatements, 'no DDL ran');
        $this->assertSame($drifted, $this->snapshotBothColumns());
    }

    /** @return array<string, array{mixed, string, bool, mixed}> */
    public static function defaultNormalisationProvider(): array
    {
        return [
            'mysql: no default' => [null, '', false, null],
            'mysql: literal' => ['belum_diberi_keterangan', '', false, 'belum_diberi_keterangan'],
            'mysql: the text NULL stays a string' => ['NULL', '', false, 'NULL'],
            'mysql: expression' => ['CURRENT_TIMESTAMP', 'DEFAULT_GENERATED', false, ['expression' => 'CURRENT_TIMESTAMP']],
            'mariadb: no default' => [null, '', true, null],
            'mariadb: DEFAULT NULL keyword' => ['NULL', '', true, null],
            'mariadb: quoted literal' => ["'belum_diberi_keterangan'", '', true, 'belum_diberi_keterangan'],
            'mariadb: quoted text NULL' => ["'NULL'", '', true, 'NULL'],
            'mariadb: escaped quote' => ["'it''s'", '', true, "it's"],
            'mariadb: unquoted expression' => ['current_timestamp()', '', true, ['expression' => 'current_timestamp()']],
            'mariadb: unquoted word is an expression, not a literal' => ['belum_diberi_keterangan', '', true, ['expression' => 'belum_diberi_keterangan']],
            // empty-string default: a literal '' — never SQL NULL (one scenario, one row per engine)
            'mysql: empty-string literal stays an empty string' => ['', '', false, ''],
            'mariadb: quoted empty-string literal becomes an empty string' => ["''", '', true, ''],
        ];
    }

    #[DataProvider('defaultNormalisationProvider')]
    public function test_column_default_is_normalised_per_engine_without_conflating_values(mixed $raw, string $extra, bool $mariaDb, mixed $expected): void
    {
        // the migration's own (private) normaliser — reflection on our class, not on Laravel internals
        $method = new ReflectionMethod($this->migration(), 'normalizeDefault');

        $this->assertSame($expected, $method->invoke($this->migration(), $raw, $extra, $mariaDb));
        // the test's independent normaliser (used by column() and the tearDown recovery) agrees
        $this->assertSame($expected, self::normalizeColumnDefault($raw, $extra, $mariaDb));
    }

    /* ================================================================== R3 — per-column states, partial DDL recovery */

    /** @return array<string, array{string, string, string, list<string>}> */
    public static function columnStateProvider(): array
    {
        return [
            'both OLD' => ['old', 'old', 'up', [self::ASSETS, self::OVERRIDE]],
            'both NEW (no-op)' => ['new', 'new', 'up', []],
            'assets NEW, override OLD (first ALTER done)' => ['new', 'old', 'up', [self::OVERRIDE]],
            'assets OLD, override NEW' => ['old', 'new', 'up', [self::ASSETS]],
            'both NEW' => ['new', 'new', 'down', [self::OVERRIDE, self::ASSETS]],
            'both OLD (no-op)' => ['old', 'old', 'down', []],
            'override OLD, assets NEW (first ALTER done)' => ['new', 'old', 'down', [self::ASSETS]],
            'override NEW, assets OLD' => ['old', 'new', 'down', [self::OVERRIDE]],
        ];
    }

    /** @param  list<string>  $expectedAlters */
    #[DataProvider('columnStateProvider')]
    public function test_each_column_is_handled_independently(string $assetsState, string $overrideState, string $direction, array $expectedAlters): void
    {
        $this->setState(self::ASSETS, $assetsState);
        $this->setState(self::OVERRIDE, $overrideState);
        $this->recordAlters();

        $this->migration()->{$direction}();

        $target = $direction === 'up' ? self::NEW_TYPE : self::OLD_TYPE;
        $this->assertSame($target, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame($target, $this->column('import_rows', 'asset_source_override')['COLUMN_TYPE']);
        $this->assertSame($expectedAlters, $this->alteredColumns(), 'only columns not yet in the target state are altered');
        $this->assertSame('belum_diberi_keterangan', $this->column('assets', 'asset_source')['COLUMN_DEFAULT']);
        $this->assertNull($this->column('import_rows', 'asset_source_override')['COLUMN_DEFAULT']);
    }

    public function test_a_partial_up_is_completed_by_running_migrate_again(): void
    {
        // up() failed after its first ALTER: assets NEW, override OLD, migration not recorded
        $this->rollbackThisMigration();
        $this->setState(self::ASSETS, 'new');

        Artisan::call('migrate', ['--force' => true]);

        $this->assertTrue(DB::table('migrations')->where('migration', self::MIGRATION)->exists());
        $this->assertSame(self::NEW_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame(self::NEW_TYPE, $this->column('import_rows', 'asset_source_override')['COLUMN_TYPE']);
    }

    public function test_a_partial_down_is_completed_by_running_the_rollback_again(): void
    {
        // down() failed after its first ALTER: override OLD, assets NEW, migration still recorded
        $this->setState(self::OVERRIDE, 'old');

        $this->rollbackThisMigration();

        $this->assertFalse(DB::table('migrations')->where('migration', self::MIGRATION)->exists());
        $this->assertSame(self::OLD_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame(self::OLD_TYPE, $this->column('import_rows', 'asset_source_override')['COLUMN_TYPE']);
    }

    public function test_a_partial_down_still_refuses_while_pt_badak_ngl_is_in_use(): void
    {
        $this->seedMasterData();
        DB::table('assets')->insert($this->assetRow('9801', 'pt_badak_ngl'));
        $this->setState(self::OVERRIDE, 'old');
        $this->recordAlters();

        try {
            $this->migration()->down();
            $this->fail('down() should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
        }

        $this->assertSame([], $this->alterStatements, 'the usage check runs before any DDL');
        $this->assertSame(self::NEW_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
    }

    /* ------------------------------------------------------------------ helpers */

    /**
     * The migration under test, loaded once per PHP process with Laravel's public
     * Filesystem::getRequire() (the anonymous migration file returns its
     * instance) and kept in a static property, so the file is never required
     * again by this test. The instance is stateless: its DB facade calls resolve
     * the current application's default connection at call time.
     */
    private function migration(): Migration
    {
        if (self::$migrationInstance === null) {
            $path = database_path('migrations/'.self::MIGRATION_FILE);
            $migration = app('files')->getRequire($path);

            if (! $migration instanceof Migration || ! method_exists($migration, 'up') || ! method_exists($migration, 'down')) {
                throw new RuntimeException("{$path} did not return a migration instance with up() and down().");
            }

            self::$migrationInstance = $migration;
        }

        return self::$migrationInstance;
    }

    /**
     * Rolls back this migration together with every migration applied after it
     * (a rollback is newest-first, so those must go first); the following
     * `migrate` re-applies all of them.
     */
    private function rollbackThisMigration(): void
    {
        $this->rollbackMigrationAndNewer(self::MIGRATION);
    }

    private function assertRollbackRefused(?string $countFragment = null): void
    {
        try {
            $this->rollbackThisMigration();
            $this->fail('the rollback should have been refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Rollback ditolak', $e->getMessage());
            $this->assertStringContainsString('PT Badak NGL', $e->getMessage());
            if ($countFragment !== null) {
                $this->assertStringContainsString($countFragment, $e->getMessage());
            }
        }

        // refused before any DDL: the migration is still recorded and both columns keep the new value
        $this->assertTrue(DB::table('migrations')->where('migration', self::MIGRATION)->exists());
        $this->assertSame(self::NEW_TYPE, $this->column('assets', 'asset_source')['COLUMN_TYPE']);
        $this->assertSame(self::NEW_TYPE, $this->column('import_rows', 'asset_source_override')['COLUMN_TYPE']);
    }

    private function recordAlters(): void
    {
        $this->alterStatements = [];
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with(strtoupper(ltrim($query->sql)), 'ALTER TABLE')) {
                $this->alterStatements[] = $query->sql;
            }
        });
    }

    /** @return list<string> keys of the columns the recorded ALTERs modified, in order */
    private function alteredColumns(): array
    {
        return array_map(
            fn (string $sql): string => str_contains($sql, '`asset_source_override`') ? self::OVERRIDE : self::ASSETS,
            $this->alterStatements,
        );
    }

    private function setState(string $key, string $state): void
    {
        $this->setDefinition($key, 'ENUM('.($state === 'new' ? self::NEW_VALUES : self::OLD_VALUES).') '.self::SUFFIX[$key]);
    }

    private function setDefinition(string $key, string $definition): void
    {
        [$table, $column] = explode('.', $key);
        DB::statement("ALTER TABLE `{$table}` MODIFY `{$column}` {$definition}");
    }

    /**
     * tearDown recovery — independent of the migration instance: puts each of
     * the two columns this migration owns back into the canonical definition for
     * the recorded state (NEW when the migration is recorded, OLD otherwise),
     * then VERIFIES both are canonical before the caller runs `migrate`. Uses
     * only the explicit spec in {@see self::canonicalAttributes()} and the
     * test's own {@see self::normalizeColumnDefault()}.
     */
    private function restoreCanonicalColumns(): void
    {
        $state = DB::table('migrations')->where('migration', self::MIGRATION)->exists() ? 'new' : 'old';

        foreach ([self::ASSETS, self::OVERRIDE] as $key) {
            if ($this->nonCanonicalAttributes($key, $state) !== []) {
                $this->setState($key, $state);
            }
        }

        foreach ([self::ASSETS, self::OVERRIDE] as $key) {
            $mismatches = $this->nonCanonicalAttributes($key, $state);
            if ($mismatches !== []) {
                throw new RuntimeException(
                    "tearDown could not restore {$key} to its canonical ".strtoupper($state)
                    .' definition ('.implode(', ', $mismatches).') — not running migrate.'
                );
            }
        }
    }

    /**
     * The canonical (Tahap 2) definition of a column in the OLD or NEW state —
     * the five attributes the migration's own guard checks.
     *
     * @return array{COLUMN_TYPE: string, IS_NULLABLE: string, COLUMN_DEFAULT: ?string, CHARACTER_SET_NAME: string, COLLATION_NAME: string}
     */
    private static function canonicalAttributes(string $key, string $state): array
    {
        return [
            'COLUMN_TYPE' => $state === 'new' ? self::NEW_TYPE : self::OLD_TYPE,
            'IS_NULLABLE' => $key === self::ASSETS ? 'NO' : 'YES',
            'COLUMN_DEFAULT' => $key === self::ASSETS ? 'belum_diberi_keterangan' : null,
            'CHARACTER_SET_NAME' => 'utf8mb4',
            'COLLATION_NAME' => 'utf8mb4_unicode_ci',
        ];
    }

    /** @return list<string> names of the attributes that differ from the canonical definition */
    private function nonCanonicalAttributes(string $key, string $state): array
    {
        [$table, $column] = explode('.', $key);
        $actual = $this->column($table, $column);

        $mismatches = [];
        foreach (self::canonicalAttributes($key, $state) as $attribute => $expected) {
            if ($actual[$attribute] !== $expected) {
                $mismatches[] = $attribute;
            }
        }

        return $mismatches;
    }

    /**
     * The test's own COLUMN_DEFAULT normalisation (deliberately NOT the
     * migration's private method, so the tearDown recovery never depends on the
     * migration instance): MySQL reports a literal unquoted and DEFAULT NULL as
     * SQL NULL, an expression flagged DEFAULT_GENERATED; MariaDB quotes literals
     * (`''` escaping a quote), reports DEFAULT NULL as the keyword NULL and an
     * expression unquoted. Expressions never equal a literal or null.
     */
    private static function normalizeColumnDefault(mixed $raw, string $extra, bool $mariaDb): mixed
    {
        if ($raw === null) {
            return null;
        }

        $raw = (string) $raw;

        if (! $mariaDb) {
            return stripos($extra, 'DEFAULT_GENERATED') !== false ? ['expression' => $raw] : $raw;
        }

        if ($raw === 'NULL') {
            return null;
        }

        if (preg_match("/^'(.*)'$/s", $raw, $m) === 1) {
            return str_replace("''", "'", $m[1]);
        }

        return ['expression' => $raw];
    }

    private function isMariaDb(): bool
    {
        return stripos((string) DB::selectOne('SELECT VERSION() AS v')->v, 'mariadb') !== false;
    }

    /** @return array<string, array<string, mixed>> */
    private function snapshotBothColumns(): array
    {
        return [
            self::ASSETS => $this->column('assets', 'asset_source'),
            self::OVERRIDE => $this->column('import_rows', 'asset_source_override'),
        ];
    }

    /** @return array<string, mixed> */
    private function column(string $table, string $column): array
    {
        $row = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', $column)
            ->first();
        $this->assertNotNull($row, "{$table}.{$column} exists");

        $attributes = array_change_key_case((array) $row, CASE_UPPER);
        $attributes['COLUMN_TYPE'] = strtolower((string) $attributes['COLUMN_TYPE']);
        $attributes['ORDINAL_POSITION'] = (int) $attributes['ORDINAL_POSITION'];
        // the test's own per-engine normalisation — no dependency on the migration instance
        $attributes['COLUMN_DEFAULT'] = self::normalizeColumnDefault(
            $attributes['COLUMN_DEFAULT'],
            (string) ($attributes['EXTRA'] ?? ''),
            $this->isMariaDb(),
        );

        return $attributes;
    }

    /** @return array<string, mixed> */
    private function preserved(string $table, string $column): array
    {
        return array_intersect_key($this->column($table, $column), array_flip(self::PRESERVED_ATTRIBUTES));
    }

    private function hasIndex(string $table, string $index): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $index)
            ->exists();
    }

    private function seedMasterData(): void
    {
        DB::table('locations')->insertOrIgnore(['code' => self::LOC, 'name' => 'Lokasi Uji PT Badak NGL', 'is_active' => 1]);
        DB::table('categories')->insertOrIgnore(['code' => self::CAT, 'name' => 'Kategori Uji PT Badak NGL', 'is_active' => 1]);
        DB::table('subcategories')->insertOrIgnore(['category_code' => self::CAT, 'code' => self::SUB, 'name' => 'Subkategori Uji PT Badak NGL', 'is_active' => 1]);
    }

    /** @return array<string, mixed> */
    private function assetRow(string $seq, string $source, bool $trashed = false): array
    {
        return [
            'location_code' => self::LOC, 'category_code' => self::CAT, 'subcategory_code' => self::SUB,
            'sequence_no' => $seq, 'asset_year' => 2020, 'quantity' => 1, 'is_written_off' => 0,
            'asset_source' => $source, 'brand_model' => "Merek {$seq}",
            'created_at' => '2025-01-02 03:04:05', 'updated_at' => '2025-01-02 03:04:05',
            'deleted_at' => $trashed ? '2025-02-03 04:05:06' : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function ownAssets(): array
    {
        return DB::table('assets')
            ->where('location_code', self::LOC)
            ->orderBy('sequence_no')
            ->get(['id', 'asset_code', 'sequence_no', 'asset_source', 'brand_model', 'updated_at', 'deleted_at'])
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    private function importBatch(string $status): int
    {
        return DB::table('import_batches')->insertGetId([
            'source_filename' => self::BATCH_FILE,
            'status' => $status,
            'created_at' => '2025-01-02 03:04:05',
            'updated_at' => '2025-01-02 03:04:05',
        ]);
    }

    /** @param  list<array<string, mixed>>  $messages */
    private function importRow(
        int $batchId,
        int $rowNumber,
        ?string $parsedSource,
        string $status,
        ?string $override = null,
        ?int $promotedAssetId = null,
        array $messages = [],
    ): void {
        DB::table('import_rows')->insert([
            'import_batch_id' => $batchId,
            'row_number' => $rowNumber,
            'raw_payload' => json_encode(['cells' => ['U' => 'x'], 'parsed' => ['asset_source' => $parsedSource]], JSON_THROW_ON_ERROR),
            'validation_status' => $status,
            'validation_messages' => json_encode($messages, JSON_THROW_ON_ERROR),
            'asset_source_override' => $override,
            'promoted_asset_id' => $promotedAssetId,
            'promoted_at' => $promotedAssetId !== null ? '2025-01-03 03:04:05' : null,
            'created_at' => '2025-01-02 03:04:05',
            'updated_at' => '2025-01-02 03:04:05',
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function ownImportRows(): array
    {
        $batchIds = DB::table('import_batches')->where('source_filename', self::BATCH_FILE)->pluck('id');

        return DB::table('import_rows')
            ->whereIn('import_batch_id', $batchIds)
            ->orderBy('id')
            ->get(['id', 'raw_payload', 'validation_status', 'validation_messages', 'asset_source_override', 'promoted_asset_id', 'updated_at'])
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    private function deleteOwnRows(): void
    {
        $batchIds = DB::table('import_batches')->where('source_filename', self::BATCH_FILE)->pluck('id');
        DB::table('import_rows')->whereIn('import_batch_id', $batchIds)->delete();
        DB::table('import_batches')->whereIn('id', $batchIds)->delete();
        DB::table('assets')->where('location_code', self::LOC)->delete();
        DB::table('subcategories')->where('category_code', self::CAT)->delete();
        DB::table('categories')->where('code', self::CAT)->delete();
        DB::table('locations')->where('code', self::LOC)->delete();
    }
}
