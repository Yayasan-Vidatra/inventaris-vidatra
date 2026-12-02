/**
 * "Manual" marker for an asset whose number was typed by a user (metode
 * penomoran manual) — shown next to its `asset_code` in the inventory table and
 * on the detail page. Neutral styling on purpose: it is information, not a
 * warning, and must not borrow the condition/status colours. Automatic
 * (Yayasan) assets show no badge.
 */
export default function ManualNumberBadge({ className = '' }) {
  return (
    <span
      title="Nomor aset diisi manual"
      className={[
        'inline-flex items-center whitespace-nowrap rounded-full bg-surface px-2 py-0.5 text-xs font-medium text-gray-700 ring-1 ring-inset ring-gray-300',
        className,
      ].join(' ')}
    >
      Manual
    </span>
  );
}
