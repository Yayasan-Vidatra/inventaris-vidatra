<?php

namespace App\Import\Validation;

use App\Enums\NumberingMethod;
use App\Import\Parsing\ParsedRow;
use App\Services\Asset\AssetNumberGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Duplicate detection against business identity
 *   (location_code, category_code, subcategory_code, sequence_no, asset_year)
 *
 *  - within the current batch: tracked in memory; reported via validation messages only
 *    (NOT via duplicate_of_asset_id — there is no asset id yet). Tahap 4 §23.
 *  - against existing `assets`: returns the existing asset id for duplicate_of_asset_id.
 *    Soft-deleted assets count (the number is not reusable). Tahap 4 §24.
 */
final class DuplicateChecker
{
    /** @var array<string,int>  identityKey => first row_number seen in this batch */
    private array $seenInBatch = [];

    public function firstBatchRowFor(ParsedRow $row): ?int
    {
        return $this->seenInBatch[$row->identityKey()] ?? null;
    }

    public function remember(ParsedRow $row): void
    {
        $this->seenInBatch[$row->identityKey()] ??= $row->rowNumber;
    }

    public function reset(): void
    {
        $this->seenInBatch = [];
    }

    /** @return int|null  existing asset id, or null */
    public function existingAssetId(ParsedRow $row): ?int
    {
        if ($row->locationCode === null || $row->categoryCode === null
            || $row->subcategoryCode === null || $row->sequenceNo === null || $row->assetYear === null) {
            return null;
        }

        // Plain query builder: sees ALL rows including soft-deleted (deleted_at not null),
        // so a soft-deleted asset still blocks its number from being reused.
        $id = DB::table('assets')
            ->where('location_code', $row->locationCode)
            ->where('category_code', $row->categoryCode)
            ->where('subcategory_code', $row->subcategoryCode)
            ->where('sequence_no', $row->sequenceNo)
            ->where('asset_year', $row->assetYear)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Metode penomoran — the full number this row would get (built exactly like the
     * generated `asset_code`), or null when a component is missing.
     */
    public function composedCode(ParsedRow $row): ?string
    {
        if ($row->locationCode === null || $row->categoryCode === null
            || $row->subcategoryCode === null || $row->sequenceNo === null || $row->assetYear === null) {
            return null;
        }

        return AssetNumberGenerator::assetCode(
            $row->locationCode, $row->categoryCode, $row->subcategoryCode, $row->sequenceNo, (int) $row->assetYear,
        );
    }

    /**
     * True when a MANUALLY numbered asset (soft-deleted included) already uses the
     * number this row would get. Imports are always automatic; such a row could
     * never be inserted (`uq_assets_asset_code`) so it is rejected at staging and
     * re-checked at promotion. Exact match, case-insensitive by the column
     * collation. Deliberately no asset id: a manual asset's classification may lie
     * outside the uploader's unit, so nothing about it is disclosed beyond the
     * number (which the uploader's own row already contains).
     */
    public function codeTakenByManualAsset(ParsedRow $row): bool
    {
        $code = $this->composedCode($row);
        if ($code === null) {
            return false;
        }

        return DB::table('assets')
            ->where('asset_code', $code)
            ->where('numbering_method', NumberingMethod::Manual->value)
            ->exists();
    }
}
