// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { TerminalPage } from '../pages/terminal/TerminalPage.jsx';
import { MobileUploadPage } from '../pages/terminal/MobileUploadPage.jsx';
import { fetchDocument } from '../pages/terminal/terminalApi.js';

const worker = { id: 12, user_id: 4, name: '王师傅', session_id: 'worker-session', expires_at: '2099-01-01T00:00:00Z' };
const session = { station: { id: 3, code: 'S03', name: '补水单元工位', line_name: '组装一线' }, worker, revision: 19, personal_login: false };
const next = { kind: 'inspection_sheet', name: '补水单元安装', action_id: 'sheet' };
const jobBase = { unit: 7, order_id: 20, order_no: 'WO-20', serial: 'SN-1234', step: 4, step_name: '安装补水单元',
    cycle: 2, release: 41, mode: 'work', mine: true, presented: true, next };
const photoToken = 'f'.repeat(64);
const expiry = '2099-01-01T00:00:00Z';

function sheet({ photo = 'none', signs = 'none', rows = [], gate = {} } = {}) {
    return {
        cycle: 2, items: rows, evidences: [], signatures: [], previous_cycles: [],
        gate: { ready: false, missing_items: [], missing_photos: [], invalid_evidence: [], ng_items: [],
            missing_signatures: [], stale_signatures: [], ...gate },
        sheets: [{
            kind: 'inspection_sheet', id: 'sheet',
            parameters: { title: '补水单元安装', sign_policy: signs, items: [
                { id: 'torque', label: '螺钉 1 扭矩', type: 'numeric', min: '18.000000', max: '22.000000', precision: 6,
                    required: true, unit: 'N·m', photo_policy: photo, sign_policy: 'none' },
            ] },
        }],
    };
}

function measurement(value, verdict) {
    return { id: 11, action_id: 'sheet', item_id: 'torque', numeric_value: value, recorded_by: worker.user_id, verdict };
}

const reference = { action_id: 'sheet', item_id: 'torque' };
const data = (value) => Response.json({ ok: true, data: value });
let root;
let container;
let fetcher;

const dialog = HTMLDialogElement.prototype;
const nativeShow = Object.getOwnPropertyDescriptor(dialog, 'showModal');
const nativeClose = Object.getOwnPropertyDescriptor(dialog, 'close');

beforeAll(() => {
    Object.defineProperty(dialog, 'showModal', { configurable: true, value() { this.setAttribute('open', ''); } });
    Object.defineProperty(dialog, 'close', { configurable: true, value() { this.removeAttribute('open'); } });
});

afterAll(() => {
    if (nativeShow) Object.defineProperty(dialog, 'showModal', nativeShow);
    else delete dialog.showModal;
    if (nativeClose) Object.defineProperty(dialog, 'close', nativeClose);
    else delete dialog.close;
});

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('URL', class extends URL {
        static createObjectURL() { return 'blob:http://localhost/photo'; }
        static revokeObjectURL() {}
    });
    localStorage.clear();
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

function stub(handler) {
    fetcher = vi.fn(async (url, options) => {
        const parsed = new URL(url, location.origin);
        const path = parsed.pathname;
        const response = handler(path, options, parsed);
        if (!response) throw Error('Unexpected request ' + path);
        return response;
    });
    vi.stubGlobal('fetch', fetcher);
}

async function mountTerminal(state, extra, stationSession = session) {
    stub((path, options, parsed) => {
        if (path === '/station-terminal/session') return Response.json(stationSession);
        if (path === '/station-terminal/work') {
            const desk = {
                job: state.job,
                waiting: state.waiting ?? null,
                ...(state.queue ? { queue: state.queue } : {}),
            };
            return state.pendingDesk ? state.pendingDesk.then(() => Response.json(desk)) : Response.json(desk);
        }
        return extra?.(path, options, parsed);
    });
    await act(async () => root.render(<MemoryRouter initialEntries={['/terminal']}>
        <AuthProvider enabled={false}><TerminalPage /></AuthProvider>
    </MemoryRouter>));
}

