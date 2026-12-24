import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';

import { useAuth } from '../auth/AuthContext';
import ChartCard from '../components/charts/ChartCard';
import KpiRow from '../components/charts/KpiRow';
import SegmentBar from '../components/charts/SegmentBar';
import StackedBarCard from '../components/charts/StackedBarCard';
import YearColumnsCard, { oldYearLimit } from '../components/charts/YearColumnsCard';
import DashboardRooms from '../components/dashboard/DashboardRooms';
import LocationCards from '../components/dashboard/LocationCards';
import Icon from '../components/Icon';
import { api, ApiError } from '../lib/api';
import { recentMutationSummary } from '../lib/assetHistory';
import { conditionItems, countActive, formatNumber, formatPercent, sourceItems } from '../lib/chartData';
import { inventoryLink, ROOMLESS } from '../lib/inventoryQuery';

/** One recent change; opens the asset when the snapshot says which one it was. */
function MutationItem({ mutation: m }) {
    const item = recentMutationSummary(m);
    const assetId = m.after_snapshot?.id ?? m.before_snapshot?.id ?? null;
    const code = m.after_snapshot?.asset_code ?? m.before_snapshot?.asset_code ?? null;
    const date = m.mutation_date
        ? new Date(`${m.mutation_date}T00:00:00`).toLocaleDateString('id-ID', {
              day: 'numeric',
              month: 'short',
              year: 'numeric',
          })
        : null;

    const body = (
        <>
            <span aria-hidden="true" className="mt-1.5 h-2.5 w-2.5 shrink-0 rounded-full bg-accent" />
            <span className="flex min-w-0 flex-col gap-0.5">
                <b className="break-words">
                    {item.kind === 'move' ? `${item.from ?? '—'} → ${item.to ?? '—'}` : item.label}
                </b>
                {code && <span className="font-mono text-[13px] break-all">{code}</span>}
                <span className="text-[13px] text-muted">
                    {[date, m.performed_by?.name].filter(Boolean).join(' · ')}
                </span>
            </span>
        </>
    );
    const box = '-mx-2.5 flex items-start gap-3 rounded-2xl px-2.5 py-2 text-sm';

    return (
        <li>
            {assetId ? (
                <Link to={`/inventory/${assetId}`} className={`option ${box}`}>
                    {body}
                </Link>
            ) : (
                <div className={box}>{body}</div>
            )}
        </li>
    );
}

/**
 * Dashboard (design: docs/desain_ui.md). Everything but the "Aset per Ruangan" table comes
 * from one `GET /api/dashboard`; the table pages through `GET /api/dashboard/rooms` on its
 * own. Every number that stands for a set of assets links to Inventaris with exactly the
 * filters that produce that number.
 */
