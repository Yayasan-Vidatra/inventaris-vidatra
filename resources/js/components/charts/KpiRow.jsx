import { Link } from 'react-router-dom';

import { formatNumber } from '../../lib/chartData';

const TONES = { danger: 'text-red-700', warning: 'text-amber-700' };

/**
 * KPI tiles that wrap instead of breaking at fixed breakpoints.
 * `items`: [{ label, value, note?, tone?, to?, onSelect?, pressed? }]. A tile with `to` or
 * `onSelect` opens or filters the matching assets and reacts to the pointer; a plain one
 * stays still. A string `value` is shown as given ("97,4%").
 */
export default function KpiRow({ items }) {
    return (
        <div className="grid grid-cols-[repeat(auto-fit,minmax(min(160px,100%),1fr))] gap-3.5">
            {items.map((item) => {
                const body = (
                    <>
                        <span className="flex w-full items-baseline justify-between gap-2 text-[13px] font-bold text-muted">
                            {item.label}
                            {item.to && (
                                <span className="arrow" aria-hidden="true">
                                    →
                                </span>
                            )}
                        </span>
                        <span
                            className={`font-display text-[32px] leading-none font-extrabold tabular-nums ${TONES[item.tone] ?? 'text-ink'}`}
                        >
                            {typeof item.value === 'string' ? item.value : formatNumber(item.value)}
                        </span>
                        {item.note && <span className="text-[13px] text-muted">{item.note}</span>}
                    </>
                );
                const box = 'flex flex-col gap-1.5 p-[18px]';

                if (item.to) {
                    return (
                        <Link key={item.label} to={item.to} className={`card-link ${box}`}>
                            {body}
                        </Link>
                    );
                }
                if (item.onSelect) {
                    return (
                        <button
                            key={item.label}
                            type="button"
                            onClick={item.onSelect}
                            aria-pressed={item.pressed ?? false}
                            className={`card-link ${box}`}
                        >
                            {body}
                        </button>
                    );
                }
                return (
                    <div key={item.label} className={`panel rounded-[20px] ${box}`}>
                        {body}
                    </div>
                );
            })}
        </div>
    );
}
