// The gateway strips its mount before forwarding. Only the browser sees it.
// Keep application routes and permission checks in their original namespace.
const pathname = globalThis.location?.pathname ?? '';
export const APP_PREFIX = pathname.match(/^(\/app(?:-test)?\/[a-z0-9][a-z0-9-]*)(?=\/mes(?:\/|$))/)?.[1] ?? '';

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
