import { useEffect, useRef } from 'react';
import { Link } from 'react-router-dom';

import { AssetSourceBadge } from '../../lib/assetSources';
import { isManualNumbering } from '../../lib/numberingMethods';
import ConditionBadge from '../ConditionBadge';
import Icon from '../Icon';
import UnitBadge from '../UnitBadge';
import ManualNumberBadge, { TemporaryNumberBadge } from './ManualNumberBadge';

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
      className="h-4 w-4"
    />
  );
}

function StatusCell({ writtenOff }) {
  if (writtenOff) {
    return (
      <span className="badge bg-gray-100 text-gray-700">
        Written-off
      </span>
    );
  }
  return <span className="text-muted">Aktif</span>;
}

function SkeletonRows({ columns = 6 }) {
  return Array.from({ length: 8 }).map((_, i) => (
    <tr key={i} className="row">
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
  const columns = selectable ? 9 : 8;
  const selectableCount = assets.length;
  const selectedCount = selectable ? assets.filter((a) => selectedIds.has(a.id)).length : 0;
  const allSelected = selectableCount > 0 && selectedCount === selectableCount;
  const someSelected = selectedCount > 0 && !allSelected;

  return (
    <div className="panel overflow-hidden">
      <div className="overflow-x-auto">
        <table className="tbl min-w-[860px]">
          <thead>
            <tr>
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
              <th className="w-10">
                <span className="sr-only">Buka</span>
              </th>
            </tr>
          </thead>
          <tbody
            className={refreshing ? 'opacity-60 transition-opacity' : 'transition-opacity'}
          >
            {loading ? (
              <SkeletonRows columns={columns} />
            ) : (
              assets.map((asset) => (
                <tr key={asset.id} className="row" data-selected={selectable && selectedIds.has(asset.id)}>
                  {selectable && (
                    <td className="px-4 py-3">
                      <input
                        type="checkbox"
                        checked={selectedIds.has(asset.id)}
                        onChange={() => onToggleRow(asset.id)}
                        aria-label={`Pilih aset ${asset.asset_code}`}
                        className="h-4 w-4"
                      />
                    </td>
                  )}
                  <td className="px-4 py-3">
                    <Link
                      to={`/inventory/${asset.id}`}
                      state={{ from: listSearch }}
                      aria-label={`Lihat detail aset ${asset.asset_code}`}
                      className="link font-mono text-[13px] whitespace-nowrap"
                    >
                      {asset.asset_code}
                    </Link>
                    {(isManualNumbering(asset) || asset.has_temporary_number) && (
                      <span className="mt-1 flex flex-wrap gap-1">
                        {/* metode penomoran — marker only, no filter */}
                        {isManualNumbering(asset) && <ManualNumberBadge />}
                        {asset.has_temporary_number && <TemporaryNumberBadge />}
                      </span>
                    )}
                  </td>
                  <td className="px-4 py-3">
                    <span className="block font-bold text-ink">
                      {asset.subcategory?.name ?? '—'}
                    </span>
                    {(asset.brand_model || asset.detail_type) && (
                      <span className="block text-[13px] text-muted">
                        {[asset.brand_model, asset.detail_type].filter(Boolean).join(' · ')}
                      </span>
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
                      <span className="block text-gray-700">{asset.room.name}</span>
                    ) : (
                      <span className="block text-muted">Belum dipetakan</span>
                    )}
                    <UnitBadge code={asset.location?.code} name={asset.location?.name} className="mt-1" />
                  </td>
                  <td className="px-4 py-3">
                    <ConditionBadge value={asset.condition} />
                  </td>
                  <td className="px-4 py-3">
                    <StatusCell writtenOff={asset.is_written_off} />
                  </td>
                  <td>
                    <Link
                      to={`/inventory/${asset.id}`}
                      state={{ from: listSearch }}
                      tabIndex={-1}
                      aria-hidden="true"
                      className="arrow arrow-reveal inline-flex text-muted"
                    >
                      <Icon name="chevron" strokeWidth={2.2} />
                    </Link>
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
