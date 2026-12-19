// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import TerminalPage from '../pages/terminal/TerminalPage.jsx';

const station = { id: 3, code: 'S03', name: '装配工位', line_name: '一线' };
const worker = { id: 4, user_id: 6, name: '王师傅', session_id: 'shift-4', can_operate: true, can_material_sign: false };
const material = { id: 11, code: 'PUMP', name: '泵', revision: 'A', tracking_type: 'serial', required: 1, installed: 0 };
const lot = { lot_number: 'LOT-33', material_id: 11, material_revision: 'A', material_code: 'PUMP', material_name: '泵' };
const candidate = { ...lot, lot_id: 33, revision: 'A', serial_no: 'P-99', serial_deficit: 1 };
const signedLot = { ...lot, id: 33, material_lot_id: 33, net_received: 2, available_quantity: 2 };
const job = { unit: 7, order_id: 20, order_no: 'WO-20', serial: 'SN-7', step: 4, step_name: '安装',
    cycle: 2, release: 41, mode: 'work', active: true, mine: true, presented: true, materials: [material], next: { kind: 'material' } };
const focus = { unit_id: 7, step: 4, cycle: 2, release: 41 };
const labelUrl = '/station-terminal/inline/sn-escape/label/92';
const reprintUrl = '/station-terminal/label/7?receipt=51';
const dialog = HTMLDialogElement.prototype;
const originalDialog = Object.getOwnPropertyDescriptors(dialog);
let root;
let container;
let requests;
let unexpected;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('URL', class extends URL {
        static createObjectURL() { return 'blob:label-preview'; }
        static revokeObjectURL() {}
    });
    dialog.showModal = function () { this.setAttribute('open', ''); };
    dialog.close = function () { this.removeAttribute('open'); };
    localStorage.clear();
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    requests = [];
    unexpected = [];
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    localStorage.clear();
    for (const method of ['showModal', 'close']) {
        if (originalDialog[method]) Object.defineProperty(dialog, method, originalDialog[method]);
        else delete dialog[method];
    }
    vi.unstubAllGlobals();
    expect(unexpected).toEqual([]);
});

async function mount({ current = job, signedIn = true, responses = {} } = {}) {
    let session = { station, worker: signedIn ? worker : null, personal_login: false, revision: 1 };
    vi.stubGlobal('fetch', vi.fn(async (url, init) => {
        const { pathname, search, searchParams } = new URL(url, location.origin);
        const path = pathname.replace(/^\/station-terminal/, '');
        requests.push({ path, query: searchParams, method: init.method ?? 'GET',
            headers: new Headers(init.headers), body: init.body && JSON.parse(init.body) });
        if (path === '/session') return Response.json(session);
        if (path === '/work') return Response.json({ job: current });
        if (path === '/badge') {
            if (session.worker) return Response.json({ status: 'not_badge' });
            session = { ...session, worker, revision: 2 };
            return Response.json({ ...session, status: 'entered' });
        }
        if (path === '/action') {
            current = null;
            return Response.json({ status: 'misscan_cancelled' });
        }
        if (path === '/inline/bad-parts/options') return Response.json({ data: { signed_lots: [signedLot] } });
        if (pathname === labelUrl || pathname + search === reprintUrl) {
            return new Response('%PDF-1.7', { headers: { 'Content-Type': 'application/pdf' } });
        }
        if (Object.hasOwn(responses, path)) return Response.json(responses[path]);
        unexpected.push(pathname);
        throw new Error('意外请求 ' + pathname);
    }));
    await act(async () => root.render(<MemoryRouter><AuthProvider enabled={false}><TerminalPage /></AuthProvider></MemoryRouter>));
}

function button(text) {
    return [...container.querySelectorAll('button')].find((node) => node.textContent.trim() === text);
}

async function click(text) {
    const target = button(text);
    expect(target?.disabled, text).toBe(false);
    await act(async () => target.click());
}

async function scan(code) {
    const field = container.querySelector('#st-scan');
    field.value = code;
    await act(async () => field.form.requestSubmit());
}

