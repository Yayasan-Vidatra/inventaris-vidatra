import { useEffect, useMemo, useRef, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';

import { useAuth } from '../auth/AuthContext';
import PrintLabelMenu from '../components/PrintLabelMenu';
import { api, ApiError } from '../lib/api';
import {
  CONDITION_CHOICES,
  CenteredState,
  Field,
  FormSkeleton,
  FullWidth,
  MAX_LEN,
  MAX_YEAR,
  Section,
  SelectInput,
  TextInput,
  controlClass,
  trimOrNull,
} from '../lib/assetFields';
import { ASSET_SOURCES, FUNDING_NOTE_HINT } from '../lib/assetSources';
import { printBatchLabels } from '../lib/labels';
import {
  MANUAL_CODE_MAX,
  NUMBERING_AUTOMATIC,
  NUMBERING_MANUAL,
  NUMBERING_METHODS,
  manualCodeError,
  manualCodeLength,
  normalizeManualCode,
  numberingMethodLabel,
} from '../lib/numberingMethods';
import { useMasterData } from '../lib/useMasterData';

/**
 * Create / Edit Asset form (Tahap 5.8.3) — one component, two modes.
 *
 *   create, 1 unit     →  POST /api/assets                  →  /inventory/:newId
 *   create, 2–99 units →  POST /api/assets/batch {…, count} →  result view on this page
 *   edit               →  PUT  /api/assets/:assetId         →  /inventory/:assetId
 *
 * Create mode has a "Jumlah Unit" (1–99, default 1) — the old separate Tambah
 * Banyak Aset page (`/inventory/batch`) now redirects here. More than one unit
 * creates that many SEPARATE asset rows (each `quantity = 1`, each with its own
 * consecutive server-generated number) in one all-or-nothing transaction; the
 * first submit only opens a confirmation step whose button stays disabled until
 * an explicit consent checkbox is ticked. Edit mode has no unit count.
 *
 * The frontend NEVER computes `sequence_no` / `asset_code` — the backend
 * (`AssetNumberGenerator`) is authoritative. On edit, `asset_code`, `sequence_no`
 * and `asset_year` are read-only. Master data comes only from the Tahap 5.3
 * endpoints; category→subcategory and location→room dependencies are enforced in the
 * UI *and* re-validated by the backend. Room/location mutation logging is entirely a
 * backend concern — this form just submits.
 *
 * Metode penomoran (create only): "Otomatis (Yayasan)" (default — the flow above)
 * or "Manual" — the user types the number ("Nomor Aset Manual", required, max 40
 * characters); Jumlah Unit is locked to 1 (never a batch) and no generator runs.
 * Switching back to Otomatis clears the typed number. On edit the method is shown
 * read-only; a manual asset's number may be corrected (duplicates → 422 on
 * `manual_code`, shown under the field).
 */

const EMPTY_FORM = {
  location_code: '',
  room_id: '',
  category_code: '',
  subcategory_code: '',
  asset_year: '',
  condition: '',
  brand_model: '',
  detail_type: '',
  serial_no: '',
  material: '',
  capacity_note: '',
  purchase_date: '',
  funding_source: '',
  // Tahap 2 — never pre-selected on create: the user must choose explicitly
  asset_source: '',
  notes: '',
  mutation_note: '',
  numbering_method: NUMBERING_AUTOMATIC,
  manual_code: '',
};

/** Jumlah Unit upper bound — same as the backend's BatchStoreAssetRequest::MAX_COUNT. */
const MAX_UNITS = 99;

/* ------------------------------------------------------------------ page */

export default function AssetForm({ mode }) {
  const isEdit = mode === 'edit';
  const { assetId } = useParams();
  const navigate = useNavigate();
  const location = useLocation();
  const { canWriteInventory, canPrintLabels, refreshUser } = useAuth();
  const md = useMasterData();
  const { ensureRooms, ensureSubcategories } = md;

  const fromQuery = typeof location.state?.from === 'string' ? location.state.from : '';
  const listTo = fromQuery ? `/inventory?${fromQuery}` : '/inventory';
  const detailTo = isEdit ? `/inventory/${assetId}` : '/inventory';
  const cancelTo = isEdit ? detailTo : listTo;

  const [form, setForm] = useState(EMPTY_FORM);
  const [original, setOriginal] = useState(null); // the loaded asset (edit)
  const [phase, setPhase] = useState(isEdit ? 'loading' : 'ready'); // loading|ready|notfound|error
  const [fieldErrors, setFieldErrors] = useState({});
  const [generalError, setGeneralError] = useState('');
  const [submitting, setSubmitting] = useState(false);
  // create mode only
  const [unitCount, setUnitCount] = useState('1');
  const [confirming, setConfirming] = useState(false); // batch confirmation step is open
  // explicit consent checkbox inside the confirmation step — the confirm button
  // stays disabled until it is ticked, so a fast double-click on "Simpan N Aset"
  // (whose second click lands on the confirm button) cannot create the batch
  const [acknowledged, setAcknowledged] = useState(false);
  const [batchResult, setBatchResult] = useState(null);
  const [labelBusy, setLabelBusy] = useState(false);
  const [labelError, setLabelError] = useState('');

  const dirtyRef = useRef(false);
  const submittingRef = useRef(false);
  /** Every path that closes the confirmation step also withdraws the consent. */
  const closeConfirm = () => {
    setConfirming(false);
    setAcknowledged(false);
  };
  const markDirty = () => {
    dirtyRef.current = true;
    // any change after the confirmation step opened makes its summary stale
    closeConfirm();
  };

  /* ---- guard: browser refresh / close with unsaved changes ---- */
  useEffect(() => {
    const handler = (e) => {
      if (dirtyRef.current && !submittingRef.current) {
        e.preventDefault();
        e.returnValue = '';
      }
    };
    window.addEventListener('beforeunload', handler);
    return () => window.removeEventListener('beforeunload', handler);
  }, []);

  /* ---- edit: load the asset ---- */
  useEffect(() => {
    if (!isEdit || !canWriteInventory) return undefined;
    let alive = true;
    setPhase('loading');

    api
      .get(`/api/assets/${encodeURIComponent(assetId)}`)
      .then((res) => {
        if (!alive) return;
        const a = res?.data;
        if (!a) {
          setPhase('error');
          return;
        }
        setOriginal(a);
        setForm({
          ...EMPTY_FORM,
          location_code: a.location?.code ?? '',
          room_id: a.room ? String(a.room.id) : '',
          category_code: a.category?.code ?? '',
          subcategory_code: a.subcategory?.code ?? '',
          asset_year: a.asset_year != null ? String(a.asset_year) : '',
          condition: a.condition ?? '',
          brand_model: a.brand_model ?? '',
          detail_type: a.detail_type ?? '',
          serial_no: a.serial_no ?? '',
          material: a.material ?? '',
          capacity_note: a.capacity_note ?? '',
          purchase_date: a.purchase_date ?? '',
          funding_source: a.funding_source ?? '',
          asset_source: a.asset_source ?? '',
          notes: a.notes ?? '',
          numbering_method: a.numbering_method ?? NUMBERING_AUTOMATIC,
          manual_code: a.manual_code ?? '',
        });
        dirtyRef.current = false;
        setPhase('ready');
      })
      .catch((e) => {
        if (!alive) return;
        if (e instanceof ApiError && e.status === 401) {
          refreshUser();
          return;
        }
        if (e instanceof ApiError && e.status === 404) setPhase('notfound');
        else if (e instanceof ApiError && e.status === 403) setPhase('forbidden');
        else setPhase('error');
      });

    return () => {
      alive = false;
    };
  }, [isEdit, canWriteInventory, assetId, refreshUser]);

  /* ---- dependent master data ---- */
  useEffect(() => {
    if (form.location_code) ensureRooms([form.location_code]);
  }, [form.location_code, ensureRooms]);

  useEffect(() => {
    if (form.category_code) ensureSubcategories([form.category_code]);
  }, [form.category_code, ensureSubcategories]);

  /* ---- option lists (dependent, with the current value kept visible on edit) ---- */
  const locationOptions = useMemo(() => {
    const opts = md.locations.map((l) => ({ value: l.code, label: `${l.code} — ${l.name}` }));
    if (original?.location?.code && !opts.some((o) => o.value === original.location.code)) {
      opts.unshift({
        value: original.location.code,
        label: `${original.location.code} — ${original.location.name} (saat ini)`,
      });
    }
    return opts;
  }, [md.locations, original]);

  const roomOptions = useMemo(() => {
    const rooms = md.roomsByLocation[form.location_code] ?? [];
    const opts = rooms.map((r) => ({ value: String(r.id), label: r.name }));
    if (
      original?.room?.id &&
      String(original.room.id) === form.room_id &&
      form.location_code === original.location?.code &&
      !opts.some((o) => o.value === form.room_id)
    ) {
      opts.unshift({ value: String(original.room.id), label: `${original.room.name} (saat ini)` });
    }
    return opts;
  }, [md.roomsByLocation, form.location_code, form.room_id, original]);

  const categoryOptions = useMemo(() => {
    const opts = md.categories.map((c) => ({ value: c.code, label: `${c.code} — ${c.name}` }));
    if (original?.category?.code && !opts.some((o) => o.value === original.category.code)) {
      opts.unshift({
        value: original.category.code,
        label: `${original.category.code} — ${original.category.name} (saat ini)`,
      });
    }
    return opts;
  }, [md.categories, original]);

  const subcategoryOptions = useMemo(() => {
    const subs = md.subcategoriesByCategory[form.category_code] ?? [];
    const opts = subs.map((s) => ({ value: s.code, label: `${s.code} — ${s.name}` }));
    if (
      original?.subcategory?.code &&
      original.subcategory.code === form.subcategory_code &&
      form.category_code === original.category?.code &&
      !opts.some((o) => o.value === form.subcategory_code)
    ) {
      opts.unshift({
        value: original.subcategory.code,
        label: `${original.subcategory.code} — ${original.subcategory.name} (saat ini)`,
      });
    }
    return opts;
  }, [md.subcategoriesByCategory, form.category_code, form.subcategory_code, original]);

  const roomsLoading = Boolean(form.location_code) && !(form.location_code in md.roomsByLocation);
  const subsLoading = Boolean(form.category_code) && !(form.category_code in md.subcategoriesByCategory);

  const assetName = useMemo(() => {
    const s = (md.subcategoriesByCategory[form.category_code] ?? []).find(
      (x) => x.code === form.subcategory_code,
    );
    return s?.name ?? original?.subcategory?.name ?? '';
  }, [md.subcategoriesByCategory, form.category_code, form.subcategory_code, original]);

  const placementChanged =
    isEdit &&
    original &&
    (form.location_code !== original.location?.code ||
      String(form.room_id || '') !== String(original.room?.id || ''));

  /* ---- field setters (dependent resets happen here, not in an effect) ---- */
  const set = (key) => (value) => {
    markDirty();
    setForm((f) => ({ ...f, [key]: value }));
    setFieldErrors((e) => (e[key] ? { ...e, [key]: undefined } : e));
  };
  const setLocation = (value) => {
    markDirty();
    setForm((f) => ({ ...f, location_code: value, room_id: '' }));
    setFieldErrors((e) => ({ ...e, location_code: undefined, room_id: undefined }));
  };
  const setCategory = (value) => {
    markDirty();
    setForm((f) => ({ ...f, category_code: value, subcategory_code: '' }));
    setFieldErrors((e) => ({ ...e, category_code: undefined, subcategory_code: undefined }));
  };

  const setUnits = (value) => {
    markDirty();
    setUnitCount(value);
    setFieldErrors((e) => (e.count ? { ...e, count: undefined } : e));
  };

  // create only — the method is read-only on edit
  const setNumberingMethod = (value) => {
    markDirty();
    setForm((f) => ({
      ...f,
      numbering_method: value,
      // back to Otomatis: the typed number is discarded
      manual_code: value === NUMBERING_MANUAL ? f.manual_code : '',
    }));
    // manual numbering is always exactly one asset
    if (value === NUMBERING_MANUAL) setUnitCount('1');
    setFieldErrors((e) => ({ ...e, numbering_method: undefined, manual_code: undefined, count: undefined }));
  };

  const isManual = form.numbering_method === NUMBERING_MANUAL;
  // Audit F-09 — no maxLength on the input (a browser would silently cut a pasted
  // 45-character number to 40); the full text stays visible, with a live counter
  // and a live error once it is too long or holds a forbidden character.
  const manualCodeCount = isManual ? manualCodeLength(form.manual_code) : 0;
  const manualCodeLiveError = isManual ? manualCodeError(form.manual_code, { requireValue: false }) : null;
  const unitNum = Number(unitCount);
  const unitValid = Number.isInteger(unitNum) && unitNum >= 1 && unitNum <= MAX_UNITS;
  const isBatch = !isEdit && !isManual && unitValid && unitNum > 1;
  const locationLabel = locationOptions.find((o) => o.value === form.location_code)?.label ?? '';
  const roomLabel = form.room_id
    ? (roomOptions.find((o) => o.value === form.room_id)?.label ?? '')
    : 'Belum dipetakan';

  /* ---- validate + submit ---- */
  const validate = () => {
    const e = {};
    if (!isEdit) {
      if (unitCount === '' || unitCount == null) e.count = 'Jumlah unit wajib diisi.';
      else if (!Number.isInteger(unitNum)) e.count = 'Jumlah unit harus bilangan bulat.';
      else if (unitNum < 1) e.count = 'Jumlah unit minimal 1.';
      else if (unitNum > MAX_UNITS) e.count = `Jumlah unit maksimal ${MAX_UNITS}.`;
      else if (isManual && unitNum !== 1) e.count = 'Penomoran manual hanya untuk 1 unit.';
    }
    if (isManual) {
      // same trim / code-point length / forbidden characters as the server (numberingMethods.js)
      const codeError = manualCodeError(form.manual_code);
      if (codeError) e.manual_code = codeError;
    }
    if (!form.location_code) e.location_code = 'Lokasi wajib dipilih.';
    if (!form.category_code) e.category_code = 'Kategori wajib dipilih.';
    if (!form.subcategory_code) e.subcategory_code = 'Subkategori wajib dipilih.';
    if (!form.asset_source) e.asset_source = 'Sumber aset wajib dipilih.';
    if (!isEdit) {
      if (!form.asset_year) e.asset_year = 'Tahun aset wajib diisi.';
      else {
        const y = Number(form.asset_year);
        if (!Number.isInteger(y) || y < 1980 || y > MAX_YEAR)
          e.asset_year = `Tahun harus antara 1980 dan ${MAX_YEAR}.`;
      }
    }
    for (const [k, max] of Object.entries(MAX_LEN)) {
      if (form[k] && form[k].trim().length > max) e[k] = `Maksimal ${max} karakter.`;
    }
    if (form.purchase_date && Number.isNaN(new Date(form.purchase_date).getTime()))
      e.purchase_date = 'Tanggal tidak valid.';
    return e;
  };

  const buildPayload = () => {
    const p = {
      location_code: form.location_code,
      category_code: form.category_code,
      subcategory_code: form.subcategory_code,
      room_id: form.room_id === '' ? null : Number(form.room_id),
      condition: form.condition === '' ? null : form.condition,
      brand_model: trimOrNull(form.brand_model),
      detail_type: trimOrNull(form.detail_type),
      serial_no: trimOrNull(form.serial_no),
      material: trimOrNull(form.material),
      capacity_note: trimOrNull(form.capacity_note),
      purchase_date: trimOrNull(form.purchase_date),
      funding_source: trimOrNull(form.funding_source),
      notes: trimOrNull(form.notes),
    };
    if (!isEdit) p.asset_year = Number(form.asset_year);
    // Metode penomoran — sent on create only (immutable afterwards). A manual
    // asset's number is sent on edit only when it actually changed.
    if (!isEdit) {
      p.numbering_method = form.numbering_method;
      if (isManual) p.manual_code = normalizeManualCode(form.manual_code);
    } else if (isManual && normalizeManualCode(form.manual_code) !== (original?.manual_code ?? '')) {
      p.manual_code = normalizeManualCode(form.manual_code);
    }
    // Tahap 2 — create always sends the explicit choice; edit sends it only when
    // the user actually changed it, so an untouched source is never rewritten.
    if (!isEdit || form.asset_source !== (original?.asset_source ?? '')) p.asset_source = form.asset_source;
    if (isEdit && placementChanged && trimOrNull(form.mutation_note))
      p.mutation_note = form.mutation_note.trim();
    return p;
  };

  const handleSubmit = (event) => {
    event.preventDefault();
    // While the batch confirmation is open only its explicit button (which
    // calls runSubmit directly) proceeds — an Enter in some field must not.
    if (confirming) return;
    runSubmit();
  };

  const runSubmit = async () => {
    // The ref, not the `submitting` state, and checked before anything else: a
    // second click or Enter that lands before React re-renders the disabled
    // button must not start a second request (a second batch = more assets).
    if (submittingRef.current) return;

    setGeneralError('');
    const clientErrors = validate();
    if (Object.keys(clientErrors).length > 0) {
      setFieldErrors(clientErrors);
      closeConfirm();
      return;
    }
    setFieldErrors({});

    // 2–99 units: the first submit only opens the confirmation step, with
    // consent un-ticked.
    if (isBatch && !confirming) {
      setAcknowledged(false);
      setConfirming(true);
      return;
    }
    // Backstop for the disabled confirm button: no batch without the consent.
    if (isBatch && !acknowledged) return;

    submittingRef.current = true;
    setSubmitting(true);
    // a batch failure is all-or-nothing on the backend — say so
    const nothingCreated = isBatch ? ' Tidak ada aset yang dibuat.' : '';

    try {
      const payload = buildPayload();

      if (isBatch) {
        const res = await api.post('/api/assets/batch', { ...payload, count: unitNum });
        dirtyRef.current = false;
        setBatchResult({
          count: res?.count ?? res?.data?.length ?? unitNum,
          assets: (res?.data ?? []).map((a) => ({ id: a.id, asset_code: a.asset_code })),
          summary: [
            ['Lokasi', locationLabel],
            ['Ruangan', roomLabel],
            ['Kategori', categoryOptions.find((o) => o.value === form.category_code)?.label ?? ''],
            ['Subkategori', assetName || form.subcategory_code],
            ['Tahun', form.asset_year],
          ],
          // newest-first so the just-created batch shows at the top of the list
          filterLink: `/inventory?${new URLSearchParams([
            ['category_code[]', form.category_code],
            ['subcategory_code[]', `${form.category_code}.${form.subcategory_code}`],
            ['sort', 'created_at'],
            ['direction', 'desc'],
          ]).toString()}`,
        });
        closeConfirm();
        setSubmitting(false);
        // submittingRef stays true until "Tambah aset lain" resets the form
        return;
      }

      const res = isEdit
        ? await api.put(`/api/assets/${encodeURIComponent(assetId)}`, payload)
        : await api.post('/api/assets', payload);

      dirtyRef.current = false;
      const id = isEdit ? assetId : res?.data?.id;
      navigate(`/inventory/${id}`, {
        replace: true,
        state: { from: fromQuery, [isEdit ? 'updated' : 'created']: true },
      });
    } catch (e) {
      submittingRef.current = false;
      setSubmitting(false);
      closeConfirm();
      if (e instanceof ApiError) {
        if (e.status === 401) {
          refreshUser();
          return;
        }
        if (e.status === 403) {
          setGeneralError(`Anda tidak memiliki izin untuk menyimpan aset.${nothingCreated}`);
          return;
        }
        if (e.status === 404) {
          setGeneralError('Aset tidak ditemukan. Mungkin sudah dihapus.');
          return;
        }
        if (e.status === 422 && e.errors) {
          const mapped = {};
          for (const [key, msgs] of Object.entries(e.errors)) {
            mapped[key.split('.')[0]] = Array.isArray(msgs) ? msgs[0] : String(msgs);
          }
          setFieldErrors(mapped);
          setGeneralError(`Periksa kembali isian yang ditandai.${nothingCreated}`);
          return;
        }
        setGeneralError(`${e.message || 'Gagal menyimpan aset. Coba lagi.'}${nothingCreated}`);
        return;
      }
      setGeneralError(`Terjadi kesalahan tak terduga. Coba lagi.${nothingCreated}`);
    }
  };

  const handlePrintBatchLabels = async (size, mode) => {
    if (!batchResult || labelBusy) return;
    setLabelError('');
    setLabelBusy(true);
    try {
      // exactly the assets this batch created — nothing else is sent
      await printBatchLabels(batchResult.assets, size, mode);
    } catch (e) {
      setLabelError(e?.message || 'Gagal membuat label. Coba lagi.');
    } finally {
      setLabelBusy(false);
    }
  };

  const resetForAnother = () => {
    setForm(EMPTY_FORM);
    setUnitCount('1');
    setBatchResult(null);
    closeConfirm();
    setFieldErrors({});
    setGeneralError('');
    setLabelError('');
    dirtyRef.current = false;
    submittingRef.current = false;
    setSubmitting(false);
  };

  /* ---- render gates ---- */
  if (!canWriteInventory) {
    return (
      <CenteredState
        title="Akses ditolak"
        message="Anda tidak memiliki izin untuk menambah atau mengubah aset."
        backTo={isEdit ? detailTo : '/inventory'}
        backLabel="Kembali"
      />
    );
  }
  if (phase === 'loading' || (!isEdit && !md.ready)) return <FormSkeleton />;
  if (phase === 'notfound')
    return (
      <CenteredState
        title="Aset tidak ditemukan"
        message="Aset yang ingin diubah tidak tersedia atau mungkin sudah dihapus."
        backTo="/inventory"
        backLabel="Kembali ke Inventaris"
      />
    );
  if (phase === 'forbidden')
    return (
      <CenteredState
        title="Akses ditolak"
        message="Anda tidak memiliki izin atas aset ini."
        backTo="/inventory"
        backLabel="Kembali ke Inventaris"
      />
    );
  if (phase === 'error')
    return (
      <CenteredState
        title="Gagal memuat data"
        message="Terjadi kendala saat memuat data aset. Muat ulang halaman lalu coba lagi."
        backTo={isEdit ? detailTo : '/inventory'}
        backLabel="Kembali"
      />
    );

  /* ---- batch success view (2–99 units) ---- */
  if (batchResult) {
    const { assets } = batchResult;
    const first = assets[0]?.asset_code;
    const last = assets[assets.length - 1]?.asset_code;
    return (
      <div className="mx-auto max-w-2xl space-y-5">
        <Link
          to={listTo}
          className="inline-flex items-center gap-1.5 rounded text-sm font-medium text-gray-600 hover:text-gray-900"
        >
          <span aria-hidden="true">←</span> Kembali ke Inventaris
        </Link>

        <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-5">
          <h1 className="text-base font-semibold text-emerald-900">
            {batchResult.count} aset berhasil dibuat
          </h1>
          <p className="mt-1 text-sm text-emerald-800">
            Setiap unit menjadi aset terpisah dengan nomor aset sendiri.
            {first && last && first !== last && (
              <>
                {' '}
                Nomor: <span className="font-mono">{first}</span> s.d.{' '}
                <span className="font-mono">{last}</span>.
              </>
            )}
          </p>
        </div>

        <dl className="divide-y divide-gray-100 overflow-hidden rounded-xl border border-gray-200 bg-surface">
          {batchResult.summary.map(([k, v]) => (
            <div key={k} className="grid grid-cols-1 gap-0.5 px-4 py-3 sm:grid-cols-3 sm:gap-4">
              <dt className="text-sm text-gray-500">{k}</dt>
              <dd className="text-sm text-gray-900 sm:col-span-2">{v || '—'}</dd>
            </div>
          ))}
        </dl>

        {assets.length > 0 && (
          <div className="rounded-xl border border-gray-200 bg-surface p-4">
            <p className="text-xs font-medium uppercase tracking-wide text-gray-400">
              Nomor aset yang dibuat ({assets.length})
            </p>
            {/* every code, never truncated — scrolls when long */}
            <ol className="mt-2 grid max-h-72 grid-cols-1 gap-1.5 overflow-y-auto pr-1 sm:grid-cols-2">
              {assets.map((a, i) => (
                <li
                  key={a.id}
                  className="flex items-baseline gap-2 rounded border border-gray-200 bg-gray-50 px-2 py-1 text-xs text-gray-700"
                >
                  <span className="w-6 shrink-0 text-right text-gray-400">{i + 1}.</span>
                  <Link to={`/inventory/${a.id}`} className="font-mono break-all hover:underline">
                    {a.asset_code}
                  </Link>
                </li>
              ))}
            </ol>
          </div>
        )}

        {labelError && (
          <div role="alert" className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            {labelError}
          </div>
        )}

        <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
          <button
            type="button"
            onClick={resetForAnother}
            className="rounded-lg border border-gray-300 px-4 py-2 text-center text-sm font-medium text-gray-700 hover:border-gray-400"
          >
            Tambah aset lain
          </button>
          {canPrintLabels && assets.length > 0 && (
            <PrintLabelMenu
              onSelect={handlePrintBatchLabels}
              busy={labelBusy}
              align="right"
              showModeSelector
              selectionCount={assets.length}
              label="Cetak Label Batch Ini"
              buttonClassName="w-full rounded-lg border border-gray-300 px-4 py-2 text-center text-sm font-medium text-gray-700 hover:border-gray-400 disabled:cursor-not-allowed disabled:opacity-60"
            />
          )}
          <Link
            to={batchResult.filterLink}
            className="rounded-lg bg-accent px-4 py-2 text-center text-sm font-medium text-accent-fg hover:bg-accent-hover"
          >
            Lihat di Inventaris
          </Link>
        </div>
      </div>
    );
  }

  const submitLabel = isEdit
    ? 'Simpan Perubahan'
    : isBatch
      ? confirming
        ? `Ya, Buat ${unitNum} Aset`
        : `Simpan ${unitNum} Aset`
      : 'Simpan Aset';

  return (
    <div className="mx-auto max-w-3xl space-y-5 pb-4">
      <Link
        to={cancelTo}
        className="inline-flex items-center gap-1.5 rounded text-sm font-medium text-gray-600 hover:text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-900 focus-visible:ring-offset-2"
      >
        <span aria-hidden="true">←</span> {isEdit ? 'Kembali ke detail aset' : 'Kembali ke Inventaris'}
      </Link>

      <header>
        <h1 className="text-xl font-semibold tracking-tight">
          {isEdit ? 'Edit Aset' : 'Tambah Aset'}
        </h1>
        <p className="mt-1 text-sm text-gray-500">
          {isEdit
            ? isManual
              ? 'Perbarui informasi aset. Metode penomoran dan tahun tidak dapat diubah; nomor aset manual dapat dikoreksi.'
              : 'Perbarui informasi aset. Kode aset dan tahun tidak dapat diubah.'
            : isManual
              ? 'Lengkapi informasi aset. Nomor aset diisi manual dan tidak dibuat oleh sistem.'
              : 'Lengkapi informasi aset. Kode aset dibuat otomatis oleh sistem setelah disimpan.'}
        </p>
      </header>

      {isEdit && original && (
        <div className="rounded-xl border border-gray-200 bg-gray-50 p-4">
          <p className="text-xs font-medium uppercase tracking-wide text-gray-400">Kode Aset</p>
          <p className="mt-0.5 font-mono text-base font-semibold break-all text-gray-900">
            {original.asset_code}
          </p>
          <p className="mt-1 text-xs text-gray-500">
            {isManual ? (
              <>
                Metode penomoran: {numberingMethodLabel(original.numbering_method)} · Tahun{' '}
                {original.asset_year} · Nomor tidak mengikuti klasifikasi; koreksi di kolom “Nomor
                Aset Manual” di bawah. Metode penomoran tidak dapat diubah.
              </>
            ) : (
              <>
                Metode penomoran: {numberingMethodLabel(original.numbering_method)} · Nomor urut{' '}
                {original.sequence_no} · Tahun {original.asset_year} · Kode aset mengikuti klasifikasi
                dan tidak diubah manual.
              </>
            )}
          </p>
          {/* Foto Aset is managed on the detail page only — no upload on this form. */}
          <p className="mt-2 text-xs text-gray-500">
            Foto aset dikelola di{' '}
            <Link
              to={detailTo}
              state={{ from: fromQuery }}
              className="font-medium text-gray-700 underline underline-offset-2 hover:text-gray-900"
            >
              halaman detail aset
            </Link>
            . Simpan perubahan di form ini terlebih dahulu.
          </p>
        </div>
      )}

      {generalError && (
        <div
          role="alert"
          className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"
        >
          {generalError}
        </div>
      )}

      {md.ready && md.locations.length === 0 && (
        <div className="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
          Gagal memuat data master (lokasi/kategori). Muat ulang halaman lalu coba lagi.
        </div>
      )}

      <form onSubmit={handleSubmit} noValidate className="space-y-5">
        <Section
          title="Identitas Aset"
          description={
            isManual
              ? 'Penomoran, klasifikasi, dan penempatan aset.'
              : 'Klasifikasi dan penempatan aset. Menentukan kode aset.'
          }
        >
          {!isEdit && (
            <FullWidth>
              <fieldset>
                <legend className="mb-1 block text-sm font-medium text-gray-700">
                  Metode Penomoran<span className="text-red-600"> *</span>
                </legend>
                <div className="grid gap-2 sm:grid-cols-2">
                  {NUMBERING_METHODS.map((m) => {
                    const checked = form.numbering_method === m.value;
                    return (
                      <label
                        key={m.value}
                        className={`flex cursor-pointer items-start gap-2 rounded-lg border px-3 py-2 text-sm ${
                          checked ? 'border-gray-900 bg-gray-50' : 'border-gray-300 hover:bg-gray-50'
                        }`}
                      >
                        <input
                          type="radio"
                          name="numbering_method"
                          value={m.value}
                          checked={checked}
                          onChange={() => setNumberingMethod(m.value)}
                          className="mt-0.5 h-3.5 w-3.5 border-gray-300 text-gray-900 focus:ring-gray-900"
                        />
                        <span>
                          <span className="block font-medium text-gray-900">{m.label}</span>
                          <span className="block text-xs text-gray-500">{m.hint}</span>
                        </span>
                      </label>
                    );
                  })}
                </div>
                {fieldErrors.numbering_method && (
                  <p className="mt-1 text-xs text-red-600" role="alert">
                    {fieldErrors.numbering_method}
                  </p>
                )}
              </fieldset>
            </FullWidth>
          )}

          {isManual && (
            <FullWidth>
              <Field
                label="Nomor Aset Manual"
                htmlFor="manual_code"
                required
                error={fieldErrors.manual_code ?? manualCodeLiveError}
                hint={`Maksimal ${MANUAL_CODE_MAX} karakter. Harus unik — tidak boleh sama dengan nomor aset lain mana pun, termasuk aset di Trash. Huruf besar/kecil dan tanda aksen dianggap sama (mis. "É-1" = "e-1"). Hanya karakter yang dapat dicetak di label (huruf Latin, angka, spasi, tanda baca).`}
              >
                <TextInput
                  id="manual_code"
                  value={form.manual_code}
                  onChange={set('manual_code')}
                  error={fieldErrors.manual_code ?? manualCodeLiveError}
                  autoComplete="off"
                  spellCheck={false}
                  aria-describedby="manual_code_count"
                  aria-invalid={Boolean(fieldErrors.manual_code ?? manualCodeLiveError)}
                  className={`${controlClass(fieldErrors.manual_code ?? manualCodeLiveError)} font-mono`}
                />
                <p
                  id="manual_code_count"
                  className={`mt-1 text-right text-xs tabular-nums ${
                    manualCodeCount > MANUAL_CODE_MAX ? 'font-medium text-red-600' : 'text-gray-400'
                  }`}
                >
                  {manualCodeCount}/{MANUAL_CODE_MAX} karakter
                </p>
              </Field>
            </FullWidth>
          )}

          <Field label="Lokasi" htmlFor="location_code" required error={fieldErrors.location_code}>
            <SelectInput
              id="location_code"
              value={form.location_code}
              onChange={setLocation}
              error={fieldErrors.location_code}
            >
              <option value="">Pilih lokasi…</option>
              {locationOptions.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </SelectInput>
          </Field>

          <Field
            label="Ruangan"
            htmlFor="room_id"
            error={fieldErrors.room_id}
            hint={
              !form.location_code
                ? 'Pilih lokasi terlebih dahulu.'
                : roomsLoading
                  ? 'Memuat ruangan…'
                  : 'Opsional — kosongkan jika belum dipetakan.'
            }
          >
            <SelectInput
              id="room_id"
              value={form.room_id}
              onChange={set('room_id')}
              error={fieldErrors.room_id}
              disabled={!form.location_code || roomsLoading}
            >
              <option value="">Belum dipetakan</option>
              {roomOptions.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </SelectInput>
          </Field>

          <Field label="Kategori" htmlFor="category_code" required error={fieldErrors.category_code}>
            <SelectInput
              id="category_code"
              value={form.category_code}
              onChange={setCategory}
              error={fieldErrors.category_code}
            >
              <option value="">Pilih kategori…</option>
              {categoryOptions.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </SelectInput>
          </Field>

          <Field
            label="Subkategori"
            htmlFor="subcategory_code"
            required
            error={fieldErrors.subcategory_code}
            hint={
              !form.category_code
                ? 'Pilih kategori terlebih dahulu.'
                : subsLoading
                  ? 'Memuat subkategori…'
                  : undefined
            }
          >
            <SelectInput
              id="subcategory_code"
              value={form.subcategory_code}
              onChange={set('subcategory_code')}
              error={fieldErrors.subcategory_code}
              disabled={!form.category_code || subsLoading}
            >
              <option value="">Pilih subkategori…</option>
              {subcategoryOptions.map((o) => (
                <option key={o.value} value={o.value}>
                  {o.label}
                </option>
              ))}
            </SelectInput>
          </Field>

          <FullWidth>
            <div className="rounded-lg bg-gray-50 px-3 py-2 text-sm">
              <span className="text-gray-500">Nama aset: </span>
              <span className="font-medium text-gray-900">{assetName || '—'}</span>
              <span className="ml-1 text-xs text-gray-400">(mengikuti subkategori)</span>
            </div>
          </FullWidth>

          {!isEdit && (
            <Field
              label="Jumlah Unit"
              htmlFor="count"
              required
              error={fieldErrors.count}
              hint={
                isManual
                  ? 'Penomoran manual selalu membuat tepat 1 aset.'
                  : isBatch
                    ? `${unitNum} aset terpisah, masing-masing dengan nomor aset sendiri, di lokasi dan ruangan yang sama.`
                    : `1–${MAX_UNITS}. Lebih dari 1 membuat beberapa aset identik sekaligus.`
              }
            >
              <TextInput
                id="count"
                type="number"
                inputMode="numeric"
                min={1}
                max={isManual ? 1 : MAX_UNITS}
                step={1}
                value={isManual ? '1' : unitCount}
                onChange={setUnits}
                error={fieldErrors.count}
                disabled={isManual}
              />
            </Field>
          )}
        </Section>

        <Section title="Detail Aset" description="Atribut fisik aset. Semua opsional.">
          <Field label="Merek / Model" htmlFor="brand_model" error={fieldErrors.brand_model}>
            <TextInput
              id="brand_model"
              value={form.brand_model}
              onChange={set('brand_model')}
              error={fieldErrors.brand_model}
              maxLength={MAX_LEN.brand_model}
              placeholder="mis. Lenovo ThinkCentre M70q"
            />
          </Field>
          <Field label="Jenis / Tipe" htmlFor="detail_type" error={fieldErrors.detail_type}>
            <TextInput
              id="detail_type"
              value={form.detail_type}
              onChange={set('detail_type')}
              error={fieldErrors.detail_type}
              maxLength={MAX_LEN.detail_type}
            />
          </Field>
          <Field
            label="Nomor Seri"
            htmlFor="serial_no"
            error={fieldErrors.serial_no}
            hint={
              isBatch
                ? `Nomor seri yang diisi akan diterapkan ke seluruh ${unitNum} aset. Kosongkan jika tiap unit punya nomor seri berbeda, lalu isi per aset setelah disimpan.`
                : undefined
            }
          >
            <TextInput
              id="serial_no"
              value={form.serial_no}
              onChange={set('serial_no')}
              error={fieldErrors.serial_no}
              maxLength={MAX_LEN.serial_no}
            />
          </Field>
          <Field label="Bahan" htmlFor="material" error={fieldErrors.material}>
            <TextInput
              id="material"
              value={form.material}
              onChange={set('material')}
              error={fieldErrors.material}
              maxLength={MAX_LEN.material}
              placeholder="mis. Besi, Kayu, Plastik"
            />
          </Field>
          <Field label="Kapasitas" htmlFor="capacity_note" error={fieldErrors.capacity_note}>
            <TextInput
              id="capacity_note"
              value={form.capacity_note}
              onChange={set('capacity_note')}
              error={fieldErrors.capacity_note}
              maxLength={MAX_LEN.capacity_note}
            />
          </Field>
          <Field
            label={isEdit ? 'Jumlah' : 'Jumlah per aset'}
            htmlFor="quantity"
            hint="Setiap aset dicatat sebagai 1 unit."
          >
            <TextInput id="quantity" value="1 unit" onChange={() => {}} disabled readOnly />
          </Field>
        </Section>

        <Section title="Informasi Perolehan">
          <Field
            label="Tahun Aset"
            htmlFor="asset_year"
            required={!isEdit}
            error={fieldErrors.asset_year}
            hint={isEdit ? 'Tidak dapat diubah.' : 'Tahun perolehan aset (1980–' + MAX_YEAR + ').'}
          >
            <TextInput
              id="asset_year"
              type="number"
              inputMode="numeric"
              min={1980}
              max={MAX_YEAR}
              value={isEdit ? String(original?.asset_year ?? '') : form.asset_year}
              onChange={set('asset_year')}
              error={fieldErrors.asset_year}
              disabled={isEdit}
              placeholder="mis. 2025"
            />
          </Field>
          <Field label="Tanggal Pembelian" htmlFor="purchase_date" error={fieldErrors.purchase_date}>
            <TextInput
              id="purchase_date"
              type="date"
              value={form.purchase_date}
              onChange={set('purchase_date')}
              error={fieldErrors.purchase_date}
              max="2999-12-31"
            />
          </Field>
          <Field
            label="Sumber"
            htmlFor="asset_source"
            required
            error={fieldErrors.asset_source}
            hint="Pilih “Belum diberi keterangan” jika sumbernya belum diketahui."
          >
            <SelectInput
              id="asset_source"
              value={form.asset_source}
              onChange={set('asset_source')}
              error={fieldErrors.asset_source}
            >
              <option value="" disabled>
                Pilih sumber…
              </option>
              {ASSET_SOURCES.map((s) => (
                <option key={s.value} value={s.value}>
                  {s.label}
                </option>
              ))}
            </SelectInput>
          </Field>
          <Field
            label="Keterangan Sumber"
            htmlFor="funding_source"
            error={fieldErrors.funding_source}
            hint={FUNDING_NOTE_HINT}
          >
            <TextInput
              id="funding_source"
              value={form.funding_source}
              onChange={set('funding_source')}
              error={fieldErrors.funding_source}
              maxLength={MAX_LEN.funding_source}
              placeholder="mis. Hibah alumni 2024"
            />
          </Field>
        </Section>

        <Section title="Kondisi">
          <Field label="Kondisi" htmlFor="condition" error={fieldErrors.condition}>
            <SelectInput
              id="condition"
              value={form.condition}
              onChange={set('condition')}
              error={fieldErrors.condition}
            >
              {CONDITION_CHOICES.map((c) => (
                <option key={c.value} value={c.value}>
                  {c.label}
                </option>
              ))}
            </SelectInput>
          </Field>
        </Section>

        <Section title="Catatan">
          <FullWidth>
            <Field label="Catatan" htmlFor="notes" error={fieldErrors.notes}>
              <textarea
                id="notes"
                rows={3}
                value={form.notes}
                onChange={(e) => set('notes')(e.target.value)}
                className={controlClass(fieldErrors.notes)}
                placeholder="Catatan tambahan tentang aset ini (opsional)."
              />
            </Field>
          </FullWidth>
        </Section>

        {placementChanged && (
          <Section
            title="Pemindahan Lokasi / Ruangan"
            description="Perubahan lokasi atau ruangan akan dicatat di riwayat mutasi aset."
          >
            <FullWidth>
              <Field
                label="Alasan pemindahan"
                htmlFor="mutation_note"
                error={fieldErrors.mutation_note}
                hint="Opsional — dilampirkan ke catatan mutasi."
              >
                <textarea
                  id="mutation_note"
                  rows={2}
                  value={form.mutation_note}
                  onChange={(e) => set('mutation_note')(e.target.value)}
                  className={controlClass(fieldErrors.mutation_note)}
                  maxLength={1000}
                />
              </Field>
            </FullWidth>
          </Section>
        )}

        {isBatch && (
          <div
            role={confirming ? 'alert' : undefined}
            className={
              confirming
                ? 'rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900'
                : 'rounded-xl border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700'
            }
          >
            <p className="font-semibold">
              {confirming ? 'Konfirmasi pembuatan aset' : 'Ringkasan'}: {unitNum} aset
              {assetName ? ` ${assetName}` : ''}
            </p>
            <ul className="mt-1.5 space-y-0.5">
              <li>Lokasi: {locationLabel || '—'}</li>
              <li>Ruangan: {form.location_code ? roomLabel || '—' : '—'}</li>
            </ul>
            <p className="mt-2">
              Setiap unit dibuat sebagai aset terpisah dan mendapat nomor aset sendiri
              (berurutan, dibuat otomatis oleh sistem). Nomor yang sudah dipakai tidak dapat
              digunakan kembali, walaupun asetnya dihapus.
            </p>
            {trimOrNull(form.serial_no) && (
              <p className="mt-1">
                Nomor seri <span className="font-mono">{form.serial_no.trim()}</span> akan sama
                untuk ke-{unitNum} aset.
              </p>
            )}
            {confirming && (
              <>
                <p className="mt-2 font-medium">
                  Periksa kembali isian di atas, centang persetujuan, lalu tekan “Ya, Buat{' '}
                  {unitNum} Aset”.
                </p>
                {/* Its own state setter, NOT markDirty() — ticking it must not
                    close the confirmation it belongs to. */}
                <label
                  htmlFor="batch_ack"
                  className="mt-3 flex cursor-pointer items-start gap-2 rounded-lg border border-amber-300 bg-surface px-3 py-2.5 text-gray-900"
                >
                  <input
                    id="batch_ack"
                    type="checkbox"
                    checked={acknowledged}
                    onChange={(e) => setAcknowledged(e.target.checked)}
                    disabled={submitting}
                    className="mt-0.5 h-4 w-4 shrink-0 rounded border-gray-300 text-gray-900 focus:ring-gray-900"
                  />
                  <span>
                    Saya memahami bahwa sistem akan membuat {unitNum} aset individual dengan nomor
                    aset masing-masing, dan nomor yang sudah digunakan tidak dapat digunakan
                    kembali.
                  </span>
                </label>
              </>
            )}
          </div>
        )}

        <div className="flex flex-col-reverse gap-3 sm:flex-row sm:justify-end">
          {confirming ? (
            <button
              type="button"
              onClick={closeConfirm}
              disabled={submitting}
              className="rounded-lg border border-gray-300 px-4 py-2 text-center text-sm font-medium text-gray-700 hover:border-gray-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-900 disabled:cursor-not-allowed disabled:opacity-60"
            >
              Ubah Isian
            </button>
          ) : (
            <Link
              to={cancelTo}
              className="rounded-lg border border-gray-300 px-4 py-2 text-center text-sm font-medium text-gray-700 hover:border-gray-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-900"
            >
              Batal
            </Link>
          )}
          {/* Confirm is type="button" + onClick, never a form submit, so only
              this explicit click creates the batch (see handleSubmit), and it
              stays disabled until the consent checkbox is ticked — the second
              click of a double-click on "Simpan N Aset" lands on a disabled
              button. */}
          <button
            key={confirming ? 'confirm' : 'submit'}
            type={confirming ? 'button' : 'submit'}
            onClick={confirming ? runSubmit : undefined}
            disabled={submitting || (confirming && !acknowledged)}
            className="rounded-lg bg-accent px-4 py-2 text-sm font-medium text-accent-fg hover:bg-accent-hover focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-900 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
          >
            {submitting ? (isBatch ? `Membuat ${unitNum} aset…` : 'Menyimpan…') : submitLabel}
          </button>
        </div>
      </form>
    </div>
  );
}
