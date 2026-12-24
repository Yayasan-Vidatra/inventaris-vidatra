import { useLayoutEffect, useRef, useState } from 'react';

/**
 * Tab row with one underline that slides to the chosen tab. `tabs`: [{ id, label, count? }].
 * Panels are the caller's: give each `role="tabpanel"` and `aria-labelledby={`tab-${id}`}`.
 * Left/Right/Home/End move between tabs.
 */
export default function Tabs({ tabs, active, onChange, label }) {
    const listRef = useRef(null);
    const [line, setLine] = useState(null);

    useLayoutEffect(() => {
        const list = listRef.current;
        if (!list) return undefined;
        const place = () => {
            const el = list.querySelector('[aria-selected="true"]');
            if (el) setLine({ left: el.offsetLeft, width: el.offsetWidth });
        };
        place();
        // fonts and counts can change a tab's width after the first paint
        const observer = new ResizeObserver(place);
        for (const el of list.querySelectorAll('[role="tab"]')) observer.observe(el);
        return () => observer.disconnect();
    }, [active, tabs]);

    const onKeyDown = (e) => {
        const at = tabs.findIndex((t) => t.id === active);
        const next = { ArrowRight: at + 1, ArrowLeft: at - 1, Home: 0, End: tabs.length - 1 }[e.key];
        if (next === undefined) return;
        e.preventDefault();
        const tab = tabs[(next + tabs.length) % tabs.length];
        onChange(tab.id);
        listRef.current?.querySelector(`#tab-${tab.id}`)?.focus();
    };

    return (
        <div className="overflow-x-auto border-b border-border">
            <div
                ref={listRef}
                role="tablist"
                aria-label={label}
                onKeyDown={onKeyDown}
                className="relative flex w-max gap-6"
            >
                {tabs.map((t) => (
                    <button
                        key={t.id}
                        id={`tab-${t.id}`}
                        type="button"
                        role="tab"
                        aria-selected={t.id === active}
                        tabIndex={t.id === active ? 0 : -1}
                        onClick={() => onChange(t.id)}
                        className="tab flex h-12 items-center gap-2 rounded-lg text-[15px] whitespace-nowrap outline-offset-[-2px]"
                    >
                        {t.label}
                        {t.count != null && (
                            <span className="text-xs font-semibold text-muted tabular-nums">{t.count}</span>
                        )}
                    </button>
                ))}
                {line && (
                    <span
                        aria-hidden="true"
                        className="tab-line absolute bottom-0 left-0 h-[3px] w-px origin-left rounded-full bg-accent"
                        style={{ transform: `translateX(${line.left}px) scaleX(${line.width})` }}
                    />
                )}
            </div>
        </div>
    );
}
