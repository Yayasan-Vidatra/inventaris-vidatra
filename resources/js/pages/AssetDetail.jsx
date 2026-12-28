import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useLocation, useNavigate, useParams } from 'react-router-dom';

import { useAuth } from '../auth/AuthContext';
import AssetHistorySection from '../components/asset-detail/AssetHistorySection';
import AssetPhotosSection from '../components/asset-detail/AssetPhotosSection';
import ConditionBadge from '../components/ConditionBadge';
import Icon from '../components/Icon';
import LifecycleConfirmDialog from '../components/LifecycleConfirmDialog';
import PrintLabelMenu from '../components/PrintLabelMenu';
import Tabs from '../components/Tabs';
import UnitBadge from '../components/UnitBadge';
import { api, ApiError } from '../lib/api';
import { getAssetMutations } from '../lib/assetHistory';
import { assetSourceLabel } from '../lib/assetSources';
import { printAssetLabel } from '../lib/labels';
import { isManualNumbering, numberingMethodLabel } from '../lib/numberingMethods';
import ManualNumberBadge, { TemporaryNumberBadge } from '../components/inventory/ManualNumberBadge';

/**
 * Asset Detail page — `/inventory/:assetId` (Tahap 5.8.2, lifecycle Tahap 5.8.5).
 *
 * Read for everyone; lifecycle actions (write-off / unwrite-off / soft delete /
 * restore) for whoever holds the matching `/api/me` ability (R9.3), each behind a confirmation dialog and the existing
 * backend endpoints. Soft delete and write-off are kept strictly separate:
 *  - soft delete  → row survives, hidden from the active list, `is_trashed = true`,
 *    restorable (same id / code / sequence).
 *  - write-off    → still an active row, `is_written_off = true`.
 */

const CONDITION_CHOICES = [
    { value: 'baik', label: 'Baik' },
    { value: 'kurang_baik', label: 'Kurang Baik' },
    { value: 'rusak_berat', label: 'Rusak Berat' },
];

const MISSING = 'Belum diisi';

const DETAIL_TABS = [
    { id: 'info', label: 'Informasi' },
    { id: 'history', label: 'Riwayat' },
    { id: 'photos', label: 'Foto' },
];

const todayISO = () => new Date().toISOString().slice(0, 10);

const formatDate = (iso) => {
    if (!iso) return null;
    const d = new Date(`${iso}T00:00:00`);
    if (Number.isNaN(d.getTime())) return iso;
    return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
};

function StatusBadge({ trashed, writtenOff }) {
    if (trashed) {
        return <span className="badge bg-gray-100 text-gray-700">Di Trash</span>;
    }
    if (writtenOff) {
        return <span className="badge bg-amber-50 text-amber-800">Write-off</span>;
    }
    return <span className="badge bg-gray-100 text-gray-700">Aktif</span>;
}

const statusText = (asset) =>
    asset.is_trashed ? 'Di Trash' : asset.is_written_off ? 'Write-off' : 'Aktif';

/** One label / value row inside a section's <dl>. */
function Row({ label, children }) {
    const empty = children == null || children === '';
    return (
        <div className="grid grid-cols-1 gap-0.5 px-5 py-3 sm:grid-cols-[minmax(0,9rem)_minmax(0,1fr)] sm:gap-4">
            <dt className="text-sm text-muted">{label}</dt>
            <dd className={`text-sm ${empty ? 'text-muted' : 'font-semibold text-ink'}`}>
                {empty ? MISSING : children}
            </dd>
        </div>
    );
}

function Section({ title, children, list = true }) {
    return (
        <section className="panel overflow-hidden">
            <h2 className="px-5 pt-5 pb-2 text-lg leading-tight font-bold text-ink">{title}</h2>
            {list ? <dl className="divide-y divide-divider">{children}</dl> : children}
        </section>
    );
}

function BackLink({ to, label = 'Kembali ke Inventaris' }) {
    return (
        <Link to={to} className="link inline-flex items-center gap-1.5 text-sm">
            <span aria-hidden="true">←</span> {label}
        </Link>
    );
}

