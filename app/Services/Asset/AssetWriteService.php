<?php

namespace App\Services\Asset;

use App\Enums\MutationEventType;
use App\Enums\NumberingMethod;
use App\Http\Requests\Api\BatchDeleteAssetRequest;
use App\Http\Requests\Api\BatchUpdateAssetRequest;
use App\Models\Asset;
use App\Models\Room;
use App\Models\User;
use App\Support\LocationScope;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/**
 * Business-critical asset lifecycle operations (Tahap 5.4 §27).
 *
 * The controller stays thin: it validates (FormRequests) and delegates here. This
 * service owns transactions, the sequence generator, concurrency retries, and
 * mutation logging.
 *
 *  - `asset_code` is a DB generated column — never assigned; the model is refreshed
 *    after every write so the Resource emits the current value (§20).
 *  - `sequence_no` is allocated by {@see AssetNumberGenerator} on create and is
 *    NEVER changed afterwards (§10, §19).
 *  - Soft delete / restore keep the same row, id, sequence and asset_code (§7, §23).
 *  - Numbering method ({@see NumberingMethod}) is chosen on create and never changes.
 *    A manual asset gets its `manual_code` (the DB copies it into `asset_code`),
 *    `sequence_no` NULL, and never touches the generator, `lockScope()` or the
 *    duplicate retry; a taken manual number is a 422 on `manual_code`. Batch create
 *    is automatic only. An automatic number conflict that outlives the retry (or the
 *    generator's skip cap) is a 409; an edit whose new code is taken is a 422.
 *  - written-off is a business status, independent of soft delete (§8).
 *
 * Stage 6.9 R5 — `batchUpdate()`/`batchSoftDelete()` authorize the COMPLETE
 * resolved+locked asset set (every unique `location_code` present) BEFORE
 * any row in the batch is mutated or any mutation log is written: if even
 * one targeted asset is outside the actor's `LocationScope`, the whole
 * request aborts (403) and nothing changes — no partial batch. Single-asset
 * actions (`create`/`update`/`softDelete`/`restore`/`writeOff`/`unwriteOff`)
 * are authorized one layer up, in `AssetController`, via `AssetPolicy` —
 * there's no existing-row lock for those to piggyback on, so checking in
 * the controller before this service is ever called is equally safe.
 */
class AssetWriteService
{
    /** Descriptive + placement columns a client may set on create/update. */
    private const WRITABLE = [
        'location_code', 'category_code', 'subcategory_code', 'asset_year', 'room_id',
        'condition', 'brand_model', 'serial_no', 'material', 'purchase_date',
        'funding_source', 'asset_source', 'detail_type', 'capacity_note', 'notes',
    ];

    private const MANUAL_CODE_TAKEN = 'Nomor aset ini sudah digunakan oleh aset lain (termasuk aset di Trash).';

    /**
     * The fields an automatic asset's generated `asset_code` is built from, in
     * form order (location.category.subcategory.sequence.year — `sequence_no` never
     * changes on edit), each with the 422 shown on it when an edit of that field
     * makes the code collide (audit F-13).
     */
    private const AUTOMATIC_CODE_FIELDS = [
        'location_code' => 'Lokasi ini menghasilkan nomor aset yang sudah digunakan aset lain (termasuk aset di Trash).',
        'category_code' => 'Kategori ini menghasilkan nomor aset yang sudah digunakan aset lain (termasuk aset di Trash).',
        'subcategory_code' => 'Subkategori ini menghasilkan nomor aset yang sudah digunakan aset lain (termasuk aset di Trash).',
        'asset_year' => 'Tahun ini menghasilkan nomor aset yang sudah digunakan aset lain (termasuk aset di Trash).',
    ];

    public function __construct(
        private readonly AssetNumberGenerator $numbers,
        private readonly AssetMutationRecorder $mutations,
    ) {}

