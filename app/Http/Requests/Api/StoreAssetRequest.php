<?php

namespace App\Http\Requests\Api;

use App\Enums\AssetCondition;
use App\Enums\AssetSource;
use App\Enums\NumberingMethod;
use App\Rules\SubcategoryInCategory;
use App\Support\LabelFontGlyphs;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * `POST /api/assets` (Tahap 5.4 §16–§18, §25).
 *
 * The client never sends `sequence_no` or `asset_code` — both are `prohibited`
 * (explicit rejection, not silent drop). The server allocates the sequence and the
 * database generates `asset_code`.
 *
 * Metode penomoran: `numbering_method` is optional and defaults to `automatic`.
 * `manual` requires `manual_code` — trimmed, at most 40 characters (Unicode code
 * points), valid UTF-8 without control / format / line- or paragraph-separator
 * characters ({@see self::MANUAL_CODE_FORBIDDEN_PATTERN}), made only of characters
 * the label font can print ({@see LabelFontGlyphs}), and not already used as
 * ANY asset's `asset_code` (automatic or manual, soft-deleted included; compared
 * through the column collation — see docs/api_convention.md §21 for exactly what
 * that collation treats as equal).
 * `manual_code` is prohibited for automatic numbering. The unique rule is the
 * friendly check; `uq_assets_asset_code` stays the authority under a race
 * (AssetWriteService turns that into the same 422).
 */
class StoreAssetRequest extends FormRequest
{
    public const MANUAL_CODE_MAX = 40;

    /**
     * Characters never allowed anywhere in a manual number (audit F-10): they are
     * invisible or change how the text is displayed, so the number could look
     * different from what is stored and printed —
     *  - Cc: C0 controls (tab, newline, …), DEL and the C1 controls U+0080–009F;
     *  - Cf: format characters — bidi controls (U+202A–202E, U+2066–2069, LRM/RLM,
     *    ALM), zero-width space/joiners (U+200B–200D), word joiner U+2060, BOM
     *    U+FEFF, soft hyphen U+00AD, …;
     *  - Zl / Zp: line separator U+2028 and paragraph separator U+2029.
     * The form (resources/js/lib/numberingMethods.js) uses the identical class.
     */
    public const MANUAL_CODE_FORBIDDEN_PATTERN = '/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u';

    private const MANUAL_CODE_FORBIDDEN_MESSAGE = 'Nomor aset manual tidak boleh berisi karakter kontrol atau karakter tak terlihat (mis. baris baru, tab, penanda arah teks, spasi lebar-nol).';

    public function authorize(): bool
    {
        return true; // route middleware: auth:sanctum + auth.active + can:assets.create
    }

    /**
     * Tahap 2 — `asset_source` is normalised (trim, whitespace, case, value or
     * label) to its stored slug before the enum rule runs; unrecognised input is
     * left as-is and rejected by that rule.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('asset_source')) {
            $this->merge(['asset_source' => AssetSource::canonicalOrOriginal($this->input('asset_source'))]);
        }

        if ($this->input('numbering_method') === null) {
            $this->merge(['numbering_method' => NumberingMethod::Automatic->value]);
        }

        $this->merge(self::trimmedManualCode($this));
    }

    /**
     * `manual_code` trimmed; an all-blank value becomes null (then "required").
     * Str::trim() — the same Unicode whitespace + invisible characters the global
     * TrimStrings middleware strips (and the form mirrors), applied here explicitly
     * so the rule never depends on middleware configuration.
     *
     * @return array<string, mixed>
     */
    public static function trimmedManualCode(FormRequest $request): array
    {
        if (! $request->has('manual_code') || ! is_string($request->input('manual_code'))) {
            return [];
        }

        $trimmed = Str::trim($request->input('manual_code'));

        return ['manual_code' => $trimmed === '' ? null : $trimmed];
    }

    /**
     * Rules for a manual number; `$ignoreAssetId` excludes the asset being edited.
     *
     * @return list<mixed>
     */
    public static function manualCodeRules(?int $ignoreAssetId = null): array
    {
        $unique = Rule::unique('assets', 'asset_code');
        if ($ignoreAssetId !== null) {
            $unique->ignore($ignoreAssetId);
        }

        // order = the form's (numberingMethods.js manualCodeError): characters first,
        // then length; `max` counts code points (mb_strlen) — the form counts the same way
        return ['string', self::printableTextRule(), 'max:'.self::MANUAL_CODE_MAX, $unique];
    }

