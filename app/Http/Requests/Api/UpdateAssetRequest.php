<?php

namespace App\Http\Requests\Api;

use App\Enums\AssetCondition;
use App\Enums\AssetSource;
use App\Enums\NumberingMethod;
use App\Models\Asset;
use App\Rules\SubcategoryInCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * `PUT|PATCH /api/assets/{asset}` (Tahap 5.4 §19).
 *
 * Partial update semantics (PATCH-style) for both verbs. `sequence_no` and
 * `asset_code` can never change. Written-off status changes go through the
 * dedicated `write-off` / `unwrite-off` endpoints, so those fields are `prohibited`
 * here (§8, §24).
 *
 * `prepareForValidation()` backfills the placement keys from the current asset so
 * the composite-subcategory and room↔location rules always see a complete picture.
 *
 * Metode penomoran: `numbering_method` can never change (prohibited). A manual
 * asset may correct `manual_code` (same rules as create, uniqueness ignoring the
 * asset itself but still counting every other asset, soft-deleted included); an
 * automatic asset may not send `manual_code` at all.
 */
class UpdateAssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route middleware: auth:sanctum + auth.active + can:assets.edit
    }

    protected function prepareForValidation(): void
    {
        $asset = $this->route('asset');
        if (! $asset instanceof Asset) {
            return;
        }

        $backfill = [];
        foreach (['location_code', 'category_code', 'subcategory_code'] as $key) {
            if (! $this->has($key)) {
                $backfill[$key] = $asset->{$key};
            }
        }
        if (! $this->has('room_id')) {
            $backfill['room_id'] = $asset->room_id;
        }
        // Tahap 2 — normalised like StoreAssetRequest; never backfilled, so an
        // omitted `asset_source` leaves the stored value untouched.
        if ($this->has('asset_source')) {
            $backfill['asset_source'] = AssetSource::canonicalOrOriginal($this->input('asset_source'));
        }

        $this->merge([...$backfill, ...StoreAssetRequest::trimmedManualCode($this)]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxYear = (int) date('Y') + 1;

        return [
            'sequence_no' => ['prohibited'],
            'asset_code' => ['prohibited'],
            'is_written_off' => ['prohibited'],
            'written_off_on' => ['prohibited'],
            'written_off_note' => ['prohibited'],

            'numbering_method' => ['prohibited'],
            'manual_code' => $this->isManualAsset()
                ? ['sometimes', 'required', ...StoreAssetRequest::manualCodeRules($this->route('asset')->id)]
                : ['prohibited'],

            'location_code' => ['required', 'string', Rule::exists('locations', 'code')->where('is_active', true)],
            'category_code' => ['required', 'string', Rule::exists('categories', 'code')->where('is_active', true)],
            'subcategory_code' => ['required', 'string', new SubcategoryInCategory($this->input('category_code'))],

            'asset_year' => ['sometimes', 'integer', "between:1980,{$maxYear}"],

            'room_id' => [
                'nullable', 'integer',
                Rule::exists('rooms', 'id')
                    ->where('is_active', true)
                    ->where('location_code', $this->input('location_code')),
            ],

            'condition' => ['sometimes', 'nullable', Rule::enum(AssetCondition::class)],

            'quantity' => ['sometimes', 'integer', 'in:1'],

            'brand_model' => ['sometimes', 'nullable', 'string', 'max:150'],
            'serial_no' => ['sometimes', 'nullable', 'string', 'max:150'],
            'material' => ['sometimes', 'nullable', 'string', 'max:80'],
            'purchase_date' => ['sometimes', 'nullable', 'date'],
            'funding_source' => ['sometimes', 'nullable', 'string', 'max:80'],
            // Tahap 2 — optional on update, but never clearable to NULL.
            'asset_source' => ['sometimes', 'required', Rule::enum(AssetSource::class)],
            'detail_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'capacity_note' => ['sometimes', 'nullable', 'string', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string'],

            // optional free-text attached to the mutation log when a relocation happens
            'mutation_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.in' => 'Quantity harus selalu 1 (tidak ada grouped asset).',
            'is_written_off.prohibited' => 'Gunakan endpoint write-off / unwrite-off untuk mengubah status penghapusan.',
            'written_off_on.prohibited' => 'Gunakan endpoint write-off / unwrite-off untuk mengubah status penghapusan.',
            'written_off_note.prohibited' => 'Gunakan endpoint write-off / unwrite-off untuk mengubah status penghapusan.',
            'asset_source.required' => 'Sumber aset tidak boleh dikosongkan.',
            'numbering_method.prohibited' => 'Metode penomoran tidak dapat diubah setelah aset dibuat.',
            ...StoreAssetRequest::manualCodeMessages(),
            'manual_code.prohibited' => 'Aset ini memakai penomoran otomatis; nomornya tidak dapat diisi manual.',
        ];
    }

    private function isManualAsset(): bool
    {
        $asset = $this->route('asset');

        return $asset instanceof Asset && $asset->numbering_method === NumberingMethod::Manual;
    }
}