    /**
     * Create an asset with a server-allocated sequence number.
     *
     * @param  array<string, mixed>  $data  validated StoreAssetRequest payload
     */
    public function create(array $data, User $actor): Asset
    {
        $writtenOff = (bool) ($data['is_written_off'] ?? false);

        if (NumberingMethod::from($data['numbering_method'] ?? NumberingMethod::Automatic->value) === NumberingMethod::Manual) {
            return $this->createManual($data, $actor, $writtenOff);
        }

        return $this->withDuplicateRetry(function () use ($data, $actor, $writtenOff): Asset {
            return DB::transaction(function () use ($data, $actor, $writtenOff): Asset {
                $this->numbers->lockScope($data['category_code'], $data['subcategory_code']);

                $asset = new Asset(Arr::only($data, self::WRITABLE));
                $asset->numbering_method = NumberingMethod::Automatic;
                $asset->manual_code = null;
                $asset->sequence_no = $this->numbers->next(
                    $data['location_code'],
                    $data['category_code'],
                    $data['subcategory_code'],
                    (int) $data['asset_year'],
                );
                $asset->quantity = 1;
                $asset->is_written_off = $writtenOff;
                $asset->written_off_on = $writtenOff ? ($data['written_off_on'] ?? null) : null;
                $asset->written_off_note = $writtenOff ? ($data['written_off_note'] ?? null) : null;
                $asset->created_by = $actor->id;
                $asset->updated_by = $actor->id;
                $asset->save();
                $asset->refresh();

                $this->mutations->record($asset, MutationEventType::Create, null, $this->mutations->snapshot($asset), $actor);

                return $asset;
            });
        });
    }

