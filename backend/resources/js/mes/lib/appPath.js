// Trust a server-provided mount only when it matches the loaded shell.
// Older gateways strip their mount without forwarding a prefix header.
const pathname = globalThis.location?.pathname ?? '';
const mount = globalThis.document?.querySelector('meta[name="mes-prefix"]')?.content;
export const APP_PREFIX = mount && /^(?:\/[a-zA-Z0-9_-]+)+$/.test(mount)
    && (pathname === mount + '/mes' || pathname.startsWith(mount + '/mes/'))
    ? mount : pathname.match(/^(\/app(?:-test)?\/[a-z0-9][a-z0-9-]*)(?=\/mes(?:\/|$))/)?.[1]
        ?? pathname.match(/^(\/app(?:-test)?\/mes)(?=\/(?!mes))/)?.[1] ?? '';

export function localPath(path) {
    return APP_PREFIX && typeof path === 'string' && path.startsWith(APP_PREFIX + '/')
        ? path.slice(APP_PREFIX.length) : path;
}

export function appPath(path) {
    if (!APP_PREFIX || typeof path !== 'string' || !path.startsWith('/') || path.startsWith('//')
        || path.startsWith(APP_PREFIX + '/') || path === APP_PREFIX) return path;
    return APP_PREFIX + path;
}

// Production and test share a browser origin, including local/session storage.
export function storageKey(key) {
    return APP_PREFIX ? `${APP_PREFIX}:${key}` : key;
}
