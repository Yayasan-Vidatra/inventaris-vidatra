import { formatNumber, formatPercent } from '../../lib/chartData';
import ChartCard from './ChartCard';
import SegmentBar from './SegmentBar';

/**
 * 100% stacked bar + legend (Sumber, Kondisi). The legend always lists every item,
 * zero ones included, with count and percentage, so nothing depends on colour alone.
 * `items`: [{ key, label, value, color }]. With `onSelect(key)` each legend line is a
 * button that filters by it; `selected` lists the keys filtered now.
 */
export default function StackedBarCard({ title, items, onSelect, selected = [], className }) {
    const total = items.reduce((sum, item) => sum + item.value, 0);
    const Item = onSelect ? 'button' : 'div';

    return (
        <ChartCard title={title} className={className}>
            <SegmentBar items={items} label={title} className="h-[18px]" />
            <ul className="flex flex-col gap-0.5 text-sm text-ink">
                {items.map((item) => (
                    <li key={item.label}>
                        <Item
                            {...(onSelect && {
                                type: 'button',
                                onClick: () => onSelect(item.key),
                                'aria-pressed': selected.includes(item.key),
                            })}
                            className={`flex items-center gap-2.5 text-left ${onSelect ? 'option -mx-2.5 w-[calc(100%+1.25rem)] px-2.5 py-1.5' : 'py-1'}`}
                        >
                            <span
                                aria-hidden="true"
                                className="h-2.5 w-2.5 shrink-0 rounded-[3px]"
                                style={{ backgroundColor: item.color }}
                            />
                            <span className="min-w-0 flex-1">{item.label}</span>
                            <span className="font-bold tabular-nums">{formatNumber(item.value)}</span>
                            <span className="w-[52px] text-right text-muted tabular-nums">
                                {formatPercent(item.value, total)}
                            </span>
                        </Item>
                    </li>
                ))}
            </ul>
        </ChartCard>
    );
}