    /**
     * Manual numbering: exactly one asset whose number is the user's `manual_code`
     * (already trimmed and validated by StoreAssetRequest). No generator, no
     * `lockScope()`, no retry — a race on the same number is decided by
     * `uq_assets_asset_code` and reported as a 422 on `manual_code`, never a 500.
     *
     * @param  array<string, mixed>  $data
     */
    private function createManual(array $data, User $actor, bool $writtenOff): Asset
    {
        try {
            return DB::transaction(function () use ($data, $actor, $writtenOff): Asset {
                $asset = new Asset(Arr::only($data, self::WRITABLE));
                $asset->numbering_method = NumberingMethod::Manual;
                $asset->manual_code = $data['manual_code'];
                $asset->sequence_no = null;
                $asset->quantity = 1;
                $asset->is_written_off = $writtenOff;
                $asset->written_off_on = $writtenOff ? ($data['written_off_on'] ?? null) : null;
                $asset->written_off_note = $writtenOff ? ($data['written_off_note'] ?? null) : null;
                $asset->created_by = $actor->id;
                $asset->updated_by = $actor->id;
                $asset->save();
                $asset->refresh();

                $this->mutations->record($asset, MutationEventType::Create, null, $this->mutations->snapshot($asset), $actor);

                return $asset;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['manual_code' => [self::MANUAL_CODE_TAKEN]]);
        }
    }

    /**
     * Create many identical assets in ONE transaction (Tahap 5.8.4).
     *
     *  - Every record has `quantity = 1` — the batch is `count` separate physical
     *    units, never `quantity = count`.
     *  - Each asset's `sequence_no` comes from the SAME {@see AssetNumberGenerator}
     *    used by single create: `lockScope()` is taken once for the whole batch, then
     *    `next()` is called per asset. Because the loop runs inside one transaction on
     *    one connection, each `next()` sees the rows the previous iterations inserted,
     *    so the numbers come out consecutive with no gaps and no separate counter.
     *  - Atomic: any failure rolls the whole batch back to 0 assets. A
     *    duplicate-key / deadlock race retries the whole batch against committed state.
     *  - Every created asset gets a `CREATE` history event sharing one
     *    `batch_operation_id` (Tahap 5.8.8). Recorded AFTER the bulk reload below
     *    (not per-iteration) so `snapshot()` sees the DB-generated `asset_code` and
     *    the eager-loaded `room` relation — one bulk query, not N.
     *
     * @param  array<string, mixed>  $data  validated per-asset template (no `count`)
     * @return Collection<int, Asset> the created assets, fresh
     */
    public function createBatch(array $data, int $count, User $actor): Collection
    {
        // BatchStoreAssetRequest already rejects anything but automatic (422); this is the backstop.
        if (($data['numbering_method'] ?? NumberingMethod::Automatic->value) !== NumberingMethod::Automatic->value
            || ($data['manual_code'] ?? null) !== null) {
            throw new LogicException('Batch create supports automatic numbering only.');
        }

        return $this->withDuplicateRetry(function () use ($data, $count, $actor): Collection {
            return DB::transaction(function () use ($data, $count, $actor): Collection {
                $this->numbers->lockScope($data['category_code'], $data['subcategory_code']);

                $ids = [];
                for ($i = 0; $i < $count; $i++) {
                    $asset = new Asset(Arr::only($data, self::WRITABLE));
                    $asset->numbering_method = NumberingMethod::Automatic;
                    $asset->manual_code = null;
                    $asset->sequence_no = $this->numbers->next(
                        $data['location_code'],
                        $data['category_code'],
                        $data['subcategory_code'],
                        (int) $data['asset_year'],
                    );
                    $asset->quantity = 1;
                    $asset->is_written_off = false;
                    $asset->written_off_on = null;
                    $asset->written_off_note = null;
                    $asset->created_by = $actor->id;
                    $asset->updated_by = $actor->id;
                    $asset->save();

                    $ids[] = $asset->id;
                }

                // one bulk reload so `asset_code` (DB generated column) is populated
                $created = Asset::query()
                    ->with(['location', 'category', 'room'])
                    ->whereIn('id', $ids)
                    ->orderBy('id')
                    ->get();

                Asset::loadSubcategoriesFor($created);

                $batchOperationId = (string) Str::uuid();
                foreach ($created as $asset) {
                    $this->mutations->record(
                        $asset,
                        MutationEventType::Create,
                        null,
                        $this->mutations->snapshot($asset),
                        $actor,
                        batchOperationId: $batchOperationId,
                    );
                }

                return $created;
            });
        });
    }

    /**
     * Update descriptive / placement fields. Never touches `sequence_no` or
     * `asset_code`. Records history (Tahap 5.8.8) iff the asset's relevant state
     * actually differs afterward:
     *  - location/room changed -> `MOVE_ROOM` (§19, §33, unchanged since Tahap 5.4)
     *  - anything else relevant changed (brand_model, condition, category, ...) ->
     *    generic `EDIT`
     *  - nothing relevant changed (a request that resubmits identical values) -> no
     *    event at all, even though `save()` still runs (and still bumps `updated_by`)
     *
     * The before/after comparison is on the full {@see AssetMutationRecorder::snapshot()}
     * arrays, not raw Eloquent dirty-tracking — `updated_by` always changes on save,
     * so comparing snapshots (which exclude it) is what keeps a true no-op silent.
     *
     * Numbering: the method never changes. A manual asset may correct its
     * `manual_code` (validated + trimmed by UpdateAssetRequest; recorded like any
     * other edit, before/after in the snapshots). An automatic asset keeps the old
     * behaviour — a classification change changes its generated `asset_code`. If the
     * resulting `asset_code` is already taken (by any asset, trashed included) the
     * unique index rejects it and this becomes a 422, never a 500 — on `manual_code`
     * for a manual asset, otherwise on each number-defining field the edit changed
     * (location / category / subcategory / year; audit F-13).
     *
     * Event type: a request that changes location or room is recorded as MOVE_ROOM
     * even when it also corrects `manual_code` (both changes are in the same
     * before/after snapshots and a revert restores both) — the existing rule,
     * kept deliberately (audit F-08, see docs/api_convention.md §21).
     *
     * @param  array<string, mixed>  $data  validated UpdateAssetRequest payload
     */
    public function update(Asset $asset, array $data, User $actor): Asset
    {
        // the number-defining values before this edit, to name the field(s) that collided
        $original = $asset->only(array_keys(self::AUTOMATIC_CODE_FIELDS));

        try {
            return $this->performUpdate($asset, $data, $actor);
        } catch (UniqueConstraintViolationException) {
            $asset->refresh();

            throw ValidationException::withMessages($asset->isManuallyNumbered()
                ? ['manual_code' => [self::MANUAL_CODE_TAKEN]]
                : $this->automaticCodeCollisionErrors($original, $data));
        }
    }

    /**
     * Audit F-13 — attach the collision 422 to every number-defining field this
     * edit actually changed (location, category, subcategory and/or year), not
     * always to the subcategory. Values are compared as the DB stores them
     * (CHAR codes right-trimmed, the year as an integer). Falls back to the
     * subcategory only if no change can be identified (cannot normally happen:
     * an unchanged code cannot newly collide).
     *
     * @param  array<string, mixed>  $original
     * @param  array<string, mixed>  $data
     * @return array<string, list<string>>
     */
    private function automaticCodeCollisionErrors(array $original, array $data): array
    {
        $normalise = fn (string $field, mixed $value): string => $field === 'asset_year'
            ? (string) (int) $value
            : rtrim((string) $value);

        $errors = [];
        foreach (self::AUTOMATIC_CODE_FIELDS as $field => $message) {
            if (array_key_exists($field, $data)
                && $normalise($field, $data[$field]) !== $normalise($field, $original[$field] ?? null)) {
                $errors[$field] = [$message];
            }
        }

        return $errors !== [] ? $errors : ['subcategory_code' => [self::AUTOMATIC_CODE_FIELDS['subcategory_code']]];
    }

    /** @param  array<string, mixed>  $data */
    private function performUpdate(Asset $asset, array $data, User $actor): Asset
    {
        return DB::transaction(function () use ($asset, $data, $actor): Asset {
            $before = $this->mutations->snapshot($asset);

            $asset->fill(Arr::only($data, self::WRITABLE));
            if ($asset->isManuallyNumbered() && array_key_exists('manual_code', $data)) {
                $asset->manual_code = $data['manual_code'];
            }
            $asset->quantity = 1;
            $asset->updated_by = $actor->id;
            $asset->save();
            $asset->refresh();

            $after = $this->mutations->snapshot($asset);

            if ($before['location_code'] !== $after['location_code'] || $before['room_id'] !== $after['room_id']) {
                $this->mutations->recordRelocation(
                    $asset,
                    $before,
                    $after,
                    $actor,
                    $data['mutation_note'] ?? null,
                );
            } elseif ($before !== $after) {
                $this->mutations->record($asset, MutationEventType::Edit, $before, $after, $actor);
            }

            return $asset->refresh();
        });
    }

    /**
     * Batch-edit the safe descriptive fields (`room_id`, `condition`, `notes`, and
     * since Tahap 2 `asset_source`) across many assets in ONE atomic transaction
     * (Tahap 5.8.6). A key that is absent from `$changes` is never touched — in
     * particular an asset's source only changes when the request carries
     * `asset_source` explicitly.
     *
     *  - Rows are locked in ascending id order (`lockForUpdate()` + `orderBy('id')`)
     *    — a deterministic lock order across every caller, so two overlapping
     *    batches can never deadlock each other.
     *  - Re-checks the asset set under lock: if any id no longer resolves to a
     *    non-trashed asset (e.g. concurrently soft-deleted after this request's
     *    {@see BatchUpdateAssetRequest} validated it), the
     *    whole batch aborts with 404 rather than silently applying a partial set.
     *  - `room_id` (when present and non-null) is authoritatively re-validated here,
     *    not just in the FormRequest: a room belongs to exactly one location, so it
     *    can only ever be valid when every selected asset shares that location. Any
     *    mismatch fails the WHOLE batch (422) — never a partial move.
     *  - Never touches `location_code`, `asset_code`, `sequence_no`, `quantity`, or
     *    any lifecycle field — those all stay untouched (§ integrity contract).
     *  - Eloquent's dirty-tracking (`isDirty()`) decides "did this asset actually
     *    change": an asset already holding the target value is left completely
     *    unsaved — no `updated_by` bump, no history event. Every asset that DID
     *    change gets exactly one `BATCH_EDIT` history event (Tahap 5.8.8) — a
     *    room-changing one included, on purpose (see {@see MutationEventType}) —
     *    all sharing one `batch_operation_id` for the whole request. The legacy
     *    `type='pindah_ruangan'` column is still set whenever room/location
     *    actually changed, so the original relocation ledger stays correct too.
     *
     * @param  array<int, int>  $assetIds
     * @param  array{room_id?: ?int, condition?: ?string, notes?: ?string, asset_source?: string}  $changes
     * @return array{requested: int, updated: int, unchanged: int}
     */
    public function batchUpdate(array $assetIds, array $changes, User $actor): array
    {
        $sortedIds = collect($assetIds)->unique()->sort()->values()->all();

        return DB::transaction(function () use ($sortedIds, $changes, $actor): array {
            $assets = Asset::query()
                ->with('room')
                ->whereIn('id', $sortedIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($assets->count() !== count($sortedIds)) {
                abort(404, 'Salah satu aset tidak ditemukan.');
            }

            // Stage 6.9 R5 — authorize the WHOLE target set before anything
            // else (including before the room↔location check below, which
            // only validates data consistency, not actor authorization). One
            // out-of-scope asset aborts the entire batch — nothing is mutated,
            // no mutation log is written, and the transaction this closure
            // runs in rolls back automatically when abort() throws.
            $scope = LocationScope::for($actor);
            foreach ($assets as $asset) {
                if (! $scope->allows($asset->location_code)) {
                    abort(403, 'Anda tidak berwenang mengubah salah satu aset yang dipilih.');
                }
            }

            $targetRoom = null;
            if (array_key_exists('room_id', $changes) && $changes['room_id'] !== null) {
                $targetRoom = Room::query()->find($changes['room_id']);
                $mismatched = $targetRoom === null || $assets->contains(
                    fn (Asset $a): bool => $a->location_code !== $targetRoom->location_code
                );
                if ($mismatched) {
                    throw ValidationException::withMessages([
                        'changes.room_id' => ['Ruangan tidak valid untuk salah satu aset yang dipilih (lokasi berbeda).'],
                    ]);
                }
            }

            $batchOperationId = (string) Str::uuid();
            $updated = 0;

            foreach ($assets as $asset) {
                $before = $this->mutations->snapshot($asset);

                if (array_key_exists('room_id', $changes)) {
                    $asset->room_id = $changes['room_id'];
                }
                if (array_key_exists('condition', $changes)) {
                    $asset->condition = $changes['condition'];
                }
                if (array_key_exists('notes', $changes)) {
                    $asset->notes = $changes['notes'];
                }
                if (array_key_exists('asset_source', $changes)) {
                    $asset->asset_source = $changes['asset_source'];
                }

                if (! $asset->isDirty()) {
                    continue;
                }

                $asset->updated_by = $actor->id;
                $asset->save();
                // refresh() also reloads the eager-loaded `room` relation against the
                // now-saved room_id, so the "after" snapshot's room_name is correct
                // with no manual relation juggling needed.
                $asset->refresh();
                $updated++;

                $after = $this->mutations->snapshot($asset);
                if ($before['room_id'] !== $after['room_id']) {
                    $this->mutations->recordRelocation($asset, $before, $after, $actor, batchOperationId: $batchOperationId);
                } else {
                    $this->mutations->record($asset, MutationEventType::BatchEdit, $before, $after, $actor, batchOperationId: $batchOperationId);
                }
            }

            return [
                'requested' => count($sortedIds),
                'updated' => $updated,
                'unchanged' => count($sortedIds) - $updated,
            ];
        });
    }

    /** Soft delete. The row, its number and its mutation history all remain (§22, §36). */
    public function softDelete(Asset $asset, User $actor): void
    {
        DB::transaction(function () use ($asset, $actor): void {
            $before = $this->mutations->snapshot($asset);
            $asset->delete();
            $after = $this->mutations->snapshot($asset);
            $this->mutations->record($asset, MutationEventType::SoftDelete, $before, $after, $actor);
        });
    }

    /**
     * Soft-delete many assets in ONE atomic transaction (Tahap 5.8.7).
     *
     *  - Same locking strategy as {@see self::batchUpdate()}: rows are locked in
     *    ascending id order so overlapping batches can never deadlock each other.
     *  - Re-checks the locked count under lock: if any id no longer resolves to a
     *    non-trashed asset (concurrently soft-deleted after
     *    {@see BatchDeleteAssetRequest} validated it), the
     *    whole batch aborts with 404 — never a partial delete.
     *  - Just like the single-asset `softDelete()`, this never touches `updated_by`
     *    or `is_written_off`/`written_off_*`. Every deleted asset gets a
     *    `BATCH_DELETE` history event (Tahap 5.8.8) sharing one `batch_operation_id`
     *    for the whole request.
     *
     * @param  array<int, int>  $assetIds
     * @return array{requested: int, deleted: int}
     */
    public function batchSoftDelete(array $assetIds, User $actor): array
    {
        $sortedIds = collect($assetIds)->unique()->sort()->values()->all();

        return DB::transaction(function () use ($sortedIds, $actor): array {
            $assets = Asset::query()
                ->with('room')
                ->whereIn('id', $sortedIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($assets->count() !== count($sortedIds)) {
                abort(404, 'Salah satu aset tidak ditemukan.');
            }

            // Stage 6.9 R5 — same all-or-nothing authorization as batchUpdate()
            // above: the complete target set is checked before any delete.
            $scope = LocationScope::for($actor);
            foreach ($assets as $asset) {
                if (! $scope->allows($asset->location_code)) {
                    abort(403, 'Anda tidak berwenang menghapus salah satu aset yang dipilih.');
                }
            }

            $batchOperationId = (string) Str::uuid();

            foreach ($assets as $asset) {
                $before = $this->mutations->snapshot($asset);
                $asset->delete();
                $after = $this->mutations->snapshot($asset);
                $this->mutations->record($asset, MutationEventType::BatchDelete, $before, $after, $actor, batchOperationId: $batchOperationId);
            }

            return [
                'requested' => count($sortedIds),
                'deleted' => $assets->count(),
            ];
        });
    }

    /**
     * Restore a soft-deleted asset. Same id / sequence / asset_code, no new number
     * consumed, no duplicate created — the row already owns its identity slot in
     * `uq_assets_number` (which counts trashed rows), so a collision is impossible
     * unless the DB was tampered with directly (§23, §37). A no-op restore (already
     * active) records no history — there is nothing to audit.
     */
    public function restore(Asset $asset, User $actor): Asset
    {
        if (! $asset->trashed()) {
            return $asset->refresh();
        }

        return $this->withDuplicateRetry(function () use ($asset, $actor): Asset {
            return DB::transaction(function () use ($asset, $actor): Asset {
                $before = $this->mutations->snapshot($asset);
                $asset->restore();
                $asset->refresh();
                $after = $this->mutations->snapshot($asset);
                $this->mutations->record($asset, MutationEventType::Restore, $before, $after, $actor);

                return $asset;
            });
        }, attempts: 1);
    }

    /**
     * Mark written-off. Physical `condition` is left untouched (§8, §18, §24, §35).
     *
     * @param  array{written_off_on:string, written_off_note?:string|null}  $data
     */
    public function writeOff(Asset $asset, array $data, User $actor): Asset
    {
        if ($asset->is_written_off) {
            abort(409, 'Aset sudah berstatus written-off.');
        }

        return DB::transaction(function () use ($asset, $data, $actor): Asset {
            $before = $this->mutations->snapshot($asset);

            $asset->is_written_off = true;
            $asset->written_off_on = $data['written_off_on'];
            $asset->written_off_note = $data['written_off_note'] ?? null;
            $asset->updated_by = $actor->id;
            $asset->save();
            $asset->refresh();

            $after = $this->mutations->snapshot($asset);
            $this->mutations->record($asset, MutationEventType::WriteOff, $before, $after, $actor);

            return $asset;
        });
    }

    /** Clear written-off status, date and note (§8, §35). */
    public function unwriteOff(Asset $asset, User $actor): Asset
    {
        if (! $asset->is_written_off) {
            abort(409, 'Aset tidak berstatus written-off.');
        }

        return DB::transaction(function () use ($asset, $actor): Asset {
            $before = $this->mutations->snapshot($asset);

            $asset->is_written_off = false;
            $asset->written_off_on = null;
            $asset->written_off_note = null;
            $asset->updated_by = $actor->id;
            $asset->save();
            $asset->refresh();

            $after = $this->mutations->snapshot($asset);
            $this->mutations->record($asset, MutationEventType::UnwriteOff, $before, $after, $actor);

            return $asset;
        });
    }

    /**
     * Retry a closure a few times when it hits a duplicate-key / deadlock / lock-wait
     * race — each retry re-runs the generator against the now-committed state (§12).
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function withDuplicateRetry(callable $operation, int $attempts = 4): mixed
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return $operation();
            } catch (AssetNumberConflictException $e) {
                $this->throwNumberConflict($e);
            } catch (QueryException $e) {
                if (! $this->isRetryable($e)) {
                    throw $e;
                }
                $lastException = $e;
                usleep(random_int(5_000, 25_000));
            }
        }

        // every attempt hit a race: a conflict the client may retry, not a server error
        $this->throwNumberConflict($lastException);
    }

    private function throwNumberConflict(?Throwable $previous): never
    {
        throw new ConflictHttpException(
            'Nomor aset tidak dapat dialokasikan karena bentrok dengan aset lain. Tidak ada perubahan yang disimpan — coba lagi.',
            $previous,
        );
    }

    private function isRetryable(QueryException $e): bool
    {
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        // 1062 duplicate entry · 1213 deadlock · 1205 lock wait timeout
        return in_array($driverCode, [1062, 1213, 1205], true);
    }
}
