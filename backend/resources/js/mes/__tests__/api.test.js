// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '../lib/api.js';

const csrfURL = '/api/mes/v1/csrf-token';
const operationURL = '/api/mes/v1/operation';

beforeEach(() => {
    document.head.innerHTML = '<meta name="csrf-token" content="expired">';
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.head.replaceChildren();
});

describe('MES API transport', () => {
    it('refreshes CSRF after a 419 and retries the same write once', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({ code: 'CSRF_MISMATCH' }, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: { csrf_token: 'fresh' } }))
            .mockResolvedValueOnce(Response.json({ data: { saved: true } }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST', body: { quantity: 2 }, headers: { 'Idempotency-Key': 'operation-id' } }))
            .resolves.toEqual({ data: { saved: true } });

        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([operationURL, csrfURL, operationURL]);
        const [, first] = fetchMock.mock.calls[0];
        const [, retry] = fetchMock.mock.calls[2];
        expect(first.headers.get('X-CSRF-TOKEN')).toBe('expired');
        expect(retry.headers.get('X-CSRF-TOKEN')).toBe('fresh');
        expect(retry.headers.get('Idempotency-Key')).toBe('operation-id');
        expect(retry.credentials).toBe('same-origin');
        expect(retry.body).toBe(first.body);
        expect(document.querySelector('meta[name="csrf-token"]').content).toBe('fresh');
    });

    it('uses the station token endpoint as fallback and stops at a second 419', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(new Response('<html>missing</html>', { status: 404, headers: { 'Content-Type': 'text/html' } }))
            .mockResolvedValueOnce(Response.json({ token: 'station-token' }))
            .mockResolvedValueOnce(Response.json({ code: 'CSRF_MISMATCH' }, { status: 419 }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST' })).rejects.toMatchObject({ status: 419, code: 'CSRF_MISMATCH' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([
            operationURL, csrfURL, '/station-terminal/csrf-token', operationURL,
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
