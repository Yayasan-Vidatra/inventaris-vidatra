import { useEffect, useRef, useState } from 'react';
import { Link, NavLink, Outlet, useLocation, useNavigate } from 'react-router-dom';

import { useAuth } from '../auth/AuthContext';
import Icon from '../components/Icon';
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
    { label: 'Dashboard', icon: 'dashboard', to: '/dashboard', show: () => true },
    { label: 'Inventaris', icon: 'box', to: '/inventory', show: () => true },
    // R9.4-14 — the asset Trash, for whoever may restore (`assets.restore`; the page and
    // `GET /api/assets/trash` enforce it too): global roles and unit_admin, never viewer.
    { label: 'Sampah Aset', icon: 'trash', to: '/trash', show: (auth) => auth.can('assets.restore') },
    { label: 'Import Excel', icon: 'upload', to: '/imports', show: (auth) => auth.canImport },
    { label: 'Laporan', icon: 'report', to: '/reports', show: (auth) => auth.canViewReports },
    // R7.1 — a dedicated room-management entry point (`rooms.manage`) for an
    // actor WITHOUT the Master Data page — today that is `unit_admin` (own
    // location only). Whoever has Master Data (admin, and since R9.3 also
    // super_admin) already manages rooms in its Rooms panel, so this second
    // entry is deliberately not shown to them too (one UI per actor for the
    // same job; `/rooms` itself still works by URL).
    { label: 'Ruangan', icon: 'room', to: '/rooms', show: (auth) => auth.canManageRooms && !auth.canManageMasterData },
    // Tahap 6.4 — unlike every other item above (always visible, gated only on
    // the page itself), this one is gated in the NAV LIST too, per the
    // stage's explicit requirement: an unauthorized role must not even see it.
    // R7.1: `canManageUsers` now also admits `super_admin` (the `users.manage`
    // named ability already covers it — R2).
    { label: 'Pengguna', icon: 'users', to: '/users', show: (auth) => auth.canManageUsers },
    // Tahap 6.8.1 — same gated-in-the-nav-list treatment as 'Pengguna' above.
    // R9.3: `canManageMasterData` = locations/categories/subcategories.manage
    // (from /api/me abilities), now that those routes are named abilities
    // instead of the legacy literal-`admin` Gate — so `super_admin` sees it
    // too; unit_admin/operator/viewer hold none of them.
    { label: 'Master Data', icon: 'database', to: '/master-data', show: (auth) => auth.canManageMasterData },
];

/**
 * Sidebar entries. The active one is a sheet in the page colour that joins the content
 * like a folder and its tab; one element slides between entries, so moving to another
 * page reads as the folder travelling up or down. Entry height shrinks on short screens
 * so all entries fit without scrolling.
 */
