<?php

namespace App\Services\Asset;

use Illuminate\Support\Facades\DB;

/**
 * Allocates the next `sequence_no` for a new asset (Tahap 5.4 §4–§6, §28).
 *
 * Scope of a sequence family is **location_code + category_code + subcategory_code** —
 * NOT the year (§4). Numbering is continuous across years.
 *
 *  - The "family" of an existing sequence is its leading numeric run:
 *    `005`, `005A`, `005B` all belong to family 5; `0017B` → 17; `0001` → 1.
 *    Comparison is numeric (via MySQL `REGEXP_SUBSTR` + `CAST … UNSIGNED`), never
 *    lexical — otherwise `'1000' < '999'`.
 *  - Soft-deleted rows are counted (§13): a plain query builder sees `deleted_at`
 *    rows, so a retired number is never handed out again.
 *  - New numbers are zero-padded to 3 digits up to `999`, then plain (`1000`, `1001`).
 *    Letter suffixes are historical-only and never generated (§6).
 *
 * Concurrency (§12): callers run inside a transaction and first call
 * {@see self::lockScope()} to take a row lock on the owning subcategory, which
 * serialises concurrent allocations for that (category, subcategory). The
 * `uq_assets_number` unique index is the final defence; {@see AssetWriteService}
 * retries on a duplicate race.
 *
 * Manual numbers (metode penomoran manual): a manual asset has `sequence_no` NULL,
 * so it never takes part in the MAX above — the scope stays location + category +
 * subcategory, without the year, exactly as before. But a manual number may look
 * like a Yayasan number, so the FULL candidate `asset_code` (built exactly like the
 * generated column) is checked against every existing `asset_code` — manual and
 * soft-deleted included — and a candidate that is really taken is skipped to the
 * next one. Only true collisions are skipped (no pattern / prefix matching).
 *
 * The candidate check is deliberately a plain (non-locking) read (audit F-05).
 * A locking read of a code that does not exist yet takes a GAP lock on
 * `uq_assets_asset_code`; `lockScope()` only serialises the same subcategory,
 * so two automatic creates in different subcategories (or a 99-unit batch
 * holding up to 99 such gaps) could deadlock on a shared gap. Without the lock
 * the check sees every committed row plus this transaction's own inserts (so a
 * batch stays consecutive); a code inserted concurrently but not yet committed
 * is not seen, and that race is decided by `uq_assets_asset_code` — the final
 * authority — whose 1062 (or a 1213/1205) makes {@see AssetWriteService} re-run
 * the whole transaction against the then-committed state, at most 4 attempts,
 * then 409. A duplicate number is never stored. The MAX read above keeps its
 * `FOR UPDATE` and its scope (location + category + subcategory, no year).
 */
class AssetNumberGenerator
{
    /**
     * Safety cap on the candidates checked in one call: at most this many are
     * tried, and if every one of them is taken the call gives up — far beyond any
     * realistic run of manual collisions.
     */
    public const MAX_SKIPPED_CANDIDATES = 1000;

    /**
     * Take a `FOR UPDATE` row lock on the owning subcategory so that concurrent
     * asset creations in the same (category, subcategory) are serialised. Must be
     * called inside the same transaction as the subsequent insert.
     */
    public function lockScope(string $categoryCode, string $subcategoryCode): void
    {
        DB::table('subcategories')
            ->where('category_code', $categoryCode)
            ->where('code', $subcategoryCode)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Next free sequence string for the given family scope. `$assetYear` is used
     * ONLY to build the full candidate code for the collision check — the MAX
     * scope does not include the year.
     *
     * @throws AssetNumberConflictException when all MAX_SKIPPED_CANDIDATES candidates checked are taken
     */
    public function next(string $locationCode, string $categoryCode, string $subcategoryCode, int $assetYear): string
    {
        $row = DB::table('assets')
            ->where('location_code', $locationCode)
            ->where('category_code', $categoryCode)
            ->where('subcategory_code', $subcategoryCode)
            ->lockForUpdate()
            ->selectRaw("MAX(CAST(REGEXP_SUBSTR(sequence_no, '^[0-9]+') AS UNSIGNED)) AS max_family")
            ->first();

        $next = (int) ($row->max_family ?? 0) + 1;

        // exactly MAX_SKIPPED_CANDIDATES candidates: $next … $next + MAX − 1 (audit F-16)
        for ($checked = 0; $checked < self::MAX_SKIPPED_CANDIDATES; $checked++, $next++) {
            $sequence = self::format($next);
            $candidate = self::assetCode($locationCode, $categoryCode, $subcategoryCode, $sequence, $assetYear);

            // exact match on the full code (case-insensitive by the column collation),
            // every row incl. manual and soft-deleted (plain query builder, no SoftDeletes
            // scope). Non-locking on purpose — see the class docblock (F-05).
            $taken = DB::table('assets')->where('asset_code', $candidate)->exists();

            if (! $taken) {
                return $sequence;
            }
        }

        throw new AssetNumberConflictException(
            'No free asset number: all '.self::MAX_SKIPPED_CANDIDATES." candidates checked are taken in {$locationCode}.{$categoryCode}.{$subcategoryCode}."
        );
    }

    /** Zero-padded to 3 digits up to 999, then plain (§6). */
    public static function format(int $sequence): string
    {
        return $sequence <= 999
            ? str_pad((string) $sequence, 3, '0', STR_PAD_LEFT)
            : (string) $sequence;
    }

    /**
     * The automatic `asset_code` exactly as the generated column builds it:
     * `concat_ws('.', rtrim(location), rtrim(category), rtrim(subcategory), sequence, year)`.
     */
    public static function assetCode(string $locationCode, string $categoryCode, string $subcategoryCode, string $sequenceNo, int $assetYear): string
    {
        return implode('.', [rtrim($locationCode), rtrim($categoryCode), rtrim($subcategoryCode), $sequenceNo, (string) $assetYear]);
    }
}
