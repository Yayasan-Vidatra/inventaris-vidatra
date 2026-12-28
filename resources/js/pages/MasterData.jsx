import { useSearchParams } from 'react-router-dom';

import { useAuth } from '../auth/AuthContext';
import CategoriesPanel from '../components/master-data/CategoriesPanel';
import LocationsPanel from '../components/master-data/LocationsPanel';
import RoomAliasesPanel from '../components/master-data/RoomAliasesPanel';
import RoomsPanel from '../components/master-data/RoomsPanel';
import SubcategoriesPanel from '../components/master-data/SubcategoriesPanel';
import Tabs from '../components/Tabs';
import { CenteredState } from '../lib/assetFields';

/**
 * Master Data — `/master-data` (Tahap 6.8.1). Same "gated in the nav list,
 * page also self-gates" pattern as `Users.jsx` (backend stays authoritative
 * regardless).
 *
 * Tahap 6.8.1 added Ruangan (Rooms); Tahap 6.8.2 added Alias Ruangan (Room
 * Aliases); Tahap 6.8.3 added Lokasi (Locations); Tahap 6.8.4 adds Kategori
 * and Subkategori. One tab each, ordered by structural
 * dependency (Lokasi -> Kategori -> Subkategori -> Ruangan -> Alias Ruangan),
 * matching how an admin would actually work through onboarding new master
 * data. The open tab is in the URL (`?tab=`), so back and refresh keep it.
 * Only the open panel is mounted, so each opens with fresh data.
 *
 * Stage 6.9 R9.3 — the page is gated on `canManageMasterData` (structural
 * master-data abilities from `/api/me`) instead of literal `isAdmin`, so
 * `super_admin` reaches it too; each panel is additionally shown only when
 * the actor holds that panel's own ability. The Rooms and Room Aliases
 * panels list every location (unscoped endpoints), so they also need a
 * global scope. An operator still never reaches this page (holds no
 * structural master-data ability) even though the API allows its generic
 * alias writes — widening page access to operators stays a deliberate
 * future decision, not a side effect of this one.
 */
export default function MasterData() {
    const { can, canManageMasterData, canManageRoomAliases, isGlobalScope } = useAuth();
    const [searchParams, setSearchParams] = useSearchParams();

    if (!canManageMasterData) {
        return (
            <CenteredState
                title="Akses ditolak"
                message="Anda tidak memiliki izin untuk mengakses Master Data."
                backTo="/dashboard"
                backLabel="Kembali ke Dashboard"
            />
        );
    }

    const panels = [
        { id: 'lokasi', label: 'Lokasi', show: can('locations.manage'), Panel: LocationsPanel },
        { id: 'kategori', label: 'Kategori', show: can('categories.manage'), Panel: CategoriesPanel },
        { id: 'subkategori', label: 'Subkategori', show: can('subcategories.manage'), Panel: SubcategoriesPanel },
        { id: 'ruangan', label: 'Ruangan', show: can('rooms.manage') && isGlobalScope, Panel: RoomsPanel },
        { id: 'alias', label: 'Alias Ruangan', show: canManageRoomAliases, Panel: RoomAliasesPanel },
    ].filter((p) => p.show);
    const current = panels.find((p) => p.id === searchParams.get('tab')) ?? panels[0];

    return (
        <div className="space-y-5">
            <header>
                <h1 className="text-[28px] leading-tight font-bold">Master Data</h1>
                <p className="mt-1 text-sm text-muted">Kelola data referensi aplikasi.</p>
            </header>

            <Tabs
                label="Jenis master data"
                tabs={panels}
                active={current?.id}
                onChange={(id) => setSearchParams({ tab: id }, { replace: true })}
            />

            {current && (
                <div key={current.id} role="tabpanel" aria-labelledby={`tab-${current.id}`} className="enter">
                    <current.Panel />
                </div>
            )}
        </div>
    );
}
