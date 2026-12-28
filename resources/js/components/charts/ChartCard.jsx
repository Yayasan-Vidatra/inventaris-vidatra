/**
 * Card shell shared by the Dashboard and Laporan charts. `className` carries the
 * flex basis the parent row wants (e.g. `flex-[1_1_300px]` for three across);
 * `aside` is a short note or link on the title line.
 */
export default function ChartCard({ title, aside, className = '', children }) {
    return (
        <section className={`panel flex flex-col gap-4 p-5 sm:p-[22px] ${className}`}>
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="text-lg leading-tight font-bold text-ink">{title}</h2>
                {aside && <span className="shrink-0 text-[13px] text-muted">{aside}</span>}
            </div>
            {children}
        </section>
    );
}