async function approveWithCurrentBadge() {
    const approval = container.querySelector('dialog[open] .st-check input[type="checkbox"]');
    expect(approval?.checked).toBe(false);
    await act(async () => approval.click());
    expect(approval.checked).toBe(true);
}

function post(path) {
    const matches = requests.filter((row) => row.path === path && row.method === 'POST');
    expect(matches, path).toHaveLength(1);
    if (path.startsWith('/inline/')) {
        expect(matches[0].headers.get('X-Station-Session')).toBe(worker.session_id);
        expect(matches[0].headers.has('Idempotency-Key')).toBe(true);
    }
    return matches[0].body;
}

describe('工位引导和误扫保护', () => {
    it('刷工牌前扫码框失焦，收到全局字符按键后恢复焦点并保持遮码', async () => {
        await mount({ signedIn: false });
        const scanner = container.querySelector('#st-scan');
        await act(async () => scanner.blur());
        expect(document.activeElement).not.toBe(scanner);
        await act(async () => document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'B', bubbles: true })));
        expect(document.activeElement).toBe(scanner);
        expect(scanner.type).toBe('password');
    });

    it('按刷卡、作业、回扫显示三步引导，刷卡前遮码，上岗后显示明码', async () => {
        await mount({ signedIn: false });
        const steps = [...container.querySelectorAll('ol[aria-label="工位作业步骤"] li')];
        expect(steps.map((item) => item.textContent)).toEqual(['① 刷工牌上岗', '② 扫整机 / 物料条码作业', '③ 完工回扫 / 刷工牌下岗']);
        expect(steps[0].getAttribute('aria-current')).toBe('step');
        expect(container.querySelector('#st-scan').type).toBe('password');
        await scan('工牌示例');
        expect(post('/badge').intent).toBe('enter');
        expect(container.querySelector('#st-scan').type).toBe('text');
        // With a unit in hand the generic guide gives way to the step's own route actions.
        expect(container.querySelector('ol[aria-label="工位作业步骤"]')).toBeNull();
        expect(container.querySelector('.st-job')).toBeTruthy();
        await click('更多');
        await click('换人交接');
        expect(container.querySelector('#st-scan').type).toBe('password');
    });

    it('浏览器不支持 Web Audio 时仍可静音与恢复，保存本机偏好', async () => {
        await mount({ current: null });
        await click('更多');
        await click('声音开');
        await click('更多');
        expect(button('静音').getAttribute('aria-pressed')).toBe('true');
        expect(localStorage.getItem('openmes_terminal_mute')).toBe('1');
        await click('静音');
        await click('更多');
        expect(button('声音开').getAttribute('aria-pressed')).toBe('false');
        expect(localStorage.getItem('openmes_terminal_mute')).toBe('0');
    });

    it('缺料诊断中的待签提示直接打开物料签收台', async () => {
        await mount({ current: { ...job, shortage_diagnosis: { has_pending_sign: true, pending_sign_count: 2 } } });
        expect(container.textContent).toContain('仓库已发料待产线签收（2 笔）');
        await click('立即前往签收物料');
        expect(container.querySelector('dialog[open]').textContent).toContain('核验工牌并进入签收');
    });

    it('刷新后尚无当前作业时仍保留扫码返回的作业内待签提示', async () => {
        await mount({ current: null, responses: {
            '/scan': { status: 'warning', job: { ...job, shortage_diagnosis: { has_pending_sign: true, pending_sign_count: 3 } } },
        } });
        await scan(job.serial);
        expect(container.querySelector('.st-empty--scan')).toBeTruthy();
        expect(container.textContent).toContain('仓库已发料待产线签收（3 笔）');
    });

    it('零进度误扫先确认再撤销，成功后清空作业焦点', async () => {
        await mount();
        await click('误扫撤销（退出本工位）');
        expect(requests.some(({ path }) => path === '/action')).toBe(false);
        container.querySelector('dialog textarea[name="reason"]').value = '错扫相邻设备';
        await click('确认撤销误扫');
        expect(post('/action')).toMatchObject({ kind: 'cancel_misscan', unit: 7, step: 4, cycle: 2, release: 41, reason: '错扫相邻设备' });
        expect(container.querySelector('.st-empty--scan')).toBeTruthy();
    });

    it('已有装件时隐藏误扫撤销', async () => {
        await mount({ current: { ...job, installed_components: [{ id: 32, identifier: 'P-32', quantity: 1 }] } });
        expect(container.querySelector('[aria-label="已装组件"]').textContent).toContain('P-32');
        expect(button('误扫撤销（退出本工位）')).toBeUndefined();
    });

    it('原标签可读时回扫整机 SN 并按补打凭证预览', async () => {
        await mount({ responses: { '/inline/label-reprint': { data: { unit_id: 7, receipt_id: 51, pdf: reprintUrl } } } });
        await click('补打整机标签');
        const original = container.querySelector('dialog input[name="scan"]');
        expect(original.required).toBe(true);
        original.value = job.serial;
        container.querySelector('dialog textarea[name="reason"]').value = '标签边角破损';
        await click('确认补打并预览');
        expect(post('/inline/label-reprint')).toEqual({ unit_id: 7, mode: 'readable', scan: job.serial, reason: '标签边角破损' });
        expect(requests.find(({ path }) => path === '/label/7').query.get('receipt')).toBe('51');
        expect(container.querySelector('iframe[title="标签 PDF 预览"]').getAttribute('src')).toBe('blob:label-preview');
    });
});