export default function Dashboard() {
    const { user, refreshUser, isUnitAdmin, locationCode, canImport, canViewReports, canWriteInventory } = useAuth();
    const [status, setStatus] = useState('loading'); // loading | ready | error
    const [data, setData] = useState(null);
    const [error, setError] = useState('');

    useEffect(() => {
        let alive = true;

        api.get('/api/dashboard')
            .then((res) => {
                if (alive) {
                    setData(res?.data ?? null);
                    setStatus('ready');
                }
            })
            .catch((e) => {
                if (!alive) return;
                if (e instanceof ApiError && (e.status === 401 || e.status === 403)) {
                    // let the auth layer drop us back to /login
                    refreshUser();
                    return;
                }
                setError(e instanceof ApiError ? e.message : 'Gagal memuat dashboard.');
                setStatus('error');
            });

        return () => {
            alive = false;
        };
    }, [refreshUser]);

    const byLocation = useMemo(() => data?.by_location ?? [], [data]);
    const byCategory = data?.by_category ?? [];

    // a unit_admin's data is limited to their own location, so that is the only useful filter choice
    const roomLocations = useMemo(
        () =>
            byLocation.filter((l) =>
                isUnitAdmin ? l.code === locationCode : l.is_active !== false || l.asset_count > 0,
            ),
        [byLocation, isUnitAdmin, locationCode],
    );

    if (status === 'loading') {
        return <p className="text-sm text-muted">Memuat dashboard…</p>;
    }

    if (status === 'error') {
        return (
            <div className="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{error}</div>
        );
    }

    const summary = data?.summary ?? {};
    const insights = data?.insights ?? {};
    const quality = insights.quality ?? {};
    const condition = insights.active_condition ?? {};
    const total = summary.total_assets ?? 0;
    const active = summary.active_assets ?? 0;
    const needRepair = (condition.kurang_baik ?? 0) + (condition.rusak_berat ?? 0);
    const unknownYear = total - (quality.known_year ?? 0);
    const years = insights.by_year ?? [];
    const oldAssets = years.filter((y) => y.year <= oldYearLimit()).reduce((sum, y) => sum + y.asset_count, 0);
    const scopeName = isUnitAdmin
        ? (byLocation.find((l) => l.code === locationCode)?.name ?? locationCode)
        : 'semua lokasi';
    const locations = insights.by_location ?? [];
    const today = new Date().toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });

    const todos = [
        {
            key: 'temporary',
            count: quality.temporary_number ?? 0,
            title: 'Ganti nomor sementara',
            unit: 'aset belum punya nomor tetap',
            icon: 'tag',
            tone: 'bg-red-50 text-red-700',
            filters: { number_status: ['temporary'] },
        },
        {
            key: 'broken',
            count: condition.rusak_berat ?? 0,
            title: 'Cek aset rusak berat',
            unit: 'aset aktif rusak berat',
            icon: 'warn',
            tone: 'bg-amber-50 text-amber-700',
            filters: { condition: ['rusak_berat'], is_written_off: ['0'] },
        },
        {
            key: 'source',
            count: total - (quality.known_source ?? 0),
            title: 'Lengkapi sumber',
            unit: 'aset belum diberi keterangan sumber',
            icon: 'edit',
            tone: 'bg-gray-100 text-gray-700',
            filters: { asset_source: ['belum_diberi_keterangan'] },
        },
        {
            key: 'room',
            count: total - (quality.with_room ?? 0),
            title: 'Tentukan ruangan',
            unit: 'aset belum punya ruangan',
            icon: 'room',
            tone: 'bg-chip text-chip-fg',
            filters: { room_id: [ROOMLESS] },
        },
        {
            key: 'condition',
            count: condition.unknown ?? 0,
            title: 'Isi kondisi',
            unit: 'aset aktif belum diisi kondisinya',
            icon: 'check',
            tone: 'bg-emerald-50 text-emerald-700',
            filters: { condition: ['unknown'], is_written_off: ['0'] },
        },
    ].filter((t) => t.count > 0);

    return (
        <div className="flex flex-col gap-5 text-ink">
            <header className="flex flex-wrap items-end justify-between gap-4">
                <div className="flex flex-col gap-1">
                    <h1 className="text-[28px] leading-tight font-bold">Halo, {user?.name?.split(' ')[0] ?? ''}</h1>
                    <p className="text-sm text-muted">
                        Ringkasan aset per {today} · {scopeName}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2.5">
                    {canViewReports && (
                        <Link to="/reports" className="btn">
                            <Icon name="report" /> Laporan
                        </Link>
                    )}
                    {canWriteInventory && (
                        <Link to="/inventory/new" className="btn btn-primary">
                            <Icon name="plus" /> Tambah Aset
                        </Link>
                    )}
                </div>
            </header>

            <KpiRow
                items={[
                    {
                        label: 'Total aset',
                        value: total,
                        note: isUnitAdmin
                            ? `${countActive(byCategory)} kategori`
                            : `${countActive(byLocation)} lokasi · ${countActive(byCategory)} kategori`,
                        to: inventoryLink(),
                    },
                    {
                        label: 'Aset aktif',
                        value: active,
                        note: `${formatPercent(condition.baik ?? 0, active)} kondisi baik`,
                        to: inventoryLink({ is_written_off: ['0'] }),
                    },
                    {
                        label: 'Perlu perbaikan',
                        value: needRepair,
                        note: `${formatNumber(condition.kurang_baik)} kurang baik · ${formatNumber(condition.rusak_berat)} rusak berat`,
                        tone: needRepair > 0 ? 'warning' : undefined,
                        to: inventoryLink({ condition: ['kurang_baik', 'rusak_berat'], is_written_off: ['0'] }),
                    },
                    {
                        label: 'Nomor sementara',
                        value: quality.temporary_number ?? 0,
                        note: `${formatPercent(quality.temporary_number ?? 0, total)} dari semua aset`,
                        tone: quality.temporary_number > 0 ? 'danger' : undefined,
                        to: inventoryLink({ number_status: ['temporary'] }),
                    },
                    {
                        label: 'Ditulis off',
                        value: summary.written_off ?? 0,
                        note: 'tidak dipakai lagi',
                        to: inventoryLink({ is_written_off: ['1'] }),
                    },
                ]}
            />

            {locations.length > 1 && <LocationCards locations={locations} canImport={canImport} />}

            <div className="flex flex-wrap items-stretch gap-4">
                {/* one unit only (unit_admin): its card shares the row instead of stretching across the page */}
                {locations.length === 1 && (
                    <LocationCards locations={locations} canImport={canImport} className="flex-[1_1_260px]" />
                )}
                <ChartCard title="Kondisi per kategori" aside="aset aktif" className="flex-[1_1_360px]">
                    <ul className="flex flex-col gap-1">
                        {(insights.by_category ?? []).map((c) => {
                            const items = conditionItems(c.active_condition);
                            const inUse = items.reduce((sum, i) => sum + i.value, 0);
                            const bad = c.active_condition.kurang_baik + c.active_condition.rusak_berat;

                            return (
                                <li key={c.code}>
                                    <Link
                                        to={inventoryLink({ category_code: [c.code], is_written_off: ['0'] })}
                                        className="option -mx-2.5 flex flex-col gap-2 px-2.5 py-2 text-sm"
                                    >
                                        <span className="flex justify-between gap-3">
                                            <b className="min-w-0">{c.name}</b>
                                            <span className="text-right tabular-nums">
                                                {formatNumber(inUse)}
                                                {bad > 0 && (
                                                    <b className="text-amber-700">
                                                        {' '}
                                                        · {formatNumber(bad)} perlu perbaikan
                                                    </b>
                                                )}
                                            </span>
                                        </span>
                                        <SegmentBar items={items} label={`Kondisi ${c.name}`} className="h-3" />
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                    <ul className="mt-auto flex flex-wrap gap-x-4 gap-y-1.5 text-[13px] text-muted">
                        {conditionItems().map((c) => (
                            <li key={c.key} className="flex items-center gap-2">
                                <span
                                    aria-hidden="true"
                                    className="h-2.5 w-2.5 rounded-[3px]"
                                    style={{ backgroundColor: c.color }}
                                />
                                {c.label}
                            </li>
                        ))}
                    </ul>
                </ChartCard>

                <YearColumnsCard
                    title="Tahun perolehan"
                    aside={`${formatNumber(quality.known_year)} aset`}
                    rows={years}
                    className="flex-[1_1_360px]"
                >
                    <p className="text-sm leading-relaxed text-gray-700">
                        {oldAssets > 0 && (
                            <>
                                <b>{formatNumber(oldAssets)} aset berumur 10 tahun atau lebih.</b>{' '}
                            </>
                        )}
                        {unknownYear > 0 &&
                            `${formatNumber(unknownYear)} aset tidak masuk grafik karena tahun perolehannya belum diketahui.`}
                    </p>
                </YearColumnsCard>
            </div>

            <div className="flex flex-wrap items-stretch gap-4">
                <StackedBarCard
                    title="Aset per Sumber"
                    items={sourceItems(data?.by_source)}
                    className="flex-[1_1_280px]"
                />

                <ChartCard title="Kelengkapan data" className="flex-[1_1_260px]">
                    <ul className="flex flex-col gap-4 text-sm">
                        {[
                            ['Nomor tetap', quality.permanent_number],
                            ['Sumber terisi', quality.known_source],
                            ['Tahun perolehan diketahui', quality.known_year],
                            ['Merek terisi', quality.with_brand],
                        ].map(([label, value = 0]) => (
                            <li key={label} className="flex flex-col gap-1.5">
                                <span className="flex justify-between gap-2">
                                    {label}
                                    <b className="tabular-nums">{formatPercent(value, total)}</b>
                                </span>
                                <span className="block h-2.5 overflow-hidden rounded-full bg-track">
                                    <span
                                        className="grow-bar block h-full rounded-full bg-bar"
                                        style={{ width: `${total ? (value / total) * 100 : 0}%` }}
                                    />
                                </span>
                                <span className="text-[13px] text-muted tabular-nums">
                                    {formatNumber(value)} dari {formatNumber(total)}
                                </span>
                            </li>
                        ))}
                    </ul>
                </ChartCard>

                <ChartCard title="Perlu ditindaklanjuti" className="flex-[1_1_300px]">
                    {todos.length === 0 ? (
                        <p className="text-sm text-muted">Tidak ada. Semua data sudah lengkap.</p>
                    ) : (
                        <ul className="flex flex-col gap-1">
                            {todos.map((t) => (
                                <li key={t.key}>
                                    <Link
                                        to={inventoryLink(t.filters)}
                                        className="option -mx-2.5 flex items-center gap-3 rounded-2xl px-2.5 py-2"
                                    >
                                        <span
                                            className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-[13px] ${t.tone}`}
                                        >
                                            <Icon name={t.icon} />
                                        </span>
                                        <span className="flex min-w-0 flex-1 flex-col">
                                            <b className="text-sm">{t.title}</b>
                                            <span className="text-[13px] text-muted">
                                                {formatNumber(t.count)} {t.unit}
                                            </span>
                                        </span>
                                        <span className="arrow" aria-hidden="true">
                                            →
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </ChartCard>
            </div>

            <div className="flex flex-wrap items-start gap-4">
                <DashboardRooms locations={roomLocations} className="flex-[3_1_520px]" />

                <ChartCard title="Mutasi terbaru" className="flex-[1_1_280px]">
                    {(data?.recent_mutations ?? []).length === 0 ? (
                        <p className="text-sm text-muted">Belum ada mutasi.</p>
                    ) : (
                        <ol className="flex flex-col gap-1">
                            {data.recent_mutations.map((m) => (
                                <MutationItem key={m.id} mutation={m} />
                            ))}
                        </ol>
                    )}
                </ChartCard>
            </div>
        </div>
    );
}