async function until(read) {
    for (let index = 0; index < 45; index++) {
        const result = read();
        if (result) return result;
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 10)); });
    }
    throw Error('Element or request did not appear.');
}

async function button(label) {
    return until(() => [...container.querySelectorAll('button')].find((element) => element.textContent.trim() === label));
}

async function click(label) {
    const element = await button(label);
    expect(element.disabled).toBe(false);
    await act(async () => element.click());
}

async function write(selector, value) {
    const element = await until(() => container.querySelector(selector));
    await act(async () => {
        const prototype = element instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(element, value);
        element.dispatchEvent(new Event('input', { bubbles: true }));
    });
    return element;
}

async function scan(code) {
    await write('#st-scan', code);
    await act(async () => container.querySelector('.st-scan-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
}

function calls(path) {
    return fetcher.mock.calls.filter(([url]) => new URL(url, location.origin).pathname === path);
}

describe('fixed station terminal', () => {
    it('accepts a 128-character scan and uses a receipt UUID for work scans', async () => {
        await mountTerminal({ job: { ...jobBase, mine: false, mode: 'start', next: null } }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/scan')) return Response.json({ status: 'started', message: '已开工' });
        });
        const scanner = await until(() => container.querySelector('#st-scan'));
        expect(scanner.maxLength).toBe(128);
        expect(document.activeElement).toBe(scanner);
        const code = 'S'.repeat(128);
        await scan(code);
        const [call] = calls('/station-terminal/scan');
        expect(JSON.parse(call[1].body)).toMatchObject({ code, operation: expect.stringMatching(/^[a-f0-9-]{36}$/), unit: 7 });
        expect(call[1].headers.get('X-Station-Session')).toBe(worker.session_id);
        expect(document.activeElement).toBe(scanner);
    });

    it('retains the focused torque input through each keystroke and submits only on save', async () => {
        await mountTerminal({ job: { ...jobBase, inspection: sheet() } }, (path) => {
            if (path.endsWith('/inspection/record')) return data({});
        });
        const selector = 'input[aria-label="螺钉 1 扭矩"]';
        const field = await until(() => container.querySelector(selector));
        await act(async () => field.focus());
        for (const digit of ['1', '9', '.', '5']) {
            await write(selector, field.value + digit);
            await act(async () => window.dispatchEvent(new Event('focus')));
            expect(container.querySelector(selector)).toBe(field);
            expect(document.activeElement).toBe(field);
        }
        expect(field.value).toBe('19.5');
        expect(calls('/station-terminal/inline/inspection/record')).toHaveLength(0);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
        await click('保存检验记录');
        expect(JSON.parse(calls('/station-terminal/inline/inspection/record')[0][1].body).items[0].value).toBe('19.5');
    });

    it('reports the selected installed component binding from the quick bad-part dialog', async () => {
        await mountTerminal({ job: { ...jobBase, installed_components: [{ id: 94, identifier: 'P2-A-M02', quantity: '2.0000' }] } }, (path) => {
            if (path.endsWith('/bad-part')) return data({ id: 31, removed_component_id: 94 });
        });
        await click('快速报坏件');
        const select = await until(() => container.querySelector('dialog[open] select'));
        await act(async () => {
            select.value = '94';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await write('dialog[open] textarea[name="reason"]', '螺纹破损');
        await click('登记坏件');
        const [call] = calls('/station-terminal/inline/bad-part');
        expect(JSON.parse(call[1].body)).toEqual({
            unit_id: 7, step: 4, cycle: 2, release: 41, component_binding_id: 94, defect_reason: '螺纹破损', defect_category: null,
        });
    });

    it('posts the exact decimal string, shows NG, and blocks a finish rescan', async () => {
        const state = { job: { ...jobBase, inspection: sheet({ gate: { missing_items: [reference] } }) } };
        await mountTerminal(state, (path, options) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/inspection/record')) {
                const entry = JSON.parse(options.body).items[0];
                state.job.inspection = sheet({ rows: [measurement(entry.value, 'ng')], gate: { ng_items: [reference] } });
                return data(state.job.inspection);
            }
            if (path.endsWith('/inspection/ng-hold')) {
                state.job = { ...state.job, mode: 'inspection_hold', mine: false, next: { kind: 'inspection_hold' } };
                return data({ hold_id: 1 });
            }
        });
        const field = await write('input[aria-label="螺钉 1 扭矩"]', '17.999999');
        expect(field.type).toBe('text');
        expect(field.inputMode).toBe('decimal');
        expect(container.querySelector('.st-inspection-row .mes-badge').textContent).toBe('NG');
        await click('保存检验记录');
        expect(JSON.parse(calls('/station-terminal/inline/inspection/record')[0][1].body)).toMatchObject({
            unit_id: 7, step: 4, cycle: 2, release: 41, action_id: 'sheet',
            items: [{ item_id: 'torque', value: '17.999999', note: null }],
        });
        await click('检查完工条件');
        await until(() => container.textContent.includes('存在 NG，完工已阻止'));
        await scan('SN-1234');
        expect(calls('/station-terminal/scan')).toHaveLength(0);
        await click('提交 NG 冻结并登记异常');
        expect(calls('/station-terminal/inline/inspection/ng-hold')).toHaveLength(1);
    });

    it('highlights the exact inspection row when a required photo gap is selected', async () => {
        await mountTerminal({ job: { ...jobBase, inspection: sheet({
            photo: 'required', rows: [measurement('20.000000', 'ok')], gate: { missing_photos: [reference] },
        }) } });
        await click('检查完工条件');
        await click('螺钉 1 扭矩 · 缺少照片');
        const row = await until(() => container.querySelector('#st-inspection-sheet-torque[data-highlighted]'));
        expect(row.textContent).toContain('必拍照片');
    });

    it('creates a mobile grant and renders its fragment URL as a QR code', async () => {
        await mountTerminal({ job: { ...jobBase, inspection: sheet({ photo: 'required' }) } }, (path) => {
            if (path.endsWith('/inspection/mobile-token')) return data({
                id: 30, upload_url: '/mes/mobile-upload#token=' + photoToken, expires_at: expiry, max_uploads: 5,
            });
        });
        await click('手机扫码传图');
        const modal = await until(() => container.querySelector('dialog[open]'));
        const url = new URL(modal.querySelector('a').href);
        expect(url.pathname + url.hash).toBe('/mes/mobile-upload#token=' + photoToken);
        expect(url.search).toBe('');
        expect(modal.querySelector('svg[role="img"]')).toBeTruthy();
        expect(JSON.parse(calls('/station-terminal/inline/inspection/mobile-token')[0][1].body)).toMatchObject({ item_id: 'torque' });
    });

    it('uses badge plus challenge for a second signer and preserves the active worker session', async () => {
        await mountTerminal({ job: { ...jobBase, inspection: sheet({
            signs: 'mutual', rows: [measurement('20.000000', 'ok')],
        }) } }, (path) => {
            if (path.endsWith('/sign/challenge')) return data({ challenge: 'proof', methods: ['pin', 'password'], expires_at: expiry });
            if (path.endsWith('/inspection/sign')) return data({ signatures: [] });
        });
        await click('互检签认');
        await write('dialog input[type="password"]', 'inspector-badge');
        await click('核验工牌');
        await write('dialog input[type="password"]', '123456');
        await click('核验并签认');
        const challenge = calls('/station-terminal/inline/inspection/sign/challenge')[0][1];
        const sign = calls('/station-terminal/inline/inspection/sign')[0][1];
        expect(JSON.parse(challenge.body)).toMatchObject({ role: 'mutual', badge_code: 'inspector-badge' });
        expect(JSON.parse(sign.body)).toMatchObject({ role: 'mutual', badge_code: 'inspector-badge',
            quality_challenge: 'proof', quality_method: 'pin', quality_credential: '123456' });
        expect(challenge.headers.get('X-Station-Session')).toBe(worker.session_id);
        expect(sign.headers.get('X-Station-Session')).toBe(worker.session_id);
        expect(calls('/station-terminal/badge')).toHaveLength(0);
        expect(container.querySelector('.st-operator').textContent).toContain(worker.name);
    });

    it('renders only the inline test tools for a manual device-test task and posts multipart evidence', async () => {
        await mountTerminal({ job: { ...jobBase, next: { kind: 'test', mode: 'manual', test: {
            task: 'a1c4c432-cd79-4a6a-ad16-9fb400da58c8', can_test: true, mine: true, started: true, reports: [],
        } } } }, (path) => {
            if (path.endsWith('/test/manual')) return data({ id: 99 });
        });
        expect(container.textContent).toContain('获准手录');
        expect(container.textContent).not.toContain('包装入库');
        const form = container.querySelector('input[name="run_key"]').form;
        form.elements.run_key.value = 'RUN-123';
        form.elements.ended_at.value = '2026-12-06T20:15';
        form.elements.measurements.value = '18.000000\n19.000000';
        form.elements.reason.value = '获准手录';
        const original = new File(['Torque 18, 19'], 'measurements.txt', { type: 'text/plain' });
        Object.defineProperty(form.elements.original, 'files', { value: [original] });
        await act(async () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        const body = calls('/station-terminal/inline/test/manual')[0][1].body;
        expect(body).toBeInstanceOf(FormData);
        expect(body.get('original').name).toBe('measurements.txt');
        expect(body.get('measurements')).toBe('["18.000000","19.000000"]');
        expect(body.get('unit_id')).toBe('7');
    });

    it('shows packaging actions in place and routes an SN scan to the packing endpoint', async () => {
        const state = { job: { ...jobBase, next: { kind: 'wait', name: '等待本台完成包装封装' }, actions: [
            { id: 'pack', kind: 'pack_to_stock', state: 'ready' },
        ] } };
        await mountTerminal(state, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/packaging')) return data({ unit: { serial_no: 'SN-1234' }, package: { state: 'unassigned' },
                pallets: [], cartons: [], print_jobs: [] });
            if (path.endsWith('/scan-unit')) return data({ print_jobs: [] });
        });
        await button('开新箱');
        expect(container.textContent).not.toContain('本台设备测试');
        await scan('SN-1234');
        expect(JSON.parse(calls('/station-terminal/inline/packaging/scan-unit')[0][1].body)).toMatchObject({ serial: 'SN-1234', unit_id: 7 });
    });

    it('reuses the operation UUID after an uncertain write', async () => {
        let writes = 0;
        await mountTerminal({ job: null }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/scan') && ++writes > 1) return Response.json({ status: 'started', message: '已开工' });
        });
        await scan('SN-1234');
        await click('重试原请求');
        const requests = calls('/station-terminal/scan');
        expect(requests).toHaveLength(2);
        expect(requests[1][1].body).toBe(requests[0][1].body);
    });

    it('shows the bound terminal label and invalidates a pending retry when only the terminal ID changes', async () => {
        const stationSession = { ...session, terminal: { id: 31, label: 'S03-PC1' } };
        await mountTerminal({ job: null }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...stationSession, status: 'not_badge' });
        }, stationSession);
        const title = await until(() => container.querySelector('h1'));
        expect(title.querySelector('.mes-badge')?.textContent).toBe('S03-PC1');

        await scan('SN-1234');
        expect(calls('/station-terminal/scan')).toHaveLength(1);
        stationSession.terminal = { ...stationSession.terminal, id: 32 };
        await click('重试原请求');

        expect(calls('/station-terminal/scan')).toHaveLength(1);
        expect(container.textContent).toContain('工位或操作员已变化，请重新扫码。');
    });

    it('continues an ambiguous work scan with the chosen frozen step, cycle and release', async () => {
        await mountTerminal({ job: null }, (path, options) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/scan')) return JSON.parse(options.body).selected_step
                ? Response.json({ status: 'started', message: '已开工' })
                : Response.json({ status: 'choose', choices: [{ step: 4, cycle: 2, name: '安装' }, { step: 5, cycle: 1, name: '测试' }], release: 41 });
        });
        await scan('SN-1234');
        await click('测试 · 第 1 轮');
        const [first, second] = calls('/station-terminal/scan').map((request) => JSON.parse(request[1].body));
        expect(second).toMatchObject({ code: 'SN-1234', selected_step: 5, selected_cycle: 1, selected_release: 41 });
        expect(second.operation).not.toBe(first.operation);
    });

    it('obtains a fresh CSRF token and verifies the station session before replaying a 419', async () => {
        let attempts = 0;
        const stationSession = { ...session, terminal: { id: 31, label: 'S03-PC1' } };
        await mountTerminal({ job: null }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...stationSession, status: 'not_badge' });
            if (path.endsWith('/csrf-token')) return data({ csrf_token: 'refreshed-terminal-csrf' });
            if (path.endsWith('/scan')) return ++attempts === 1
                ? Response.json({ message: 'expired' }, { status: 419 }) : Response.json({ status: 'started', message: '已开工' });
        }, stationSession);
        await scan('SN-1234');
        const scans = calls('/station-terminal/scan');
        expect(scans).toHaveLength(2);
        expect(scans[1][1].body).toBe(scans[0][1].body);
        expect(scans[1][1].headers.get('X-CSRF-TOKEN')).toBe('refreshed-terminal-csrf');
        const paths = fetcher.mock.calls.map(([url]) => new URL(url, location.origin).pathname);
        expect(paths.slice(paths.indexOf('/station-terminal/scan'), paths.lastIndexOf('/station-terminal/scan') + 1)).toEqual([
            '/station-terminal/scan', '/api/mes/v1/csrf-token', '/station-terminal/session', '/station-terminal/scan',
        ]);
    });

    it('rejects an automatic 419 replay when the workstation and worker match but the terminal ID changes', async () => {
        const stationSession = { ...session, terminal: { id: 31, label: 'S03-PC1' } };
        await mountTerminal({ job: null }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...stationSession, status: 'not_badge' });
            if (path.endsWith('/csrf-token')) return data({ csrf_token: 'new-terminal-csrf' });
            if (path.endsWith('/scan')) {
                stationSession.terminal = { ...stationSession.terminal, id: 32 };
                return Response.json({ message: 'expired' }, { status: 419 });
            }
        }, stationSession);

        await scan('SN-1234');
        expect(calls('/api/mes/v1/csrf-token')).toHaveLength(1);
        expect(calls('/station-terminal/scan')).toHaveLength(1);
        expect(container.textContent).toContain('当前登录人员、组织或工位会话已变化或无法确认，请刷新后重新提交。');
    });
});

