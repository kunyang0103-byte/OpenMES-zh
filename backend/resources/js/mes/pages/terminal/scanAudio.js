import { storageKey } from '../../lib/appPath.js';

const muteKey = storageKey('openmes_terminal_mute');
const tones = {
    ok: { frequencies: [880, 1320], duration: 0.075, gap: 0.025 },
    warn: { frequencies: [587, 587], duration: 0.115, gap: 0.065 },
    error: { frequencies: [240, 240], duration: 0.16, gap: 0.06 },
};
let context;
let sessionMute;

export function isScanMuted() {
    if (sessionMute !== undefined) return sessionMute;
    try { return window.localStorage.getItem(muteKey) === '1'; } catch { return false; }
}

export function setScanMuted(value) {
    try {
        window.localStorage.setItem(muteKey, value ? '1' : '0');
        sessionMute = undefined;
    } catch {
        sessionMute = Boolean(value);
    }
}

// Start during the scanner's submit gesture, before the network round trip.
export function prepareScanAudio() {
    try {
        if (isScanMuted()) return;
        const AudioContext = window.AudioContext || window.webkitAudioContext;
        if (!AudioContext) return;
        if (!context || context.state === 'closed') context = new AudioContext();
        if (context.state === 'suspended') context.resume()?.catch(() => {});
        return context;
    } catch { /* Sound is optional on locked-down terminals. */ }
}

export function playScanTone(kind) {
    try {
        const tone = tones[kind];
        const audio = prepareScanAudio();
        if (!tone || !audio) return;
        const now = audio.currentTime;
        tone.frequencies.forEach((frequency, index) => {
            const start = now + index * (tone.duration + tone.gap);
            const end = start + tone.duration;
            const oscillator = audio.createOscillator();
            const gain = audio.createGain();
            oscillator.type = kind === 'error' ? 'square' : 'sine';
            oscillator.frequency.value = frequency;
            gain.gain.setValueAtTime(0, start);
            gain.gain.linearRampToValueAtTime(kind === 'error' ? 0.08 : 0.18, start + 0.006);
            gain.gain.exponentialRampToValueAtTime(0.001, end);
            oscillator.connect(gain);
            gain.connect(audio.destination);
            oscillator.start(start);
            oscillator.stop(end);
        });
    } catch { /* Browsers with partial Web Audio support must still accept scans. */ }
}
