<?php

namespace App\Models;

use App\Enums\AssetCondition;
use App\Enums\AssetSource;
use App\Enums\NumberingMethod;
use Database\Factories\AssetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/**
 * Inventory asset — one row = one physical unit (schema_design.md §2.6, Tahap 4 B3).
 *
 * Key rules honoured here:
 *  - `asset_code` is a DB STORED GENERATED column: for an automatic asset
 *    location.category.subcategory.sequence.year, for a manual asset its `manual_code`
 *    ({@see NumberingMethod}). It is NOT fillable, has no mutator, and is never assigned
 *    by application code — the database produces it.
 *  - `numbering_method` is fixed at creation and is NOT fillable (audit F-17): only
 *    AssetWriteService sets it, by direct assignment; the import promoter inserts it
 *    explicitly and factories run unguarded. `manual_code` is set only for manual
 *    assets (then `sequence_no` is NULL); it stays fillable because a revert restores
 *    it through `fill()` (MutationRevertService), but no request payload is ever
 *    mass-assigned with it (AssetWriteService's WRITABLE list excludes it).
 *  - `sequence_no` stays a STRING verbatim ('001', '0001', '005A', '0017B'); never cast
 *    to int (Tahap 4 B2). NULL for manual assets.
 *  - `quantity` is fixed at 1 (DB `CHECK (quantity = 1)`); grouped assets are unsupported.
 *  - The FK to `subcategories` is composite `(category_code, subcategory_code)`; see the
 *    `subcategory` accessor below.
 *  - `deleted_at` (SoftDeletes) = an erroneous record. Business disposal uses
 *    `is_written_off` — the row stays queryable.
 *  - `asset_source` (Tahap 2) is a fixed category ({@see AssetSource}); the
 *    free-text `funding_source` ("Keterangan Sumber") is a separate column and
 *    the two are never merged. The default mirrors the DB default
 *    (`belum_diberi_keterangan`) — never `yayasan`.
 */
#[Fillable([
    'location_code',
    'category_code',
    'subcategory_code',
    'sequence_no',
    'asset_year',
    'manual_code',
    'room_id',
    'room_raw_value',
    'condition',
    'is_written_off',
    'written_off_on',
    'written_off_note',
    'brand_model',
    'serial_no',
    'material',
    'purchase_date',
    'funding_source',
    'asset_source',
    'detail_type',
    'capacity_note',
    'quantity',
    'notes',
    'import_row_id',
    'created_by',
    'updated_by',
])]
class Asset extends Model
{
    /** @use HasFactory<AssetFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Marker at the start of `notes` for an asset recorded from a room census before it got
     * its real number: the sequence in its code is provisional. There is no column for it;
     * removing the marker (when the real number is set) makes the asset an ordinary one.
     */
    public const TEMPORARY_NUMBER_NOTE = 'NOMOR SEMENTARA';

    /** Marker anywhere in `notes`: `asset_year` is the year of recording, not of acquisition. */
    public const UNKNOWN_YEAR_NOTE = 'Tahun perolehan tidak diketahui';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'quantity' => 1,
        'is_written_off' => false,
        'asset_source' => 'belum_diberi_keterangan',
        'numbering_method' => 'automatic',
    ];

    protected function casts(): array
    {
        return [
            // sequence_no: intentionally NOT cast — must stay a string verbatim.
            // asset_code: intentionally NOT cast — read-only DB generated column.
            'asset_year' => 'integer',
            'quantity' => 'integer',
            'is_written_off' => 'boolean',
            'condition' => AssetCondition::class,
            'asset_source' => AssetSource::class,
            'numbering_method' => NumberingMethod::class,
            'purchase_date' => 'date',
            'written_off_on' => 'date',
        ];
    }

    /** True when the asset's number was typed by a user (see {@see NumberingMethod::Manual}). */
    public function isManuallyNumbered(): bool
    {
        return $this->numbering_method === NumberingMethod::Manual;
    }

    /** True when the number is provisional — see {@see TEMPORARY_NUMBER_NOTE}. */
    public function hasTemporaryNumber(): bool
    {
        return stripos((string) $this->notes, self::TEMPORARY_NUMBER_NOTE) === 0;
    }

    /* ------------------------------------------------------------------ relations */

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_code', 'code');
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_code', 'code');
    }

    /** @return BelongsTo<Room, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class, 'room_id');
    }

    /** @return BelongsTo<ImportRow, $this> */
    public function importRow(): BelongsTo
    {
        return $this->belongsTo(ImportRow::class, 'import_row_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return HasMany<MutationLog, $this> */
    public function mutationLogs(): HasMany
    {
        return $this->hasMany(MutationLog::class, 'asset_id');
    }

    /**
     * Foto Aset — 0..3 photos, ordered by slot. Kept when the asset is
     * soft-deleted or written off (they only become visible again together
     * with the asset, through AssetPolicy::viewDetail).
     *
     * @return HasMany<AssetPhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(AssetPhoto::class, 'asset_id')->orderBy('slot');
    }

    /**
     * The subcategory this asset belongs to.
     *
     * NOT a `belongsTo` relation: the DB FK is composite
     * `(category_code, subcategory_code) -> subcategories(category_code, code)` and
     * `subcategory_code` alone is not unique across categories (schema_design.md §3.2).
     * This accessor resolves the exact subcategory; it is cached per instance but is
     * NOT eager-loadable (`with('subcategory')` will not work). For a collection, use
     * {@see self::loadSubcategoriesFor()} to bulk-resolve without N+1.
     * Property access works: `$asset->subcategory`.
     *
     * @return Attribute<?Subcategory, never>
     */
    protected function subcategory(): Attribute
    {
        return Attribute::get(function (): ?Subcategory {
            // if a caller bulk-resolved it, reuse that (see loadSubcategoriesFor)
            if ($this->relationLoaded('subcategoryRef')) {
                return $this->getRelation('subcategoryRef');
            }

            return Subcategory::query()
                ->where('category_code', $this->category_code)
                ->where('code', $this->subcategory_code)
                ->first();
        })->shouldCache();
    }

    /**
     * Bulk-resolve the composite subcategory for a collection of assets so that
     * `$asset->subcategory` costs no extra query per asset (Tahap 5.3 §24).
     *
     * `subcategories` is a tiny master table, so all of it is loaded in one query and
     * indexed by the natural key. Each asset gets a `subcategoryRef` relation slot.
     *
     * @param  Collection<int, self>  $assets
     */
    public static function loadSubcategoriesFor(Collection $assets): void
    {
        if ($assets->isEmpty()) {
            return;
        }

        $subcategories = Subcategory::query()
            ->get()
            ->keyBy(fn (Subcategory $s): string => $s->category_code.'|'.$s->code);

        $assets->each(function (self $asset) use ($subcategories): void {
            $asset->setRelation(
                'subcategoryRef',
                $subcategories->get($asset->category_code.'|'.$asset->subcategory_code)
            );
        });
    }
}
