// Shared CSRF + JSON fetch helpers for same-origin admin actions.

function getCsrf() {
    return document.querySelector('meta[name=csrf-token]')?.content ?? '';
}

let refreshing;
async function newToken(url, previous) {
    if (getCsrf() && getCsrf() !== previous) return getCsrf();
    const endpoint = url.startsWith('/station-terminal/') ? '/station-terminal/csrf-token' : '/api/mes/v1/csrf-token';
    refreshing ??= apiGet(endpoint, { cache: 'no-store', redirect: 'manual' }).then(async (response) => {
        if (!response.ok) return response;
        const json = await response.json().catch(() => null);
        const token = json?.data?.csrf_token ?? json?.csrf_token;
        if (typeof token !== 'string' || !token) return null;
        const meta = document.querySelector('meta[name=csrf-token]');
        if (meta) meta.content = token;
        return token;
    }).finally(() => { refreshing = null; });
    return refreshing;
}

async function verifySameActor(url, headers, signal) {
    if (url.startsWith('/station-terminal/') || headers?.['X-Station-Session']) return { ok: true };
    const expected = window.history?.state?.page?.props?.auth?.user;
    if (!expected || expected.id == null) return { ok: true };
    const response = await apiGet('/api/mes/v1/me', { cache: 'no-store', redirect: 'manual', signal });
    if (response.status === 401) return { ok: false, response };
    if (!response.ok) return { ok: false, response: null };
    const json = await response.json().catch(() => null);
    const current = json?.data ?? json;
    if (!current || Number(current.id) !== Number(expected.id)
        || (current.tenant_id ?? null) !== (expected.tenant_id ?? null)) {
        return {
            ok: false,
            response: new Response(JSON.stringify({ message: '当前登录账号已变更，请刷新页面后重试。' }), {
                status: 409,
                headers: { 'Content-Type': 'application/json' },
            }),
        };
    }
    return { ok: true };
}

// Only replay a rejected write once, with the original body and station headers.
export async function apiCall(url, method, body, { signal, keepalive, headers } = {}) {
    const previous = getCsrf();
    const payload = body === undefined ? undefined : JSON.stringify(body);
    const send = (token) => fetch(url, {
        method, keepalive, signal,
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...headers,
            'X-CSRF-TOKEN': token,
        },
        body: payload,
    });
    const response = await send(previous);
    if (response.status !== 419 || /^(GET|HEAD|OPTIONS)$/i.test(method)) return response;
    signal?.throwIfAborted();
    const token = await newToken(url, previous);
    signal?.throwIfAborted();
    if (typeof token !== 'string') return token?.status === 401 ? token : response;
    const actor = await verifySameActor(url, headers, signal);
    signal?.throwIfAborted();
    if (!actor.ok) return actor.response ?? response;
    return send(token);
}

// Read-only JSON GET (no CSRF needed); pairs with apiCall for writes.
export async function apiGet(url, { signal, headers, cache, redirect } = {}) {
    return fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...headers },
        cache,
        redirect,
        signal,
    });
}
