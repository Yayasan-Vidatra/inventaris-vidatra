import { Link } from 'react-router-dom';

import { formatNumber } from '../../lib/chartData';
import UnitBadge from '../UnitBadge';

/**
 * "Aset per Ruangan" table body: room · location · count. Used by the Dashboard (one page
 * at a time, `linkTo(row)` opens the room's assets) and the Laporan (every row,
 * `onSelect(row)` filters by the room). The "Tanpa Ruangan" bucket has no location.
 */
export default function RoomCountTable({
    rows,
    linkTo,
    onSelect,
    emptyText = 'Tidak ada ruangan yang cocok dengan filter.',
}) {
    const name = (row) => {
        if (linkTo) {
            return (
                <Link to={linkTo(row)} className="link">
                    {row.name}
                </Link>
            );
        }
        if (onSelect) {
            return (
                <button type="button" onClick={() => onSelect(row)} className="link text-left">
                    {row.name}
                </button>
            );
        }
        return row.name;
    };

    return (
        <table className="tbl table-fixed">
            <thead>
                <tr>
                    <th scope="col">Ruangan</th>
                    <th scope="col" className="w-28 sm:w-36">
                        Lokasi
                    </th>
                    <th scope="col" className="w-20 text-right! sm:w-28">
                        Jumlah
                    </th>
                </tr>
            </thead>
            <tbody>
                {rows.length === 0 ? (
                    <tr>
                        <td colSpan={3} className="py-7 text-center text-muted">
                            {emptyText}
                        </td>
                    </tr>
                ) : (
                    rows.map((row) => (
                        <tr key={row.id ?? 'roomless'} className={linkTo || onSelect ? 'row' : undefined}>
                            <td className="break-words">{name(row)}</td>
                            <td>
                                {row.location_code && <UnitBadge code={row.location_code} name={row.location_name} />}
                            </td>
                            <td className="text-right font-bold tabular-nums">{formatNumber(row.asset_count)}</td>
                        </tr>
                    ))
                )}
            </tbody>
        </table>
    );
}
