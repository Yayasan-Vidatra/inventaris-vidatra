<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Real up/down tests of one migration that stay valid when NEWER migrations are
 * added later. A rollback is newest-first, so rolling back the migration under
 * test also rolls back everything applied after it — a schema snapshot taken
 * while those newer migrations were applied would then differ for reasons that
 * have nothing to do with the migration under test (new columns, shifted
 * ORDINAL_POSITION). Take snapshots after {@see rollbackMigrationsAfter()}: the
 * schema exactly as it was right after the migration under test ran.
 *
 * Every rollback counts rows in the `migrations` table by id (the order they were
 * applied) and passes `--step`, so it never depends on batch numbers. Callers
 * finish with a plain `migrate`, which re-applies everything that was rolled back.
 */
trait RollsBackMigrations
{
    /** Rolls back every migration applied after `$migration`; `$migration` itself stays applied. */
    protected function rollbackMigrationsAfter(string $migration): void
    {
        $steps = DB::table('migrations')->where('id', '>', $this->appliedMigrationId($migration))->count();

        if ($steps > 0) {
            Artisan::call('migrate:rollback', ['--step' => $steps, '--force' => true]);
        }
    }

    /** Rolls back `$migration` and every migration applied after it. */
    protected function rollbackMigrationAndNewer(string $migration): void
    {
        $steps = DB::table('migrations')->where('id', '>=', $this->appliedMigrationId($migration))->count();

        Artisan::call('migrate:rollback', ['--step' => $steps, '--force' => true]);
    }

    private function appliedMigrationId(string $migration): int
    {
        $id = DB::table('migrations')->where('migration', $migration)->value('id');
        $this->assertNotNull($id, "migration {$migration} is applied");

        return (int) $id;
    }
}