function NavItems({ onNavigate }) {
    const auth = useAuth();
    const { pathname } = useLocation();
    const items = NAV.filter((item) => item.show(auth));
    const active = items.findIndex((item) => pathname === item.to || pathname.startsWith(`${item.to}/`));
    // keep the last position while a page without an entry (Ubah Kata Sandi) is open, so it fades in place
    const last = useRef(0);
    if (active >= 0) last.current = active;

    return (
        <nav
            aria-label="Menu utama"
            className="relative flex flex-col py-[18px]"
            style={{ '--nav-h': `clamp(56px, calc((100dvh - 150px) / ${items.length}), 72px)` }}
        >
            <span
                aria-hidden="true"
                className="nav-fold absolute top-[18px] right-0 left-0 rounded-l-[18px]"
                style={{
                    height: 'var(--nav-h)',
                    transform: `translateY(calc(var(--nav-h) * ${last.current}))`,
                    opacity: active >= 0 ? 1 : 0,
                }}
            />
            {items.map((item, i) => (
                <NavLink
                    key={item.label}
                    to={item.to}
                    onClick={onNavigate}
                    className={[
                        'nav-tab relative z-10 flex flex-col items-center justify-center gap-1 rounded-l-[18px] pr-3 text-center text-xs outline-offset-[-3px] transition-colors duration-200',
                        i === active ? 'font-extrabold text-nav-active' : 'font-semibold text-nav-fg hover:text-white',
                    ].join(' ')}
                    style={{ height: 'var(--nav-h)' }}
                >
                    <span className="nav-icon inline-flex">
                        <Icon name={item.icon} size={22} />
                    </span>
                    {item.label}
                </NavLink>
            ))}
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
    const menuRef = useRef(null);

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
        api.get(`/api/locations/${encodeURIComponent(locationCode)}`)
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

    // a click elsewhere or Escape closes the user menu
    useEffect(() => {
        if (!menuOpen && !sidebarOpen) return undefined;
        const onDown = (e) => {
            if (menuRef.current && !menuRef.current.contains(e.target)) setMenuOpen(false);
        };
        const onKey = (e) => {
            if (e.key === 'Escape') {
                setMenuOpen(false);
                setSidebarOpen(false);
            }
        };
        document.addEventListener('mousedown', onDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [menuOpen, sidebarOpen]);

    const menuItem = 'option block w-full px-3 py-2.5 text-left text-sm font-semibold';

    return (
        // The sidebar is the first flex child with a constant width, so its position never
        // depends on the page; `max-w-*` / `mx-auto` are scoped to the page content only.
        <div className="flex min-h-screen bg-page text-gray-900">
            {/* desktop sidebar */}
            <aside className="sticky top-0 hidden h-dvh w-28 shrink-0 self-start overflow-x-clip overflow-y-auto bg-nav pl-3 [scrollbar-width:none] md:block print:hidden">
                <Link to="/dashboard" title="Inventaris Vidatra" className="flex justify-center pt-5 pr-3">
                    <span className="flex h-14 w-14 items-center justify-center rounded-2xl bg-white">
                        <img src={logoUrl} alt="Inventaris Vidatra" width="44" height="44" />
                    </span>
                </Link>
                <NavItems />
            </aside>

            {/* mobile drawer */}
            {sidebarOpen && (
                <div className="fixed inset-0 z-40 md:hidden">
                    <button
                        type="button"
                        aria-label="Tutup menu"
                        className="absolute inset-0 bg-black/40"
                        onClick={() => setSidebarOpen(false)}
                    />
                    <div className="drawer absolute top-0 left-0 h-full w-32 overflow-x-clip overflow-y-auto bg-nav pl-3">
                        <div className="flex justify-center pt-5 pr-3">
                            <span className="flex h-14 w-14 items-center justify-center rounded-2xl bg-white">
                                <img src={logoUrl} alt="Logo Yayasan Vidatra" width="44" height="44" />
                            </span>
                        </div>
                        <NavItems onNavigate={() => setSidebarOpen(false)} />
                    </div>
                </div>
            )}

            {/* content column — `min-w-0` lets it shrink instead of pushing the sidebar */}
            <div className="min-w-0 flex-1">
                <header className="sticky top-0 z-30 flex h-16 items-center justify-between gap-3 bg-page/90 px-4 backdrop-blur-sm sm:px-8 print:hidden">
                    <div className="flex min-w-0 items-center gap-2.5">
                        <button
                            type="button"
                            onClick={() => setSidebarOpen(true)}
                            className="icon-btn -ml-2 h-11 w-11 md:hidden"
                            aria-label="Buka menu"
                        >
                            <Icon name="menu" size={22} />
                        </button>
                        <span className="truncate font-display text-[15px] font-bold text-ink">Inventaris Vidatra</span>
                    </div>

                    <div ref={menuRef} className="relative">
                        <button
                            type="button"
                            onClick={() => setMenuOpen((v) => !v)}
                            aria-haspopup="true"
                            aria-expanded={menuOpen}
                            className="option flex items-center gap-2.5 py-1 pr-1 pl-3 text-sm"
                        >
                            <span className="hidden text-right sm:block">
                                <span className="block leading-tight font-bold text-ink">{user?.name}</span>
                                <span className="block text-xs text-muted">{roleLabel}</span>
                            </span>
                            <span className="flex h-10 w-10 items-center justify-center rounded-full bg-accent text-sm font-bold text-accent-fg">
                                {(user?.name ?? '?').slice(0, 1).toUpperCase()}
                            </span>
                        </button>

                        {menuOpen && (
                            <div className="popover absolute right-0 mt-2 w-60 p-1.5">
                                <div className="px-3 py-2">
                                    <p className="text-sm font-bold sm:hidden">{user?.name}</p>
                                    <p className="text-xs break-all text-muted">{user?.email}</p>
                                    <p className="text-xs text-muted sm:hidden">{roleLabel}</p>
                                </div>
                                <NavLink to="/account/password" className={menuItem}>
                                    Ubah Kata Sandi
                                </NavLink>
                                <button
                                    type="button"
                                    onClick={handleLogout}
                                    disabled={loggingOut}
                                    className={`${menuItem} text-red-700`}
                                >
                                    {loggingOut ? 'Keluar…' : 'Keluar'}
                                </button>
                            </div>
                        )}
                    </div>
                </header>

                {/* pb-24: room for the fixed theme toggle (bottom-right) */}
                <main className="px-4 pt-3 pb-24 sm:px-8">
                    <div className="mx-auto w-full max-w-[1200px]">
                        <Outlet />
                    </div>
                </main>
            </div>
        </div>
    );
}
