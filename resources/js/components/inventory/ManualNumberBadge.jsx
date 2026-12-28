/**
 * "Manual" marker for an asset whose number was typed by a user (metode
 * penomoran manual) — shown next to its `asset_code` in the inventory table and
 * on the detail page. Neutral styling on purpose: it is information, not a
 * warning, and must not borrow the condition/status colours. Automatic
 * (Yayasan) assets show no badge.
 */
export default function ManualNumberBadge({ className = '' }) {
  return (
    <span title="Nomor aset diisi manual" className={`badge bg-gray-100 text-gray-700 ${className}`}>
      Manual
    </span>
  );
}

/** "Sementara" marker: a provisional number from a room census (`has_temporary_number`). */
export function TemporaryNumberBadge({ className = '' }) {
  return (
    <span
      title="Nomor sementara dari sensus ruangan, belum nomor tetap"
      className={`badge bg-red-50 text-red-700 ${className}`}
    >
      Sementara
    </span>
  );
}
