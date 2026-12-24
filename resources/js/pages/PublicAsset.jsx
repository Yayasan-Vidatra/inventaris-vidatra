import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';

import { api, ApiError } from '../lib/api';
import logoUrl from '../../images/inventaris-logo-128.png';

/**
 * Public, read-only asset page reached by scanning a label QR (`/q/:token`).
 * No login and no app chrome: one asset, the backend's allowlisted fields only
 * (`GET /api/public/assets/{token}`), and no action of any kind.
 */
export default function PublicAsset() {
  const { token } = useParams();
  const [asset, setAsset] = useState(null);
  const [phase, setPhase] = useState('loading'); // loading | ready | not_found | error

  useEffect(() => {
    let alive = true;
    setPhase('loading');
    api
      .get(`/api/public/assets/${encodeURIComponent(token ?? '')}`)
      .then((res) => {
        if (!alive) return;
        setAsset(res?.data ?? null);
        setPhase(res?.data ? 'ready' : 'not_found');
      })
      .catch((e) => {
        if (!alive) return;
        setPhase(e instanceof ApiError && e.status === 404 ? 'not_found' : 'error');
      });
    return () => {
      alive = false;
    };
  }, [token]);

  return (
    <div className="min-h-screen bg-page px-4 pt-10 pb-[72px] text-gray-900">
      <div className="mx-auto w-full max-w-lg">
        <p className="mb-4 flex items-center justify-center gap-2 text-sm font-semibold tracking-tight text-gray-500">
          <img src={logoUrl} alt="Logo Yayasan Vidatra" width="32" height="32" className="h-8 w-8 shrink-0" />
          Inventaris Vidatra
        </p>

        {phase === 'loading' && (
          <div className="panel p-6 text-center text-sm text-gray-500">
            Memuat data aset…
          </div>
        )}

        {phase === 'not_found' && (
          <div role="alert" className="panel p-6 text-center">
            <h1 className="text-xl leading-tight font-bold text-ink">Aset tidak ditemukan</h1>
            <p className="mt-1 text-sm text-gray-500">Kode QR ini tidak valid atau asetnya tidak tersedia.</p>
          </div>
        )}

        {phase === 'error' && (
          <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-6 text-center text-sm text-red-800">
            Data aset tidak dapat dimuat saat ini. Coba lagi beberapa saat lagi.
          </div>
        )}

        {phase === 'ready' && asset && (
          <article className="panel overflow-hidden">
            <header className="border-b border-gray-200 p-6">
              <h1 className="text-[28px] leading-tight font-bold">{asset.name ?? 'Aset'}</h1>
              <p className="mt-1 font-mono text-sm text-gray-600">{asset.asset_code}</p>
              <span
                className={[
                  'badge mt-3',
                  asset.status === 'written_off' ? 'bg-amber-50 text-amber-800' : 'bg-emerald-50 text-emerald-700',
                ].join(' ')}
              >
                {asset.status_label}
              </span>
            </header>

            {asset.photos?.length > 0 && (
              <div className="grid grid-cols-3 gap-2 border-b border-gray-200 p-4">
                {asset.photos.map((photo) => (
                  <img
                    key={photo.slot}
                    src={photo.url}
                    alt={`Foto aset ${photo.slot}`}
                    loading="lazy"
                    className="aspect-square w-full rounded-xl object-cover"
                  />
                ))}
              </div>
            )}

            <dl className="divide-y divide-gray-100 px-6">
              <Row label="Kategori" value={asset.category} />
              <Row label="Lokasi" value={asset.location} />
              <Row label="Ruangan" value={asset.room} />
              <Row label="Kondisi" value={asset.condition_label} />
            </dl>
          </article>
        )}
      </div>
    </div>
  );
}

function Row({ label, value }) {
  return (
    <div className="flex justify-between gap-4 py-3 text-sm">
      <dt className="text-gray-500">{label}</dt>
      <dd className="text-right font-medium">{value || '—'}</dd>
    </div>
  );
}