describe('mobile photo grant', () => {
    it('removes the fragment credential and sends it only in the inspection header', async () => {
        window.history.replaceState(null, '', '/mes/mobile-upload#token=' + photoToken);
        stub((path) => {
            if (path.endsWith('/info')) return data({ step_label: '补水单元安装', item_label: '螺钉 1 扭矩',
                masked_ref: '••••1234', remaining_uploads: 4, expires_at: expiry });
            if (path.endsWith('/upload')) return data({ evidence: { id: 3, filename: 'camera.jpg' } });
        });
        await act(async () => root.render(<MemoryRouter initialEntries={['/mobile-upload']}>
            <Routes><Route path="/mobile-upload" element={<MobileUploadPage />} /></Routes>
        </MemoryRouter>));
        expect(location.pathname + location.hash).toBe('/mes/mobile-upload');
        const camera = await until(() => container.querySelector('input[type="file"]'));
        expect(camera.getAttribute('accept')).toBe('image/*');
        expect(camera.getAttribute('capture')).toBe('environment');
        expect(container.textContent).toContain('••••1234');
        const picture = new File(['photo'], 'camera.jpg', { type: 'image/jpeg' });
        Object.defineProperty(camera, 'files', { value: [picture] });
        await act(async () => camera.dispatchEvent(new Event('change', { bubbles: true })));
        await click('上传照片');
        for (const [path, options] of fetcher.mock.calls) {
            expect(path).not.toContain(photoToken);
            expect(options.headers).toEqual({ Accept: 'application/json', 'X-Inspection-Token': photoToken });
            expect(options.credentials).toBe('omit');
        }
        const multipart = calls('/api/mes/v1/mobile-upload/upload')[0][1].body;
        expect([...multipart.keys()]).toEqual(['photo']);
        expect(multipart.get('photo').name).toBe('camera.jpg');
        expect(container.textContent).toContain('照片已上传');
    });

    it.each([['/' + photoToken, '/mobile-upload/:token'], ['?token=' + photoToken, '/mobile-upload']])(
        'ignores a token supplied outside the fragment (%s)',
        async (suffix, pattern) => {
            const path = '/mobile-upload' + suffix;
            window.history.replaceState(null, '', '/mes' + path);
            stub(() => { throw new Error('unexpected upload request'); });
            await act(async () => root.render(<MemoryRouter initialEntries={[path]}>
                <Routes><Route path={pattern} element={<MobileUploadPage />} /></Routes>
            </MemoryRouter>));
            expect(container.textContent).toContain('缺少上传凭证');
            expect(fetcher).not.toHaveBeenCalled();
        },
    );
});