    /**
     * Two checks, in this order, one message each:
     *  1. valid UTF-8 and none of {@see self::MANUAL_CODE_FORBIDDEN_PATTERN} (a
     *     closure, not `not_regex`, because preg_match() returns false on malformed
     *     UTF-8 and `not_regex` would then let the value through);
     *  2. every character printable on the label (audit F-06): it has a glyph in
     *     the label font file dompdf uses — the generated list
     *     resources/data/label-font-glyphs.json, see {@see LabelFontGlyphs}. The
     *     message names the unsupported characters.
     */
    private static function printableTextRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return; // the `string` rule reports it
            }

            if (! mb_check_encoding($value, 'UTF-8') || preg_match(self::MANUAL_CODE_FORBIDDEN_PATTERN, $value) !== 0) {
                $fail(self::MANUAL_CODE_FORBIDDEN_MESSAGE);

                return;
            }

            $unsupported = LabelFontGlyphs::unsupportedCharacters($value);
            if ($unsupported !== []) {
                $fail(LabelFontGlyphs::message($unsupported));
            }
        };
    }

    /** @return array<string, string> */
    public static function manualCodeMessages(): array
    {
        return [
            'manual_code.required' => 'Nomor aset manual wajib diisi.',
            'manual_code.required_if' => 'Nomor aset manual wajib diisi.',
            'manual_code.max' => 'Nomor aset manual maksimal '.self::MANUAL_CODE_MAX.' karakter.',
            'manual_code.unique' => 'Nomor aset ini sudah digunakan oleh aset lain (termasuk aset di Trash).',
            'manual_code.prohibited_unless' => 'Nomor aset manual hanya diisi bila metode penomoran Manual.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxYear = (int) date('Y') + 1;

        return [
            // server-controlled — never accepted from the client
            'sequence_no' => ['prohibited'],
            'asset_code' => ['prohibited'],

            'numbering_method' => ['required', Rule::enum(NumberingMethod::class)],
            'manual_code' => [
                'nullable',
                'prohibited_unless:numbering_method,'.NumberingMethod::Manual->value,
                'required_if:numbering_method,'.NumberingMethod::Manual->value,
                ...self::manualCodeRules(),
            ],

            'location_code' => ['required', 'string', Rule::exists('locations', 'code')->where('is_active', true)],
            'category_code' => ['required', 'string', Rule::exists('categories', 'code')->where('is_active', true)],
            'subcategory_code' => ['required', 'string', new SubcategoryInCategory($this->input('category_code'))],

            'asset_year' => ['required', 'integer', "between:1980,{$maxYear}"],

            'room_id' => [
                'nullable', 'integer',
                Rule::exists('rooms', 'id')
                    ->where('is_active', true)
                    ->where('location_code', $this->input('location_code')),
            ],

            'condition' => ['nullable', Rule::enum(AssetCondition::class)],

            'is_written_off' => ['sometimes', 'boolean'],
            'written_off_on' => ['nullable', 'date', 'before_or_equal:today', 'required_if:is_written_off,true,1'],
            'written_off_note' => ['nullable', 'string', 'max:255'],

            'quantity' => ['sometimes', 'integer', 'in:1'],

            'brand_model' => ['nullable', 'string', 'max:150'],
            'serial_no' => ['nullable', 'string', 'max:150'],
            'material' => ['nullable', 'string', 'max:80'],
            'purchase_date' => ['nullable', 'date'],
            'funding_source' => ['nullable', 'string', 'max:80'],
            // Tahap 2 — an explicit choice is required on create (no silent
            // default; "belum_diberi_keterangan" is a valid explicit choice).
            'asset_source' => ['required', Rule::enum(AssetSource::class)],
            'detail_type' => ['nullable', 'string', 'max:100'],
            'capacity_note' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'quantity.in' => 'Quantity harus selalu 1 (tidak ada grouped asset).',
            'sequence_no.prohibited' => 'sequence_no ditentukan oleh server, bukan client.',
            'asset_code.prohibited' => 'asset_code dihasilkan oleh database, bukan client.',
            'asset_source.required' => 'Pilih sumber aset.',
            'numbering_method.required' => 'Pilih metode penomoran.',
            'numbering_method.enum' => 'Metode penomoran tidak dikenal.',
            ...self::manualCodeMessages(),
        ];
    }
}
