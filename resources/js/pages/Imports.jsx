import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';

import { useAuth } from '../auth/AuthContext';
import ImportRowsTable from '../components/imports/ImportRowsTable';
import RoomMappingSection from '../components/imports/RoomMappingSection';
import Icon from '../components/Icon';
import LifecycleConfirmDialog from '../components/LifecycleConfirmDialog';
import { ApiError } from '../lib/api';
import { CenteredState } from '../lib/assetFields';
import { ASSET_SOURCES, assetSourceLabel } from '../lib/assetSources';
import {
    IMPORT_STATUS_OPTIONS,
    IMPORT_TEMPLATE_CATEGORY_CODES,
    downloadImportTemplate,
    getImportBatch,
    getImportRows,
    getRoomMappings,
    listImportBatches,
    promoteImportBatch,
    resolveImportAssetSource,
    roomMappingGroupKey,
    uploadImportFile,
} from '../lib/imports';
import { promotionErrorText } from '../lib/importMessages';
import { useMasterData } from '../lib/useMasterData';

/**
 * Import Excel UI (Tahap 6.1) — `/imports`, for whoever holds `assets.import`
 * (`canImport`, from `/api/me` abilities — R9.3).
 *
 * Follows the existing staging workflow end to end:
 *   Download Template -> Upload -> Stage/Preview -> Review -> Promote -> Result
 * Every number and status shown here comes straight from the API, which is itself a
 * thin layer over the pre-existing `App\Import` pipeline — this page never decides
 * what is valid/warning/error/duplicate, it only displays it.
 *
 * Tahap 6.9 R9.4-A1 — this page is the single owner of the active batch's
 * SERVER state: the batch itself, its rows page, and its unmapped room groups
 * (plus the feedback for groups resolved in it). `activeBatchIdRef` identifies
 * the batch every in-flight response must still belong to, so a slow response
 * for a previously opened batch can never overwrite the current one.
 *   - Opening a batch fetches batch, rows and room mappings in PARALLEL (they
 *     only need the batch id) instead of batch -> rows -> mappings (R9.4-18).
 *   - A resolve or a promotion refreshes rows and mappings in the BACKGROUND,
 *     exactly once each: the mapping section keeps its cards mounted, so unsaved
 *     drafts in other groups survive (R9.4-04), and after a promotion groups whose
 *     rows were promoted disappear instead of staying actionable (R9.4-05).
 *   - Master data comes from ONE `useMasterData()` instance shared with the
 *     mapping section via props (R9.4-03).
 *
 * Tahap 6.9 R9.4-06a — WHICH batch is active lives in the URL (`?batch=<id>`),
 * so a refresh, a direct link and browser back/forward all restore it; the
 * React state above only holds the LOADED server data for it. One effect is
 * the only path that opens or clears a batch from the URL: selecting a history
 * row, uploading, or closing only ever change the URL. The URL is not
 * authorization — `GET /imports/{id}` (ImportBatchPolicy) still decides; a
 * batch that can't be loaded (missing or not visible: both are the same 404)
 * clears the parameter (replace, so Back doesn't return to it) without
 * retrying.
 */

/** A positive integer id from `?batch=`, else null. */
function parseBatchParam(raw) {
    return raw !== null && /^[1-9]\d{0,9}$/.test(raw) ? Number(raw) : null;
}

const BATCH_STATUS_LABEL = {
    uploaded: 'Diunggah',
    validating: 'Memvalidasi',
    validated: 'Tervalidasi',
    partially_imported: 'Sebagian Diimpor',
    imported: 'Sudah Diimpor',
    failed: 'Gagal',
    rolled_back: 'Dibatalkan',
};

/** Batch count; with `onSelect` a button that filters the rows table to that status. */
function SummaryTile({ label, value, tone = 'default', onSelect, pressed }) {
    const toneClass = {
        default: 'text-ink',
        emerald: 'text-emerald-700',
        amber: 'text-amber-700',
        red: 'text-red-700',
    }[tone];
    const Tile = onSelect ? 'button' : 'div';

    return (
        <Tile
            {...(onSelect && { type: 'button', onClick: onSelect, 'aria-pressed': pressed })}
            className={`${onSelect ? 'card-link' : 'panel flex flex-col rounded-[20px]'} gap-1 px-4 py-3.5`}
        >
            <span className="text-[13px] font-bold text-muted">{label}</span>
            <span className={`font-display text-[28px] leading-none font-extrabold tabular-nums ${toneClass}`}>
                {value}
            </span>
        </Tile>
    );
}

