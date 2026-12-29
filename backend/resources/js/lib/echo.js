import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { APP_PREFIX, appPath } from '../mes/lib/appPath.js';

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
const port = window.location.port
    ? Number(window.location.port)
    : (isHttps ? 443 : 80);

const options = {
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY || 'openmeskey',
    wsHost: window.location.hostname,
    wsPath: APP_PREFIX,
    authEndpoint: appPath('/broadcasting/auth'),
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
