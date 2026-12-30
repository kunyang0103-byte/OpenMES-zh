import { syncServerClock } from '../../lib/serverClock.js';
import { api, ApiError, MES_API, newOperationId } from '../../lib/api.js';
import { appPath, localPath } from '../../lib/appPath.js';
import { translateErrorMessage } from '../../lib/errorMessages.js';

export const stationRoot = appPath('/station-terminal');
export const inlineRoot = stationRoot + '/inline';
export const mobileUploadPath = appPath('/mes/mobile-upload');
export const payload = (response) => response?.data ?? response;
export const quick = { duration: 0.18, ease: 'easeOut' };

export function focusOf(job) {
    return job?.unit ? { unit: job.unit, step: job.step, cycle: job.cycle, release: job.release } : {};
}

export function inlineFocus(job) {
    const { unit, ...rest } = focusOf(job);
    return { unit_id: unit, ...rest };
}

export function stationHeaders(session) {
    return { 'X-Station-Session': session.worker.session_id };
}

export function sessionKey(session) {
    return JSON.stringify([session?.station?.id, session?.terminal?.id, session?.revision, session?.worker?.session_id, session?.personal_login]);
}

export function multipart(values) {
    const data = new FormData();
    for (const [key, value] of Object.entries(values)) {
        if (value == null) continue;
        data.append(key, value instanceof Blob || typeof value !== 'object' ? value : JSON.stringify(value));
    }
    return data;
}

export async function readDesk(session, focus, signal) {
    const query = new URLSearchParams(focus);
    return api(stationRoot + '/work?' + query, { headers: stationHeaders(session), cache: 'no-store', signal });
}

export function stationWrite(session, path, body, method = 'POST') {
    const operation = newOperationId();
    const inline = path.startsWith('/inline/');
    const badge = path === '/badge';
    const secondary = path.startsWith('/inline/secondary-sign/');
    const headers = badge || (secondary && !session.worker?.session_id) ? {} : stationHeaders(session);
    if (inline) headers['Idempotency-Key'] = operation;
    const requestBody = path === '/inline/secondary-sign/execute' || (!inline && !badge) ? { ...body, operation } : body;
    return () => api(stationRoot + path, {
        method, stationSession: session, headers, body: requestBody,
        skipSessionExpiry: requestBody instanceof FormData
            ? requestBody.has('quality_credential') : Object.hasOwn(requestBody ?? {}, 'quality_credential'),
    });
}

export async function materialSignRead(session, path, signToken, signal) {
    const headers = { ...stationHeaders(session) };
    if (signToken) headers['X-Material-Sign-Token'] = signToken;
    return api(stationRoot + '/material-sign' + path, { headers, cache: 'no-store', signal });
}

export function materialSignWrite(session, path, body, signToken, { includeOperation = true } = {}) {
    const operation = newOperationId();
    const headers = { ...stationHeaders(session) };
    if (signToken) headers['X-Material-Sign-Token'] = signToken;
    const requestBody = includeOperation ? { ...body, operation } : body;
    return () => api(stationRoot + '/material-sign' + path, { method: 'POST', stationSession: session, headers, body: requestBody });
}

export function isUncertain(error) {
    return error.code === 'network_error' || error.code === 'invalid_json' || error.status >= 500
        || (error.code === 'unexpected_response' && error.status >= 200 && error.status < 300);
}

const labelPaths = ['/station-terminal/label/', '/station-terminal/inline/sn-escape/label/', '/packaging/labels/'];
const receivingLabel = /^\/operator\/receiving\/\d+\/label(?:$|\?)/;

export async function fetchDocument(path, workerSession, signal, type) {
    const url = new URL(path, window.location.origin);
    if (url.origin !== window.location.origin || !['http:', 'https:'].includes(url.protocol)) throw new Error('文件地址无效。');
    // Validate the application path even when a queued URL already has a gateway prefix.
    let pathname = localPath(url.pathname);
    if (pathname.startsWith('//')) throw new Error('文件地址无效。');
    if (type === 'pdf') {
        // Translate PDF links already saved in existing station print queues.
        pathname = pathname.replace(
            /^\/station-terminal\/inline\/packaging\/labels\/(carton|pallet)\/([1-9][0-9]{0,15})\/pdf$/,
            '/station-terminal/label/packing/$1/$2',
        );
        const allowed = labelPaths.some((prefix) => pathname.startsWith(prefix)) || receivingLabel.test(pathname + url.search);
        if (/%2f|%5c/i.test(pathname) || !allowed) {
            throw new Error('标签地址无效。');
        }
    }
    url.pathname = appPath(pathname);
    const response = await fetch(url.pathname + url.search, {
        headers: { 'X-Station-Session': workerSession }, credentials: 'same-origin', redirect: 'error', cache: 'no-store', signal,
    });
    if (!response.ok) throw new ApiError('文件无法打开，请确认工位会话。', { status: response.status });
    if (type === 'pdf' && response.headers.get('Content-Type')?.split(';')[0].trim().toLowerCase() !== 'application/pdf') {
        throw new Error('无法预览此 PDF。');
    }
    const blob = await response.blob();
    if (type === 'image' && !blob.type.startsWith('image/')) throw new Error('无法预览此图片。');
    return type === 'zpl' ? blob.text() : blob;
}

export async function mobileRequest(token, { photo, signal } = {}) {
    const response = await fetch(MES_API + '/mobile-upload/' + (photo ? 'upload' : 'info'), {
        method: photo ? 'POST' : 'GET', credentials: 'omit', cache: 'no-store', redirect: 'error',
        headers: { Accept: 'application/json', 'X-Inspection-Token': token },
        body: photo ? multipart({ photo }) : undefined, signal,
    });
    if (!signal?.aborted) syncServerClock(response);
    const data = await response.json().catch(() => null);
    if (!response.ok || !data) throw new ApiError(translateErrorMessage(data?.message) || '无法读取上传服务，请重试。', { status: response.status });
    return payload(data);
}