function DetailSkeleton() {
    return (
        <div className="space-y-5" aria-hidden="true">
            <div className="h-4 w-40 animate-pulse rounded bg-gray-100" />
            <div className="space-y-3">
                <div className="h-3 w-20 animate-pulse rounded bg-gray-100" />
                <div className="h-7 w-72 max-w-full animate-pulse rounded bg-gray-100" />
                <div className="h-4 w-40 animate-pulse rounded bg-gray-100" />
            </div>
            <div className="grid gap-6 lg:grid-cols-2">
                {[0, 1].map((i) => (
                    <div key={i} className="panel p-4">
                        <div className="mb-4 h-4 w-32 animate-pulse rounded bg-gray-100" />
                        <div className="space-y-3">
                            {[0, 1, 2, 3].map((j) => (
                                <div
                                    key={j}
                                    className="h-3 w-full animate-pulse rounded bg-gray-100"
                                />
                            ))}
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}

function CenteredState({ backTo, backLabel, title, message, action }) {
    return (
        <div className="mx-auto max-w-2xl">
            <BackLink to={backTo} label={backLabel} />
            <div className="panel mt-6 px-6 py-14 text-center">
                <h1 className="text-xl leading-tight font-bold text-ink">{title}</h1>
                <p className="mx-auto mt-1.5 max-w-sm text-sm text-gray-500">{message}</p>
                {action}
            </div>
        </div>
    );
}

export default function AssetDetail() {
    const { assetId } = useParams();
    const location = useLocation();
    const navigate = useNavigate();
    const { refreshUser, can, canWriteInventory, canPrintLabels } = useAuth();

    const [phase, setPhase] = useState('loading'); // loading | ready | notfound | forbidden | error
    const [asset, setAsset] = useState(null);
    const [attempt, setAttempt] = useState(0);
    const [flash, setFlash] = useState(
        location.state?.created
            ? 'Aset berhasil ditambahkan. Anda dapat menambahkan foto aset di tab Foto.'
            : location.state?.updated
              ? 'Perubahan aset berhasil disimpan.'
              : '',
    );

    // lifecycle dialog
    const [action, setAction] = useState(null); // null | 'delete' | 'writeoff' | 'unwriteoff' | 'restore'
    const [busy, setBusy] = useState(false);
    const [actionError, setActionError] = useState('');
    const [woDate, setWoDate] = useState(todayISO());
    const [woNote, setWoNote] = useState('');

    // bump after every successful lifecycle action so AssetHistorySection reloads —
    // a history-refresh failure never implies the lifecycle action itself failed.
    const [historyRefreshKey, setHistoryRefreshKey] = useState(0);

    // label PDF generation (Tahap 6.0) — not a lifecycle dialog, just a background
    // download; only needs its own busy flag + inline error.
    const [labelBusy, setLabelBusy] = useState(false);
    const [labelError, setLabelError] = useState('');

    const [tab, setTab] = useState('info'); // info | history | photos
    const [copied, setCopied] = useState(false);
    const [conditionBusy, setConditionBusy] = useState(false);
    const [conditionError, setConditionError] = useState('');

    const from = location.state?.from;
    // R9.4-14 — opened from the asset Trash: go back there (with its filters), not to the Inventory list
    const fromTrash = location.state?.fromTrash;
    const backLabel = typeof fromTrash === 'string' ? 'Kembali ke Sampah Aset' : undefined;
    const backTo =
        typeof fromTrash === 'string'
            ? `/trash${fromTrash ? `?${fromTrash}` : ''}`
            : typeof from === 'string' && from
              ? `/inventory?${from}`
              : '/inventory';

    // Tahap 6.9 R9.1 (P2, request-waterfall hardening): starts the mutation-history
    // request at the same time as the asset-detail request below, instead of
    // AssetHistorySection only starting it once it mounts (which only happened
    // after THIS fetch resolved and phase became 'ready' — a sequential waterfall
    // even though history only ever needs `assetId` from the route, never the
    // resolved asset). Re-fires on the same [assetId, attempt] as the asset fetch
    // so a "Coba lagi" retry gets a genuinely fresh history prefetch too, not a
    // stale one from the original failed attempt. If the asset turns out
    // notfound/forbidden/error, AssetHistorySection never mounts and this
    // prefetch's result is simply never consumed — harmless, and the identical
    // backend authorization check on `/api/assets/{id}/mutations` runs regardless
    // of whether anything reads the response (see AssetHistorySection's docblock).
    const historyPrefetchRef = useRef(null);
    useEffect(() => {
        const request = getAssetMutations(assetId, { page: 1 });
        request.catch(() => {}); // avoid an unhandled-rejection warning if never consumed below
        historyPrefetchRef.current = request;
    }, [assetId, attempt]);

    useEffect(() => {
        let alive = true;
        setPhase('loading');

        api.get(`/api/assets/${encodeURIComponent(assetId)}`)
            .then((res) => {
                if (!alive) return;
                setAsset(res?.data ?? null);
                setPhase('ready');
            })
            .catch((e) => {
                if (!alive) return;
                if (e instanceof ApiError && e.status === 401) {
                    refreshUser();
                    return;
                }
                if (e instanceof ApiError && e.status === 403) setPhase('forbidden');
                else if (e instanceof ApiError && e.status === 404) setPhase('notfound');
                else setPhase('error');
            });

        return () => {
            alive = false;
        };
    }, [assetId, attempt, refreshUser]);

    const retry = useCallback(() => setAttempt((n) => n + 1), []);

    const closeDialog = useCallback(() => {
        if (busy) return;
        setAction(null);
        setActionError('');
    }, [busy]);

    /**
     * Run a lifecycle request. `request()` either returns the fresh asset resource
     * (write-off / unwrite-off / restore) or resolves with nothing (soft delete → 204,
     * followed by a re-read so the trash view can render).
     */
    const runAction = async (request, successMsg, { refetch = false } = {}) => {
        setBusy(true);
        setActionError('');
        try {
            const res = await request();
            let next = res?.data ?? null;
            if (refetch || !next) {
                const fresh = await api.get(`/api/assets/${encodeURIComponent(assetId)}`);
                next = fresh?.data ?? null;
            }
            setBusy(false);
            setAction(null);
            if (next) setAsset(next);
            else setAttempt((n) => n + 1); // fall back to the full reload path
            setFlash(successMsg);
            setHistoryRefreshKey((n) => n + 1);
        } catch (e) {
            setBusy(false);
            if (e instanceof ApiError) {
                if (e.status === 401) {
                    refreshUser();
                    return;
                }
                if (e.status === 404) {
                    setAction(null);
                    navigate(backTo);
                    return;
                }
                if (e.status === 403) {
                    setActionError('Anda tidak memiliki izin untuk tindakan ini.');
                    return;
                }
                if (e.status === 409) {
                    setActionError(e.message || 'Status aset sudah berubah. Muat ulang halaman.');
                    return;
                }
                if (e.status === 422 && e.errors) {
                    setActionError(
                        Object.values(e.errors)[0]?.[0] ?? 'Data yang dikirim tidak valid.',
                    );
                    return;
                }
                setActionError(e.message || 'Gagal memproses. Coba lagi.');
                return;
            }
            setActionError('Terjadi kesalahan tak terduga. Coba lagi.');
        }
    };

    const doWriteOff = () =>
        runAction(
            () =>
                api.post(`/api/assets/${encodeURIComponent(assetId)}/write-off`, {
                    written_off_on: woDate,
                    written_off_note: woNote.trim() || null,
                }),
            'Aset ditandai write-off.',
        );
    const doUnwriteOff = () =>
        runAction(
            () => api.post(`/api/assets/${encodeURIComponent(assetId)}/unwrite-off`),
            'Status write-off dibatalkan.',
        );
    const doDelete = () =>
        runAction(
            () => api.delete(`/api/assets/${encodeURIComponent(assetId)}`),
            'Aset dipindahkan ke Trash.',
            { refetch: true },
        );
    const doRestore = () =>
        runAction(
            () => api.post(`/api/assets/${encodeURIComponent(assetId)}/restore`),
            'Aset berhasil dipulihkan.',
        );

    const doPrintLabel = async (size) => {
        setLabelBusy(true);
        setLabelError('');
        try {
            await printAssetLabel(assetId, size);
        } catch (e) {
            setLabelError(e?.message || 'Gagal membuat label. Coba lagi.');
        } finally {
            setLabelBusy(false);
        }
    };

    const copyCode = async () => {
        try {
            await navigator.clipboard.writeText(asset.asset_code);
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            // no clipboard access (plain http or denied): the code is on screen to select
        }
    };

    /** Condition straight from this page: the ordinary asset update, so it is logged and can be reverted. */
    const changeCondition = async (condition) => {
        if (condition === asset.condition) return;
        setConditionBusy(true);
        setConditionError('');
        try {
            const res = await api.patch(`/api/assets/${encodeURIComponent(assetId)}`, {
                location_code: asset.location.code,
                category_code: asset.category.code,
                subcategory_code: asset.subcategory.code,
                room_id: asset.room?.id ?? null,
                condition,
            });
            if (res?.data) setAsset(res.data);
            setFlash(
                `Kondisi diubah menjadi ${CONDITION_CHOICES.find((c) => c.value === condition).label}.`,
            );
            setHistoryRefreshKey((n) => n + 1);
        } catch (e) {
            if (e instanceof ApiError && e.status === 401) {
                refreshUser();
                return;
            }
            const first =
                e instanceof ApiError && e.errors ? Object.values(e.errors)[0]?.[0] : null;
            setConditionError(first ?? e?.message ?? 'Kondisi gagal diubah. Coba lagi.');
        } finally {
            setConditionBusy(false);
        }
    };

    if (phase === 'loading') return <DetailSkeleton />;

    if (phase === 'notfound') {
        return (
            <CenteredState
                backTo={backTo}
                backLabel={backLabel}
                title="Aset tidak ditemukan"
                message="Aset yang Anda cari tidak tersedia atau mungkin sudah dihapus permanen."
            />
        );
    }
    if (phase === 'forbidden') {
        return (
            <CenteredState
                backTo={backTo}
                backLabel={backLabel}
                title="Akses ditolak"
                message="Anda tidak memiliki izin untuk melihat aset ini."
            />
        );
    }
    if (phase === 'error' || !asset) {
        return (
            <CenteredState
                backTo={backTo}
                backLabel={backLabel}
                title="Gagal memuat data aset"
                message="Terjadi kendala saat memuat data. Silakan coba lagi."
                action={
                    <button type="button" onClick={retry} className="btn btn-md btn-primary mt-4">
                        Coba lagi
                    </button>
                }
            />
        );
    }

    const name = asset.subcategory?.name ?? asset.category?.name ?? 'Aset';
    const roomLabel = asset.room?.name ?? null;
    const isTrashed = asset.is_trashed === true;

    return (
        <div className="space-y-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <BackLink to={backTo} label={backLabel} />

                {canWriteInventory && !isTrashed && (
                    <div className="flex flex-wrap gap-2">
                        <Link
                            to={`/inventory/${asset.id}/edit`}
                            state={{ from }}
                            className="btn btn-md"
                        >
                            Edit
                        </Link>
                        {asset.is_written_off ? (
                            <button
                                type="button"
                                onClick={() => setAction('unwriteoff')}
                                className="btn btn-md"
                            >
                                Batalkan Write-off
                            </button>
                        ) : (
                            <button
                                type="button"
                                onClick={() => {
                                    setWoDate(todayISO());
                                    setWoNote('');
                                    setAction('writeoff');
                                }}
                                className="btn btn-md"
                            >
                                Tandai Write-off
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={() => setAction('delete')}
                            className="btn btn-md btn-danger"
                        >
                            Hapus Aset
                        </button>
                        {/* Label printing is its own ability (`assets.printLabel`), so
                this button is gated separately here rather than folded into
                canWriteInventory. unit_admin holds it for its own location. */}
                        {canPrintLabels && (
                            <PrintLabelMenu
                                onSelect={doPrintLabel}
                                busy={labelBusy}
                                align="right"
                                buttonClassName="btn btn-md"
                            />
                        )}
                    </div>
                )}

                {can('assets.restore') && isTrashed && (
                    <button
                        type="button"
                        onClick={() => setAction('restore')}
                        className="btn btn-md btn-primary"
                    >
                        Restore Aset
                    </button>
                )}
            </div>

            {flash && (
                <div className="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-2.5 text-sm text-emerald-800">
                    {flash}
                </div>
            )}

            {conditionError && (
                <div
                    role="alert"
                    className="rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800"
                >
                    {conditionError}
                </div>
            )}

            {labelError && (
                <div className="rounded-2xl border border-red-200 bg-red-50 px-4 py-2.5 text-sm text-red-800">
                    {labelError}
                </div>
            )}

            {isTrashed && (
                <div className="rounded-2xl border border-gray-300 bg-gray-100 px-4 py-3 text-sm">
                    <p className="font-medium text-gray-900">Aset berada di Trash</p>
                    <p className="mt-1 text-gray-600">
                        Record ini masih tersimpan di sistem (kode aset {asset.asset_code}
                        {asset.sequence_no != null ? `, nomor urut ${asset.sequence_no}` : ''}) dan
                        dapat dipulihkan oleh pengguna yang memiliki akses pemulihan aset. Kode aset
                        tidak akan digunakan ulang.
                    </p>
                </div>
            )}

            {/* identity */}
            <header className="panel flex flex-col gap-3 p-5 sm:p-[22px]">
                <div className="flex flex-wrap gap-1.5">
                    <UnitBadge code={asset.location?.code} name={asset.location?.name} />
                    <ConditionBadge value={asset.condition} emptyLabel={MISSING} />
                    <StatusBadge trashed={isTrashed} writtenOff={asset.is_written_off} />
                    {isManualNumbering(asset) && <ManualNumberBadge />}
                    {asset.has_temporary_number && <TemporaryNumberBadge />}
                </div>
                <div>
                    <h1 className="text-[28px] leading-tight font-bold text-ink">{name}</h1>
                    <p className="mt-0.5 text-sm text-muted">
                        {[asset.brand_model, roomLabel ?? 'Belum dipetakan']
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <span className="sr-only">Kode Aset</span>
                    <span className="font-mono text-lg font-bold break-all text-ink">
                        {asset.asset_code}
                    </span>
                    <button
                        type="button"
                        onClick={copyCode}
                        className="btn btn-sm"
                        aria-live="polite"
                    >
                        <Icon name={copied ? 'check' : 'copy'} size={15} />
                        {copied ? 'Tersalin' : 'Salin kode'}
                    </button>
                </div>
            </header>

            {asset.is_written_off && (
                <div className="rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                    <p className="font-medium">Aset ini berstatus write-off.</p>
                    <p className="mt-1 text-amber-800">
                        {asset.written_off_on
                            ? `Tanggal write-off: ${formatDate(asset.written_off_on)}`
                            : 'Tanggal write-off tidak dicatat.'}
                    </p>
                    {asset.written_off_note && (
                        <p className="mt-1 text-amber-800">Catatan: {asset.written_off_note}</p>
                    )}
                </div>
            )}

            <Tabs label="Bagian detail aset" tabs={DETAIL_TABS} active={tab} onChange={setTab} />

            {/* All three stay mounted: switching tabs never drops a photo being uploaded or a loaded history. */}
            <div
                role="tabpanel"
                aria-labelledby="tab-info"
                hidden={tab !== 'info'}
                className="enter"
            >
                <div className="grid items-start gap-4 lg:grid-cols-2">
                    <div className="flex flex-col gap-4">
                        <Section title="Informasi Aset">
                            <Row label="Kategori">{asset.category?.name}</Row>
                            <Row label="Subkategori">{asset.subcategory?.name}</Row>
                            <Row label="Lokasi">{asset.location?.name}</Row>
                            <Row label="Ruangan">
                                {roomLabel ?? (
                                    <span className="text-gray-400">
                                        Belum dipetakan
                                        {asset.room_raw_value && (
                                            <span className="block text-xs">
                                                Data asal: {asset.room_raw_value}
                                            </span>
                                        )}
                                    </span>
                                )}
                            </Row>
                            <Row label="Tahun">{asset.asset_year}</Row>
                            <Row label="Metode Penomoran">
                                {numberingMethodLabel(asset.numbering_method)}
                            </Row>
                            {!isManualNumbering(asset) && (
                                <Row label="Nomor Urut">{asset.sequence_no}</Row>
                            )}
                        </Section>

                        <Section title="Kondisi & Status">
                            <Row label="Kondisi">
                                {canWriteInventory && !isTrashed ? (
                                    <span
                                        role="group"
                                        aria-label="Ubah kondisi"
                                        className="flex flex-wrap gap-2"
                                    >
                                        {CONDITION_CHOICES.map((c) => (
                                            <button
                                                key={c.value}
                                                type="button"
                                                disabled={conditionBusy}
                                                aria-pressed={asset.condition === c.value}
                                                onClick={() => changeCondition(c.value)}
                                                className={`btn btn-sm ${asset.condition === c.value ? 'btn-on' : ''}`}
                                            >
                                                {c.label}
                                            </button>
                                        ))}
                                        {!asset.condition && (
                                            <span className="self-center font-normal text-muted">
                                                {MISSING}
                                            </span>
                                        )}
                                    </span>
                                ) : (
                                    <ConditionBadge value={asset.condition} emptyLabel={MISSING} />
                                )}
                            </Row>
                            <Row label="Status">{statusText(asset)}</Row>
                        </Section>
                    </div>

                    <div className="flex flex-col gap-4">
                        <Section title="Spesifikasi">
                            <Row label="Merek / Model">{asset.brand_model}</Row>
                            <Row label="Nomor Seri">{asset.serial_no}</Row>
                            <Row label="Bahan">{asset.material}</Row>
                            <Row label="Tanggal Pembelian">{formatDate(asset.purchase_date)}</Row>
                            <Row label="Sumber">{assetSourceLabel(asset.asset_source)}</Row>
                            <Row label="Keterangan Sumber">{asset.funding_source}</Row>
                            {asset.detail_type && (
                                <Row label="Jenis / Tipe">{asset.detail_type}</Row>
                            )}
                            {asset.capacity_note && (
                                <Row label="Kapasitas">{asset.capacity_note}</Row>
                            )}
                            <Row label="Jumlah">
                                {asset.quantity != null ? `${asset.quantity} unit` : null}
                            </Row>
                        </Section>

                        {asset.notes && (
                            <Section title="Catatan" list={false}>
                                <p className="px-5 pt-1 pb-5 text-sm leading-relaxed whitespace-pre-line text-ink">
                                    {asset.notes}
                                </p>
                            </Section>
                        )}
                    </div>
                </div>
            </div>

            {/* Foto Aset — add/view/delete lives here only (never on the create/edit form). */}
            <div
                role="tabpanel"
                aria-labelledby="tab-photos"
                hidden={tab !== 'photos'}
                className="enter"
            >
                <AssetPhotosSection
                    assetId={asset.id}
                    canManage={can('assets.edit')}
                    isTrashed={isTrashed}
                    onChanged={() => setHistoryRefreshKey((n) => n + 1)}
                />
            </div>

            <div
                role="tabpanel"
                aria-labelledby="tab-history"
                hidden={tab !== 'history'}
                className="enter"
            >
                <AssetHistorySection
                    assetId={asset.id}
                    refreshSignal={historyRefreshKey}
                    canRevert={can('assets.revert')}
                    initialFetch={historyPrefetchRef.current}
                    onReverted={(reverted) => {
                        const updated = reverted.find((a) => a.id === asset.id);
                        if (updated) setAsset(updated);
                        // the message of the change that was just undone is no longer true
                        setFlash('');
                    }}
                />
            </div>

            {/* ---- lifecycle dialogs ---- */}
            <LifecycleConfirmDialog
                open={action === 'delete'}
                title="Hapus aset ini?"
                tone="danger"
                confirmLabel="Hapus Aset"
                busy={busy}
                error={actionError}
                onConfirm={doDelete}
                onClose={closeDialog}
            >
                <p>
                    Aset <span className="font-mono text-gray-900">{asset.asset_code}</span> akan
                    dihapus dari daftar aset aktif.
                </p>
                <p>
                    Data <span className="font-medium text-gray-900">tidak</span> dihapus dari
                    database — record tetap tersimpan dan dapat dipulihkan oleh pengguna yang
                    memiliki akses pemulihan aset. Nomor aset tidak akan digunakan ulang.
                </p>
            </LifecycleConfirmDialog>

            <LifecycleConfirmDialog
                open={action === 'writeoff'}
                title="Tandai aset sebagai write-off?"
                confirmLabel="Tandai Write-off"
                busy={busy}
                error={actionError}
                confirmDisabled={!woDate}
                onConfirm={doWriteOff}
                onClose={closeDialog}
            >
                <p>
                    Write-off <span className="font-medium text-gray-900">tidak</span> menghapus
                    record aset dari sistem. Aset tetap tercatat, statusnya menjadi{' '}
                    <span className="font-medium">Write-off</span>.
                </p>
                <div className="pt-1">
                    <label
                        htmlFor="wo-date"
                        className="mb-1 block text-xs font-medium text-gray-700"
                    >
                        Tanggal write-off <span className="text-red-600">*</span>
                    </label>
                    <input
                        id="wo-date"
                        type="date"
                        value={woDate}
                        max={todayISO()}
                        onChange={(e) => setWoDate(e.target.value)}
                        className="field w-full"
                    />
                </div>
                <div>
                    <label
                        htmlFor="wo-note"
                        className="mb-1 block text-xs font-medium text-gray-700"
                    >
                        Catatan (opsional)
                    </label>
                    <textarea
                        id="wo-note"
                        rows={2}
                        value={woNote}
                        maxLength={255}
                        onChange={(e) => setWoNote(e.target.value)}
                        className="field w-full"
                    />
                </div>
            </LifecycleConfirmDialog>

            <LifecycleConfirmDialog
                open={action === 'unwriteoff'}
                title="Batalkan status write-off?"
                confirmLabel="Batalkan Write-off"
                busy={busy}
                error={actionError}
                onConfirm={doUnwriteOff}
                onClose={closeDialog}
            >
                <p>
                    Status write-off akan dibatalkan dan aset kembali berstatus aktif. Kode aset dan
                    nomor urut tidak berubah.
                </p>
            </LifecycleConfirmDialog>

            <LifecycleConfirmDialog
                open={action === 'restore'}
                title="Pulihkan aset dari Trash?"
                confirmLabel="Restore Aset"
                busy={busy}
                error={actionError}
                onConfirm={doRestore}
                onClose={closeDialog}
            >
                <p>
                    Pulihkan aset ini ke daftar aset aktif? Record yang sama akan aktif kembali —
                    ID, kode aset{' '}
                    <span className="font-mono text-gray-900">{asset.asset_code}</span>
                    {isManualNumbering(asset) ? '' : ', dan nomor urut'} tetap sama.
                </p>
            </LifecycleConfirmDialog>
        </div>
    );
}
