import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { APP_PREFIX } from '../mes/lib/appPath.js';

/**
 * Single app-wide WebSocket to Laravel Reverb (Pusher protocol). One connection
 * carries every collection channel (multiplexed), so the browser's ~6-connection
 * per-origin limit on HTTP/1.1 doesn't apply.
 *
 * Connects to the SAME host/port the app is served from (works on a factory-LAN
 * IP over plain http → ws:// with no cert), proxied by Caddy to Reverb. Private
 * channels auth via the session cookie at /broadcasting/auth (CSRF-exempt).
 */
window.Pusher = Pusher;

const isHttps = window.location.protocol === 'https:';
// Inertia pages can be mounted outside the /mes router.
const mount = document.querySelector('meta[name="mes-prefix"]')?.content;
const prefix = APP_PREFIX || (mount && /^(?:\/[a-zA-Z0-9_-]+)+$/.test(mount)
    && window.location.pathname.startsWith(mount + '/') ? mount : '');
const port = window.location.port
    ? Number(window.location.port)
    : (isHttps ? 443 : 80);

const options = {
    broadcaster: 'reverb',
    key: document.querySelector('meta[name="reverb-key"]')?.content?.trim() || import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: window.location.hostname,
    wsPath: prefix,
    authEndpoint: prefix + '/broadcasting/auth',
    wsPort: port,
    wssPort: port,
    forceTLS: isHttps,
    enabledTransports: ['ws', 'wss'],
};

function createEcho() {
    if (document.querySelector('meta[name="mes-realtime"]')?.content !== 'off') {
        try {
            return new Echo(options);
        } catch {
            // Keep Echo's public channel interface available to legacy consumers.
        }
    }
    return new Echo({ broadcaster: 'null' });
}

export const echo = createEcho();
