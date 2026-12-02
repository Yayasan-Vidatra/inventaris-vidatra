<?php

namespace Tests\Concerns;

use App\Enums\AssetSource;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\TestCase;

/**
 * Runs a test inside a database transaction on the ALREADY-MIGRATED test
 * database, instead of RefreshDatabase's `migrate:fresh` (which drops every
 * table). Each test is rolled back by {@see DatabaseTransactions}; nothing here
 * migrates, truncates, deletes, repairs or otherwise writes.
 *
 * Lifecycle (Laravel `setUpTheTestEnvironment()`):
 *   refreshApplication()  — Tests\TestCase verifies the configured AND live DB;
 *   setUpTraits()         — DatabaseTransactions::beginDatabaseTransaction()
 *                           first (framework traits), then the per-trait hooks,
 *                           which call {@see self::setUpUsesMigratedTestDatabase()};
 *   … the subclass's setUp() remainder, then the test body.
 * So the read-only preconditions below run inside the test's transaction and
 * before the test body; a failed precondition aborts the test before it writes.
 *
 * Preconditions (all must hold, otherwise the test stops with every reason):
 *   1. Tests\TestCase verified this application's database, and the live
 *      `SELECT DATABASE()` is still {@see TestCase::TEST_DATABASE};
 *   2. the transaction is open;
 *   3. the migrations table exists, every migration file is recorded, and no
 *      recorded migration is unknown to the code base;
 *   4. every table these tests touch exists;
 *   5. the asset-source ENUM columns match {@see AssetSource} exactly (catches a
 *      partially applied or drifted schema the migrations table cannot show);
 *   6. EVERY base table except `migrations` is empty — the same starting state
 *      RefreshDatabase's freshly migrated, unseeded database had. Checked on the
 *      tables themselves, not inferred from the migration repository.
 */
trait UsesMigratedTestDatabase
{
    use DatabaseTransactions;

    /** Tables the asset / import / report tests read or write (directly, via FKs, or via the API). */
    private static array $usesMigratedTestDatabaseRequiredTables = [
        'assets', 'asset_photos', 'asset_public_tokens', 'mutation_logs',
        'import_batches', 'import_rows', 'import_room_mapping_resolutions',
        'locations', 'categories', 'subcategories', 'rooms', 'room_aliases',
        'users', 'personal_access_tokens',
    ];

    protected function setUpUsesMigratedTestDatabase(): void
    {
        if (! $this instanceof TestCase || ! $this->testDatabaseVerified) {
            throw new RuntimeException(
                'UsesMigratedTestDatabase: the database of this application was not verified by '
                .'Tests\TestCase::refreshApplication() — refusing to use it.'
            );
        }

        $connection = $this->app->make('db')->connection();
        $problems = [];

        // 1. live database, re-read on the connection the transaction is on
        $live = $connection->selectOne('SELECT DATABASE() AS db')?->db;
        if ($live !== TestCase::TEST_DATABASE) {
            throw new RuntimeException(
                'UsesMigratedTestDatabase: live database is ['.var_export($live, true)
                .'], expected ['.TestCase::TEST_DATABASE.'] — refusing to use it.'
            );
        }

        // 2. the per-test transaction must already be open
        if ($connection->transactionLevel() < 1) {
            $problems[] = 'no database transaction is open (DatabaseTransactions did not start one)';
        }

        // 3. migrations: every file recorded, nothing recorded that has no file
        $repository = $this->app->make('migration.repository');
        if (! $repository->repositoryExists()) {
            $problems[] = 'the migrations table does not exist — the test database is not migrated';
        } else {
            $migrator = $this->app->make('migrator');
            $files = array_keys($migrator->getMigrationFiles(
                array_merge([$this->app->databasePath('migrations')], $migrator->paths())
            ));
            $ran = $repository->getRan();

            $missing = array_values(array_diff($files, $ran));
            $unknown = array_values(array_diff($ran, $files));
            if ($missing !== []) {
                $problems[] = 'migrations not applied: '.implode(', ', $missing);
            }
            if ($unknown !== []) {
                $problems[] = 'migrations recorded without a file: '.implode(', ', $unknown);
            }
        }

        // 4. tables
        $tables = array_map(
            fn (object $row): string => (string) $row->name,
            $connection->select(
                "SELECT TABLE_NAME AS name FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME"
            ),
        );
        $absent = array_values(array_diff(self::$usesMigratedTestDatabaseRequiredTables, $tables));
        if ($absent !== []) {
            $problems[] = 'required tables missing: '.implode(', ', $absent);
        }

        // 5. asset-source ENUMs exactly as the application expects
        $expectedEnum = "enum('".implode("','", AssetSource::values())."')";
        foreach ([['assets', 'asset_source'], ['import_rows', 'asset_source_override']] as [$table, $column]) {
            if (! in_array($table, $tables, true)) {
                continue; // already reported as missing
            }
            $type = $connection->selectOne(
                'SELECT COLUMN_TYPE AS type FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                [$table, $column],
            )?->type;
            if (strtolower((string) $type) !== $expectedEnum) {
                $problems[] = "{$table}.{$column} is ".var_export($type, true).", expected {$expectedEnum}";
            }
        }

        // 6. every base table except `migrations` must be empty (checked on the tables themselves)
        $notEmpty = [];
        foreach ($tables as $table) {
            if ($table === 'migrations') {
                continue;
            }
            $quoted = '`'.str_replace('`', '``', $table).'`';
            if ((int) $connection->selectOne("SELECT EXISTS(SELECT 1 FROM {$quoted} LIMIT 1) AS has_rows")->has_rows === 1) {
                $notEmpty[] = $table;
            }
        }
        if ($notEmpty !== []) {
            $problems[] = 'tables must be empty before the test but hold rows: '.implode(', ', $notEmpty)
                .' (left over from an earlier run? clean them deliberately — nothing is deleted automatically)';
        }

        if ($problems !== []) {
            throw new RuntimeException(
                'UsesMigratedTestDatabase: precondition failed on ['.TestCase::TEST_DATABASE.'] — '
                .implode('; ', $problems).'.'
            );
        }
    }
}
