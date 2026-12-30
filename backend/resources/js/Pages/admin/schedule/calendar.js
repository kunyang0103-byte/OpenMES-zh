import { fmtKey, parseDate } from '@openmes/ui/planner';

function toCalendarDate(value) {
    if (value instanceof Date) return value;
    if (typeof value === 'string') {
        const prefix = value.match(/^(\d{4}-\d{2}-\d{2})/);
        if (prefix) return parseDate(prefix[1]);
        return new Date(value);
    }
    return new Date(NaN);
}

export function fmtWeek(value, weeks = 0) {
    const date = toCalendarDate(value);
    if (Number.isNaN(date.getTime())) return '';
    const tmp = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()));
    // The Thursday determines both the ISO week and its year.
    tmp.setUTCDate(tmp.getUTCDate() + weeks * 7 + 4 - (tmp.getUTCDay() || 7));
    const year = tmp.getUTCFullYear();
    const yearStart = Date.UTC(year, 0, 1);
    const week = Math.ceil(((tmp.getTime() - yearStart) / 86400000 + 1) / 7);
    return `${year}-W${String(week).padStart(2, '0')}`;
}

export function monthStartAt(value, delta) {
    const date = toCalendarDate(value);
    if (Number.isNaN(date.getTime())) return '';
    return fmtKey(new Date(date.getFullYear(), date.getMonth() + delta, 1));
}
