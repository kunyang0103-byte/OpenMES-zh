// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { storageKey } from '../lib/appPath.js';
import ReceivingPage from '../pages/warehouse/ReceivingPage.jsx';

vi.hoisted(() => window.history.replaceState(null, '', '/app-test/mes/mes/warehouse/receiving'));
vi.mock('../lib/auth.jsx', () => ({ useAuth: () => ({ can: (name) => name === 'receiving.receive' }) }));

let container;
let root;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    sessionStorage.clear();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function mount(labels = []) {
    const data = labels.map((label_url, index) => ({
        id: index + 1, delivery_no: 'DN', delivery_line_no: String(index + 1),
        received_qty: '1.000', status: 'pending_putaway', label_url,
    }));
    const fetcher = vi.fn(async () => Response.json({ ok: true, data, meta: { bins: [] } }));
    vi.stubGlobal('fetch', fetcher);
    await act(async () => root.render(<MemoryRouter><ReceivingPage /></MemoryRouter>));
    return fetcher;
}

it('代理收货台保留本环境标签地址，拒绝跨环境和非标签路径', async () => {
    const fetcher = await mount([
        '/operator/receiving/1/label',
        '/app-test/mes/operator/receiving/2/label',
        '/app/mes/operator/receiving/3/label',
        '/operator/receiving/4/label?extra=1',
        '//example.invalid/operator/receiving/5/label',
    ]);
    expect(fetcher.mock.calls[0][0]).toMatch(/^\/app-test\/mes\/api\/mes\/v1\/warehouse\/receiving\/receipts\?/);
    const links = [...container.querySelectorAll('a')].filter((link) => link.textContent === '打印标签');
    expect(links.map((link) => link.getAttribute('href')).sort()).toEqual([
        '/app-test/mes/operator/receiving/1/label',
        '/app-test/mes/operator/receiving/2/label',
    ]);
});

it('测试代理的上架库位单独记忆，不读取或覆盖原入口的库位', async () => {
    const key = 'mes.receiving.lastLocation';
    sessionStorage.setItem(key, 'RM-01');
    await mount();
    const input = container.querySelector('input[list="mes-intake-bins"]');
    expect(input.value).toBe('');
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, 'RM-02');
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    expect(sessionStorage.getItem(storageKey(key))).toBe('RM-02');
    expect(sessionStorage.getItem(key)).toBe('RM-01');
});