describe('label document preview', () => {
    it('rejects cross-origin and unlisted label URLs before fetching', async () => {
        stub(() => { throw new Error('unexpected label request'); });
        await expect(fetchDocument('https://other.test/station-terminal/label/7', 'worker', null, 'pdf')).rejects.toThrow();
        await expect(fetchDocument('/station-terminal/work', 'worker', null, 'pdf')).rejects.toThrow();
        await expect(fetchDocument('/station-terminal/label/packing%2Fcarton%2F7', 'worker', null, 'pdf')).rejects.toThrow();
        await expect(fetchDocument('/operator/receiving/7', 'worker', null, 'pdf')).rejects.toThrow();
        await expect(fetchDocument('/operator/receiving/7/label/preview', 'worker', null, 'pdf')).rejects.toThrow();
        expect(fetcher).not.toHaveBeenCalled();
    });

    it('rejects an HTML response from a label endpoint', async () => {
        stub(() => new Response('<html>label</html>', { headers: { 'Content-Type': 'text/html' } }));
        await expect(fetchDocument('/station-terminal/label/7', 'worker', null, 'pdf')).rejects.toThrow('无法预览此 PDF');
    });

    it('loads a saved packing label through the allowlisted PDF endpoint', async () => {
        stub(() => new Response('%PDF-1.7', { headers: { 'Content-Type': 'application/pdf' } }));
        const pdf = await fetchDocument('/station-terminal/inline/packaging/labels/carton/7/pdf', 'worker', null, 'pdf');
        expect(pdf.type).toBe('application/pdf');
        expect(fetcher.mock.calls[0][0]).toBe('/station-terminal/label/packing/carton/7');
    });

    it('allows a receiving label with a query string', async () => {
        stub(() => new Response('%PDF-1.7', { headers: { 'Content-Type': 'application/pdf' } }));
        const path = '/operator/receiving/7/label?format=pdf';
        expect((await fetchDocument(path, 'worker', null, 'pdf')).type).toBe('application/pdf');
        expect(fetcher.mock.calls[0][0]).toBe(path);
    });
});

