// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api, setApiSession } from '../lib/api.js';

const csrfURL = '/api/mes/v1/csrf-token';
const operationURL = '/api/mes/v1/operation';
const sessionURL = '/api/mes/v1/me';
const stationSessionURL = '/station-terminal/session';
const actor = { user: { id: 7 }, tenant_id: 12 };
const station = { station: { id: 5 }, worker: { session_id: 'worker-session' }, revision: 3, personal_login: false };

beforeEach(() => {
    document.head.innerHTML = '<meta name="csrf-token" content="expired">';
    setApiSession(actor);
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.head.replaceChildren();
    setApiSession();
});

describe('MES API transport', () => {
    it('refreshes CSRF after a 419 and retries the same write once', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({ code: 'CSRF_MISMATCH' }, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: { csrf_token: 'fresh' } }))
            .mockResolvedValueOnce(Response.json({ data: actor }))
            .mockResolvedValueOnce(Response.json({ data: { saved: true } }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST', body: { quantity: 2 }, headers: { 'Idempotency-Key': 'operation-id' } }))
            .resolves.toEqual({ data: { saved: true } });

        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([operationURL, csrfURL, sessionURL, operationURL]);
        const [, first] = fetchMock.mock.calls[0];
        const [, check] = fetchMock.mock.calls[2];
        const [, retry] = fetchMock.mock.calls[3];
        expect(check.cache).toBe('no-store');
        expect(first.headers.get('X-CSRF-TOKEN')).toBe('expired');
        expect(retry.headers.get('X-CSRF-TOKEN')).toBe('fresh');
        expect(retry.headers.get('Idempotency-Key')).toBe('operation-id');
        expect(retry.credentials).toBe('same-origin');
        expect(retry.body).toBe(first.body);
        expect(document.querySelector('meta[name="csrf-token"]').content).toBe('fresh');
    });

    it.each([
        ['user', { ...actor, user: { id: 99 } }],
        ['tenant', { ...actor, tenant_id: 99 }],
        ['tenant selection', { ...actor, tenant_id: null }],
    ])('refuses to replay a write when the %s changes during a CSRF refresh', async (_context, activeActor) => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: { csrf_token: 'different-session-token' } }))
            .mockResolvedValueOnce(Response.json({ data: activeActor }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST', body: { quantity: 2 } }))
            .rejects.toMatchObject({ status: 409, code: 'session_changed' });

        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([operationURL, csrfURL, sessionURL]);
        expect(document.querySelector('meta[name="csrf-token"]').content).toBe('expired');
    });

    it('does not replay a challenge when the pending 2FA identity cannot be confirmed', async () => {
        setApiSession(null);
        const url = '/api/mes/v1/auth/2fa';
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ csrf_token: 'fresh' }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(url, { method: 'POST', body: { code: '123456' } }))
            .rejects.toMatchObject({ code: 'session_changed' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([url, csrfURL]);
    });

    it('revalidates the current badge worker after CSRF refresh and rejects a changed worker', async () => {
        const url = '/station-terminal/action';
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ csrf_token: 'fresh' }))
            .mockResolvedValueOnce(Response.json({ data: { ...station, worker: { session_id: 'next-worker' } } }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(url, { method: 'POST', headers: { 'X-Station-Session': 'worker-session' } }))
            .rejects.toMatchObject({ code: 'session_changed' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([url, csrfURL, stationSessionURL]);
    });

    it('rejects replay of a badge transition if the bound station changes with the same revision', async () => {
        const url = '/station-terminal/badge';
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ csrf_token: 'fresh' }))
            .mockResolvedValueOnce(Response.json({ ...station, station: { id: 9 } }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(url, { method: 'POST', body: { revision: 3 }, stationSession: station }))
            .rejects.toMatchObject({ code: 'session_changed' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([url, csrfURL, stationSessionURL]);
    });

    it('uses the station token endpoint as fallback and stops at a second 419', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(new Response('<html>missing</html>', { status: 404, headers: { 'Content-Type': 'text/html' } }))
            .mockResolvedValueOnce(Response.json({ token: 'station-token' }))
            .mockResolvedValueOnce(Response.json({ data: actor }))
            .mockResolvedValueOnce(Response.json({ code: 'CSRF_MISMATCH' }, { status: 419 }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST' })).rejects.toMatchObject({ status: 419, code: 'CSRF_MISMATCH' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([
            operationURL, csrfURL, '/station-terminal/csrf-token', sessionURL, operationURL,
        ]);
    });

    it('lets the browser set the multipart boundary and refuses redirects', async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 302 }));
        vi.stubGlobal('fetch', fetchMock);
        const data = new FormData();
        data.append('file', new Blob(['evidence']), 'photo.png');

        await expect(api(operationURL, { method: 'POST', body: data })).rejects.toMatchObject({
            status: 302, code: 'unexpected_redirect',
        });
        const [, options] = fetchMock.mock.calls[0];
        expect(options.headers.get('Content-Type')).toBeNull();
        expect(options.headers.get('Accept')).toBe('application/json');
        expect(options.body).toBe(data);
        expect(options.redirect).toBe('manual');
    });

    it('rejects paths the browser would normalize to a different origin before fetching', async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        await expect(api('/\t/invalid.example/operation')).rejects.toMatchObject({ code: 'invalid_path' });
        expect(fetchMock).not.toHaveBeenCalled();
    });
});
