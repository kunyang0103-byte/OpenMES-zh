/**
 * Format an ISO-8601 timestamp or date string into a consistent local datetime string.
 * @param {string|null|undefined} value
 * @returns {string}
 */
export function formatDateTime(value) {
    if (!value) return '—';
    // A plant calendar date and a SQL wall time carry no UTC offset.
    let timestamp = value;
    if (typeof value === 'string') {
        timestamp = /^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T00:00:00` : value.replace(/^(\d{4}-\d{2}-\d{2}) /, '$1T');
    }
    const date = new Date(timestamp);
    if (Number.isNaN(date.getTime())) return String(value);
    const pad = (part) => String(part).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
}

export function formatQty(value, maxDecimals = 4) {
    if (value == null || String(value).trim() === '') return '—';
    const number = Number(value);
    if (!Number.isFinite(number)) return '—';
    const precision = Number.isInteger(maxDecimals) ? Math.min(20, Math.max(0, maxDecimals)) : 4;
    return number.toLocaleString('zh-CN', { useGrouping: false, maximumFractionDigits: precision }).replace(/^-0$/, '0');
}
