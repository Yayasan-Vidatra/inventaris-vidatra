/** Line icons (24×24 grid), one path per name, drawn in the current text colour. */
const PATHS = {
    dashboard: 'M3 11 12 4l9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
    box: 'M21 8 12 3 3 8v8l9 5 9-5zM3 8l9 5 9-5M12 13v8',
    trash: 'M4 7h16M7 7v13h10V7M10 7V4h4v3',
    upload: 'M14 3v5h5M14 3H6a1 1 0 0 0-1 1v16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8zM12 12v6M9 15l3 3 3-3',
    download: 'M12 3v12M7 10l5 5 5-5M4 21h16',
    report: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    room: 'M4 21V5l8-2v18M12 7h8v14M2 21h20M8 12h.01M16 12v2',
    users: 'M13 8a4 4 0 1 1-8 0a4 4 0 1 1 8 0M2 21c0-4 3-6 7-6s7 2 7 6M16 4.5a4 4 0 0 1 0 7M18.5 15.5c2 .8 3.5 2.6 3.5 5.5',
    database: 'M4 5a8 3 0 1 0 16 0a8 3 0 1 0-16 0M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5',
    down: 'm6 9 6 6 6-6',
    chevron: 'm9 6 6 6-6 6',
    close: 'M6 6l12 12M18 6 6 18',
    search: 'M18 11a7 7 0 1 1-14 0a7 7 0 1 1 14 0M20 20l-3.5-3.5',
    menu: 'M4 7h16M4 12h16M4 17h16',
    tag: 'M20 12 12 20l-9-9V4h7zM7.5 7.5h.01',
    warn: 'M12 9v4M12 17h.01M10.3 3.9 2 18a2 2 0 0 0 1.7 3h16.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z',
    print: 'M6 9V3h12v6M6 18H4v-7h16v7h-2M8 14h8v7H8z',
    plus: 'M12 5v14M5 12h14',
    check: 'm5 12 5 5 9-10',
    copy: 'M9 9h11v11H9zM5 15V5a1 1 0 0 1 1-1h10',
    edit: 'M4 20h4L19 9l-4-4L4 16z',
};

export default function Icon({ name, size = 18, strokeWidth = 2, className = '' }) {
    return (
        <svg
            aria-hidden="true"
            width={size}
            height={size}
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth={strokeWidth}
            strokeLinecap="round"
            strokeLinejoin="round"
            className={`shrink-0 ${className}`}
        >
            <path d={PATHS[name]} />
        </svg>
    );
}