export default function Imports() {
    const { canImport, canViewImportHistory } = useAuth();
    // the page's ONLY master-data instance — also handed to RoomMappingSection
    const { categories, locations, roomsByLocation, ensureRooms } = useMasterData();

    // Tahap 6.8.4: codes are the fixed backend constant (which categories the
    // template generator actually knows a column layout for); names/labels
    // and availability (only currently-ACTIVE categories) come live from
    // master data — no hardcoded category name lives in this page anymore.
    const templateCategoryOptions = useMemo(
        () =>
            categories
                .filter((c) => IMPORT_TEMPLATE_CATEGORY_CODES.includes(c.code))
                .map((c) => ({ value: c.code, label: `${c.code} — ${c.name}` })),
        [categories],
    );

    const [category, setCategory] = useState('');
    useEffect(() => {
        if (category === '' && templateCategoryOptions.length > 0) {
            setCategory(templateCategoryOptions[0].value);
        }
    }, [category, templateCategoryOptions]);

    const [templateBusy, setTemplateBusy] = useState(false);
    const [templateError, setTemplateError] = useState('');

    const [uploadBusy, setUploadBusy] = useState(false);
    const [uploadError, setUploadError] = useState('');
    const fileInputRef = useRef(null);

    const [flash, setFlash] = useState('');
    const [flashTone, setFlashTone] = useState('success');

    const [searchParams, setSearchParams] = useSearchParams();
    const rawBatchParam = searchParams.get('batch');
    const urlBatchId = parseBatchParam(rawBatchParam);
    // the batch resource an upload just returned, consumed by the URL effect so
    // the new batch isn't fetched a second time
    const pendingKnownBatchRef = useRef(null);

    const [batch, setBatch] = useState(null);
    const [batchLoading, setBatchLoading] = useState(false);
    const activeBatchIdRef = useRef(null);

    const [mappingGroups, setMappingGroups] = useState([]);
    const [mappingsPhase, setMappingsPhase] = useState('loading'); // loading | ready | error (initial load)
    const [mappingsError, setMappingsError] = useState('');
    const [mappingNotices, setMappingNotices] = useState([]); // groups resolved in the active batch

    const [rows, setRows] = useState([]);
    const [rowsMeta, setRowsMeta] = useState(null);
    const [rowsLoading, setRowsLoading] = useState(false);
    const [statusFilter, setStatusFilter] = useState('');
    const [rowsPage, setRowsPage] = useState(1);

    const [promoteOpen, setPromoteOpen] = useState(false);
    const [promotePreparing, setPromotePreparing] = useState(false);
    const [promoteBusy, setPromoteBusy] = useState(false);
    const [promoteError, setPromoteError] = useState('');
    // Tahap 2 — the staged row whose source correction is being saved (one at a time)
    const [sourceBusyRowId, setSourceBusyRowId] = useState(null);
    const [bulkSource, setBulkSource] = useState('');
    const [promotionResult, setPromotionResult] = useState(null);

    const [history, setHistory] = useState([]);
    const [historyLoading, setHistoryLoading] = useState(true);

    const loadHistory = useCallback(async () => {
        setHistoryLoading(true);
        try {
            const res = await listImportBatches({ page: 1 });
            setHistory(res?.data ?? []);
        } catch {
            // history is a convenience list; a failure here should not block the page
        } finally {
            setHistoryLoading(false);
        }
    }, []);

    useEffect(() => {
        if (canViewImportHistory) loadHistory();
    }, [canViewImportHistory, loadHistory]);

    // Never throws (a rows failure only empties the table, as before).
    const loadRows = useCallback(async (batchId, status, page) => {
        setRowsLoading(true);
        try {
            const res = await getImportRows(batchId, { status: status || undefined, page });
            if (activeBatchIdRef.current !== batchId) return;
            setRows(res?.data ?? []);
            setRowsMeta(res?.meta ?? null);
        } catch (e) {
            if (activeBatchIdRef.current !== batchId) return;
            setRows([]);
            setRowsMeta(null);
        } finally {
            if (activeBatchIdRef.current === batchId) setRowsLoading(false);
        }
    }, []);

    // Never throws. `background` = keep the current groups on screen while
    // refreshing (no return to the loading placeholder, so no card remounts);
    // a background failure keeps them too and surfaces an inline error instead.
    const loadMappings = useCallback(async (batchId, { background = false } = {}) => {
        if (!background) setMappingsPhase('loading');
        setMappingsError('');
        try {
            const res = await getRoomMappings(batchId);
            if (activeBatchIdRef.current !== batchId) return;
            setMappingGroups(res?.data ?? []);
            setMappingsPhase('ready');
        } catch (e) {
            if (activeBatchIdRef.current !== batchId) return;
            setMappingsError(e?.message || 'Gagal memuat pemetaan ruangan.');
            if (!background) setMappingsPhase('error');
        }
    }, []);

    // `knownBatch`: the batch resource the caller already holds (the upload
    // response), so it isn't fetched a second time. Resolves `true` (loaded),
    // `false` (could not be loaded) or `null` (superseded by a newer batch).
    const openBatch = useCallback(
        async (batchId, knownBatch = null) => {
            activeBatchIdRef.current = batchId;
            setBatchLoading(true);
            setPromotionResult(null);
            setStatusFilter('');
            setRowsPage(1);
            setMappingGroups([]);
            setMappingNotices([]);

            const [batchResult] = await Promise.allSettled([
                knownBatch ? Promise.resolve({ data: knownBatch }) : getImportBatch(batchId),
                loadRows(batchId, '', 1),
                loadMappings(batchId),
            ]);
            if (activeBatchIdRef.current !== batchId) return null; // a newer batch was opened meanwhile

            setBatchLoading(false);
            if (batchResult.status === 'fulfilled') {
                setBatch(batchResult.value?.data ?? null);
                return true;
            }
            // rows/mappings were fetched for this id in parallel — never show them
            // under a previously opened batch's header
            setBatch(null);
            setFlashTone('error');
            setFlash(batchResult.reason?.message || 'Gagal memuat data import.');
            return false;
        },
        [loadRows, loadMappings],
    );

    const clearActiveBatch = useCallback(() => {
        activeBatchIdRef.current = null; // in-flight responses for the old batch are ignored from here on
        setBatch(null);
        setBatchLoading(false);
        setPromotionResult(null);
        setPromoteOpen(false);
        setRows([]);
        setRowsMeta(null);
        setRowsLoading(false);
        setStatusFilter('');
        setRowsPage(1);
        setMappingGroups([]);
        setMappingsPhase('loading');
        setMappingsError('');
        setMappingNotices([]);
    }, []);

    // R9.4-06a — the ONLY place a batch is opened or cleared. Re-running for the
    // batch that is already active (StrictMode, or a state change that re-creates
    // a dependency) is a no-op thanks to activeBatchIdRef, so a URL is never
    // loaded twice.
    useEffect(() => {
        // This hook runs before the page's `canImport` gate below returns early, so
        // without this guard a viewer opening /imports?batch=<id> would fire batch
        // requests it is never allowed to make (all 403). No import access -> the
        // URL is simply ignored and nothing is requested.
        if (!canImport) return;
        if (rawBatchParam !== null && urlBatchId === null) {
            setSearchParams({}, { replace: true }); // malformed id: drop it, don't request anything
            return;
        }
        if (urlBatchId === null) {
            clearActiveBatch();
            return;
        }
        if (activeBatchIdRef.current === urlBatchId) return;

        const known = pendingKnownBatchRef.current?.id === urlBatchId ? pendingKnownBatchRef.current.data : null;
        pendingKnownBatchRef.current = null;
        openBatch(urlBatchId, known).then((loaded) => {
            // missing or not visible (same 404 either way): leave no dangling ?batch=
            // behind and never retry it — replace, so Back doesn't return to it
            if (loaded === false && activeBatchIdRef.current === urlBatchId) setSearchParams({}, { replace: true });
        });
    }, [canImport, rawBatchParam, urlBatchId, openBatch, clearActiveBatch, setSearchParams]);

    // Selecting a batch only changes the URL (a new history entry, so Back
    // returns to the previous one); the effect above does the loading.
    const selectBatch = (batchId) => {
        if (batchId === urlBatchId) return;
        setSearchParams({ batch: String(batchId) });
    };

    const closeBatch = () => setSearchParams({});

    // R9.4-04 — record the ACTUAL server result as feedback, drop only that group
    // locally (other cards stay mounted with their drafts), then refresh rows and
    // mappings once each in the background.
    const handleMappingResolved = (group, result, fallbackRoomName) => {
        if (!batch) return;
        const key = roomMappingGroupKey(group);
        setMappingNotices((current) => [
            ...current.filter((n) => n.key !== key),
            {
                key,
                locationCode: group.location_code,
                rawValue: group.raw_value,
                roomName: result?.room?.name ?? fallbackRoomName,
                updatedRows: result?.updated_rows ?? 0,
                rowsBecameValid: result?.rows_became_valid ?? 0,
                resolvedBy: result?.resolution?.resolved_by?.name ?? null,
                aliasCreated: Boolean(result?.alias_created),
                aliasAlreadyExisted: Boolean(result?.alias_already_existed),
            },
        ]);
        setMappingGroups((current) => current.filter((g) => roomMappingGroupKey(g) !== key));
        // R9.4-01 — rows whose only issue was the unmapped room are now valid; apply
        // the server-reported delta to the counters instead of refetching the batch.
        const becameValid = result?.rows_became_valid ?? 0;
        if (becameValid > 0) {
            setBatch((current) =>
                current && current.id === batch.id
                    ? {
                          ...current,
                          valid_rows: current.valid_rows + becameValid,
                          warning_rows: Math.max(0, current.warning_rows - becameValid),
                      }
                    : current,
            );
        }
        loadRows(batch.id, statusFilter, rowsPage);
        loadMappings(batch.id, { background: true });
    };

    // Tahap 2 — save an explicit source choice for one or more staged rows
    // server-side (stored on those rows, used by the next promotion), apply the
    // reported warning->valid delta and the resolved-unrecognised count locally,
    // then reload the visible rows page.
    const handleResolveSource = async (targetRows, assetSource) => {
        if (!batch || sourceBusyRowId !== null || targetRows.length === 0) return;
        const batchId = batch.id;
        const unrecognizedResolved = targetRows.filter((r) => r.asset_source_status === 'unrecognized').length;
        setSourceBusyRowId(targetRows.length === 1 ? targetRows[0].id : 'bulk');
        try {
            const res = await resolveImportAssetSource(batchId, {
                rowIds: targetRows.map((r) => r.id),
                assetSource,
            });
            if (activeBatchIdRef.current !== batchId) return;
            const becameValid = res?.data?.rows_became_valid ?? 0;
            setBatch((current) =>
                current && current.id === batchId
                    ? {
                          ...current,
                          valid_rows: current.valid_rows + becameValid,
                          warning_rows: Math.max(0, current.warning_rows - becameValid),
                          ...(current.unresolved_source_pending_count != null && {
                              unresolved_source_pending_count: Math.max(
                                  0,
                                  current.unresolved_source_pending_count - unrecognizedResolved,
                              ),
                          }),
                      }
                    : current,
            );
            setFlashTone('success');
            setFlash(
                targetRows.length === 1
                    ? `Sumber baris ${targetRows[0].row_number} diatur ke "${assetSourceLabel(assetSource)}".`
                    : `Sumber ${targetRows.length} baris diatur ke "${assetSourceLabel(assetSource)}".`,
            );
            await loadRows(batchId, statusFilter, rowsPage);
        } catch (e) {
            if (activeBatchIdRef.current !== batchId) return;
            setFlashTone('error');
            setFlash(e?.message || 'Gagal menyimpan sumber. Coba lagi.');
        } finally {
            setSourceBusyRowId(null);
        }
    };

    const handleDownloadTemplate = async () => {
        if (!category) return;
        setTemplateBusy(true);
        setTemplateError('');
        try {
            await downloadImportTemplate(category);
        } catch (e) {
            setTemplateError(e?.message || 'Gagal mengunduh template. Coba lagi.');
        } finally {
            setTemplateBusy(false);
        }
    };

    const handleUpload = async () => {
        const file = fileInputRef.current?.files?.[0];
        if (!file) {
            setUploadError('Pilih file Excel (.xlsx) terlebih dahulu.');
            return;
        }
        setUploadBusy(true);
        setUploadError('');
        setFlash('');
        try {
            const res = await uploadImportFile(file);
            if (fileInputRef.current) fileInputRef.current.value = '';
            setFlashTone('success');
            setFlash(res?.message || 'File berhasil diunggah dan divalidasi.');
            // the upload response IS the batch resource (same shape as GET /imports/{id});
            // hand it to the URL effect instead of fetching it again, then select it
            pendingKnownBatchRef.current = { id: res.data.id, data: res.data };
            setSearchParams({ batch: String(res.data.id) });
            if (canViewImportHistory) await loadHistory();
        } catch (e) {
            setUploadError(e?.message || 'Gagal mengunggah file. Coba lagi.');
        } finally {
            setUploadBusy(false);
        }
    };

    const handleFilterChange = (value) => {
        setStatusFilter(value);
        setRowsPage(1);
        if (batch) loadRows(batch.id, value, 1);
    };

    const handlePageChange = (nextPage) => {
        setRowsPage(nextPage);
        if (batch) loadRows(batch.id, statusFilter, nextPage);
    };

    // R9.4-10 — before asking, re-read the batch: the server says how many assets
    // the promotion would create without a room (`roomless_pending_count`, same rule
    // as the promotion itself) and the counters are current. Advisory only — the
    // promote request below is validated again server-side.
    const openPromote = async () => {
        if (!batch || promotePreparing) return;
        const batchId = batch.id;
        setPromotePreparing(true);
        setPromoteError('');
        try {
            const res = await getImportBatch(batchId);
            if (activeBatchIdRef.current !== batchId) return;
            const fresh = res?.data ?? null;
            setBatch(fresh);
            if (fresh && fresh.valid_rows + fresh.warning_rows > fresh.imported_rows) setPromoteOpen(true);
        } catch (e) {
            if (activeBatchIdRef.current !== batchId) return;
            setFlashTone('error');
            setFlash(e?.message || 'Gagal memuat data import.');
        } finally {
            setPromotePreparing(false);
        }
    };

    const handlePromote = async () => {
        if (!batch) return;
        setPromoteBusy(true);
        setPromoteError('');
        try {
            const res = await promoteImportBatch(batch.id);
            // R9.4-05 — the promote response already carries the updated batch: use it
            // as-is (no extra GET), then refresh rows and room mappings once each in the
            // background. Promoted rows drop out of the mapping groups server-side, so
            // their cards disappear; feedback for groups resolved before the promotion
            // is cleared since it no longer describes pending work.
            setBatch(res.data);
            setPromotionResult(res.promotion);
            setPromoteOpen(false);
            setMappingNotices([]);
            await Promise.all([
                loadRows(batch.id, statusFilter, rowsPage),
                loadMappings(batch.id, { background: true }),
                canViewImportHistory ? loadHistory() : null,
            ]);
        } catch (e) {
            setPromoteError(e?.message || 'Gagal mempromosikan batch. Coba lagi.');
        } finally {
            setPromoteBusy(false);
        }
    };

    if (!canImport) {
        return (
            <CenteredState
                title="Akses ditolak"
                message="Anda tidak memiliki izin untuk mengakses Import Excel."
                backTo="/dashboard"
                backLabel="Kembali ke Dashboard"
            />
        );
    }

    // 0 template · 1 upload · 2 check rows · 3 promote (4 = everything promotable is in)
    const step = !batch ? (uploadBusy ? 1 : 0) : batch.imported_rows > 0 ? 4 : 2;
    const promotable = batch ? batch.valid_rows + batch.warning_rows : 0;
    const alreadyImported = batch ? batch.imported_rows : 0;
    const canPromote = batch && promotable > alreadyImported;
    // R9.4-10 — only present on a freshly read batch (show / promote responses)
    const roomlessPending = batch?.roomless_pending_count ?? 0;
    // Tahap 2 — unrecognised, uncorrected SUMBER values (stored as "Belum diberi keterangan")
    const sourcePending = batch?.unresolved_source_pending_count ?? 0;
    const unresolvedOnPage = rows.filter(
        (r) =>
            r.asset_source_status === 'unrecognized' && r.promoted_asset_id == null && r.validation_status !== 'error',
    );
    const showUnresolvedSources = () => {
        setPromoteOpen(false);
        handleFilterChange('source_unresolved');
    };

    return (
        <div className="space-y-5">
            <header>
                <h1 className="text-[28px] leading-tight font-bold text-ink">Import Excel</h1>
                <p className="mt-1 text-sm text-gray-500">
                    Unduh template, isi data aset, unggah untuk divalidasi, lalu promosikan ke Inventaris.
                </p>
            </header>

            {flash && (
                <div
                    role="status"
                    className={
                        flashTone === 'error'
                            ? 'rounded-2xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-sm text-amber-800'
                            : 'rounded-2xl border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-sm text-emerald-800'
                    }
                >
                    {flash}
                </div>
            )}

            <ol className="flex flex-wrap items-center gap-x-3 gap-y-2 text-sm font-bold">
                {['Unduh template', 'Unggah & validasi', 'Periksa baris', 'Promosikan'].map((label, i) => {
                    const state = i === step ? 'current' : i < step ? 'done' : 'todo';
                    return (
                        <li
                            key={label}
                            aria-current={state === 'current' ? 'step' : undefined}
                            className="flex items-center gap-2"
                        >
                            {i > 0 && (
                                <span aria-hidden="true" className="mr-1 hidden h-px w-8 bg-field-border sm:block" />
                            )}
                            <span
                                className={`flex h-7 w-7 items-center justify-center rounded-full text-[13px] ${
                                    state === 'current'
                                        ? 'bg-accent text-accent-fg'
                                        : state === 'done'
                                          ? 'bg-emerald-50 text-emerald-700'
                                          : 'bg-gray-100 text-muted'
                                }`}
                            >
                                {state === 'done' ? <Icon name="check" size={14} strokeWidth={2.6} /> : i + 1}
                            </span>
                            <span className={state === 'todo' ? 'text-muted' : 'text-ink'}>{label}</span>
                        </li>
                    );
                })}
            </ol>

            <div className="grid gap-4 lg:grid-cols-2">
                {/* Step 1: template */}
                <section className="panel p-4 sm:p-5">
                    <h2 className="text-lg leading-tight font-bold text-ink">1. Unduh Template Excel</h2>
                    <p className="mt-1 text-[13px] text-muted">
                        Pilih kategori aset, unduh template, lalu isi sheet DATA sesuai panduan di dalamnya.
                    </p>
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                        <select
                            value={category}
                            onChange={(e) => setCategory(e.target.value)}
                            disabled={templateBusy || templateCategoryOptions.length === 0}
                            className="field"
                        >
                            {templateCategoryOptions.length === 0 && <option value="">Memuat kategori…</option>}
                            {templateCategoryOptions.map((opt) => (
                                <option key={opt.value} value={opt.value}>
                                    {opt.label}
                                </option>
                            ))}
                        </select>
                        <button
                            type="button"
                            onClick={handleDownloadTemplate}
                            disabled={templateBusy || !category}
                            className="btn btn-md"
                        >
                            {templateBusy ? 'Menyiapkan Template…' : 'Download Template Excel'}
                        </button>
                    </div>
                    {templateError && <p className="mt-2 text-sm text-red-600">{templateError}</p>}
                </section>

                {/* Step 2: upload */}
                <section className="panel p-4 sm:p-5">
                    <h2 className="text-lg leading-tight font-bold text-ink">2. Unggah File yang Sudah Diisi</h2>
                    <p className="mt-1 text-[13px] text-muted">
                        Mengunggah file HANYA memvalidasi dan menyimpan data sementara — belum membuat aset baru.
                    </p>
                    <div className="mt-3 flex flex-wrap items-center gap-2">
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept=".xlsx"
                            disabled={uploadBusy}
                            className="field max-w-full min-w-0 flex-1 cursor-pointer py-1.5 pl-2 text-muted file:mr-3 file:h-8 file:cursor-pointer file:rounded-full file:border-0 file:bg-gray-100 file:px-3.5 file:text-[13px] file:font-bold file:text-ink"
                        />
                        <button
                            type="button"
                            onClick={handleUpload}
                            disabled={uploadBusy}
                            className="btn btn-md btn-primary"
                        >
                            {uploadBusy ? 'Mengunggah…' : 'Upload & Validasi'}
                        </button>
                    </div>
                    {uploadError && <p className="mt-2 text-sm text-red-600">{uploadError}</p>}
                </section>
            </div>

            {/* Step 3: preview */}
            {batchLoading && <div className="panel p-5 text-sm text-gray-400">Memuat data import…</div>}

            {batch && !batchLoading && (
                <section className="space-y-4">
                    <div className="panel p-4 sm:p-5">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <h2 className="text-lg leading-tight font-bold text-ink">{batch.source_filename}</h2>
                                <p className="mt-1 text-[13px] text-muted">
                                    {batch.category_name ?? batch.category_code ?? 'Kategori tidak dikenal'} · Status:{' '}
                                    {BATCH_STATUS_LABEL[batch.status] ?? batch.status}
                                </p>
                                {batch.imported_at && (
                                    <p className="mt-1 text-[13px] text-muted">
                                        Pertama diimpor: {new Date(batch.imported_at).toLocaleString('id-ID')}
                                        {batch.imported_by ? ` oleh ${batch.imported_by.name}` : ''}
                                    </p>
                                )}
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <button type="button" onClick={closeBatch} className="btn btn-md">
                                    Tutup
                                </button>
                                <button
                                    type="button"
                                    onClick={openPromote}
                                    disabled={!canPromote || promotePreparing}
                                    className="btn btn-md btn-primary"
                                >
                                    {promotePreparing ? 'Memuat…' : 'Promote / Import ke Inventaris'}
                                </button>
                            </div>
                        </div>

                        <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
                            <SummaryTile
                                label="Total"
                                value={batch.total_rows}
                                onSelect={() => handleFilterChange('')}
                                pressed={statusFilter === ''}
                            />
                            <SummaryTile
                                label="Valid"
                                value={batch.valid_rows}
                                tone="emerald"
                                onSelect={() => handleFilterChange('valid')}
                                pressed={statusFilter === 'valid'}
                            />
                            <SummaryTile
                                label="Warning"
                                value={batch.warning_rows}
                                tone="amber"
                                onSelect={() => handleFilterChange('warning')}
                                pressed={statusFilter === 'warning'}
                            />
                            <SummaryTile
                                label="Error"
                                value={batch.error_rows}
                                tone="red"
                                onSelect={() => handleFilterChange('error')}
                                pressed={statusFilter === 'error'}
                            />
                            <SummaryTile label="Sudah Diimpor" value={batch.imported_rows} />
                        </div>
                    </div>

                    {promotionResult && (
                        <div className="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                            <p className="font-medium">Hasil promosi</p>
                            <p className="mt-1">
                                Berhasil dipromosikan: {promotionResult.promoted} · Sudah dipromosikan sebelumnya:{' '}
                                {promotionResult.skipped_already} · Gagal: {promotionResult.failed}
                            </p>
                            {promotionResult.errors.length > 0 && (
                                <ul className="mt-2 list-inside list-disc space-y-0.5 text-xs text-emerald-900">
                                    {promotionResult.errors.map((err, i) => (
                                        <li key={i}>
                                            Baris {err.row}: {promotionErrorText(err.message)}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    )}

                    <RoomMappingSection
                        batchId={batch.id}
                        groups={mappingGroups}
                        phase={mappingsPhase}
                        error={mappingsError}
                        onRetry={() => loadMappings(batch.id, { background: mappingsPhase === 'ready' })}
                        notices={mappingNotices}
                        locations={locations}
                        roomsByLocation={roomsByLocation}
                        ensureRooms={ensureRooms}
                        onResolved={handleMappingResolved}
                    />

                    {sourcePending > 0 && (
                        <div
                            role="status"
                            className="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-amber-200 bg-amber-50 px-3.5 py-2.5 text-sm text-amber-900"
                        >
                            <span>
                                {sourcePending} baris memiliki nilai Sumber yang tidak dikenali. Pilih sumbernya sebelum
                                promosi.
                            </span>
                            {statusFilter !== 'source_unresolved' && (
                                <button type="button" onClick={showUnresolvedSources} className="link text-[13px]">
                                    Tampilkan baris
                                </button>
                            )}
                        </div>
                    )}

                    {statusFilter === 'source_unresolved' && unresolvedOnPage.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2 rounded-2xl border border-gray-200 bg-gray-50 px-3.5 py-2.5 text-sm">
                            <label htmlFor="bulk-source" className="text-gray-700">
                                Pilih sumber untuk {unresolvedOnPage.length} baris di halaman ini:
                            </label>
                            <select
                                id="bulk-source"
                                value={bulkSource}
                                onChange={(e) => setBulkSource(e.target.value)}
                                className="field field-sm"
                            >
                                <option value="">— Pilih sumber —</option>
                                {ASSET_SOURCES.map((src) => (
                                    <option key={src.value} value={src.value}>
                                        {src.label}
                                    </option>
                                ))}
                            </select>
                            <button
                                type="button"
                                disabled={bulkSource === '' || sourceBusyRowId !== null}
                                onClick={async () => {
                                    await handleResolveSource(unresolvedOnPage, bulkSource);
                                    setBulkSource('');
                                }}
                                className="btn btn-sm btn-primary"
                            >
                                Terapkan
                            </button>
                        </div>
                    )}

                    <div className="flex flex-wrap gap-2">
                        {IMPORT_STATUS_OPTIONS.map((opt) => (
                            <button
                                key={opt.value || 'all'}
                                type="button"
                                onClick={() => handleFilterChange(opt.value)}
                                aria-pressed={statusFilter === opt.value}
                                className={`btn btn-sm ${statusFilter === opt.value ? 'btn-on' : ''}`}
                            >
                                {opt.label}
                            </button>
                        ))}
                    </div>

                    <ImportRowsTable
                        rows={rows}
                        loading={rowsLoading}
                        onResolveSource={(row, value) => handleResolveSource([row], value)}
                        sourceBusyRowId={sourceBusyRowId}
                    />

                    {rowsMeta && rowsMeta.total > 0 && (
                        <div className="flex flex-wrap items-center justify-between gap-2 text-sm text-gray-500">
                            <span>
                                Menampilkan {(rowsMeta.current_page - 1) * rowsMeta.per_page + 1}–
                                {Math.min(rowsMeta.current_page * rowsMeta.per_page, rowsMeta.total)} dari{' '}
                                {rowsMeta.total} baris
                            </span>
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    onClick={() => handlePageChange(rowsMeta.current_page - 1)}
                                    disabled={rowsMeta.current_page <= 1}
                                    className="btn btn-sm"
                                >
                                    ‹ Sebelumnya
                                </button>
                                <button
                                    type="button"
                                    onClick={() => handlePageChange(rowsMeta.current_page + 1)}
                                    disabled={rowsMeta.current_page >= rowsMeta.last_page}
                                    className="btn btn-sm"
                                >
                                    Selanjutnya ›
                                </button>
                            </div>
                        </div>
                    )}
                </section>
            )}

            {/* History — GET /api/imports is an unscoped, cross-user list, so it
          needs `assets.import` AND a global scope (`canViewImportHistory`,
          R9.3): admin/operator/super_admin yes; a unit_admin gets real import
          access (R6) but not this browser (R6 "Scope Control"). Hidden
          entirely rather than shown-then-empty, since an empty list here
          would misleadingly read as "no imports yet" rather than "you can't
          see this". */}
            {canViewImportHistory && (
                <section className="panel p-4 sm:p-5">
                    <h2 className="text-lg leading-tight font-bold text-ink">Riwayat Import</h2>
                    {historyLoading ? (
                        <p className="mt-3 text-sm text-gray-400">Memuat riwayat…</p>
                    ) : history.length === 0 ? (
                        <p className="mt-3 text-sm text-gray-400">Belum ada riwayat import.</p>
                    ) : (
                        <div className="mt-3 overflow-x-auto">
                            <table className="tbl min-w-[640px]">
                                <thead>
                                    <tr>
                                        <th>File</th>
                                        <th>Kategori</th>
                                        <th>Status</th>
                                        <th>Total</th>
                                        <th>Diimpor</th>
                                        <th>Tanggal</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {history.map((b) => (
                                        <tr key={b.id} onClick={() => selectBatch(b.id)} className="row cursor-pointer">
                                            <td>
                                                <button type="button" className="link text-left break-all">
                                                    {b.source_filename}
                                                </button>
                                            </td>
                                            <td className="text-gray-700">
                                                {b.category_name ?? b.category_code ?? '—'}
                                            </td>
                                            <td className="text-gray-700">
                                                {BATCH_STATUS_LABEL[b.status] ?? b.status}
                                            </td>
                                            <td className="text-gray-700">{b.total_rows}</td>
                                            <td className="text-gray-700">{b.imported_rows}</td>
                                            <td className="text-gray-500">
                                                {b.created_at ? new Date(b.created_at).toLocaleString('id-ID') : '—'}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            )}

            <LifecycleConfirmDialog
                open={promoteOpen}
                title="Promosikan batch ini ke Inventaris?"
                confirmLabel={roomlessPending > 0 ? 'Lanjutkan' : 'Promote'}
                confirmDisabled={sourcePending > 0}
                busy={promoteBusy}
                error={promoteError}
                onConfirm={handlePromote}
                onClose={() => !promoteBusy && setPromoteOpen(false)}
            >
                {batch && (
                    <>
                        <p>
                            File: <span className="font-medium text-gray-900">{batch.source_filename}</span>
                        </p>
                        <p>Total baris: {batch.total_rows}</p>
                        <p>
                            Valid: {batch.valid_rows} · Warning: {batch.warning_rows} · Error: {batch.error_rows}
                        </p>
                        <p>Sudah dipromosikan sebelumnya: {batch.imported_rows}</p>
                        <p className="mt-2 text-xs text-gray-500">
                            Baris berstatus Valid/Warning yang belum dipromosikan akan dibuat sebagai aset baru. Baris
                            Error tidak akan diproses.
                        </p>
                        {roomlessPending > 0 && (
                            <div
                                role="status"
                                className="mt-3 rounded-2xl border border-amber-200 bg-amber-50 px-3 py-2 text-amber-900"
                            >
                                <p className="font-medium">Ada aset tanpa ruangan</p>
                                <p className="mt-1 text-xs">
                                    {roomlessPending} aset belum memiliki ruangan. Jika dilanjutkan, aset tersebut akan
                                    tetap dibuat tanpa ruangan. Anda dapat menemukannya kembali menggunakan filter
                                    &quot;Tanpa Ruangan&quot; di Inventaris.
                                </p>
                            </div>
                        )}
                        {sourcePending > 0 && (
                            <div
                                role="alert"
                                className="mt-3 rounded-2xl border border-red-200 bg-red-50 px-3 py-2 text-red-800"
                            >
                                <p className="font-medium">Promosi belum dapat dilakukan</p>
                                <p className="mt-1 text-xs">
                                    {sourcePending} baris memiliki nilai SUMBER yang tidak dikenali. Pilih salah satu
                                    kategori Sumber — termasuk &quot;Belum diberi keterangan&quot; bila memang belum
                                    diketahui — untuk setiap baris tersebut, lalu promosikan kembali.
                                </p>
                                <button
                                    type="button"
                                    onClick={showUnresolvedSources}
                                    className="btn btn-sm btn-danger mt-2"
                                >
                                    Tampilkan baris yang perlu dipilih
                                </button>
                            </div>
                        )}
                    </>
                )}
            </LifecycleConfirmDialog>
        </div>
    );
}
