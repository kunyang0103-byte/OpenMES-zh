import { syncServerClock } from './serverClock.js';
import { localizeApiErrorData } from './errorMessages.js';
import { APP_PREFIX, appPath, localPath } from './appPath.js';

export const MES_API = appPath('/api/mes/v1');
export const SESSION_EXPIRED = 'mes:session-expired';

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
let proxyXsrf = readProxyXsrf();
let csrfRefresh;
let currentActor;
let personalSession;

const sessionUrl = `${MES_API}/me`;
const stationSessionUrl = appPath('/station-terminal/session');

function actorIdentity(response) {
    const session = response?.data ?? response;
    const user = session?.user ?? session;
    const tenantId = session?.tenant_id === undefined ? user?.tenant_id : session.tenant_id;
    if (user?.id && tenantId !== undefined) return { userId: user.id, tenantId };
}

// null represents a confirmed guest, while undefined means the session is unknown.
export function setApiSession(response) {
    currentActor = response === null ? null : actorIdentity(response);
    // A new login, even by the same user, supersedes earlier requests.
    const data = response?.data ?? response;
    personalSession = (data?.user ?? data)?.id ? {} : null;
}

function expireSession(path, session) {
    if (!session || session !== personalSession) return;
    const source = localPath(path).split(/[?#]/, 1)[0].replace(/\/+$/, '');
    if (!source.startsWith('/api/mes/v1/')
        || source.startsWith('/api/mes/v1/mobile-upload/')
        || /^\/api\/mes\/v1\/(?:me|csrf-token|auth\/(?:login|pin|2fa|logout))$/.test(source)) return;
    setApiSession(null);
    window.dispatchEvent(new CustomEvent(SESSION_EXPIRED, { detail: { source } }));
}

function sameActor(expected, actual) {
    return expected === actual || Boolean(
        expected && actual && expected.userId === actual.userId && expected.tenantId === actual.tenantId
    );
}

function stationIdentity(response) {
    const session = response?.data ?? response;
    if (session?.station?.id && Number.isInteger(session.revision) && session.personal_login === false) {
        return {
            stationId: session.station.id,
            terminalId: session.terminal?.id,
            revision: session.revision,
            workerSession: session.worker?.session_id ?? null,
        };
    }
}

function csrfMeta() {
    return globalThis.document?.querySelector('meta[name="csrf-token"]');
}

function readCsrfToken() {
    return csrfMeta()?.content || csrfToken;
}

// The gateway reserves X-CSRF-TOKEN. Use Laravel's encrypted alternative
// on that mount and keep it paired with the token loaded by this tab.
function readProxyXsrf() {
    if (!APP_PREFIX) return '';
    try {
        return decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
    } catch {
        return '';
    }
}

export function setCsrfHeader(headers, token = readCsrfToken()) {
    if (!token) return;
    const latest = readProxyXsrf();
    if (latest && token === readCsrfToken()) {
        headers.delete('X-CSRF-TOKEN');
        headers.set('X-XSRF-TOKEN', latest);
    } else {
        headers.delete('X-XSRF-TOKEN');
        headers.set('X-CSRF-TOKEN', token);
    }
}

export function updateCsrfToken(token) {
    if (typeof token !== 'string' || !token) return;
    proxyXsrf = readProxyXsrf();
    csrfToken = token;
    const meta = csrfMeta();
    if (meta) meta.content = token;
}

function jsonHeaders(headers, token, body) {
    const result = new Headers(headers);
    result.set('Accept', 'application/json');
    if (body instanceof FormData) result.delete('Content-Type');
    else if (body != null) result.set('Content-Type', 'application/json');
    if (token) setCsrfHeader(result, token);
    return result;
}

function assertActive(signal) {
    if (signal?.aborted) throw signal.reason ?? new DOMException('请求已取消。', 'AbortError');
}

async function request(path, { timeoutMs = 20_000, signal: external, ...options }, consume = (response) => readJson(response)) {
    assertActive(external);
    const timeout = timeoutMs > 0 ? new AbortController() : null;
    let signal = timeout?.signal ?? external;
    const forward = () => timeout.abort(external.reason);
    if (timeout && external) {
        if (typeof AbortSignal.any === 'function') signal = AbortSignal.any([external, timeout.signal]);
        else external.addEventListener('abort', forward, { once: true });
    }
    const timer = timeout && setTimeout(() => timeout.abort(), timeoutMs);
    let onAbort;
    try {
        // Keep the deadline active through JSON decoding. A stalled response
        // body can otherwise hold the station's write lock after headers arrive.
        const read = async () => {
            const response = await fetch(path, { credentials: 'same-origin', ...options, signal, redirect: 'manual' });
            assertActive(signal);
            syncServerClock(response);
            return consume(response, signal);
        };
        if (!signal) return await read();
        const aborted = new Promise((_, reject) => {
            onAbort = () => reject(signal.reason);
            signal.addEventListener('abort', onAbort, { once: true });
        });
        return await Promise.race([read(), aborted]);
    } catch (error) {
        assertActive(external);
        if (timeout?.signal.aborted) {
            throw new ApiError('请求超时，请检查网络并核对操作结果后重试。', { code: 'network_error', cause: error });
        }
        if (error instanceof ApiError || error?.name === 'AbortError') throw error;
        throw new ApiError('网络连接失败，请重试。', { code: 'network_error', cause: error });
    } finally {
        if (timer != null) clearTimeout(timer);
        if (onAbort) signal.removeEventListener('abort', onAbort);
        external?.removeEventListener('abort', forward);
    }
}

function responseCsrfToken(data, response, path) {
    // Import previews, route drafts and delegated signatures have their own token.
    // Only session endpoints and standalone token payloads can use that alias.
    const source = path.split(/[?#]/, 1)[0];
    const session = source === sessionUrl || source.startsWith(`${MES_API}/auth/`) || source.endsWith('/csrf-token');
    const standalone = (obj) => obj && typeof obj === 'object' && !Array.isArray(obj) && Object.keys(obj).length === 1;
    const topToken = session || standalone(data) ? data?.token : undefined;
    const nestedToken = session || standalone(data?.data) ? data?.data?.token : undefined;
    // A reverse proxy may replace the header with its own token.
    return [
        data?.csrf_token, data?.data?.csrf_token, data?.meta?.csrf_token,
        topToken, nestedToken, response.headers.get('X-CSRF-TOKEN'),
    ].find((value) => typeof value === 'string' && value.length > 0);
}

async function readJson(response, path, signal) {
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
        const localized = localizeApiErrorData(data);
        const message = localized?.message || localized?.error?.message || '操作失败，请重试。';
        throw new ApiError(message, {
            status,
            code: localized?.code ?? localized?.error?.code,
            details: localized,
        });
    }
    if (path && !signal?.aborted) updateCsrfToken(responseCsrfToken(data, response, path));
    return data;
}

async function fetchCsrfToken() {
    let error;
    for (const path of [`${MES_API}/csrf-token`, appPath('/station-terminal/csrf-token')]) {
        try {
            const token = await request(path, { headers: jsonHeaders(), cache: 'no-store' }, async (response) =>
                responseCsrfToken(await readJson(response), response, path));
            if (typeof token !== 'string' || !token) {
                throw new ApiError('接口未提供新的会话令牌。', { code: 'missing_csrf_token' });
            }
            return token;
        } catch (failure) {
            if (failure.code === 'network_error') throw failure;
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

async function canRetryWrite(path, { actor, station, stationToken, session }, signal, refreshed) {
    const options = { headers: jsonHeaders(), cache: 'no-store', signal };
    if (station || stationToken) {
        const current = stationIdentity(await request(stationSessionUrl, options));
        return Boolean(current
            && (!stationToken || current.workerSession === stationToken)
            && (!station || (current.stationId === station.stationId && current.terminalId === station.terminalId
                && current.revision === station.revision && current.workerSession === station.workerSession)));
    }

    // Only the initial credential-based entry points can be retried as a guest.
    // A 401 from /me cannot identify the account behind a pending 2FA challenge.
    const guestLogin = actor === null && [`${MES_API}/auth/login`, `${MES_API}/auth/pin`].includes(path);
    if (localPath(path).startsWith('/station-terminal/') || (!actor && !guestLogin && !session) || !sameActor(actor, currentActor)) return false;
    const activeActor = await request(sessionUrl, options, async (response) => {
        if (response.status === 401 && session && session === personalSession) {
            updateCsrfToken(refreshed);
            expireSession(path, session);
            throw new ApiError('登录已过期，请刷新重新登录。', { status: 401, code: 'session_expired' });
        }
        return response.status === 401 ? null : actorIdentity(await readJson(response));
    });
    return Boolean((actor || guestLogin) && session === personalSession
        && sameActor(actor, activeActor) && sameActor(actor, currentActor));
}

async function verifyWriteSession(path, session, signal, refreshed) {
    let cause;
    try {
        if (await canRetryWrite(path, session, signal, refreshed)) return;
    } catch (error) {
        assertActive(signal);
        if (error.code === 'session_expired' || error.code === 'network_error') throw error;
        cause = error;
    }
    throw new ApiError('当前登录人员、组织或工位会话已变化或无法确认，请刷新后重新提交。', {
        status: 409, code: 'session_changed', cause,
    });
}

/**
 * Fetch JSON from a same-origin endpoint. Plain objects are serialized as JSON.
 * Pass FormData directly so the browser can set the multipart boundary.
 * Badge transitions take the displayed stationSession. Worker writes carry
 * X-Station-Session in their headers.
 */
export async function api(endpoint, { body, headers, stationSession, skipSessionExpiry = false, ...options } = {}) {
    const origin = globalThis.location?.origin ?? 'https://mes.invalid';
    const path = appPath(endpoint);
    if (typeof endpoint !== 'string' || !endpoint.startsWith('/') || endpoint.startsWith('//')
        || new URL(endpoint, origin).origin !== origin
        || (APP_PREFIX && !new URL(path, origin).pathname.startsWith(APP_PREFIX + '/'))) {
        throw new ApiError('接口地址必须是同源路径。', { code: 'invalid_path' });
    }
    const payload = body == null || body instanceof FormData || typeof body === 'string'
        ? body
        : JSON.stringify(body);
    const originalHeaders = new Headers(headers);
    const method = (options.method ?? 'GET').toUpperCase();
    const isWrite = !['GET', 'HEAD', 'OPTIONS', 'TRACE'].includes(method);
    const originalSession = {
        session: personalSession,
        actor: currentActor,
        station: stationIdentity(stationSession),
        stationToken: originalHeaders.get('X-Station-Session'),
    };
    const session = personalSession;
    const refreshRequired = Symbol('refreshRequired');
    const send = (token, retried = false) => request(path, {
        ...options, credentials: 'same-origin', body: payload, headers: jsonHeaders(originalHeaders, token, payload),
    }, async (response, signal) => {
        if (response.status === 401 && !originalSession.station && !originalSession.stationToken && !skipSessionExpiry) {
            // A rejected signature can return 401 while the personal session is still valid.
            const parsed = await response.clone().json().catch(() => null);
            if (!signal?.aborted && !Object.hasOwn(parsed?.errors ?? {}, 'quality_credential')) {
                expireSession(path, session);
            }
        }
        if (!retried && response.status === 419 && !response.redirected) return refreshRequired;
        return readJson(response, path, signal);
    });
    const token = readCsrfToken();
    // A gateway cookie can rotate in another tab. Before using that cookie
    // for an authenticated write, verify the same actor or station still owns it.
    if (isWrite && APP_PREFIX && readProxyXsrf() !== proxyXsrf && path !== `${MES_API}/auth/logout`
        && (session || originalSession.station || originalSession.stationToken)) {
        await verifyWriteSession(path, originalSession, options.signal);
        assertActive(options.signal);
        proxyXsrf = readProxyXsrf();
    }
    const response = await send(token);
    if (response !== refreshRequired) return response;

    const refreshed = await refreshCsrfToken(token);
    assertActive(options.signal);
    // Ending an expired session must work even when /me no longer identifies the actor.
    if (isWrite && path !== `${MES_API}/auth/logout`) await verifyWriteSession(path, originalSession, options.signal, refreshed);
    assertActive(options.signal);
    updateCsrfToken(refreshed);
    return send(refreshed, true);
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
