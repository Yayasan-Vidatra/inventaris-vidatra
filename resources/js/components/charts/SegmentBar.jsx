import { formatPercent } from '../../lib/chartData';

/** 100% stacked bar. `items`: [{ label, value, color }]; zero items draw nothing. */
export default function SegmentBar({ items, label, className = 'h-2.5', track = 'bg-track' }) {
    const total = items.reduce((sum, item) => sum + item.value, 0);
    const shown = items.filter((item) => item.value > 0);

    return (
        <span
            role="img"
            aria-label={`${label}: ${shown.map((i) => `${i.label} ${i.value}`).join(', ') || 'tidak ada data'}`}
            className={`flex w-full gap-0.5 overflow-hidden rounded-full ${track} ${className}`}
        >
            {shown.map((item) => (
                <span
                    key={item.label}
                    title={`${item.label}: ${item.value} (${formatPercent(item.value, total)})`}
                    className="grow-bar h-full"
                    style={{ width: `${(item.value / total) * 100}%`, backgroundColor: item.color }}
                />
            ))}
        </span>
    );
}
