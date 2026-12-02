<?php

use App\Enums\AssetSource;
use App\Import\Promotion\AssetPromoter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sumber Aset — adds `pt_badak_ngl` ("PT Badak NGL", {@see AssetSource::PtBadakNgl})
 * as the SEVENTH value of the two source ENUM columns:
 *
 *  - `assets.asset_source`               NOT NULL DEFAULT 'belum_diberi_keterangan'
 *  - `import_rows.asset_source_override` NULL (default NULL)
 *
 * Both columns were created by the Tahap 2 migrations
 * (`2026_10_15_100000_add_asset_source_to_assets_table`,
 * `2026_10_15_100001_add_asset_source_override_to_import_rows_table`) as
 * `utf8mb4` / `utf8mb4_unicode_ci` with exactly the six values below.
 *
 *  - The new value is APPENDED: the six existing values keep their position, so
 *    their stored data, their ENUM index and the `ORDER BY asset_source` order
 *    are unchanged. No row is rewritten.
 *  - `MODIFY` restates the full column definition (charset, collation,
 *    nullability, default) exactly as created. A MODIFY without FIRST/AFTER keeps
 *    the column position, and the index `ix_assets_asset_source` stays in place.
 *  - Value lists and attributes are written out literally here (not read from
 *    the PHP enum), the same convention as the Tahap 2 migrations.
 *
 * Schema guard (before ANY DDL, both directions): each column is inspected on
 * its own and must be exactly in the OLD state (six values) or the NEW state
 * (seven values) — same type AND same IS_NULLABLE, COLUMN_DEFAULT,
 * CHARACTER_SET_NAME and COLLATION_NAME. Anything else is schema drift: the
 * migration throws and changes nothing.
 *
 * Partial DDL: MySQL/MariaDB DDL is NOT transactional, and this migration runs two
 * separate ALTERs — they are not atomic. Recovery is by re-running: up() only
 * modifies columns still in the OLD state and skips columns already NEW; down()
 * only modifies columns still NEW and skips columns already OLD. A failure after
 * the first ALTER therefore leaves one column OLD and one NEW, which the next
 * `migrate` (up() not recorded yet) or `migrate:rollback` (down() not recorded as
 * done yet) completes.
 *
 * down() REFUSES (throws, before any DDL) while `pt_badak_ngl` is still in use:
 *  a. any asset — active or soft-deleted (plain query builder, no SoftDeletes
 *     scope) — with `asset_source = pt_badak_ngl`;
 *  b. any import row with `asset_source_override = pt_badak_ngl`, promoted or not:
 *     the value is stored in the ENUM column itself, and removing it from the
 *     ENUM would change that stored value (under the app's `strict` SQL mode
 *     the ALTER fails) — the override is never rewritten by this migration;
 *  c. any STILL PROMOTABLE import row whose parsed SUMBER value
 *     (`raw_payload.parsed.asset_source`) is `pt_badak_ngl` — such a row would
 *     otherwise be promoted as the default source after a rollback
 *     ({@see AssetPromoter::effectiveSource()} falls back to the default for an
 *     unknown value). "Still promotable" is exactly the predicate
 *     {@see AssetPromoter::promoteBatch()} applies: batch status in
 *     validated / partially_imported / imported, row not promoted
 *     (`promoted_asset_id IS NULL`), row `validation_status` in valid / warning.
 *     Promoted rows, rows in any other batch status, and rows in any other
 *     validation status can never be promoted again by the application, so their
 *     archived `raw_payload` does not block the rollback.
 * Nothing is ever remapped to another source, and `raw_payload`, overrides,
 * statuses and import history are never modified.
 */
