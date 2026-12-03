import { useEffect, useState } from 'react';
import { NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';

import { useAuth } from '../auth/AuthContext';
import { api } from '../lib/api';
import logoUrl from '../../images/inventaris-logo-128.png';

const ROLE_LABELS = {
  admin: 'Administrator',
  operator: 'Operator',
  viewer: 'Viewer',
  // R7.1
  super_admin: 'Super Admin',
  unit_admin: 'Unit Admin',
};

/**
 * Navigation. Asset mutation/audit history is shown inline on Asset Detail
 * ("Riwayat Perubahan", Tahap 5.8.9) — there is no separate global history page,
 * so no corresponding sidebar entry exists here.
 *
 * R7.1 — each item's visibility is now driven by a named capability from
 * `useAuth()` (`show`) instead of a single hardcoded `adminOnly` flag, so a
 * `unit_admin`/`super_admin` sees exactly the functional surface backend
 * actually grants them (R9.3: every flag is derived from the `/api/me`
 * `abilities` list — see `AuthContext.jsx`). Dashboard/Inventaris are
 * `show: () => true` — every active role has at least read access to both,
 * unchanged from before; the PAGE itself still narrows what's rendered
 * inside (e.g. a viewer's Inventory has no write actions).
 */
const NAV = [
  { label: 'Dashboard', to: '/dashboard', ready: true, show: () => true },
  { label: 'Inventaris', to: '/inventory', ready: true, show: () => true },
  // R9.4-14 — the asset Trash, for whoever may restore (`assets.restore`; the page and
  // `GET /api/assets/trash` enforce it too): global roles and unit_admin, never viewer.
  { label: 'Sampah Aset', to: '/trash', ready: true, show: (auth) => auth.can('assets.restore') },
  { label: 'Import Excel', to: '/imports', ready: true, show: (auth) => auth.canImport },
  { label: 'Laporan', to: '/reports', ready: true, show: (auth) => auth.canViewReports },
  // R7.1 — a dedicated room-management entry point (`rooms.manage`) for an
  // actor WITHOUT the Master Data page — today that is `unit_admin` (own
  // location only). Whoever has Master Data (admin, and since R9.3 also
  // super_admin) already manages rooms in its Rooms panel, so this second
  // entry is deliberately not shown to them too (one UI per actor for the
  // same job; `/rooms` itself still works by URL).
  { label: 'Ruangan', to: '/rooms', ready: true, show: (auth) => auth.canManageRooms && !auth.canManageMasterData },
  // Tahap 6.4 — unlike every other item above (always visible, gated only on
  // the page itself), this one is gated in the NAV LIST too, per the
  // stage's explicit requirement: an unauthorized role must not even see it.
  // R7.1: `canManageUsers` now also admits `super_admin` (the `users.manage`
  // named ability already covers it — R2).
  { label: 'Pengguna', to: '/users', ready: true, show: (auth) => auth.canManageUsers },
  // Tahap 6.8.1 — same gated-in-the-nav-list treatment as 'Pengguna' above.
  // R9.3: `canManageMasterData` = locations/categories/subcategories.manage
  // (from /api/me abilities), now that those routes are named abilities
  // instead of the legacy literal-`admin` Gate — so `super_admin` sees it
  // too; unit_admin/operator/viewer hold none of them.
  { label: 'Master Data', to: '/master-data', ready: true, show: (auth) => auth.canManageMasterData },
];

function NavItems({ onNavigate }) {
  const auth = useAuth();
  const items = NAV.filter((item) => item.show(auth));

  return (
    <nav className="flex flex-col gap-1 p-3">
      {items.map((item) =>
        item.ready ? (
          <NavLink
            key={item.label}
            to={item.to}
            onClick={onNavigate}
            className={({ isActive }) =>
              [
                'rounded-md px-3 py-2 text-sm font-medium transition-colors',
                isActive ? 'bg-accent text-accent-fg' : 'text-gray-700 hover:bg-gray-100',
              ].join(' ')
            }
          >
            {item.label}
          </NavLink>
        ) : (
          <span
            key={item.label}
            aria-disabled="true"
            title="Segera hadir"
            className="flex items-center justify-between rounded-md px-3 py-2 text-sm font-medium text-gray-400"
          >
            {item.label}
            <span className="rounded bg-gray-100 px-1.5 py-0.5 text-[10px] uppercase tracking-wide text-gray-400">
              Segera
            </span>
          </span>
        ),
      )}
    </nav>
  );
}

export default function AppShell() {
  const { user, logout, isUnitAdmin, locationCode } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [menuOpen, setMenuOpen] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);

  // R7.1 — a unit_admin's own location NAME (not just its code) for the
  // header badge, e.g. "Unit Admin — SD". One small dedicated fetch rather
  // than pulling in the multi-endpoint `useMasterData()` hook here (this
  // layout wraps every page, so that hook's location/category/subcategory
  // fetches would otherwise re-run on every navigation for every role).
  const [unitLocationName, setUnitLocationName] = useState(null);
  useEffect(() => {
    if (!isUnitAdmin || !locationCode) {
      setUnitLocationName(null);
      return undefined;
    }
    let alive = true;
    api
      .get(`/api/locations/${encodeURIComponent(locationCode)}`)
      .then((res) => {
        if (alive) setUnitLocationName(res?.data?.name ?? null);
      })
      .catch(() => {
        /* badge simply falls back to the raw code below */
      });
    return () => {
      alive = false;
    };
  }, [isUnitAdmin, locationCode]);

  // close the mobile drawer / user menu on navigation
  useEffect(() => {
    setSidebarOpen(false);
    setMenuOpen(false);
  }, [location.pathname]);

  const handleLogout = async () => {
    setLoggingOut(true);
    await logout();
    navigate('/login', { replace: true });
  };

  const baseRoleLabel = ROLE_LABELS[user?.role] ?? user?.role ?? '';
  const roleLabel =
    isUnitAdmin && locationCode ? `${baseRoleLabel} — ${unitLocationName ?? locationCode}` : baseRoleLabel;

  return (
    <div className="min-h-screen bg-page text-gray-900">
      <header className="sticky top-0 z-30 flex h-14 items-center justify-between border-b border-gray-200 bg-surface px-4">
        <div className="flex items-center gap-3">
          <button
            type="button"
            onClick={() => setSidebarOpen((v) => !v)}
            className="rounded-md p-2 text-gray-600 hover:bg-gray-100 md:hidden"
            aria-label="Buka menu"
          >
            <span className="block h-0.5 w-5 bg-current" />
            <span className="mt-1 block h-0.5 w-5 bg-current" />
            <span className="mt-1 block h-0.5 w-5 bg-current" />
          </button>
          <img src={logoUrl} alt="Logo Yayasan Vidatra" width="32" height="32" className="h-8 w-8 shrink-0" />
          <span className="text-base font-semibold tracking-tight">Inventaris Vidatra</span>
        </div>

        <div className="relative">
          <button
            type="button"
            onClick={() => setMenuOpen((v) => !v)}
            className="flex items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-gray-100"
          >
            <span className="hidden text-right sm:block">
              <span className="block font-medium leading-tight">{user?.name}</span>
              <span className="block text-xs text-gray-500">{roleLabel}</span>
            </span>
            <span className="flex h-8 w-8 items-center justify-center rounded-full bg-accent text-xs font-semibold text-accent-fg">
              {(user?.name ?? '?').slice(0, 1).toUpperCase()}
            </span>
          </button>

          {menuOpen && (
            <div className="absolute right-0 mt-2 w-52 rounded-md border border-gray-200 bg-surface py-1 shadow-lg">
              <div className="border-b border-gray-100 px-3 py-2 sm:hidden">
                <p className="text-sm font-medium">{user?.name}</p>
                <p className="text-xs text-gray-500">{user?.email}</p>
              </div>
              <p className="hidden px-3 py-2 text-xs text-gray-500 sm:block">{user?.email}</p>
              <NavLink
                to="/account/password"
                className="block w-full px-3 py-2 text-left text-sm text-gray-700 hover:bg-gray-100"
              >
                Ubah Kata Sandi
              </NavLink>
              <button
                type="button"
                onClick={handleLogout}
                disabled={loggingOut}
                className="block w-full px-3 py-2 text-left text-sm text-red-600 hover:bg-red-50 disabled:opacity-60"
              >
                {loggingOut ? 'Keluar…' : 'Keluar'}
              </button>
            </div>
          )}
        </div>
      </header>

      {/*
        Root layout row. It spans the full viewport width and is NOT centered
        (`mx-auto` / `max-w-*` live on the page content below, never here) so the
        sidebar is always anchored to the left edge and its position can never be
        affected by the width or height of the active page.
      */}
      <div className="flex">
        {/* desktop sidebar — first flex child, constant width, viewport-left */}
        <aside className="hidden w-56 shrink-0 border-r border-gray-200 bg-surface md:block">
          <div className="sticky top-14">
            <NavItems />
          </div>
        </aside>

        {/* mobile drawer */}
        {sidebarOpen && (
          <div className="fixed inset-0 z-40 md:hidden">
            <button
              type="button"
              aria-label="Tutup menu"
              className="absolute inset-0 bg-black/30"
              onClick={() => setSidebarOpen(false)}
            />
            <div className="absolute left-0 top-0 h-full w-64 border-r border-gray-200 bg-surface shadow-xl">
              <div className="flex h-14 items-center gap-2 border-b border-gray-200 px-4 font-semibold">
                <img src={logoUrl} alt="Logo Yayasan Vidatra" width="32" height="32" className="h-8 w-8 shrink-0" />
                Inventaris Vidatra
              </div>
              <NavItems onNavigate={() => setSidebarOpen(false)} />
            </div>
          </div>
        )}

        {/* content column — `min-w-0` lets it shrink instead of pushing the
            sidebar; `max-w-*` / `mx-auto` are scoped here, to the content only */}
        {/* pb-[72px]: room for the fixed theme toggle (bottom-right) */}
        <main className="min-w-0 flex-1 px-4 pt-6 pb-[72px] sm:px-6">
          <div className="mx-auto w-full max-w-5xl">
            <Outlet />
          </div>
        </main>
      </div>
    </div>
  );
}
