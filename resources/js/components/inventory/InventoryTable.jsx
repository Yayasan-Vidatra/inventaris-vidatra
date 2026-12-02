import { useEffect, useRef } from 'react';
import { Link } from 'react-router-dom';

import { AssetSourceBadge } from '../../lib/assetSources';
import { isManualNumbering } from '../../lib/numberingMethods';
import ManualNumberBadge from './ManualNumberBadge';

/**
 * The Inventaris result table. Seven columns (Sumber added in Tahap 2) chosen so a first-time user can recognise
 * an asset without a spreadsheet's worth of columns. The asset code is a link to the
 * detail page (Tahap 5.8.2); `listSearch` is carried in navigation state so "Kembali"
 * restores the exact filtered list.
 *
 * Row selection (Tahap 5.8.6) is opt-in via `selectable` — a viewer never sees the
 * checkbox column at all, keeping their view strictly read-only. Selection only ever
 * covers the rows currently rendered (the visible page); the header checkbox reflects
 * that page only, never the full filtered result set.
 *
 * Responsive (Tahap 2): the Sumber column is hidden below `md` and the source is
 * shown as a small badge under the asset name instead, so the table does not get
 * wider on phones; the detail page always shows it in full.
 */

function HeaderCheckbox({ checked, indeterminate, onChange, disabled }) {
  const ref = useRef(null);

  useEffect(() => {
    if (ref.current) ref.current.indeterminate = indeterminate;
  }, [indeterminate]);

  return (
    <input
      ref={ref}
      type="checkbox"
      checked={checked}
      onChange={onChange}
      disabled={disabled}
      aria-label={checked ? 'Batalkan pilih semua di halaman ini' : 'Pilih semua di halaman ini'}
      className="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-900"
    />
  );
}

const CONDITION = {
  baik: { label: 'Baik', dot: 'bg-emerald-500' },
  kurang_baik: { label: 'Kurang Baik', dot: 'bg-amber-500' },
  rusak_berat: { label: 'Rusak Berat', dot: 'bg-red-500' },
};

function ConditionCell({ value }) {
  const meta = CONDITION[value] ?? { label: 'Tidak diketahui', dot: 'bg-gray-300' };
  return (
    <span className="inline-flex items-center gap-1.5 whitespace-nowrap">
      <span className={`h-2 w-2 rounded-full ${meta.dot}`} aria-hidden="true" />
      <span className="text-gray-700">{meta.label}</span>
    </span>
  );
}

function StatusCell({ writtenOff }) {
  if (writtenOff) {
    return (
      <span className="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 ring-1 ring-inset ring-gray-200">
        Written-off
      </span>
    );
  }
  return <span className="text-gray-500">Aktif</span>;
}

function SkeletonRows({ columns = 6 }) {
  return Array.from({ length: 8 }).map((_, i) => (
    <tr key={i} className="border-t border-gray-100">
      {Array.from({ length: columns }).map((__, j) => (
        <td key={j} className="px-4 py-3">
          <span className="block h-3 w-full max-w-[8rem] animate-pulse rounded bg-gray-100" />
        </td>
      ))}
    </tr>
  ));
}

export default function InventoryTable({
  assets,
  loading,
  refreshing,
  listSearch = '',
  selectable = false,
  selectedIds = null,
  onToggleRow = () => {},
  onToggleAll = () => {},
}) {
  const columns = selectable ? 8 : 7;
  const selectableCount = assets.length;
  const selectedCount = selectable ? assets.filter((a) => selectedIds.has(a.id)).length : 0;
  const allSelected = selectableCount > 0 && selectedCount === selectableCount;
  const someSelected = selectedCount > 0 && !allSelected;

  return (
    <div className="overflow-hidden rounded-xl border border-gray-200 bg-surface">
      <div className="overflow-x-auto">
        <table className="w-full min-w-[720px] text-sm">
          <thead>
            <tr className="text-left text-xs font-medium uppercase tracking-wide text-gray-400">
              {selectable && (
                <th className="w-10 px-4 py-3">
                  <HeaderCheckbox
                    checked={allSelected}
                    indeterminate={someSelected}
                    onChange={onToggleAll}
                    disabled={loading || selectableCount === 0}
                  />
                </th>
              )}
              <th className="px-4 py-3">Kode Aset</th>
              <th className="px-4 py-3">Aset</th>
              <th className="px-4 py-3">Kategori</th>
              <th className="hidden px-4 py-3 md:table-cell">Sumber</th>
              <th className="px-4 py-3">Ruangan</th>
              <th className="px-4 py-3">Kondisi</th>
              <th className="px-4 py-3">Status</th>
            </tr>
          </thead>
          <tbody
            className={refreshing ? 'opacity-60 transition-opacity' : 'transition-opacity'}
          >
            {loading ? (
              <SkeletonRows columns={columns} />
            ) : (
              assets.map((asset) => (
                <tr key={asset.id} className="border-t border-gray-100 hover:bg-gray-50/60">
                  {selectable && (
                    <td className="px-4 py-3">
                      <input
                        type="checkbox"
                        checked={selectedIds.has(asset.id)}
                        onChange={() => onToggleRow(asset.id)}
                        aria-label={`Pilih aset ${asset.asset_code}`}
                        className="h-4 w-4 rounded border-gray-300 text-gray-900 focus:ring-gray-900"
                      />
                    </td>
                  )}
                  <td className="px-4 py-3">
                    <Link
                      to={`/inventory/${asset.id}`}
                      state={{ from: listSearch }}
                      aria-label={`Lihat detail aset ${asset.asset_code}`}
                      className="rounded font-mono text-[13px] font-medium text-gray-900 underline-offset-2 hover:text-gray-600 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-900"
                    >
                      {asset.asset_code}
                    </Link>
                    {/* metode penomoran — marker only, no filter */}
                    {isManualNumbering(asset) && <ManualNumberBadge className="ml-1.5 align-middle" />}
                  </td>
                  <td className="px-4 py-3">
                    <span className="block font-medium text-gray-900">
                      {asset.subcategory?.name ?? '—'}
                    </span>
                    {asset.brand_model && (
                      <span className="block text-xs text-gray-500">{asset.brand_model}</span>
                    )}
                    <span className="mt-1 block md:hidden">
                      <span className="sr-only">Sumber: </span>
                      <AssetSourceBadge value={asset.asset_source} />
                    </span>
                  </td>
                  <td className="px-4 py-3 text-gray-700">{asset.category?.name ?? '—'}</td>
                  <td className="hidden px-4 py-3 md:table-cell">
                    <AssetSourceBadge value={asset.asset_source} />
                  </td>
                  <td className="px-4 py-3">
                    {asset.room ? (
                      <>
                        <span className="block text-gray-700">{asset.room.name}</span>
                        <span className="block text-xs text-gray-400">
                          {asset.location?.name}
                        </span>
                      </>
                    ) : (
                      <span className="text-gray-400">Belum dipetakan</span>
                    )}
                  </td>
                  <td className="px-4 py-3">
                    <ConditionCell value={asset.condition} />
                  </td>
                  <td className="px-4 py-3">
                    <StatusCell writtenOff={asset.is_written_off} />
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>
    </div>
  );
}
