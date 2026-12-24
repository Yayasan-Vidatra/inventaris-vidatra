/**
 * Location (unit) colours: one tint per location code, the same everywhere a unit is
 * named. A location added later gets the neutral tint. Tokens: resources/css/app.css.
 */
const KNOWN = ['01', '02', '03', '04'];

export function unitColors(code) {
    const key = KNOWN.includes(code) ? code : 'other';
    return { backgroundColor: `var(--color-unit-${key})`, color: `var(--color-unit-${key}-fg)` };
}

export default function UnitBadge({ code, name, className = '' }) {
    if (!name && !code) return null;
    return (
        <span className={`badge ${className}`} style={unitColors(code)}>
            {name ?? code}
        </span>
    );
}
