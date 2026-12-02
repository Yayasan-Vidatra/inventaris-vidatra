import labelFontGlyphs from '../../data/label-font-glyphs.json';

/**
 * Metode penomoran aset — mirrors App\Enums\NumberingMethod. Independent of the
 * asset's source (Sumber): every source may use either method.
 *
 *  - automatic: "Otomatis (Yayasan)" — the server generates the number from the
 *    classification (lokasi.kategori.subkategori.urut.tahun).
 *  - manual: the user types the number (max 40 characters, unique across every
 *    asset incl. Trash, case- and accent-insensitive). One asset at a time, never a batch.
 *
 * The method is fixed once the asset is created.
 */
export const NUMBERING_AUTOMATIC = 'automatic';
export const NUMBERING_MANUAL = 'manual';

/** Same limit as StoreAssetRequest::MANUAL_CODE_MAX. */
export const MANUAL_CODE_MAX = 40;

/*
 * Manual number rules, kept identical to the server (StoreAssetRequest) so the
 * form never accepts what the API rejects, or the reverse (audit F-10/F-12):
 *
 *  - trim: the same characters Laravel's Str::trim() / TrimStrings middleware
 *    strip at either end — Unicode whitespace (PCRE `\s` with UCP, incl. U+0085)
 *    plus Str::INVISIBLE_CHARACTERS, copied verbatim;
 *  - length: Unicode code points, like PHP's mb_strlen() behind `max:40` — NOT
 *    String.length (UTF-16 units, which counts an emoji as 2);
 *  - forbidden anywhere: control characters (Cc: C0, DEL, C1), format characters
 *    (Cf: bidi controls such as U+202A–202E / U+2066–2069, zero-width characters
 *    U+200B–200D, U+2060, BOM, soft hyphen), line separator (Zl, U+2028) and
 *    paragraph separator (Zp, U+2029) — StoreAssetRequest::MANUAL_CODE_FORBIDDEN_PATTERN;
 *  - printable on the label (audit F-06): every character must be in
 *    resources/data/label-font-glyphs.json — the list App\Support\LabelFontGlyphs
 *    generates from the label font file dompdf uses (DejaVu Sans Mono Bold). The
 *    server reads the SAME file, so both sides accept exactly the same characters
 *    and produce the same message;
 *  - order of checks (first failure wins, as on the server): required →
 *    forbidden → unsupported for printing → length.
 */
const EDGE_CHARS =
  '\\s\\u0085\\u0000\\u000B\\u0009\\u0020\\u00A0\\u00AD\\u034F\\u061C\\u115F\\u1160\\u17B4\\u17B5\\u180E' +
  '\\u2000-\\u200F\\u202F\\u205F\\u2060-\\u2065\\u206A-\\u206F\\u3000\\u2800\\u3164\\uFEFF\\uFFA0' +
  '\\u{1D159}\\u{1D173}-\\u{1D17A}\\u{E0020}';
const EDGE_PATTERN = new RegExp(`^[${EDGE_CHARS}]+|[${EDGE_CHARS}]+$`, 'gu');

export const MANUAL_CODE_FORBIDDEN = /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u;

/** Sorted, inclusive [first, last] code point ranges the label can print. */
const LABEL_GLYPH_RANGES = labelFontGlyphs.ranges;

/** At most this many distinct unsupported characters are named (LabelFontGlyphs::MESSAGE_MAX_CHARACTERS). */
const UNSUPPORTED_MAX_NAMED = 5;

function printableOnLabel(codePoint) {
  let low = 0;
  let high = LABEL_GLYPH_RANGES.length - 1;
  while (low <= high) {
    const mid = (low + high) >> 1;
    const [first, last] = LABEL_GLYPH_RANGES[mid];
    if (codePoint < first) high = mid - 1;
    else if (codePoint > last) low = mid + 1;
    else return true;
  }
  return false;
}

/** Distinct characters that cannot be printed on a label, in order of first appearance. */
export function unsupportedLabelCharacters(value) {
  const seen = new Set();
  for (const char of String(value ?? '')) {
    if (!seen.has(char) && !printableOnLabel(char.codePointAt(0))) seen.add(char);
  }
  return [...seen];
}

/** Same text as LabelFontGlyphs::message(). */
function unsupportedLabelMessage(chars) {
  const named = chars
    .slice(0, UNSUPPORTED_MAX_NAMED)
    .map((c) => `"${c}" (U+${c.codePointAt(0).toString(16).toUpperCase().padStart(4, '0')})`);
  const more = chars.length > UNSUPPORTED_MAX_NAMED ? ', …' : '';
  return `Karakter berikut tidak didukung untuk pencetakan label (font label tidak memiliki hurufnya): ${named.join(', ')}${more}. Gunakan huruf Latin, angka, spasi, atau tanda baca yang dapat dicetak.`;
}

/** The manual number exactly as the server will store it (trimmed like Str::trim()). */
export function normalizeManualCode(value) {
  return String(value ?? '').replace(EDGE_PATTERN, '');
}

/** Length in Unicode code points — the same count as the server's `max:40` (mb_strlen). */
export function manualCodeLength(value) {
  return [...normalizeManualCode(value)].length;
}

/**
 * The first problem with a manual number, or null. `requireValue: false` skips the
 * "required" message (for live feedback while the field is still empty).
 */
export function manualCodeError(value, { requireValue = true } = {}) {
  const code = normalizeManualCode(value);
  if (!code) return requireValue ? 'Nomor aset manual wajib diisi.' : null;
  if (MANUAL_CODE_FORBIDDEN.test(code)) {
    return 'Nomor aset manual tidak boleh berisi karakter kontrol atau karakter tak terlihat (mis. baris baru, tab, penanda arah teks, spasi lebar-nol).';
  }
  const unsupported = unsupportedLabelCharacters(code);
  if (unsupported.length > 0) return unsupportedLabelMessage(unsupported);
  const length = manualCodeLength(code);
  if (length > MANUAL_CODE_MAX) {
    return `Nomor aset manual maksimal ${MANUAL_CODE_MAX} karakter (saat ini ${length}). Tidak ada yang dipotong otomatis — periksa dan perpendek nomornya.`;
  }
  return null;
}

export const NUMBERING_METHODS = [
  {
    value: NUMBERING_AUTOMATIC,
    label: 'Otomatis (Yayasan)',
    hint: 'Nomor dibuat sistem dari lokasi, kategori, subkategori, nomor urut, dan tahun.',
  },
  {
    value: NUMBERING_MANUAL,
    label: 'Manual',
    hint: 'Isi sendiri nomor aset (mis. nomor dari pihak pemberi). Hanya untuk 1 unit.',
  },
];

export function numberingMethodLabel(value) {
  return NUMBERING_METHODS.find((m) => m.value === value)?.label ?? NUMBERING_METHODS[0].label;
}

export function isManualNumbering(asset) {
  return asset?.numbering_method === NUMBERING_MANUAL;
}
