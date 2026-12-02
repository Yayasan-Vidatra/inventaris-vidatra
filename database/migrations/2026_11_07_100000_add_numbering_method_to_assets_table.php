<?php

use App\Enums\NumberingMethod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Metode penomoran aset ({@see NumberingMethod}): automatic (Yayasan generator,
 * unchanged) or manual (user-entered number).
 *
 *  - `numbering_method` ENUM('automatic','manual') NOT NULL DEFAULT 'automatic'
 *  - `manual_code` VARCHAR(40) NULL — the user's number, manual assets only
 *  - `sequence_no` becomes NULLABLE — NULL exactly for manual assets
 *  - `asset_code` stays a STORED generated column, now
 *       CASE WHEN numbering_method = 'manual' THEN manual_code
 *            ELSE <the original Yayasan expression, character for character> END
 *    so every consumer (search, sort, export, labels, history) keeps reading the
 *    one `asset_code`, and `uq_assets_asset_code` keeps every number unique
 *    across ALL assets — automatic and manual, soft-deleted included (the index
 *    has no `deleted_at`). The column collation is case-insensitive (checked),
 *    so "ABC-1" and "abc-1" collide.
 *  - CHECK `chk_assets_numbering_consistent`: automatic ⇔ sequence_no NOT NULL
 *    and manual_code NULL; manual ⇔ manual_code NOT NULL (non-empty) and
 *    sequence_no NULL. `chk_assets_sequence_no_not_empty` is kept (NULL allowed).
 *  - `uq_assets_number` (5 components) is unchanged; manual rows (sequence_no
 *    NULL) never collide in it.
 *  - Backfill: every existing row (soft-deleted included) is `automatic` through
 *    the column default; no row is rewritten.
 *
 * `asset_code` is dropped and re-added (not MODIFY'd): MySQL rejects modifying a
 * base column that a generated column depends on, so it is removed first and
 * recreated with Laravel's own `storedAs()` grammar. Verification is exact: every
 * (id → asset_code, sequence_no) pair is read before the first DDL and compared
 * one by one afterwards; any difference throws. DDL is not transactional — each
 * ALTER commits on its own, so a failure part-way leaves a half-applied schema that
 * this migration cannot undo or resume: follow docs/runbook_penomoran_manual.md §8
 * (determine the stop point, restore from the verified backup). Deploy with
 * `migrate --step` so this migration and the PT Badak NGL one roll back separately.
 *
 * down() REFUSES (throws, before any DDL) while any asset — soft-deleted
 * included — uses manual numbering; manual numbers are never dropped or
 * converted automatically. Otherwise it restores the original definition and
 * verifies every pair again.
 */
return new class extends Migration
{
    /** The original Yayasan expression (2026_09_09_100008_create_assets_table), verbatim. */
    private const AUTOMATIC_EXPRESSION = "concat_ws('.', rtrim(location_code), rtrim(category_code), rtrim(subcategory_code), sequence_no, asset_year)";

    private const CODE_EXPRESSION = "CASE WHEN numbering_method = 'manual' THEN manual_code ELSE "
        .self::AUTOMATIC_EXPRESSION.' END';

    private const CONSISTENCY_CHECK = "(`numbering_method` = 'automatic' AND `sequence_no` IS NOT NULL AND `manual_code` IS NULL)"
        ." OR (`numbering_method` = 'manual' AND `manual_code` IS NOT NULL AND `manual_code` <> '' AND `sequence_no` IS NULL)";

    public function up(): void
    {
        if (Schema::hasColumn('assets', 'numbering_method') || Schema::hasColumn('assets', 'manual_code')) {
            throw new RuntimeException(
                'Migration add_numbering_method_to_assets_table: numbering_method/manual_code already exist — '
                .'schema drift or a partial earlier run; restore from backup, nothing was changed.'
            );
        }

        [$charset, $collation] = $this->textColumnCharsetAndCollation();
        $before = $this->identities();

        Schema::table('assets', function (Blueprint $table) use ($charset, $collation) {
            $table->enum('numbering_method', NumberingMethod::values())
                ->default(NumberingMethod::Automatic->value)
                ->after('asset_year');
            $table->string('manual_code', 40)
                ->charset($charset)
                ->collation($collation)
                ->nullable()
                ->after('numbering_method');
        });

        Schema::table('assets', function (Blueprint $table) {
            $table->dropUnique('uq_assets_asset_code');
        });
        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn('asset_code');
        });

        DB::statement('ALTER TABLE `assets` DROP CONSTRAINT `chk_assets_sequence_no_not_empty`');
        DB::statement("ALTER TABLE `assets` MODIFY `sequence_no` VARCHAR(10) CHARACTER SET {$charset} COLLATE {$collation} NULL");
        DB::statement("ALTER TABLE `assets` ADD CONSTRAINT `chk_assets_sequence_no_not_empty` CHECK (`sequence_no` IS NULL OR `sequence_no` <> '')");
        DB::statement('ALTER TABLE `assets` ADD CONSTRAINT `chk_assets_numbering_consistent` CHECK ('.self::CONSISTENCY_CHECK.')');

        Schema::table('assets', function (Blueprint $table) {
            // no explicit charset/collation: the table default, exactly like the original
            // column (checked equal to the component columns' collation above)
            $table->string('asset_code', 40)->storedAs(self::CODE_EXPRESSION)->after('asset_year');
        });
        Schema::table('assets', function (Blueprint $table) {
            $table->unique('asset_code', 'uq_assets_asset_code');
        });

        $this->assertIdentitiesUnchanged($before);

        $notAutomatic = DB::table('assets')
            ->where(fn ($q) => $q->where('numbering_method', '<>', NumberingMethod::Automatic->value)->orWhereNotNull('manual_code'))
            ->count();
        if ($notAutomatic > 0) {
            throw new RuntimeException("Migration add_numbering_method_to_assets_table: {$notAutomatic} existing row(s) are not automatic after the backfill.");
        }
    }

    public function down(): void
    {
        $manual = DB::table('assets')->where('numbering_method', NumberingMethod::Manual->value)->count();
        if ($manual > 0) {
            throw new RuntimeException(
                "Rollback ditolak: {$manual} aset (termasuk yang berada di Sampah) memakai penomoran manual. "
                .'Nomor manual tidak pernah dihapus atau dikonversi otomatis — tangani aset tersebut secara '
                .'eksplisit terlebih dahulu.'
            );
        }

        [$charset, $collation] = $this->textColumnCharsetAndCollation();
        $before = $this->identities();

        Schema::table('assets', function (Blueprint $table) {
            $table->dropUnique('uq_assets_asset_code');
        });
        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn('asset_code');
        });

        DB::statement('ALTER TABLE `assets` DROP CONSTRAINT `chk_assets_numbering_consistent`');
        DB::statement('ALTER TABLE `assets` DROP CONSTRAINT `chk_assets_sequence_no_not_empty`');
        DB::statement("ALTER TABLE `assets` MODIFY `sequence_no` VARCHAR(10) CHARACTER SET {$charset} COLLATE {$collation} NOT NULL");
        DB::statement("ALTER TABLE `assets` ADD CONSTRAINT `chk_assets_sequence_no_not_empty` CHECK (`sequence_no` <> '')");

        Schema::table('assets', function (Blueprint $table) {
            $table->dropColumn(['manual_code', 'numbering_method']);
        });

        Schema::table('assets', function (Blueprint $table) {
            $table->string('asset_code', 40)->storedAs(self::AUTOMATIC_EXPRESSION)->after('asset_year');
        });
        Schema::table('assets', function (Blueprint $table) {
            $table->unique('asset_code', 'uq_assets_asset_code');
        });

        $this->assertIdentitiesUnchanged($before);
    }

    /**
     * Charset + collation shared by the table default and the four textual
     * number components (location/category/subcategory codes, sequence_no). They
     * must all be equal (so the generated CASE never mixes collations) and
     * case-insensitive (so manual numbers are unique regardless of case).
     *
     * @return array{0: string, 1: string}
     */
    private function textColumnCharsetAndCollation(): array
    {
        $table = DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', 'assets')
            ->value('TABLE_COLLATION');

        $columns = DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', 'assets')
            ->whereIn('COLUMN_NAME', ['location_code', 'category_code', 'subcategory_code', 'sequence_no'])
            ->get(['COLUMN_NAME', 'CHARACTER_SET_NAME', 'COLLATION_NAME']);

        $collations = $columns->map(fn ($c) => ((array) $c)['COLLATION_NAME'] ?? ((array) $c)['collation_name'] ?? null)->unique()->values()->all();
        $charsets = $columns->map(fn ($c) => ((array) $c)['CHARACTER_SET_NAME'] ?? ((array) $c)['character_set_name'] ?? null)->unique()->values()->all();

        if ($columns->count() !== 4 || count($collations) !== 1 || count($charsets) !== 1 || $collations[0] !== $table) {
            throw new RuntimeException(
                'Migration add_numbering_method_to_assets_table: the asset number columns do not share one '
                .'collation with the table (table='.var_export($table, true).', columns='.json_encode($collations)
                .') — nothing was changed.'
            );
        }

        if (! str_ends_with((string) $collations[0], '_ci')) {
            throw new RuntimeException(
                "Migration add_numbering_method_to_assets_table: collation {$collations[0]} is not case-insensitive; "
                .'manual numbers must be unique regardless of case — nothing was changed.'
            );
        }

        return [(string) $charsets[0], (string) $collations[0]];
    }

    /** @return array<int, array{0: ?string, 1: ?string}> id => [asset_code, sequence_no], every row incl. soft-deleted */
    private function identities(): array
    {
        $rows = [];
        foreach (DB::table('assets')->orderBy('id')->get(['id', 'asset_code', 'sequence_no']) as $row) {
            $rows[(int) $row->id] = [$row->asset_code, $row->sequence_no];
        }

        return $rows;
    }

    /** @param  array<int, array{0: ?string, 1: ?string}>  $before */
    private function assertIdentitiesUnchanged(array $before): void
    {
        $after = $this->identities();
        $changed = [];

        foreach ($before as $id => $pair) {
            if (! array_key_exists($id, $after) || $after[$id] !== $pair) {
                $changed[] = $id;
            }
        }
        foreach (array_keys(array_diff_key($after, $before)) as $id) {
            $changed[] = $id;
        }

        if ($changed !== []) {
            throw new RuntimeException(
                'Migration add_numbering_method_to_assets_table: asset_code/sequence_no changed for '.count($changed)
                .' asset(s) (ids '.implode(', ', array_slice($changed, 0, 20)).(count($changed) > 20 ? ', …' : '')
                .') — restore from the verified backup.'
            );
        }
    }
};
