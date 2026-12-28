import { formatNumber } from '../../lib/chartData';
import ChartCard from './ChartCard';

const PLOT_HEIGHT = 150; // px for the tallest column
const OLD_AFTER_YEARS = 10;

/** First year that is NOT yet ten years old. */
export const oldYearLimit = () => new Date().getFullYear() - OLD_AFTER_YEARS;

/**
 * Column chart per acquisition year, oldest first, count above each column and a short
 * year ('15) below. Assets of ten years and older are drawn in a second colour, named in
 * the legend. `rows`: [{ year, asset_count }]. With `onSelect(year)` a column filters by
 * its year; `selected` lists the years filtered now. `children` go under the chart.
 */
export default function YearColumnsCard({ title, rows, aside, onSelect, selected = [], className, children }) {
    const sorted = [...rows].sort((a, b) => a.year - b.year);
    const max = Math.max(1, ...sorted.map((r) => r.asset_count));
    const dense = sorted.length > 12; // smaller labels so many years still fit a phone screen
    const textSize = dense ? 'text-[10px] sm:text-xs' : 'text-xs';
    const limit = oldYearLimit();
    const Item = onSelect ? 'button' : 'div';

    return (
        <ChartCard title={title} aside={aside} className={className}>
            {sorted.length === 0 ? (
                <p className="text-sm text-muted">Tidak ada data.</p>
            ) : (
                <>
                    <ul className="flex items-end gap-0.5 sm:gap-1">
                        {sorted.map((r) => (
                            <li key={r.year} className="min-w-0 flex-1">
                                <Item
                                    {...(onSelect && {
                                        type: 'button',
                                        onClick: () => onSelect(String(r.year)),
                                        'aria-pressed': selected.includes(String(r.year)),
                                    })}
                                    title={`${r.year}: ${formatNumber(r.asset_count)} aset`}
                                    className={`flex w-full flex-col items-center justify-end gap-1 px-px py-1 tabular-nums ${textSize} ${onSelect ? 'option' : ''}`}
                                >
                                    <span className="font-bold text-ink">{formatNumber(r.asset_count)}</span>
                                    <span
                                        className="grow-bar block w-full max-w-9 rounded-t-md rounded-b-xs"
                                        style={{
                                            height: `${Math.max(2, (r.asset_count / max) * PLOT_HEIGHT)}px`,
                                            backgroundColor:
                                                r.year <= limit ? 'var(--color-year-old)' : 'var(--color-year)',
                                        }}
                                    />
                                    <span aria-hidden="true" className="text-muted">
                                        &apos;{String(r.year).slice(2)}
                                    </span>
                                    <span className="sr-only">tahun {r.year}</span>
                                </Item>
                            </li>
                        ))}
                    </ul>
                    <div className="flex flex-wrap gap-x-4 gap-y-1.5 text-[13px] text-muted">
                        <span className="flex items-center gap-2">
                            <span aria-hidden="true" className="h-2.5 w-2.5 rounded-[3px] bg-year-old" />
                            10 tahun atau lebih (sampai {limit})
                        </span>
                        <span className="flex items-center gap-2">
                            <span aria-hidden="true" className="h-2.5 w-2.5 rounded-[3px] bg-year" />
                            Di bawah 10 tahun
                        </span>
                    </div>
                </>
            )}
            {children}
        </ChartCard>
    );
}
