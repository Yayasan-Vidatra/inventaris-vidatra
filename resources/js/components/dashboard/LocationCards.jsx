import { Link } from 'react-router-dom';

import { conditionItems, formatNumber, formatPercent, sourceItems } from '../../lib/chartData';
import { inventoryLink } from '../../lib/inventoryQuery';
import SegmentBar from '../charts/SegmentBar';
import { unitColors } from '../UnitBadge';

/** "Baik 2.843 · Kurang 7": the conditions that occur, as text under the bar. */
const conditionText = (items) =>
    items
        .filter((i) => i.value > 0)
        .map((i) => `${i.label} ${formatNumber(i.value)}`)
        .join(' · ') || 'Tidak ada aset aktif';

function sourceText(items, total) {
    const top = [...items].sort((a, b) => b.value - a.value)[0];
    return top.value === total ? `Semua ${top.label}` : `${formatPercent(top.value, total)} ${top.label}`;
}

function Card({ location: l, total, canImport }) {
    const colors = unitColors(l.code);
    const tag = (
        <span
            className="rounded-full bg-surface px-3 py-1.5 font-display text-[15px] leading-tight font-bold"
            style={{ color: colors.color }}
        >
            {l.name}
        </span>
    );
    const box = 'card-link gap-3.5 rounded-3xl border-transparent p-5';

    if (l.asset_count === 0) {
        const inner = (
            <>
                <span className="flex">{tag}</span>
                <span className="flex flex-col gap-1">
                    <span className="font-display text-[42px] leading-none font-extrabold">0</span>
                    <span className="text-sm">aset</span>
                </span>
                <span className="text-sm leading-relaxed">Belum ada data aset {l.name} di sistem.</span>
                {canImport && (
                    <span className="mt-auto text-sm font-bold">
                        Import data {l.name}{' '}
                        <span className="arrow" aria-hidden="true">
                            →
                        </span>
                    </span>
                )}
            </>
        );
        return canImport ? (
            <Link to="/imports" className={box} style={colors}>
                {inner}
            </Link>
        ) : (
            <div className="flex flex-col gap-3.5 rounded-3xl p-5" style={colors}>
                {inner}
            </div>
        );
    }

    const conditions = conditionItems(l.active_condition);
    const sources = sourceItems(l.by_source);

    return (
        <Link to={inventoryLink({ location_code: [l.code] })} className={box} style={colors}>
            <span className="flex items-center justify-between gap-2">
                {tag}
                <span className="text-[13px] font-bold tabular-nums">{formatPercent(l.asset_count, total)}</span>
            </span>
            <span className="flex flex-col gap-1">
                <span className="font-display text-[42px] leading-none font-extrabold tabular-nums">
                    {formatNumber(l.asset_count)}
                </span>
                <span className="text-sm">
                    aset · {formatNumber(l.room_count)} ruangan
                    {l.written_off > 0 && ` · ${formatNumber(l.written_off)} written-off`}
                </span>
            </span>
            <span className="flex flex-col gap-1.5 text-[13px]">
                <b>Kondisi aset aktif</b>
                <SegmentBar items={conditions} label={`Kondisi ${l.name}`} track="bg-surface" />
                <span>{conditionText(conditions)}</span>
            </span>
            <span className="flex flex-col gap-1.5 text-[13px]">
                <b>Sumber</b>
                <SegmentBar items={sources} label={`Sumber ${l.name}`} track="bg-surface" />
                <span>{sourceText(sources, l.asset_count)}</span>
            </span>
            <span className="flex flex-col gap-1.5 rounded-2xl bg-surface/65 p-3 text-[13px]">
                {l.top_subcategories.map((s) => (
                    <span key={`${s.category_code}.${s.code}`} className="flex justify-between gap-2">
                        <span className="min-w-0 truncate">{s.name}</span>
                        <b className="tabular-nums">{formatNumber(s.asset_count)}</b>
                    </span>
                ))}
            </span>
            <span className="mt-auto text-sm font-bold">
                Buka inventaris {l.name}{' '}
                <span className="arrow" aria-hidden="true">
                    →
                </span>
            </span>
        </Link>
    );
}

/** One coloured card per location: size, condition, sources and its most common items. */
export default function LocationCards({ locations, canImport, className = '' }) {
    const total = locations.reduce((sum, l) => sum + l.asset_count, 0);

    return (
        <section
            aria-label="Aset per lokasi"
            className={`grid grid-cols-[repeat(auto-fit,minmax(min(240px,100%),1fr))] gap-4 ${className}`}
        >
            {locations.map((l) => (
                <Card key={l.code} location={l} total={total} canImport={canImport} />
            ))}
        </section>
    );
}
