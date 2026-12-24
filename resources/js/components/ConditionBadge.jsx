const CONDITION = {
    baik: { label: 'Baik', tone: 'bg-emerald-50 text-emerald-700', dot: 'var(--color-st-baik)' },
    kurang_baik: { label: 'Kurang Baik', tone: 'bg-amber-50 text-amber-800', dot: 'var(--color-st-kurang)' },
    rusak_berat: { label: 'Rusak Berat', tone: 'bg-red-50 text-red-700', dot: 'var(--color-st-rusak)' },
};

/** Condition pill; `emptyLabel` is the wording for a condition that was never filled in. */
export default function ConditionBadge({ value, emptyLabel = 'Tidak diketahui' }) {
    const meta = CONDITION[value] ?? {
        label: emptyLabel,
        tone: 'bg-gray-100 text-gray-700',
        dot: 'var(--color-st-unknown)',
    };
    return (
        <span className={`badge ${meta.tone}`}>
            <span aria-hidden="true" className="h-2 w-2 rounded-full" style={{ backgroundColor: meta.dot }} />
            {meta.label}
        </span>
    );
}
