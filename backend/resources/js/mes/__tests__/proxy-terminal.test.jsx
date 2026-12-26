// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const prefix = '/app-test/mes';
let root;
let container;

beforeEach(() => {
    // Each page load discovers its mount before the terminal modules initialize.
    vi.resetModules();
    window.history.replaceState(null, '', prefix + '/mes/terminal');
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('fetch', vi.fn());
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    sessionStorage.clear();
    localStorage.clear();
    vi.unstubAllGlobals();
});

describe('terminal deployment paths', () => {
    it.each([prefix, '/app/mes', ''])('opens labels and protected media under "%s" exactly once', async (base) => {
        window.history.replaceState(null, '', base + '/mes/terminal');
        const { fetchDocument, mobileUploadPath } = await import('../pages/terminal/terminalApi.js');
        expect(mobileUploadPath).toBe(base + '/mes/mobile-upload');
        const worker = crypto.randomUUID();
        fetch.mockResolvedValueOnce(new Response('pdf', { headers: { 'Content-Type': 'application/pdf' } }))
            .mockResolvedValueOnce(new Response('img', { headers: { 'Content-Type': 'image/png' } }));
        await fetchDocument(base + '/station-terminal/inline/packaging/labels/carton/7/pdf?print=1', worker, null, 'pdf');
        await fetchDocument('/station-terminal/sop-media/9?thumb=1', worker, null, 'image');
        expect(fetch.mock.calls.map(([path]) => path)).toEqual([
            base + '/station-terminal/label/packing/carton/7?print=1', base + '/station-terminal/sop-media/9?thumb=1',
        ]);
        for (const [, options] of fetch.mock.calls) {
            expect(options).toMatchObject({ credentials: 'same-origin', redirect: 'error', headers: { 'X-Station-Session': worker } });
        }
    });

    it('rejects other origins, other mounts, invalid label routes and ambiguous media before sending station headers', async () => {
        const { fetchDocument } = await import('../pages/terminal/terminalApi.js');
        const worker = crypto.randomUUID();
        for (const path of ['https://other.invalid/station-terminal/label/7', '/app/mes/station-terminal/label/7',
            prefix + '/station-terminal/work', prefix + '/station-terminal/label/7%2fextra']) {
            await expect(fetchDocument(path, worker, null, 'pdf')).rejects.toThrow();
        }
        await expect(fetchDocument(prefix + '//other.invalid/photo', worker, null, 'image')).rejects.toThrow();
        expect(fetch).not.toHaveBeenCalled();
    });

    it('keeps the camera page in its mount after removing the fragment and when reloading', async () => {
        const grant = crypto.randomUUID();
        const page = prefix + '/mes/mobile-upload';
        window.history.replaceState(null, '', page + '#token=' + grant);
        const { MobileUploadPage } = await import('../pages/terminal/MobileUploadPage.jsx');
        const { mobileRequest } = await import('../pages/terminal/terminalApi.js');
        fetch.mockImplementation(async () => Response.json({ data: {
            remaining_uploads: 1, expires_at: new Date(Date.now() + 60_000).toISOString(),
        } }));
        await act(async () => root.render(<MobileUploadPage />));
        expect(location.pathname + location.search + location.hash).toBe(page);
        expect(sessionStorage.getItem('mes:mobile-photo-grant')).toBeNull();
        await act(async () => root.render(<MobileUploadPage key="reloaded" />));
        await mobileRequest(grant, { photo: new File(['image'], 'photo.jpg', { type: 'image/jpeg' }) });
        expect(fetch.mock.calls.map(([path]) => path)).toEqual(['info', 'info', 'upload'].map((action) =>
            prefix + '/api/mes/v1/mobile-upload/' + action));
        for (const [, options] of fetch.mock.calls) {
            expect(options).toMatchObject({ credentials: 'omit', redirect: 'error', headers: { 'X-Inspection-Token': grant } });
        }
    });

    it('keeps same-station print queues and scanner preferences isolated by mount', async () => {
        const { useLabelQueue } = await import('../pages/terminal/LabelPrintQueueDrawer.jsx');
        const { isScanMuted, setScanMuted } = await import('../pages/terminal/scanAudio.js');
        const { storageKey } = await import('../lib/appPath.js');
        const key = 'mes:station-labels:7';
        const original = JSON.stringify({ 1: { id: 1 } });
        localStorage.setItem(key, original);
        function Queue() {
            return <span>{useLabelQueue(7).jobs.length}</span>;
        }
        await act(async () => root.render(<Queue />));
        expect(container.textContent).toBe('0');
        expect(localStorage.getItem(key)).toBe(original);
        expect(localStorage.getItem(storageKey(key))).toBe('{}');
        setScanMuted(true);
        expect(isScanMuted()).toBe(true);
        expect(localStorage.getItem('openmes_terminal_mute')).toBeNull();
    });

    it('routes local SOP pictures through the gateway and leaves external images alone', async () => {
        const { default: SopDock } = await import('../pages/terminal/SopDock.jsx');
        const remote = 'https://images.invalid/part.png';
        const sop = '![本地](/storage/diagram.png?size=3) ![外部](' + remote + ')';
        await act(async () => root.render(<SopDock job={{ sop }} />));
        expect(container.querySelector('img[alt="本地"]').src).toBe(location.origin + prefix + '/storage/diagram.png?size=3');
        expect(container.querySelector('img[alt="外部"]').src).toBe(remote);
        expect(fetch).not.toHaveBeenCalled();
    });
});
