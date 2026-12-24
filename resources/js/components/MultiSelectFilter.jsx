import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';

import Icon from './Icon';

/** Preferred panel width; shrinks to fit narrow viewports. */
const PANEL_WIDTH = 288;
/** Gap kept between the panel and the viewport edges. */
const VIEWPORT_MARGIN = 8;

/**
 * Keep the dropdown fully inside the viewport. The panel is `position: absolute`
 * anchored to the trigger, so it is aligned to the trigger's left edge and then
 * the whole rect is clamped horizontally into the viewport (and its width capped
 * to the viewport). Purely geometric — no per-filter special-casing, no vertical
 * change (still opens directly below the trigger).
 *
 * @param {DOMRect} triggerRect  the trigger's bounding rect
 * @returns {{ left: string, width: string }}  inline style for the panel
 */
function clampPanelToViewport(triggerRect) {
  const viewportWidth = document.documentElement.clientWidth;
  const width = Math.min(PANEL_WIDTH, viewportWidth - VIEWPORT_MARGIN * 2);

  const maxLeft = viewportWidth - VIEWPORT_MARGIN - width;
  const desiredLeft = triggerRect.left; // align with the trigger's left edge
  const clampedLeft = Math.min(Math.max(desiredLeft, VIEWPORT_MARGIN), maxLeft);

  return {
    // offset is relative to the `relative` wrapper, i.e. the trigger's left edge
    left: `${Math.round(clampedLeft - triggerRect.left)}px`,
    width: `${Math.round(width)}px`,
  };
}

/**
 * Compact multi-select filter: a trigger button that opens a popover with a search
 * box, checkboxes, and "Pilih semua" / "Bersihkan". Used for every Inventaris filter.
 *
 * Props:
 *  - label:     filter name shown on the trigger ("Kategori")
 *  - options:   [{ value, label, hint? }]
 *  - selected:  array of selected values
 *  - onChange:  (nextValues) => void
 *  - disabled:  bool
 *  - loading:   bool — options still loading
 *  - searchable: bool (default: options.length > 6)
 *  - emptyText: shown when there are no options
 */
export default function MultiSelectFilter({
  label,
  options = [],
  selected = [],
  onChange,
  disabled = false,
  loading = false,
  searchable,
  emptyText = 'Tidak ada pilihan',
}) {
  const [open, setOpen] = useState(false);
  const [term, setTerm] = useState('');
  const [panelStyle, setPanelStyle] = useState(null);
  const rootRef = useRef(null);
  const searchRef = useRef(null);
  const listId = useId();

  const showSearch = searchable ?? options.length > 6;
  const selectedSet = useMemo(() => new Set(selected), [selected]);

  useEffect(() => {
    if (!open) return undefined;
    const onDocClick = (e) => {
      if (rootRef.current && !rootRef.current.contains(e.target)) setOpen(false);
    };
    const onKey = (e) => {
      if (e.key === 'Escape') setOpen(false);
    };
    document.addEventListener('mousedown', onDocClick);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onDocClick);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);

  useEffect(() => {
    if (open && showSearch) searchRef.current?.focus();
    if (!open) setTerm('');
  }, [open, showSearch]);

  // Position the panel inside the viewport before paint, and re-clamp on resize
  // (the only thing that moves the trigger horizontally / changes viewport width).
  useLayoutEffect(() => {
    if (!open) return undefined;
    const reposition = () => {
      if (!rootRef.current) return;
      const next = clampPanelToViewport(rootRef.current.getBoundingClientRect());
      setPanelStyle((prev) =>
        prev && prev.left === next.left && prev.width === next.width ? prev : next,
      );
    };
    reposition();
    window.addEventListener('resize', reposition);
    return () => window.removeEventListener('resize', reposition);
  }, [open]);

  const filtered = useMemo(() => {
    const q = term.trim().toLowerCase();
    if (!q) return options;
    return options.filter(
      (o) =>
        o.label.toLowerCase().includes(q) || (o.hint ?? '').toLowerCase().includes(q),
    );
  }, [options, term]);

  const toggle = (value) => {
    if (selectedSet.has(value)) onChange(selected.filter((v) => v !== value));
    else onChange([...selected, value]);
  };

  const selectAllVisible = () => {
    const merged = new Set(selected);
    for (const o of filtered) merged.add(o.value);
    onChange([...merged]);
  };

  const clear = () => onChange([]);

  const summary = () => {
    if (selected.length === 0) return null;
    if (selected.length === 1) {
      return options.find((o) => o.value === selected[0])?.label ?? '1 dipilih';
    }
    if (selected.length === 2) {
      return selected
        .map((v) => options.find((o) => o.value === v)?.label ?? v)
        .join(', ');
    }
    return `${selected.length} dipilih`;
  };

  const active = selected.length > 0;

  return (
    <div ref={rootRef} className="relative">
      <button
        type="button"
        disabled={disabled}
        onClick={() => setOpen((v) => !v)}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-controls={listId}
        className={[
          'btn w-full justify-between px-4 sm:w-auto sm:max-w-[260px]',
          active ? 'btn-on' : '',
        ].join(' ')}
      >
        <span className="flex min-w-0 items-center gap-1.5">
          <span>{label}</span>
          {active && (
            <span className="truncate text-[13px] font-semibold opacity-85">· {summary()}</span>
          )}
        </span>
        <Icon name="down" size={16} className={`transition-transform duration-200 ${open ? 'rotate-180' : ''}`} />
      </button>

      {open && (
        <div
          id={listId}
          style={panelStyle ?? undefined}
          className="popover absolute left-0 z-30 mt-2 w-72 max-w-[calc(100vw-1rem)]"
        >
          {showSearch && (
            <div className="p-2 pb-1">
              <input
                ref={searchRef}
                type="text"
                value={term}
                onChange={(e) => setTerm(e.target.value)}
                placeholder={`Cari ${label.toLowerCase()}…`}
                className="field field-sm w-full"
              />
            </div>
          )}

          <div className="max-h-64 overflow-y-auto p-1.5">
            {loading ? (
              <p className="px-3 py-3 text-sm text-muted">Memuat…</p>
            ) : filtered.length === 0 ? (
              <p className="px-3 py-3 text-sm text-muted">
                {options.length === 0 ? emptyText : 'Tidak ada yang cocok'}
              </p>
            ) : (
              filtered.map((o) => (
                <label
                  key={o.value}
                  className="option flex items-start gap-2.5 px-2.5 py-2 text-sm"
                >
                  <input
                    type="checkbox"
                    checked={selectedSet.has(o.value)}
                    onChange={() => toggle(o.value)}
                    className="mt-0.5 h-4 w-4"
                  />
                  <span className="min-w-0">
                    <span className="block truncate text-ink">{o.label}</span>
                    {o.hint && <span className="block truncate text-xs text-muted">{o.hint}</span>}
                  </span>
                </label>
              ))
            )}
          </div>

          <div className="flex items-center justify-between gap-1 border-t border-divider p-2">
            <button
              type="button"
              onClick={selectAllVisible}
              disabled={filtered.length === 0}
              className="option px-2.5 py-2 text-[13px] font-bold"
            >
              Pilih semua
            </button>
            <button
              type="button"
              onClick={clear}
              disabled={selected.length === 0}
              className="option px-2.5 py-2 text-[13px] font-bold"
            >
              Bersihkan
            </button>
            <button
              type="button"
              onClick={() => setOpen(false)}
              className="btn btn-sm btn-primary"
            >
              Selesai
            </button>
          </div>
        </div>
      )}
    </div>
  );
}