describe('核心件 SN 应急', () => {
    it('扫描未登记实体码后核对候选批次，确认后才补录并绑定', async () => {
        await mount({ responses: {
            '/scan': { status: 'sn_jit_candidate', job, serial_no: 'P-99', candidates: [candidate], candidate },
            '/inline/sn-escape/jit-register': { data: { serial_no: 'P-99', bound: true, binding_id: 52 } },
        } });
        await scan('P-99');
        expect(post('/scan').code).toBe('P-99');
        expect(container.querySelector('[name="serial_no"]').value).toBe('P-99');
        expect(container.querySelector('[name="lot_id"]').value).toBe('33');
        expect(requests.some(({ path }) => path.endsWith('/jit-register'))).toBe(false);
        await click('确认补录并绑定');
        expect(post('/inline/sn-escape/jit-register')).toEqual({ ...focus, material_id: 11, lot_id: 33, serial_no: 'P-99' });
        expect(container.querySelector('[name="serial_no"]')).toBeNull();
    });

    it('生成补录码后用工位会话读取返回的预览地址，提示贴标回扫', async () => {
        await mount({ responses: {
            '/inline/sn-escape/generate-label': { data: { serial_unit_id: 92, serial_no: 'P-92', bound: false, label_url: labelUrl } },
        } });
        await click('无码应急');
        expect(requests.find(({ path }) => path === '/inline/bad-parts/options').query.get('work_order_id')).toBe('20');
        await click('生成并打印补录 SN 标签');
        await approveWithCurrentBadge();
        await click('确认生成并预览标签');
        expect(post('/inline/sn-escape/generate-label')).toEqual({ ...focus, material_id: 11, lot_id: 33 });
        const preview = requests.find(({ path }) => path === '/inline/sn-escape/label/92');
        expect(preview.method).toBe('GET');
        expect(preview.headers.get('X-Station-Session')).toBe(worker.session_id);
        expect(container.querySelector('iframe[title="标签 PDF 预览"]').getAttribute('src')).toBe('blob:label-preview');
        expect(container.textContent).toContain('补录 SN · P-92');
        expect(container.textContent).toContain('再回扫标签绑定');
    });

    it('主管现场放行默认刷卡，切换账号时清空工牌并改用密码', async () => {
        await mount({ responses: { '/inline/shortages/authorize': { data: { id: 47 } } } });
        await click('主管授权欠料放行');
        const fields = container.querySelector('dialog[open] textarea').form.elements;
        expect(fields.auth_method.value).toBe('badge');
        fields.badge_code.value = 'B1';
        fields.quality_credential.value = '1234';
        fields.auth_method.value = 'username';
        await act(async () => fields.auth_method.dispatchEvent(new Event('change', { bubbles: true })));
        expect(fields.username.value).toBe('');
        expect(fields.quality_method.value).toBe('password');
        expect(fields.quality_credential.value).toBe('');
        fields.username.value = '  leader  ';
        fields.quality_credential.value = 'test-pass';
        fields.reason.value = '等待到料';
        await click('确认授权放行');
        expect(post('/inline/shortages/authorize')).toEqual({ ...focus, step_no: 4, kind: 'missing_material',
            material_id: 11, material_revision: 'A', qty_short: '1', reason: '等待到料',
            auth_method: 'username', username: 'leader', quality_method: 'password', quality_credential: 'test-pass' });
    });

    it('待批数量仅抵扣远程申请上限，不能补齐，也无需次签', async () => {
        await mount({ current: { ...job, materials: [{ ...material, required: 2, pending_shortages: [{ id: 7, qty_short: 1 }] }] },
            responses: { '/inline/shortages/request': { data: { id: 48 } } } });
        expect(container.textContent).toContain('待主管审批 1');
        expect(button('扫码补齐')).toBeUndefined();
        await click('主管授权欠料放行');
        expect(container.querySelector('dialog [name="qty_short"]').max).toBe('2');
        await click('提交远程申请（推主管审批）');
        expect(container.querySelector('dialog [name="qty_short"]').max).toBe('1');
        expect(container.querySelector('dialog [name="quality_credential"]')).toBeNull();
        container.querySelector('dialog textarea').value = '正在调料';
        await click('确认提交申请');
        expect(post('/inline/shortages/request')).toEqual({ ...focus, step_no: 4, kind: 'missing_material',
            material_id: 11, material_revision: 'A', qty_short: '1', reason: '正在调料' });
    });

    it('从无码应急转到待补录放行，按整件数量提交 deferred_sn', async () => {
        await mount({ responses: { '/inline/shortages/authorize': { data: { id: 46 } } } });
        await click('无码应急');
        await click('申请待补录 SN 放行');
        expect(container.querySelector('dialog select[name="kind"]').value).toBe('deferred_sn');
        const qty = container.querySelector('dialog input[name="qty_short"]');
        expect([qty.min, qty.step, qty.max]).toEqual(['1', '1', '1']);
        await approveWithCurrentBadge();
        container.querySelector('dialog textarea[name="reason"]').value = '等待标签';
        await click('确认授权放行');
        expect(post('/inline/shortages/authorize')).toEqual({ ...focus, step_no: 4, kind: 'deferred_sn',
            material_id: 11, material_revision: 'A', qty_short: '1', reason: '等待标签' });
    });
});

describe('工位返工', () => {
    it.each([
        ['rework_open', '签收本台返工单', 'claim', { scanned_unit: job.serial }],
        ['rework_handover', '接手返工单', 'handover', { reason: '换班接手' }],
        ['rework_claimed', '完成返工修复并提交复测', 'repair', { reason: '已更换接头' }],
    ])('%s 在本站提交 %s', async (mode, label, action, detail) => {
        const path = '/inline/rework/' + action;
        await mount({ current: { ...job, mode, rework_id: 82, materials: [], next: { kind: 'rework_' + action },
            active: mode !== 'rework_open', mine: mode === 'rework_claimed', reason: '接头泄漏',
            target_step_name: '安装', test_step_name: '气密复测', defect_code: { code: 'D01', name: '泄漏' } },
            responses: { [path]: { data: { id: 82 } } } });
        const panel = container.querySelector('[aria-label="本站返工"]');
        expect(panel.textContent).toContain('D01 · 泄漏');
        expect(panel.textContent).toContain('复测工序：气密复测');
        if (detail.reason) panel.querySelector('textarea[name="reason"]').value = detail.reason;
        await click(label);
        expect(post(path)).toEqual({ ...focus, rework_id: 82, ...detail });
    });
});
