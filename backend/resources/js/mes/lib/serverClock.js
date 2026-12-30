let offsetMs = 0;
let calibrated = false;

// HTTP Date is only precise to the second. Smooth quantization noise, but
// correct a mis-set device clock (or a system clock change) on the first read.
export function syncServerClock(response) {
    const value = response?.headers?.get?.('Date');
    if (!value || Number(response.headers.get('Age')) > 0) return;
    const timestamp = Date.parse(value);
    if (!Number.isFinite(timestamp) || !/GMT$/i.test(value)) return;
    const sample = timestamp - Date.now();
    offsetMs = calibrated && Math.abs(sample - offsetMs) < 2000
        ? Math.round(offsetMs * 0.75 + sample * 0.25) : sample;
    calibrated = true;
}

export function getServerNow() {
    return Date.now() + offsetMs;
}