describe('Phase 2 terminal rich SOP, strict inequality, crew check-in and dual-track IPQC', () => {
    it('displays rich SOP, safety PPE, tools, consumables, crew check-in, strict > bound and supervisor/IPQC actions', async () => {
        const strictSheet = {
            cycle: 1,
            items: [{ id: 1, action_id: 'sheet', item_id: 'insul', inspector_role: 'self', numeric_value: '2.00', recorded_by: worker.user_id, verdict: 'ng' }],
            ipqc_items: [{ id: 2, action_id: 'sheet', item_id: 'insul', inspector_role: 'ipqc', numeric_value: '2.50', recorded_by: 99, verdict: 'ok' }],
            evidences: [], signatures: [], previous_cycles: [],
            gate: { ready: false, missing_items: [], missing_photos: [], invalid_evidence: [], ng_items: [{ action_id: 'sheet', item_id: 'insul' }],
                missing_ipqc_items: [], ng_ipqc_items: [], missing_signatures: [{ action_id: 'sheet', role_type: 'supervisor' }], stale_signatures: [] },
            sheets: [{
                kind: 'inspection_sheet', id: 'sheet',
                parameters: { title: '安规测试', sign_policy: 'self', supervisor_sign: true, items: [
                    { id: 'insul', label: '绝缘电阻', type: 'numeric', min: '2.00', min_inclusive: false, precision: 2,
                        required: true, unit: 'MΩ', ipqc_verify: true, category: '安规', standard: 'GB4793', method: '兆欧表', photo_policy: 'none', sign_policy: 'none' },
                ] },
            }],
        };
        const richJob = {
            ...jobBase,
            doc_code: 'SOP-CDU-01', safety_notes: '高压危险，必须双人监护',
            ppe: ['绝缘手套', '护目镜'], tools: [{ name: '兆欧表', spec: '500V', qty: 1 }],
            consumables: [{ name: '热缩管', qty_note: '按需' }], general_standards: ['带电禁止触碰'],
            min_operators: 2, crew_checkins: [{ id: 5, user_id: 22, role: 'guardian' }],
            next: { ...next, independent_available: true },
            inspection: strictSheet,
        };
        const requests = [];
        await mountTerminal({ job: richJob }, (path, options) => {
            requests.push([path, JSON.parse(options.body)]);
            return Response.json({ crew_checkins: [], job: richJob, waiting: null });
        });
        await act(async () => container.querySelector('.st-stepper button').click());
        await until(() => container.textContent.includes('高压危险，必须双人监护'));
        expect(container.textContent).toContain('绝缘手套');
        expect(container.textContent).toContain('兆欧表');
        expect(container.textContent).toContain('热缩管');

        await act(async () => [...container.querySelectorAll('button')].find((b) => b.textContent.trim() === '进入本站作业').click());
        await until(() => container.textContent.includes('当前在岗 2 / 要求 ≥ 2 人'));
        expect(container.textContent).toContain('> 2.00 MΩ');
        expect(container.textContent).toContain('IPQC 复核');

        await act(async () => [...container.querySelectorAll('button')].find((b) => b.textContent.trim() === '协作者签到').click());
        const crewModal = container.querySelector('dialog[open]');
        const badgeInput = crewModal.querySelector('input');
        await act(async () => {
            Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(badgeInput, 'CREW-99');
            badgeInput.dispatchEvent(new Event('input', { bubbles: true }));
        });
        await act(async () => crewModal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        expect(requests.some(([path, body]) => path === '/station-terminal/crew-checkin' && body.badge_code === 'CREW-99')).toBe(true);
    });

    it('normalizes multiline string general_standards in SOP without crashing', async () => {
        const stringSopJob = {
            ...jobBase,
            general_standards: "整机无划痕，紧固件扭矩达标\n出厂前完成清洁",
        };
        await mountTerminal({ job: stringSopJob });
        await act(async () => container.querySelector('.st-stepper button').click());
        await until(() => container.textContent.includes('通用工艺标准'));
        expect(container.textContent).toContain('整机无划痕，紧固件扭矩达标');
        expect(container.textContent).toContain('出厂前完成清洁');
    });

    it('刷卡后等待设备扫码，开工时显示作业操作，完工后清空设备焦点', async () => {
        const state = { job: null, queue: [] };
        let allowDeskRefresh;
        await mountTerminal(state, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/scan')) {
                const completed = Boolean(state.job);
                state.job = completed ? null : { ...jobBase, next: { kind: 'finish', name: '回扫完工' } };
                if (completed) state.pendingDesk = new Promise((resolve) => { allowDeskRefresh = resolve; });
                return Response.json({ status: completed ? 'completed' : 'started', unit: jobBase.unit, job: state.job, waiting: null, queue: [] });
            }
        });
        const idle = await until(() => container.querySelector('.st-empty--scan h2'));
        expect(idle.textContent).toBe('请扫描设备 SN 码');
        for (const text of ['待作业', '切换到此作业', '快速报坏件', '待打标签']) {
            expect(container.textContent).not.toContain(text);
        }
        expect(container.textContent).toContain('物料签收');
        expect(container.textContent).toContain('换人交接');

        await scan(jobBase.serial);
        expect(await button('快速报坏件')).toBeTruthy();
        expect(container.querySelector('.st-job').textContent).toContain(jobBase.serial);
        await scan(jobBase.serial);
        expect((await until(() => container.querySelector('.st-empty--scan h2'))).textContent).toBe('请扫描设备 SN 码');
        expect(container.textContent).not.toContain('快速报坏件');
        expect(container.querySelector('#st-scan').readOnly).toBe(true);
        const [refreshUrl] = calls('/station-terminal/work').at(-1);
        expect(new URL(refreshUrl, location.origin).searchParams.has('unit')).toBe(false);
        expect(calls('/station-terminal/work').every(([url]) => !String(url).includes('order_id='))).toBe(true);
        await act(async () => allowDeskRefresh());
    });

    it('在本站作业内登记最终 SN 并显示待回扫的编号', async () => {
        const state = { job: { ...jobBase, next: { kind: 'bind_final_sn', rescan: true } }, queue: [] };
        await mountTerminal(state, (path, options) => {
            if (!path.endsWith('/action')) return undefined;
            const { code } = JSON.parse(options.body);
            state.job = { ...state.job, next: { ...state.job.next, pending_final_sn: code } };
            return Response.json({ status: 'recorded', job: state.job, waiting: null, queue: [] });
        });
        const field = await write('.st-step-content input[name="code"]', '最终-SN-01');
        expect(container.querySelector('.st-stepper [aria-current="step"]').textContent).toContain('本站作业');
        await act(async () => field.form.requestSubmit());
        const [, options] = calls('/station-terminal/action')[0];
        expect(JSON.parse(options.body)).toMatchObject({ unit: 7, step: 4, cycle: 2, release: 41, kind: 'bind_final_sn', code: '最终-SN-01' });
        await button('回扫最终 SN');
        expect(container.querySelector('.st-step-content').textContent).toContain('最终-SN-01');
        expect(await button('取消待确认 SN')).toBeTruthy();
    });

    it('exposes exit bin-scan mode button and ignores unit serial rescan without posting /scan', async () => {
        const requests = [];
        const binJob = {
            ...jobBase,
            next: { kind: 'store', name: '扫描成品库位完成入库' },
            actions: [{ kind: 'pack_to_stock', state: 'active' }],
            finish_requested: true,
        };
        const packData = {
            unit: { id: 7, serial_no: 'SN-1234' },
            package: { state: 'sealed', carton_id: 5, carton: 'CTN-1', carton_open: false, pallet_id: null, pallet: null },
            cartons: [],
            pallets: [],
        };
        stub((path, options) => {
            requests.push([path, options?.body]);
            if (path === '/api/mes/v1/me') return data({ user: { id: 4, name: worker.name, permissions: [] }, station_terminal: true });
            if (path === '/station-terminal/session') return Response.json(session);
            if (path === '/station-terminal/badge') return Response.json({ status: 'not_badge' });
            if (path === '/station-terminal/work') return Response.json({ job: binJob, waiting: null });
            if (path === '/station-terminal/inline/packaging') return data(packData);
            if (path === '/station-terminal/inline/bins') return data({ finished_goods: [{ id: 1, code: 'FG-01' }] });
            return Response.json({ status: 'finish_cancelled', message: '已撤销待完工请求', job: { ...binJob, finish_requested: false }, waiting: null });
        });
        await act(async () => {
            root.render(<MemoryRouter initialEntries={['/terminal']}><AuthProvider enabled={false}>
                <Routes><Route path="/terminal" element={<TerminalPage />} /></Routes>
            </AuthProvider></MemoryRouter>);
        });
        await until(() => container.textContent.includes('退出库位扫码'));

        // Rescanning unit serial while in bin mode must stay in bin mode and NOT call /scan
        await scan('SN-1234');
        expect(requests.some(([p]) => p === '/station-terminal/scan')).toBe(false);
        await until(() => container.textContent.includes('当前处于库位扫码模式'));

        const exitBtn = [...container.querySelectorAll('button')].find((b) => b.textContent.trim() === '退出库位扫码');
        await act(async () => exitBtn.click());
        expect(requests.some(([p, body]) => p === '/station-terminal/action' && JSON.parse(body).kind === 'cancel_finish')).toBe(true);
    });
});