return new class extends Migration
{
    private const OLD_SOURCES = ['bosda', 'bosp', 'bostk', 'yayasan', 'lainnya', 'belum_diberi_keterangan'];

    private const NEW_SOURCES = ['bosda', 'bosp', 'bostk', 'yayasan', 'lainnya', 'belum_diberi_keterangan', 'pt_badak_ngl'];

    private const NEW_VALUE = 'pt_badak_ngl';

    private const CHARSET = 'utf8mb4';

    private const COLLATION = 'utf8mb4_unicode_ci';

    /**
     * Each column exactly as the Tahap 2 migrations defined it (only the type
     * differs between OLD and NEW).
     */
    private const COLUMNS = [
        'assets.asset_source' => [
            'table' => 'assets', 'column' => 'asset_source',
            'nullable' => false, 'default' => 'belum_diberi_keterangan',
        ],
        'import_rows.asset_source_override' => [
            'table' => 'import_rows', 'column' => 'asset_source_override',
            'nullable' => true, 'default' => null,
        ],
    ];

    /** The batch / row states {@see AssetPromoter::promoteBatch()} still promotes. */
    private const PROMOTABLE_BATCH_STATUSES = ['validated', 'partially_imported', 'imported'];

    private const PROMOTABLE_ROW_STATUSES = ['valid', 'warning'];

    public function up(): void
    {
        $states = $this->columnStates(); // every check, before any DDL

        foreach (['assets.asset_source', 'import_rows.asset_source_override'] as $key) {
            if ($states[$key] === 'old') {
                $this->modify(self::COLUMNS[$key], self::NEW_SOURCES);
            }
        }
    }

    public function down(): void
    {
        $states = $this->columnStates(); // every check, before any DDL
        $this->refuseWhileInUse();

        foreach (['import_rows.asset_source_override', 'assets.asset_source'] as $key) {
            if ($states[$key] === 'new') {
                $this->modify(self::COLUMNS[$key], self::OLD_SOURCES);
            }
        }
    }

    /**
     * 'old' or 'new' per column; throws (listing every mismatch) when any column
     * is in neither state.
     *
     * @return array<string, 'old'|'new'>
     */
    private function columnStates(): array
    {
        $mariaDb = stripos((string) DB::selectOne('SELECT VERSION() AS v')->v, 'mariadb') !== false;
        $states = [];
        $problems = [];

        foreach (self::COLUMNS as $key => $spec) {
            $row = DB::table('information_schema.COLUMNS')
                ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
                ->where('TABLE_NAME', $spec['table'])
                ->where('COLUMN_NAME', $spec['column'])
                ->first();

            if ($row === null) {
                $problems[] = "{$key}: column not found";

                continue;
            }

            $actual = array_change_key_case((array) $row, CASE_UPPER);
            $type = strtolower((string) $actual['COLUMN_TYPE']);
            $state = match ($type) {
                strtolower($this->enumType(self::OLD_SOURCES)) => 'old',
                strtolower($this->enumType(self::NEW_SOURCES)) => 'new',
                default => null,
            };

            if ($state === null) {
                $problems[] = "{$key}: COLUMN_TYPE is {$type}";
            }
            if ($actual['IS_NULLABLE'] !== ($spec['nullable'] ? 'YES' : 'NO')) {
                $problems[] = "{$key}: IS_NULLABLE is ".var_export($actual['IS_NULLABLE'], true);
            }
            $default = $this->normalizeDefault($actual['COLUMN_DEFAULT'], (string) ($actual['EXTRA'] ?? ''), $mariaDb);
            if ($default !== $spec['default']) {
                $problems[] = "{$key}: COLUMN_DEFAULT is ".var_export($actual['COLUMN_DEFAULT'], true);
            }
            if ($actual['CHARACTER_SET_NAME'] !== self::CHARSET) {
                $problems[] = "{$key}: CHARACTER_SET_NAME is ".var_export($actual['CHARACTER_SET_NAME'], true);
            }
            if ($actual['COLLATION_NAME'] !== self::COLLATION) {
                $problems[] = "{$key}: COLLATION_NAME is ".var_export($actual['COLLATION_NAME'], true);
            }

            $states[$key] = $state;
        }

        if ($problems !== []) {
            throw new RuntimeException(
                'Migration add_pt_badak_ngl_to_asset_source: schema drift, nothing was changed — '
                .implode('; ', $problems).'.'
            );
        }

        return $states;
    }

    /**
     * information_schema.COLUMN_DEFAULT as the literal default value it stands
     * for, or null for "no default / DEFAULT NULL":
     *
     *  - MySQL 8 reports a literal default unquoted (`belum_diberi_keterangan`) and
     *    DEFAULT NULL as SQL NULL; an expression default is flagged
     *    `DEFAULT_GENERATED` in EXTRA.
     *  - MariaDB 10.2.7+ reports a literal string default quoted
     *    (`'belum_diberi_keterangan'`, `''` escaping a quote), DEFAULT NULL as the
     *    keyword `NULL`, and an expression default unquoted.
     *
     * An expression default is returned as `['expression' => …]`, which is never
     * equal to a literal or to null, so distinct defaults are never conflated.
     */
    private function normalizeDefault(mixed $raw, string $extra, bool $mariaDb): mixed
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

    /**
     * @param  array{table: string, column: string, nullable: bool, default: ?string}  $spec
     * @param  list<string>  $values
     */
    private function modify(array $spec, array $values): void
    {
        $nullability = $spec['nullable']
            ? 'NULL DEFAULT NULL'
            : "NOT NULL DEFAULT '{$spec['default']}'";

        DB::statement(
            "ALTER TABLE `{$spec['table']}` MODIFY `{$spec['column']}` ".$this->enumType($values)
            .' CHARACTER SET '.self::CHARSET.' COLLATE '.self::COLLATION.' '.$nullability
        );
    }

    /** @param  list<string>  $values */
    private function enumType(array $values): string
    {
        return 'ENUM('.implode(',', array_map(fn (string $v): string => "'{$v}'", $values)).')';
    }

    private function refuseWhileInUse(): void
    {
        $assets = DB::table('assets')->where('asset_source', self::NEW_VALUE)->count();

        $overrides = DB::table('import_rows')->where('asset_source_override', self::NEW_VALUE)->count();

        $promotable = DB::table('import_rows')
            ->join('import_batches', 'import_batches.id', '=', 'import_rows.import_batch_id')
            ->whereIn('import_batches.status', self::PROMOTABLE_BATCH_STATUSES)
            ->whereNull('import_rows.promoted_asset_id')
            ->whereIn('import_rows.validation_status', self::PROMOTABLE_ROW_STATUSES)
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(import_rows.raw_payload, '$.parsed.asset_source')) = ?", [self::NEW_VALUE])
            ->count();

        if ($assets + $overrides + $promotable > 0) {
            throw new RuntimeException(
                'Rollback ditolak: sumber "PT Badak NGL" (pt_badak_ngl) masih dipakai oleh '
                ."{$assets} aset (termasuk yang berada di Sampah), {$overrides} koreksi sumber baris impor, "
                ."dan {$promotable} baris impor yang masih dapat dipromosikan dengan SUMBER PT Badak NGL. "
                .'Ubah sumber data tersebut secara eksplisit terlebih dahulu — migration ini tidak pernah '
                .'memindahkan data ke sumber lain secara otomatis.'
            );
        }
    }
};
