<?php

namespace App\Import\Promotion;

use App\Enums\AssetSource;
use App\Enums\NumberingMethod;
use App\Import\Parsing\ParsedRow;
use App\Import\Validation\DuplicateChecker;
use App\Models\User;
use App\Policies\ImportBatchPolicy;
use App\Support\LocationScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Promotes staged rows into `assets` (Tahap 4 §26–§32).
 *
 *  - Only rows with validation_status IN ('valid','warning') AND promoted_asset_id IS NULL.
 *  - Each row promoted inside its own DB transaction. A row that fails on a constraint is
 *    NOT silently skipped — the error is written back to validation_messages.
 *  - Re-running is safe: an already-promoted row is skipped (idempotent).
 *  - `asset_code` is NEVER written — it is a DB generated column.
 *  - NO mutation_logs are created (initial inventory = initial state, §31).
 *  - Existing-asset duplicate is re-checked inside the transaction (final-state check, §29),
 *    and so is a manually numbered asset holding the row's number. A race that slips
 *    past both checks hits a unique index; that 1062 is reported with a specific
 *    message, never the raw SQL and never an asset id ({@see explainUniqueViolation()}).
 *
 * Stage 6.9 R6 — `$actor` is authorized against every location this batch's
 * rows represent (since R9.4-08: ALL located rows, not only those still
 * awaiting promotion — see `assertBatchWithinScope()`), BEFORE the promotion
 * loop below touches a single row. This is deliberately independent of whatever check
 * `ImportManager::stageFile()` ran at staging time: the actor calling
 * `promoteBatch()` may be a different user entirely from whoever staged it
 * (a colleague, or the same unit_admin after a location reassignment), so
 * "was this batch created by an authorized actor" is not a substitute for
 * "is the CURRENT actor authorized for this data, right now". `$actor ===
 * null` (the CLI command's path) means unrestricted, matching a global role.
 */
final class AssetPromoter
{
    public function __construct(private readonly DuplicateChecker $duplicates)
    {
    }

    /**
     * @return array{promoted:int, skipped_already:int, failed:int, errors:list<array{row:int,message:string}>}
     */
    public function promoteBatch(int $batchId, ?User $actor = null): array
    {
        $batch = DB::table('import_batches')->find($batchId);
        if ($batch === null) {
            throw new RuntimeException("Import batch {$batchId} not found.");
        }

        // Tahap 6.9 R9.4-08 — the scope check runs BEFORE the status check, so a
        // scoped actor learns nothing about a batch it may not touch (not even its
        // status, which the 422 below would otherwise reveal).
        if ($actor !== null) {
            $this->assertBatchWithinScope($batchId, LocationScope::for($actor));
        }

        if (! in_array($batch->status, ['validated', 'partially_imported', 'imported'], true)) {
            throw new RuntimeException(
                "Batch {$batchId} is [{$batch->status}] — validate it before promotion."
            );
        }

        // Tahap 2 — Sumber Aset: every unrecognised SUMBER value must be resolved
        // explicitly (preview correction) BEFORE anything in the batch is promoted.
        // Enforced here, the single promotion path for HTTP and CLI alike, so no
        // client can skip it; nothing is promoted while one remains.
        $unresolved = $this->unresolvedSourceRowNumbers($batchId);
        if ($unresolved !== []) {
            throw new RuntimeException(self::unresolvedSourceMessage($unresolved));
        }

        $result = ['promoted' => 0, 'skipped_already' => 0, 'failed' => 0, 'errors' => []];

        $rows = DB::table('import_rows')
            ->where('import_batch_id', $batchId)
            ->orderBy('row_number')
            ->get();

        foreach ($rows as $stagedRow) {
            if ($stagedRow->promoted_asset_id !== null) {
                $result['skipped_already']++;

                continue;
            }
            if (! in_array($stagedRow->validation_status, ['valid', 'warning'], true)) {
                continue;
            }

            try {
                $assetId = $this->promoteOne($stagedRow, $actor?->id);
                $result['promoted']++;
            } catch (Throwable $e) {
                $result['failed']++;
                $result['errors'][] = ['row' => (int) $stagedRow->row_number, 'message' => $e->getMessage()];
                $this->recordPromotionError($stagedRow, $e->getMessage());
            }
        }

        $this->refreshBatchCounters($batchId, $result['promoted'] > 0, $actor?->id);

        return $result;
    }

    /**
     * Tahap 6.9 R9.4-08 — a scoped actor (unit_admin) may promote a batch only
     * when EVERY row that resolved to a location — whatever its validation
     * status, promoted or not — is inside its scope, and at least one such row
     * exists. Rows with no location (unparseable) carry no location to check
     * and are ignored, same as staging.
     *
     * This is the same rule `ImportManager::rejectOutOfScopeRows()` already
     * applies at staging time. The previous
     * check looked only at rows still awaiting promotion, so once every row of
     * a foreign batch was promoted that set was empty and the check passed
     * vacuously — letting any unit_admin "promote" (and read back) another
     * unit's batch. Consequences, all deliberate:
     *   - single-location batch in scope            -> allowed (unchanged)
     *   - batch with any row outside scope (mixed,   -> 403, even if those rows
     *     or fully foreign)                             are errors or already promoted
     *   - batch with no located row at all           -> 403 (nothing ties it to the
     *                                                    actor's unit)
     * Global actors (and the CLI's `$actor === null`) never reach this method.
     * The batch-level `import_batches.location_code` is never used: it is NULL
     * for multi-location batches, so only the rows themselves are authoritative.
     *
     * Tahap 6.9 R9.4-07 (D2) — the rule itself now lives in
     * {@see ImportBatchPolicy::batchWithinScope()} (unchanged), so viewing,
     * room mapping and promotion all share one boundary. Promotion keeps its
     * 403 here.
     *
     * @throws AuthorizationException
     */
    private function assertBatchWithinScope(int $batchId, LocationScope $scope): void
    {
        if (! ImportBatchPolicy::batchWithinScope($batchId, $scope)) {
            throw new AuthorizationException(
                "Batch {$batchId} contains data outside your assigned location."
            );
        }
    }

    /**
     * Tahap 6.9 R9.4-10 (D3) — how many assets the NEXT promotion of this batch
     * would create without a room, for the confirmation warning. Same scope check
     * as {@see promoteBatch()} (403 for an out-of-scope actor; `$actor === null`
     * = unrestricted) and the same per-row decision as the promotion loop: a row
     * counts only if it would actually become an asset — not yet promoted,
     * `valid`/`warning`, a usable `parsed` payload, no existing asset with its
     * identity and no manually numbered asset holding its number (the two
     * final-state guards in {@see insertPromotedAsset()}) — and its
     * `matched_room_id` is NULL. A row with a matched room is never
     * roomless (if that room was deactivated, the row fails instead of being
     * promoted without it — R9.4-19).
     *
     * Advisory only: promotion re-checks everything itself, so a batch that
     * changes between this preview and the promotion is still handled safely.
     * Read-only.
     *
     * @throws AuthorizationException
     */
    public function roomlessPendingCount(int $batchId, ?User $actor = null): int
    {
        if ($actor !== null) {
            $this->assertBatchWithinScope($batchId, LocationScope::for($actor));
        }

        $rows = DB::table('import_rows')
            ->where('import_batch_id', $batchId)
            ->whereNull('promoted_asset_id')
            ->whereIn('validation_status', ['valid', 'warning'])
            ->whereNull('matched_room_id')
            ->get(['row_number', 'raw_payload']);

        $count = 0;
        foreach ($rows as $row) {
            $parsed = json_decode((string) $row->raw_payload, true)['parsed'] ?? null;
            if (is_array($parsed)
                && $this->duplicates->existingAssetId($identity = $this->identityOf($row, $parsed)) === null
                && ! $this->duplicates->codeTakenByManualAsset($identity)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Tahap 2 — how many promotable, not-yet-promoted rows still carry an
     * unrecognised SUMBER value with no preview correction. While this is > 0,
     * {@see promoteBatch()} refuses the WHOLE batch (422 over HTTP); the UI uses
     * the count to block the promotion dialog. Same scope check as
     * {@see roomlessPendingCount()}. Read-only.
     *
     * @throws AuthorizationException
     */
    public function unresolvedSourcePendingCount(int $batchId, ?User $actor = null): int
    {
        if ($actor !== null) {
            $this->assertBatchWithinScope($batchId, LocationScope::for($actor));
        }

        return count($this->unresolvedSourceRowNumbers($batchId));
    }

    /**
     * Tahap 2 — row numbers (sheet rows) of the promotable, unpromoted rows whose
     * SUMBER was unrecognised at staging and has no `asset_source_override` yet.
     * A correction (even to "belum_diberi_keterangan") sets the override, so a row
     * leaves this list only through an explicit user choice.
     *
     * @return list<int>
     */
    private function unresolvedSourceRowNumbers(int $batchId): array
    {
        $rows = DB::table('import_rows')
            ->where('import_batch_id', $batchId)
            ->whereNull('promoted_asset_id')
            ->whereIn('validation_status', ['valid', 'warning'])
            ->whereNull('asset_source_override')
            ->orderBy('row_number')
            ->get(['row_number', 'raw_payload']);

        $numbers = [];
        foreach ($rows as $row) {
            $parsed = json_decode((string) $row->raw_payload, true)['parsed'] ?? null;
            if (is_array($parsed) && self::isUnresolvedSource(null, $parsed)) {
                $numbers[] = (int) $row->row_number;
            }
        }

        return $numbers;
    }

    /** @param list<int> $rowNumbers */
    private static function unresolvedSourceMessage(array $rowNumbers): string
    {
        $shown = implode(', ', array_slice($rowNumbers, 0, 10)).(count($rowNumbers) > 10 ? ', …' : '');

        return 'Promosi ditahan: '.count($rowNumbers).' baris masih memiliki nilai Sumber yang tidak dikenali '
            ."(baris {$shown}). Pilih salah satu kategori Sumber — termasuk \"Belum diberi keterangan\" "
            .'— untuk setiap baris tersebut di pratinjau impor, lalu promosikan kembali.';
    }

    /**
     * Tahap 2 — a staged row whose SUMBER was unrecognised and that has no
     * explicit correction yet. Such a row is never promoted.
     *
     * @param  array<string, mixed>  $parsed
     */
    public static function isUnresolvedSource(?string $override, array $parsed): bool
    {
        return $override === null
            && ($parsed['asset_source_status'] ?? null) === ParsedRow::SOURCE_UNRECOGNIZED;
    }

    /**
     * Tahap 2 — the category a staged row becomes: the explicit preview correction
     * (`asset_source_override`) wins, then the parsed SUMBER value; a blank cell or
     * a workbook without the SUMBER column (and rows staged before Tahap 2) parse
     * as "belum_diberi_keterangan". Never Yayasan by default. An UNRESOLVED
     * unrecognised value never reaches this: promotion refuses it first
     * ({@see isUnresolvedSource()}).
     *
     * @param  array<string, mixed>  $parsed
     */
    public static function effectiveSource(?string $override, array $parsed): string
    {
        $candidate = $override ?? ($parsed['asset_source'] ?? null);

        return AssetSource::tryFrom((string) $candidate)?->value ?? AssetSource::DEFAULT->value;
    }

    /** The business identity of a staged row, as the duplicate guard checks it. */
    private function identityOf(object $stagedRow, array $parsed): ParsedRow
    {
        return new ParsedRow(
            rowNumber: (int) $stagedRow->row_number,
            locationCode: $parsed['location_code'] ?? null,
            categoryCode: $parsed['category_code'] ?? null,
            subcategoryCode: $parsed['subcategory_code'] ?? null,
            sequenceNo: $parsed['sequence_no'] ?? null,
            assetYear: $parsed['asset_year'] ?? null,
            roomRawValue: null, conditionRaw: '', conditionParsed: null,
            isWrittenOff: false, writtenOffOn: null, writtenOffNote: null,
            brandModel: null, serialNo: null, material: null, purchaseDate: null,
            fundingSource: null, detailType: null, capacityNote: null,
            quantity: 1, notes: null, blockSubcategoryCode: null,
        );
    }

    /** Promotion detail when the row's number belongs to a manually numbered asset (no id disclosed). */
    public const CODE_TAKEN_BY_MANUAL = 'asset number is already used by a manually numbered asset';

    /** Promotion detail when another asset took this identity during the promotion itself (no id disclosed). */
    public const IDENTITY_TAKEN_CONCURRENTLY = 'identity was registered by another asset during promotion';

    /** Promotion detail for any other unique-index collision on insert (no id disclosed). */
    public const NUMBER_TAKEN_CONCURRENTLY = 'asset number was taken by another asset during promotion';

    private function promoteOne(object $stagedRow, ?int $actorId): int
    {
        $payload = json_decode((string) $stagedRow->raw_payload, true, flags: JSON_THROW_ON_ERROR);
        $parsed = $payload['parsed'] ?? null;
        if (! is_array($parsed)) {
            throw new RuntimeException('raw_payload has no "parsed" section');
        }

        try {
            return $this->insertPromotedAsset($stagedRow, $parsed, $actorId);
        } catch (UniqueConstraintViolationException $e) {
            throw $this->explainUniqueViolation($stagedRow, $parsed, $e);
        }
    }

    /**
     * Audit F-20 — the pre-insert re-checks run without locks, so an asset committed
     * between them and the INSERT (an automatic asset with the same identity, or a
     * manual asset typed with this exact number) is caught by `uq_assets_number` /
     * `uq_assets_asset_code` instead. The transaction has rolled back by now, so the
     * same checks re-run against committed state and name the real cause. The raw
     * SQL message (which quotes the duplicate key) is never stored on the row, and
     * no asset id is disclosed — the other asset may lie outside the actor's unit.
     * The row stays unpromoted and promotable; the batch counters say so as usual.
     *
     * @param  array<string, mixed>  $parsed
     */
    private function explainUniqueViolation(object $stagedRow, array $parsed, UniqueConstraintViolationException $e): RuntimeException
    {
        $identity = $this->identityOf($stagedRow, $parsed);

        $detail = match (true) {
            $this->duplicates->codeTakenByManualAsset($identity) => self::CODE_TAKEN_BY_MANUAL,
            $this->duplicates->existingAssetId($identity) !== null => self::IDENTITY_TAKEN_CONCURRENTLY,
            default => self::NUMBER_TAKEN_CONCURRENTLY,
        };

        return new RuntimeException($detail, previous: $e);
    }

    /** @param  array<string, mixed>  $parsed */
    private function insertPromotedAsset(object $stagedRow, array $parsed, ?int $actorId): int
    {
        return DB::transaction(function () use ($stagedRow, $parsed, $actorId): int {
            // final-state duplicate guard (§29) — another batch may have promoted the same
            // identity since this row was validated.
            $existing = $this->duplicates->existingAssetId($this->identityOf($stagedRow, $parsed));
            if ($existing !== null) {
                throw new RuntimeException("identity already exists as asset id {$existing}");
            }
            // metode penomoran — a manual asset may have taken this number since staging
            if ($this->duplicates->codeTakenByManualAsset($this->identityOf($stagedRow, $parsed))) {
                throw new RuntimeException(self::CODE_TAKEN_BY_MANUAL);
            }

            // Tahap 6.9 R9.4-19 — final-state room guard, same idea as the duplicate
            // guard above: the room matched at staging (or resolved later) may have
            // been deactivated since. Never silently assign an asset to an inactive
            // room, and never auto-reactivate or substitute one — the row fails
            // like any other promotion failure (error recorded on the row, row stays
            // unpromoted) and a later promote succeeds once the room is active
            // again. Shared lock: the room can't be deactivated between this check
            // and the insert below. Cross-location rooms remain rejected by the
            // composite FK (location_code, room_id) -> rooms, exactly as before.
            if ($stagedRow->matched_room_id !== null) {
                $room = DB::table('rooms')->where('id', $stagedRow->matched_room_id)->sharedLock()->first(['id', 'is_active']);
                if ($room === null || ! $room->is_active) {
                    throw new RuntimeException(
                        "matched room id {$stagedRow->matched_room_id} is no longer active — reactivate it, then promote again"
                    );
                }
            }

            // Tahap 2 — re-read THIS staged row under an exclusive lock: `$stagedRow`
            // was read before the loop started, so a source correction committed
            // since then (AssetSourceResolver locks the same row FOR UPDATE and only
            // touches unpromoted rows) must win here, and a row promoted meanwhile
            // must not be promoted again. With both sides locking the row, whichever
            // locks first wins: resolver first -> this sees the new override;
            // promotion first -> the resolver sees the row promoted and refuses (422).
            // Lock order: AFTER the shared room lock above, i.e. rooms -> import_rows,
            // the same order RoomMappingResolver uses (it locks the room, then rows),
            // so no new lock-order inversion is introduced. One row per transaction.
            $fresh = DB::table('import_rows')
                ->where('id', $stagedRow->id)
                ->lockForUpdate()
                ->first(['promoted_asset_id', 'validation_status', 'asset_source_override']);
            if ($fresh === null || $fresh->promoted_asset_id !== null) {
                throw new RuntimeException('import_row was promoted concurrently');
            }
            if (! in_array($fresh->validation_status, ['valid', 'warning'], true)) {
                throw new RuntimeException('import_row is no longer promotable');
            }
            $override = $fresh->asset_source_override;

            // Tahap 2 — defence in depth behind the batch-level check in promoteBatch():
            // an unrecognised SUMBER value without an explicit correction is never
            // silently converted into a category.
            if (self::isUnresolvedSource($override, $parsed)) {
                throw new RuntimeException('asset source unresolved: choose a source for this row in the import preview');
            }

            $now = now();
            $assetId = DB::table('assets')->insertGetId([
                'location_code' => $parsed['location_code'],
                'category_code' => $parsed['category_code'],
                'subcategory_code' => $parsed['subcategory_code'],
                'sequence_no' => $parsed['sequence_no'],       // string, EXACTLY as read
                'asset_year' => $parsed['asset_year'],
                // metode penomoran — imports are always automatic (explicit, not just the DB default)
                'numbering_method' => NumberingMethod::Automatic->value,
                'manual_code' => null,
                // asset_code: GENERATED — do NOT insert
                'room_id' => $stagedRow->matched_room_id,       // null => unmapped (kept for review)
                'room_raw_value' => $parsed['room_raw_value'],
                'condition' => $parsed['condition_parsed'],     // may be null (unknown/ambiguous)
                'is_written_off' => $parsed['is_written_off'] ? 1 : 0,
                'written_off_on' => $parsed['written_off_on'],
                'written_off_note' => $parsed['written_off_note'],
                'brand_model' => $parsed['brand_model'],
                'serial_no' => $parsed['serial_no'],
                'material' => $parsed['material'],
                'purchase_date' => $parsed['purchase_date'],
                'funding_source' => $parsed['funding_source'],
                'asset_source' => self::effectiveSource($override, $parsed), // locked, current value
                'detail_type' => $parsed['detail_type'],
                'capacity_note' => $parsed['capacity_note'],
                'quantity' => 1,
                'notes' => $parsed['notes'],
                'import_row_id' => $stagedRow->id,
                'created_by' => null,
                'updated_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Tahap 6.9 R9.4-11 — `promoted_by` is written by the same UPDATE that
            // claims the row, inside this transaction: a row whose promotion fails
            // never gets an actor. NULL for the CLI (no user).
            $affected = DB::table('import_rows')
                ->where('id', $stagedRow->id)
                ->whereNull('promoted_asset_id')
                ->update(['promoted_asset_id' => $assetId, 'promoted_at' => $now, 'promoted_by' => $actorId, 'updated_at' => $now]);

            if ($affected !== 1) {
                // concurrent promotion of the same row — abort so we don't double count
                throw new RuntimeException('import_row was promoted concurrently');
            }

            return $assetId;
        });
    }

    private function recordPromotionError(object $stagedRow, string $message): void
    {
        $messages = json_decode((string) $stagedRow->validation_messages, true) ?: [];
        $messages[] = [
            'code' => 'promotion_failed',
            'severity' => 'error',
            'field' => null,
            'message' => 'promotion failed: ' . $message,
        ];
        DB::table('import_rows')->where('id', $stagedRow->id)->update([
            'validation_messages' => json_encode($messages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'updated_at' => now(),
        ]);
    }

    private function refreshBatchCounters(int $batchId, bool $promotedAny, ?int $actorId): void
    {
        $base = DB::table('import_rows')->where('import_batch_id', $batchId);

        $total = (clone $base)->count();
        $valid = (clone $base)->where('validation_status', 'valid')->count();
        $warning = (clone $base)->where('validation_status', 'warning')->count();
        $error = (clone $base)->where('validation_status', 'error')->count();
        $imported = (clone $base)->whereNotNull('promoted_asset_id')->count();
        $promotable = $valid + $warning;

        $status = match (true) {
            $total > 0 && $error === $total => 'failed',
            $promotable > 0 && $imported === 0 => 'validated',
            $imported > 0 && $imported < $promotable => 'partially_imported',
            $imported > 0 && $imported === $promotable => 'imported',
            default => 'validated',
        };

        $now = now();

        DB::table('import_batches')->where('id', $batchId)->update([
            'status' => $status,
            'total_rows' => $total,
            'valid_rows' => $valid,
            'warning_rows' => $warning,
            'error_rows' => $error,
            'imported_rows' => $imported,
            'updated_at' => $now,
        ]);

        // Tahap 6.9 R9.4-09 — `imported_at` is WHEN the batch first had an asset
        // imported, so it is written exactly once: only while still NULL, and only
        // once something is actually imported. A re-promote (idempotent or one
        // that adds more rows later) never moves it; a promote that imports
        // nothing never sets it. Previously it was rewritten to now() on every
        // call with imported > 0. The `whereNull` makes the write-once rule hold
        // even under concurrent promotes.
        //
        // Tahap 6.9 R9.4-11 — `imported_by` is the actor of that same first
        // promotion, written by the same guarded UPDATE so the pair can never
        // disagree or be replaced later. Only a call that itself promoted a row
        // may claim it (`$promotedAny`), so a no-op/all-failed promote racing a
        // successful one never takes the credit. NULL actor = CLI.
        if ($imported > 0 && $promotedAny) {
            DB::table('import_batches')->where('id', $batchId)->whereNull('imported_at')->update([
                'imported_at' => $now,
                'imported_by' => $actorId,
            ]);
        }
    }
}
