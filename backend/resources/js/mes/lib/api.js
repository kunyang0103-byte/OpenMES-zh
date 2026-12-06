export const MES_API = '/api/mes/v1';

export class ApiError extends Error {
    constructor(message, { status = 0, code = 'request_failed', details, cause } = {}) {
        super(message, { cause });
        this.name = 'ApiError';
        this.status = status;
        this.code = code;
        this.details = details;
    }
}

let csrfToken = '';
let csrfRefresh;

function csrfMeta() {
    return globalThis.document?.querySelector('meta[name="csrf-token"]');
}

function readCsrfToken() {
    return csrfMeta()?.content || csrfToken;
}

export function updateCsrfToken(token) {
    if (typeof token !== 'string' || !token) return;
    csrfToken = token;
    const meta = csrfMeta();
    if (meta) meta.content = token;
}

function jsonHeaders(headers, token, body) {
    const result = new Headers(headers);
    result.set('Accept', 'application/json');
    if (body instanceof FormData) result.delete('Content-Type');
    else if (body != null) result.set('Content-Type', 'application/json');
    if (token) result.set('X-CSRF-TOKEN', token);
    return result;
}

async function request(path, options) {
    try {
        return await fetch(path, { credentials: 'same-origin', ...options, redirect: 'manual' });
    } catch (error) {
        if (options.signal?.aborted || error.name === 'AbortError') throw error;
        throw new ApiError('网络连接失败，请重试。', { code: 'network_error', cause: error });
    }
}

async function readJson(response) {
    const { status } = response;
    if (response.redirected || response.type === 'opaqueredirect' || (status >= 300 && status < 400)) {
        throw new ApiError('接口返回了重定向，请检查当前会话。', { status, code: 'unexpected_redirect' });
    }
    if (status === 204 || status === 205) return null;
    if (!/[/+]json\b/i.test(response.headers.get('content-type') ?? '')) {
        throw new ApiError('接口未返回 JSON 数据。', { status, code: 'unexpected_response' });
    }

    let data;
    try {
        data = await response.json();
    } catch (cause) {
        throw new ApiError('接口返回的 JSON 无法读取。', { status, code: 'invalid_json', cause });
    }
    if (!response.ok) {
        throw new ApiError(data?.message || '操作失败，请重试。', {
            status,
            code: data?.code ?? data?.error?.code,
            details: data,
        });
    }
    updateCsrfToken(response.headers.get('X-CSRF-TOKEN') ?? data?.csrf_token ?? data?.data?.csrf_token);
    return data;
}

async function fetchCsrfToken() {
    let error;
    for (const path of [`${MES_API}/csrf-token`, '/station-terminal/csrf-token']) {
        try {
            const response = await request(path, { headers: jsonHeaders(), cache: 'no-store' });
            const data = await readJson(response);
            const token = response.headers.get('X-CSRF-TOKEN') ?? data?.csrf_token ?? data?.token
                ?? data?.data?.csrf_token ?? data?.data?.token;
            if (typeof token !== 'string' || !token) {
                throw new ApiError('接口未提供新的会话令牌。', { code: 'missing_csrf_token' });
            }
            updateCsrfToken(token);
            return token;
        } catch (failure) {
            error = failure;
        }
    }
    throw new ApiError('无法刷新会话，请重新登录。', { status: 419, code: 'csrf_refresh_failed', cause: error });
}

function refreshCsrfToken(previousToken) {
    if (csrfRefresh) return csrfRefresh;
    const currentToken = readCsrfToken();
    if (currentToken && currentToken !== previousToken) return Promise.resolve(currentToken);
    csrfRefresh = fetchCsrfToken().finally(() => { csrfRefresh = undefined; });
    return csrfRefresh;
}

/**
 * Fetch JSON from a same-origin endpoint. Plain objects are serialized as JSON.
 * Pass FormData directly so the browser can set the multipart boundary.
 */
export async function api(path, { body, headers, ...options } = {}) {
    const origin = globalThis.location?.origin ?? 'https://mes.invalid';
    if (typeof path !== 'string' || !path.startsWith('/') || path.startsWith('//')
        || new URL(path, origin).origin !== origin) {
        throw new ApiError('接口地址必须是同源路径。', { code: 'invalid_path' });
    }
    const payload = body == null || body instanceof FormData || typeof body === 'string'
        ? body
        : JSON.stringify(body);
    const send = (token) => request(path, {
        ...options, credentials: 'same-origin', body: payload, headers: jsonHeaders(headers, token, payload),
    });
    const token = readCsrfToken();
    const response = await send(token);
    if (response.status !== 419 || response.redirected) return readJson(response);

    const refreshed = await refreshCsrfToken(token);
    options.signal?.throwIfAborted();
    return readJson(await send(refreshed));
}

export async function mobilePhotoRequest(token, { body, signal } = {}) {
    const response = await request(`${MES_API}/mobile-photo`, {
        credentials: 'omit',
        cache: 'no-store',
        method: body ? 'POST' : 'GET',
        headers: jsonHeaders({ Authorization: `MesPhoto ${token}` }),
        body,
        signal,
    });
    return readJson(response);
}

export function newOperationId() {
    if (globalThis.crypto.randomUUID) return globalThis.crypto.randomUUID();

    // getRandomValues is available on factory LANs served over plain HTTP.
    const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
}
