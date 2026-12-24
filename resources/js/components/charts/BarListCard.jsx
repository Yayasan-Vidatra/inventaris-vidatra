import { formatNumber } from '../../lib/chartData';
import ChartCard from './ChartCard';

/**
 * Single-colour horizontal bars (Lokasi, Kategori), largest first, label top-left
 * and count top-right. `rows`: [{ key, label, value, color? }]. With `onSelect(key)`
 * every row is a button that filters by it; `selected` lists the keys filtered now.
 */
export default function BarListCard({
    title,
    rows,
    onSelect,
    selected = [],
    className,
    emptyText = 'Belum ada data.',
}) {
    const sorted = [...rows].sort((a, b) => b.value - a.value || a.label.localeCompare(b.label, 'id'));
    const max = Math.max(1, ...sorted.map((r) => r.value));
    const Item = onSelect ? 'button' : 'div';

    return (
        <ChartCard title={title} className={className}>
            {sorted.length === 0 ? (
                <p className="text-sm text-muted">{emptyText}</p>
            ) : (
                <ul className="flex flex-col gap-1">
                    {sorted.map((row) => (
                        <li key={row.key}>
                            <Item
                                {...(onSelect && {
                                    type: 'button',
                                    onClick: () => onSelect(row.key),
                                    'aria-pressed': selected.includes(row.key),
                                })}
                                className={`flex flex-col gap-1.5 text-left text-sm text-ink ${onSelect ? 'option -mx-2.5 w-[calc(100%+1.25rem)] px-2.5 py-2' : 'w-full py-1.5'}`}
                            >
                                <span className="flex w-full justify-between gap-2">
                                    <span className="min-w-0 font-semibold break-words">{row.label}</span>
                                    <span className="font-bold tabular-nums">{formatNumber(row.value)}</span>
                                </span>
                                <span className="block h-2.5 w-full overflow-hidden rounded-full bg-track">
                                    <span
                                        className="grow-bar block h-full rounded-full bg-bar"
                                        style={{ width: `${(row.value / max) * 100}%` }}
                                    />
                                </span>
                            </Item>
                        </li>
                    ))}
                </ul>
            )}
        </ChartCard>
    );
}
