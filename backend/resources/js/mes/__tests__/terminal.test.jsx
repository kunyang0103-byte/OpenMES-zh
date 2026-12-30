// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { AuthProvider } from '../lib/auth.jsx';
import { TerminalPage } from '../pages/terminal/TerminalPage.jsx';
import { MobileUploadPage } from '../pages/terminal/MobileUploadPage.jsx';
import { fetchDocument, stationWrite } from '../pages/terminal/terminalApi.js';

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
    sessionStorage.clear();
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
        if (path === '/station-terminal/inline/defect-codes') return data([
            { id: 8, code: 'D08', name: '外观破损', category: 'appearance', is_active: true },
        ]);
        if (path === '/station-terminal/inline/bad-parts/options') return data({
            installed_components: state.job?.installed_components ?? [], signed_lots: state.signedLots ?? [],
        });
        if (path === '/station-terminal/work') {
            if (state.workStatus) return Response.json({ message: '工位会话已变化。' }, { status: state.workStatus });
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

async function pressEnter(field) {
    await act(async () => {
        field.focus();
        field.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    });
}

function calls(path) {
    return fetcher.mock.calls.filter(([url]) => new URL(url, location.origin).pathname === path);
}

async function selectDefect() {
    const field = await until(() => container.querySelector('dialog[open] [name="defect_code_id"]'));
    field.value = '8';
    expect(field.checkValidity()).toBe(true);
}

async function confirmNgHold() {
    const path = '/station-terminal/inline/inspection/ng-hold';
    await click('提交 NG 冻结并登记异常');
    expect(calls(path)).toHaveLength(0);
    await selectDefect();
    await click('确认冻结并登记异常');
    expect(calls(path)).toHaveLength(1);
    expect(JSON.parse(calls(path)[0][1].body)).toMatchObject({ unit_id: 7, defect_code_id: 8 });
}

describe('工位物料绑定与签收', () => {
    const serial = {
        id: 11, code: 'PUMP', name: '循环泵', revision: 'A', tracking_type: 'serial',
        installed: 2, required: 3, bound_identifiers: ['PUMP-001', 'PUMP-002'],
    };
    const batch = {
        id: 12, code: 'SEAL', name: '密封圈', tracking_type: 'batch',
        installed: 2, required: 2, bound_identifiers: ['LOT-01'],
    };

    it('已签收返工单能复扫在装和替换预装件，且保留返工登记入口', async () => {
        const job = { ...jobBase, mode: 'rework_claimed', rework_id: 21, installed_components: [],
            next: { kind: 'stock_feeders', name: '核对预装模块', feeders: [{ key: 'module', label: '模块', quantity: 2 }] } };
        await mountTerminal({ job }, (path) => {
            if (path === '/station-terminal/action') return Response.json({ job: { ...job, next: null }, status: 'recorded' });
        });
        expect((await button('完成返工修复并提交复测')).disabled).toBe(false);
        await write('input[name=module]:first-of-type', 'PA-U-OLD');
        const second = container.querySelectorAll('input[name=module]')[1];
        await act(async () => { second.value = 'PA-U-NEW'; });
        await click('核对预装件');
        const requests = calls('/station-terminal/action');
        expect(requests).toHaveLength(1);
        expect(JSON.parse(requests[0][1].body)).toMatchObject({
            kind: 'stock_feeders', stock_feeders: { module: ['PA-U-OLD', 'PA-U-NEW'] }, unit: 7, cycle: 2,
        });
    });

    it('返工时欠料授权不能替代实物绑定，扫码按钮点击后回到主扫码框', async () => {
        const job = { ...jobBase, mode: 'rework_claimed', rework_id: 22, installed_components: [],
            next: { kind: 'material', materials: [{ ...serial, authorized_short_qty: 1 }] } };
        await mountTerminal({ job });
        const scanButton = await button('扫描核心件 SN');
        expect(container.textContent).not.toContain('主管授权欠料放行');
        expect((await button('完成返工修复并提交复测')).disabled).toBe(true);
        await act(async () => { scanButton.focus(); scanButton.click(); });
        expect(document.activeElement).toBe(container.querySelector('#st-scan'));
    });

    it('仅剩核心件待绑时提示逐件扫码，已完成的批次件不开放按批录入', async () => {
        await mountTerminal({ job: { ...jobBase, materials: [], next: { kind: 'material', materials: [serial, batch] } } });
        const checklist = await until(() => container.querySelector('section[aria-label="物料绑定"]'));
        expect(checklist.textContent).toContain('PUMP · 循环泵');
        expect(checklist.querySelector('.mes-badge--teal').textContent).toBe('核心件 · 扫SN');
        expect(checklist.textContent).toContain('已绑 SN · PUMP-001、PUMP-002');
        expect(checklist.textContent).toContain('已绑 · LOT-01');
        expect(checklist.textContent).toContain('核心物料须逐件扫描已登记零件 SN（每次绑定 1 件）。');
        expect(checklist.textContent).not.toContain('按批录入数量');
        expect(checklist.querySelector('form')).toBeNull();
        expect(container.querySelector('label[for="st-scan"]').textContent).toBe('扫描核心件 SN');
        const scanner = container.querySelector('#st-scan');
        expect(scanner.placeholder).toBe('扫描核心件 SN');
        await click('扫描核心件 SN');
        expect(document.activeElement).toBe(scanner);
    });

    it('装机明细仅允许撤销可恢复的已签收序列号零件', async () => {
        const job = { ...jobBase, next: { kind: 'material' }, materials: [serial], installed_components: [
            { id: 31, material_code: serial.code, identifier: 'PUMP-001', lot_number: 'LOT-A', quantity: '1', can_undo_mistake: false },
            { id: 32, material_code: serial.code, identifier: 'PUMP-002', lot_number: 'LOT-B', quantity: '1', can_undo_mistake: true },
        ] };
        await mountTerminal({ job }, (path) => {
            if (path === '/station-terminal/action') return Response.json({ status: 'material_saved', job });
        });
        const undo = await button('撤销误绑');
        expect(container.querySelectorAll('[aria-label="已装组件"] button')).toHaveLength(1);
        expect(undo.closest('li').textContent).toContain('PUMP-002');
        await act(async () => undo.click());
        expect(JSON.parse(calls('/station-terminal/action')[0][1].body)).toMatchObject({
            kind: 'unbind_mistake', component_id: 32, reason: '现场误扫撤销',
        });
    });

    it('签收批次的 SN 已齐时提示直接扫码，其他版本和余量不足的批次不开放补录', async () => {
        const lot = { id: 41, material_id: serial.id, revision: 'A', available_quantity: 1, serial_deficit: 0 };
        await mountTerminal({ job: { ...jobBase, materials: [serial], next: { kind: 'material' } }, signedLots: [
            lot, { ...lot, id: 42, revision: 'B', serial_deficit: 1 }, { ...lot, id: 43, available_quantity: 0, serial_deficit: 1 },
        ] });
        await click('无码应急');
        await write('dialog[open] [name="serial_no"]', 'PUMP-003');
        expect(container.querySelector('dialog[open]').textContent).toContain('缺码 0），无需无码应急补录，请直接扫描实物 SN 绑定');
        expect((await button('确认补录并绑定')).disabled).toBe(true);
        await click('生成并打印补录 SN 标签');
        expect((await button('确认生成并预览标签')).disabled).toBe(true);
        expect(calls('/station-terminal/inline/sn-escape/jit-register')).toHaveLength(0);
    });

    it('混合待绑可按批录入，批次核对通过后即使已展开也隐藏数量表单', async () => {
        const state = { job: { ...jobBase, next: { kind: 'material' }, materials: [serial, { ...batch, invalid: 1 }] } };
        await mountTerminal(state);
        await button('扫描物料');
        expect(container.querySelector('label[for="st-scan"]').textContent).toBe('扫描物料批次码 / 序列号');
        const toggle = await button('按批录入数量');
        await act(async () => { toggle.focus(); toggle.click(); });
        const checklist = container.querySelector('section[aria-label="物料绑定"]');
        expect(document.activeElement).toBe(checklist.querySelector('input[name="code"]'));
        expect(checklist.querySelector('input[name="quantity"]').value).toBe('1');
        expect(checklist.textContent).toContain('绑定批次');
        state.job = { ...state.job, materials: [serial, batch] };
        await act(async () => document.dispatchEvent(new Event('visibilitychange')));
        await button('扫描核心件 SN');
        expect(checklist.textContent).not.toContain('按批录入数量');
        expect(checklist.querySelector('form')).toBeNull();
        expect(container.querySelector('label[for="st-scan"]').textContent).toBe('扫描核心件 SN');
    });

    it('待绑批次件仍按实际数量提交绑定', async () => {
        const state = { job: { ...jobBase, next: { kind: 'material' }, materials: [{ ...batch, installed: 0 }] } };
        await mountTerminal(state, (path) => {
            if (path === '/station-terminal/action') {
                state.job = { ...state.job, next: { kind: 'finish' }, materials: [batch] };
                return Response.json({ status: 'material_saved', job: state.job });
            }
        });
        await click('按批录入数量');
        await write('.st-inline-form input[name="code"]', 'LOT-01');
        await write('.st-inline-form input[name="quantity"]', '2');
        await click('绑定批次');
        const [call] = calls('/station-terminal/action');
        expect(JSON.parse(call[1].body)).toMatchObject({ kind: 'material', code: 'LOT-01', quantity: '2' });
    });

    it('物料绑定已放行但仍有欠料时，默认展开补齐入口', async () => {
        const material = { ...serial, authorized_short_qty: 1,
            open_shortages: [{ id: 39, remaining_qty: 1, reason: '等待补发' }] };
        await mountTerminal({ job: { ...jobBase, materials: [material], inspection: sheet() } });
        const fold = (await button('扫码补齐')).closest('details.st-fold');
        expect(fold.open).toBe(true);
        expect(fold.querySelector('summary').textContent).toContain('有待闭环欠料');
    });

    it('待签明细同时标识核心件和免绑码的一般件', async () => {
        const transfer = { can_sign: true, quantity: 1, step_no: 4, uom: '件', voucher_no: 'ISS-1', order_no: 'WO-20' };
        const items = [
            { ...transfer, transfer_id: 1, material_code: 'PUMP', material_name: '循环泵', lot_number: 'L1', tracking_type: 'serial' },
            { ...transfer, transfer_id: 2, material_code: 'SEAL', material_name: '密封圈', lot_number: 'L2', supply_mode: 'factory_consumable' },
            { ...transfer, transfer_id: 3, material_code: 'TAPE', material_name: '胶带', lot_number: 'L3', is_consumable: true, tracking_type: 'serial' },
        ];
        await mountTerminal({}, (path) => {
            if (path === '/station-terminal/material-sign/queue') return Response.json({
                pending_count: 3, vouchers: [{ id: 1, voucher_no: 'ISS-1', order_no: 'WO-20', pending_count: 3, items }],
            });
        }, { ...session, worker: { ...worker, can_operate: false, can_material_sign: true } });
        await until(() => container.textContent.includes('待签批次明细 (3)'));
        const rows = container.querySelectorAll('.st-materials li');
        expect(rows[0].textContent).toContain('核心件 · 需绑 SN');
        expect(rows[1].textContent).toContain('一般件 · 免绑码');
        expect(rows[2].textContent).toContain('一般件 · 免绑码');
        expect(rows[2].textContent).not.toContain('需绑 SN');
    });
});

describe('半成品原码流转', () => {
    const material = { id: 17, code: 'BOX', name: '控制箱' };
    const receipt = { id: 2, material, warehouse: { name: '预装仓' }, location: { code: 'MAT-A' }, lot: { lot_number: 'SF-20' },
        document: { document_no: 'MR-20' }, unit: { id: 7, serial_no: jobBase.serial } };
    const pending = { ...jobBase, mode: 'store_semi_finished', end_mode: 'semi_finished',
        next: { kind: 'store_semi_finished', name: '扫描半成品入库库位', material } };

    it('完工后直接扫描半成品库位，显示回执，复扫已入库单件不重复计数', async () => {
        const state = { job: { ...jobBase, end_mode: 'semi_finished', next: { kind: 'finish' } } };
        await mountTerminal(state, (path, options) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/scan')) {
                const { code } = JSON.parse(options.body);
                if (state.job?.next?.kind === 'finish') {
                    state.job = pending;
                    return Response.json({ status: 'pending', job: pending });
                }
                if (code === 'BAD-BIN') return Response.json({ message: '请扫描已启用的半成品仓非隔离库位。' }, { status: 422 });
                state.job = null;
                return Response.json({ status: 'completed', job: null, already_stored: code === jobBase.serial, semi_finished_stock: receipt });
            }
        });
        await scan(jobBase.serial);
        expect(container.querySelector('label[for="st-scan"]').textContent).toBe('扫描半成品入库库位码');
        expect(container.textContent).toContain('BOX · 控制箱');
        expect(container.textContent).not.toContain('误扫撤销');
        await click('恢复扫码');
        expect(document.activeElement).toBe(container.querySelector('#st-scan'));
        await scan('BAD-BIN');
        expect(container.textContent).toContain('请扫描已启用的半成品仓非隔离库位。');
        await scan('MAT-A');
        expect(JSON.parse(calls('/station-terminal/scan').at(-1)[1].body)).toMatchObject({
            code: 'MAT-A', unit: 7, step: 4, cycle: 2, release: 41, operation: expect.any(String),
        });
        expect(calls('/station-terminal/inline/bins')).toHaveLength(0);
        expect(calls('/station-terminal/inline/packaging/put-away')).toHaveLength(0);
        expect(container.textContent).toContain('本班次已完工 1 台');
        for (const label of ['半成品已入库', '批次 SF-20', '半成品库位 预装仓 / MAT-A', '入库单 MR-20']) {
            expect(container.textContent).toContain(label);
        }
        await scan(jobBase.serial);
        expect(container.textContent).toContain('本班次已完工 1 台');
    });

    it('配置终检时保留半成品检验入口并等待放行', async () => {
        await mountTerminal({ job: { ...jobBase, mode: 'fqc', end_mode: 'semi_finished', next: null,
            can_fqc: true, needs_fqc: true, checks: ['控制箱外观完好'] } });
        expect(container.textContent).toContain('半成品检验（FQC）');
        expect(container.textContent).toContain('控制箱外观完好');
        expect(await button('发起放行签字核验')).toBeTruthy();
        expect(container.textContent).not.toContain('扫描半成品入库库位');
    });

    it('其他入口入库后工位显示已入库回执并提示扫描下一台', async () => {
        await mountTerminal({ job: { ...pending, mode: 'stored', next: null, mine: false, semi_finished_stock: receipt } });
        expect(container.textContent).toContain('入库单 MR-20');
        expect(container.textContent).toContain('请扫描下一台设备 SN');
        expect(container.textContent).not.toContain('扫描半成品入库库位');
        expect(container.textContent).not.toContain('接手作业');
    });

    it('主线扫描已签收半成品原 SN 时保留主工单焦点', async () => {
        const row = { ...material, revision: 'A1', tracking_type: 'serial', required: 1, installed: 0 };
        const state = { job: { ...jobBase, serial: 'MAIN-08', unit: 8, next: { kind: 'material', materials: [row] } } };
        await mountTerminal(state, (path) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/scan')) {
                state.job = { ...state.job, next: { kind: 'finish' }, materials: [{ ...row, installed: 1, bound_identifiers: [jobBase.serial] }] };
                return Response.json({ status: 'material_saved', job: state.job });
            }
        });
        await scan(jobBase.serial);
        expect(JSON.parse(calls('/station-terminal/scan')[0][1].body)).toMatchObject({ code: jobBase.serial, unit: 8, step: 4 });
        expect(container.textContent).toContain('MAIN-08');
        expect(container.textContent).toContain('已绑 SN · SN-1234');
    });
});

describe('fixed station terminal', () => {
    it('工牌预检断网时不回显扫码值，手动重试先核对会话再继续作业', async () => {
        let attempts = 0;
        await mountTerminal({ job: null }, (path) => {
            if (path.endsWith('/badge')) {
                if (++attempts === 1) throw new TypeError('网络异常');
                return Response.json({ status: 'not_badge' });
            }
            if (path.endsWith('/scan')) return Response.json({ status: 'started', message: '已开工' });
        });
        const code = crypto.randomUUID();
        await scan(code);
        expect(container.textContent).toContain('重试本次扫码');
        expect(container.textContent).not.toContain(code);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
        fetcher.mockClear();
        await click('重试本次扫码');
        expect(fetcher.mock.calls[0][0]).toBe('/station-terminal/session');
        expect(JSON.parse(calls('/station-terminal/badge')[0][1].body)).toMatchObject({ code, revision: session.revision });
        expect(calls('/station-terminal/scan')).toHaveLength(1);
        expect(JSON.parse(calls('/station-terminal/scan')[0][1].body).code).toBe(code);
        expect(container.textContent).not.toContain('重试本次扫码');
    });

    it('预检超时后工位会话变更时不再重发旧工牌', async () => {
        const assigned = { ...session };
        await mountTerminal({ job: null }, () => { throw new TypeError('网络异常'); }, assigned);
        await scan(crypto.randomUUID());
        assigned.revision++;
        await click('重试本次扫码');
        expect(calls('/station-terminal/badge')).toHaveLength(1);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
        expect(container.textContent).not.toContain('重试本次扫码');
        expect(container.textContent).toContain('工位或操作员已变化');
    });

    it('识别为非工牌后直接提交作业扫码，完成后只刷新一次会话和工位作业', async () => {
        await mountTerminal({ job: null }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/scan')) return Response.json({ status: 'started', message: '已开工' });
        });
        fetcher.mockClear();
        await scan('SN-1234');
        const requests = fetcher.mock.calls.map(([url, options]) => [options.method ?? 'GET', new URL(url, location.origin).pathname]);
        expect(requests).toEqual([
            ['POST', '/station-terminal/badge'],
            ['POST', '/station-terminal/scan'],
            ['GET', '/station-terminal/session'],
            ['GET', '/station-terminal/work'],
        ]);
    });

    it('accepts a 128-character scan and uses a receipt UUID for work scans', async () => {
        await mountTerminal({ job: { ...jobBase, mine: false, mode: 'start', next: null } }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/scan')) return Response.json({ status: 'started', message: '已开工' });
        });
        const scanner = await until(() => container.querySelector('#st-scan'));
        expect(scanner.maxLength).toBe(128);
        expect(scanner.type).toBe('text');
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

    it('按批绑定预填唯一缺料量，提交四位小数和所选代料审批，完工前仍可撤销误绑', async () => {
        const material = { id: 11, code: 'M-11', revision: 'A', installed: 1.1, required: 1.2345 };
        const state = { job: { ...jobBase, next: { kind: 'material' }, materials: [material],
            substitute_approvals: [{ id: 18, label: '替代批次批准单' }] } };
        await mountTerminal(state, (path, options) => {
            if (path.endsWith('/action')) {
                const { kind } = JSON.parse(options.body);
                state.job = { ...state.job, next: { kind: 'finish' }, materials: [{ ...material, installed: material.required }],
                    installed_components: kind === 'material' ? [
                        { id: 33, identifier: 'LOT-33', quantity: '0.1345', can_undo_mistake: true },
                        { id: 34, identifier: 'PART-34', quantity: '1', can_undo_mistake: false },
                    ] : [] };
                return Response.json({ status: 'material_saved', job: state.job });
            }
        });
        await click('按批录入数量');
        const quantity = container.querySelector('input[name="quantity"]');
        expect(quantity.value).toBe('0.1345');
        expect(quantity.checkValidity()).toBe(true);
        await write('input[name="quantity"]', '0.13456');
        expect(quantity.checkValidity()).toBe(false);
        await write('input[name="quantity"]', '0.1345');
        await write('[aria-label="物料绑定"] input[name="code"]', 'LOT-33');
        const approval = container.querySelector('select[name="substitute_approval_id"]');
        expect(approval.options[0].textContent).toBe('默认主料 / 自动匹配代料');
        approval.value = '18';
        await click('绑定批次');
        const path = '/station-terminal/action';
        expect(JSON.parse(calls(path)[0][1].body)).toMatchObject({ kind: 'material', code: 'LOT-33', quantity: '0.1345', substitute_approval_id: 18 });
        expect(container.querySelectorAll('[aria-label="已装组件"] button')).toHaveLength(1);
        await click('撤销误绑');
        expect(JSON.parse(calls(path)[1][1].body)).toMatchObject({ kind: 'unbind_mistake', component_id: 33, reason: '现场误扫撤销' });
    });

    it('未装坏件按锁定 BOM 物料和版本筛选签收批次，提交所选批次和数量', async () => {
        const lot = { material_id: 11, material_revision: 'A', available_quantity: 1 };
        await mountTerminal({ job: { ...jobBase, materials: [{ id: 11, code: 'M-11', revision: 'A' }] }, signedLots: [
            { ...lot, material_lot_id: 41, lot_number: 'L-41' },
            { ...lot, material_lot_id: 42, lot_number: 'L-42', available_quantity: 0.5 },
            { ...lot, material_lot_id: 43, lot_number: 'L-43', material_revision: 'B' },
            { ...lot, material_lot_id: 44, lot_number: 'L-44', material_id: 12 },
            { ...lot, material_lot_id: 45, lot_number: 'L-45', available_quantity: 0 },
            { ...lot, lot_number: 'NO-ID' },
        ] }, (path) => {
            if (path.endsWith('/bad-part')) return data({ id: 31 });
        });
        await click('快速报坏件');
        const material = await until(() => container.querySelector('dialog[open] select[name="material"]'));
        expect(material.required).toBe(true);
        expect([...material.options].every((option) => option.value !== '')).toBe(true);
        expect(container.textContent).toContain('误扫未坏请使用物料清单中的“撤销误绑”');
        const batch = await until(() => container.querySelector('dialog[open] select[name="material_lot_id"]'));
        expect(batch.required).toBe(true);
        expect([...batch.options].map((option) => option.value)).toEqual(['', '41', '42']);
        expect((await button('登记坏件')).disabled).toBe(true);
        expect((await button('登记坏件')).title).toContain('请选择已签收物料批次');
        await act(async () => {
            batch.value = '42';
            batch.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(container.querySelector('dialog[open] input[name="quantity"]').max).toBe('0.5');
        await write('dialog[open] input[name="quantity"]', '0.0001');
        await selectDefect();
        await write('dialog[open] textarea[name="reason"]', '外观破损');
        await click('登记坏件');
        expect(JSON.parse(calls('/station-terminal/inline/bad-part')[0][1].body)).toMatchObject({
            unit_id: 7, material_id: 11, material_revision: 'A', material_lot_id: 42,
            quantity: '0.0001', defect_reason: '外观破损', defect_code_id: 8,
        });
    });

    it('切换 BOM 后不得沿用原批次，无签收批次时即使直接提交表单也不会登记', async () => {
        await mountTerminal({ job: { ...jobBase, materials: [{ id: 11, code: 'M-11' }, { id: 12, code: 'M-12' }] },
            signedLots: [{ id: 41, material_id: 11, lot_number: 'L-41', available_quantity: 1 }] });
        await click('快速报坏件');
        const material = await until(() => container.querySelector('dialog[open] select[name="material"]'));
        const batch = material.form.elements.material_lot_id;
        expect(batch.value).toBe('41');
        await act(async () => {
            material.selectedIndex = 1;
            material.dispatchEvent(new Event('change', { bubbles: true }));
        });
        expect(batch.value).toBe('');
        const submit = await button('登记坏件');
        expect(submit.disabled).toBe(true);
        expect(submit.title).toContain('该物料暂无可用的已签收批次');
        expect(material.form.textContent).toContain(submit.title);
        await selectDefect();
        await write('dialog[open] textarea[name="reason"]', '外观破损');
        await act(async () => material.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        expect(calls('/station-terminal/inline/bad-part')).toHaveLength(0);
    });

    it('无签收批次时提示核对签收，切回原装件后不要求物料批次', async () => {
        await mountTerminal({ job: { ...jobBase, installed_components: [{ id: 94, identifier: 'PART-94', quantity: 1 }] } });
        await click('快速报坏件');
        const original = await until(() => container.querySelector('dialog[open] select[name="component_binding_id"]'));
        const choose = (value) => act(async () => {
            original.value = value;
            original.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await choose('');
        expect((await button('登记坏件')).disabled).toBe(true);
        expect((await button('登记坏件')).title).toContain('请先核对签收情况');
        await choose('94');
        expect(original.form.querySelector('[name="material_lot_id"]')).toBeNull();
        expect((await button('登记坏件')).disabled).toBe(false);
    });

    it('切换开箱模式只传已签收批次及工单，不携带在制整机焦点', async () => {
        await mountTerminal({ job: { ...jobBase, materials: [{ id: 11, code: 'M-11' }] },
            signedLots: [{ material_lot_id: 51, material_id: 12, material_revision: 'B', lot_number: 'L-51', available_quantity: 1 }] },
        (path) => path.endsWith('/bad-part') ? data({ id: 31 }) : undefined);
        await click('快速报坏件');
        await click('开箱坏件（无整机）');
        await selectDefect();
        await write('dialog[open] textarea[name="reason"]', '开箱时破损');
        await click('登记坏件');
        const payload = JSON.parse(calls('/station-terminal/inline/bad-part')[0][1].body);
        expect(payload).toMatchObject({ work_order_id: 20, material_id: 12, material_lot_id: 51, material_revision: 'B', quantity: '1' });
        expect(payload).not.toHaveProperty('unit_id');
        expect(payload).not.toHaveProperty('component_binding_id');
    });

    it('快速报坏件自动选中唯一在装件', async () => {
        await mountTerminal({ job: { ...jobBase, installed_components: [{ id: 94, identifier: 'P2-A-M02', quantity: '2.0000' }] } }, (path) => {
            if (path.endsWith('/bad-part')) return data({ id: 31, removed_component_id: 94 });
        });
        await click('快速报坏件');
        const select = await until(() => container.querySelector('dialog[open] select[name="component_binding_id"]'));
        expect(select.value).toBe('94');
        expect(container.querySelector('dialog[open] [name="material"]')).toBeNull();
        await selectDefect();
        await write('dialog[open] textarea[name="reason"]', '螺纹破损');
        await click('登记坏件');
        const [call] = calls('/station-terminal/inline/bad-part');
        expect(JSON.parse(call[1].body)).toEqual({
            unit_id: 7, step: 4, cycle: 2, release: 41, component_binding_id: 94, defect_code_id: 8, defect_reason: '螺纹破损', defect_category: null,
        });
    });

    it('恢复同值时解除未保存提示，保留大数最后一位的修改', async () => {
        const inspection = sheet({ rows: [measurement('123456789012.000001', 'ok')] });
        await mountTerminal({ job: { ...jobBase, inspection } });
        const selector = 'input[aria-label="螺钉 1 扭矩"]';
        const save = await button('保存检验记录');
        await write(selector, '123456789012.000002');
        expect(save.disabled).toBe(false);
        await write(selector, '123456789012.000001');
        expect(save.disabled).toBe(true);
    });

    it('清空已保存的数值后，轮询仍保留空白草稿并按未填项拦截完工', async () => {
        const job = { ...jobBase, inspection: sheet({ signs: 'self', rows: [measurement('20', 'ok')] }) };
        await mountTerminal({ job }, (path) => path.endsWith('/badge') && Response.json({ status: 'not_badge' }));
        const selector = 'input[aria-label="螺钉 1 扭矩"]';
        const field = await write(selector, '');
        expect(field.value).toBe('');
        await act(async () => document.dispatchEvent(new Event('visibilitychange')));
        expect(container.querySelector(selector).value).toBe('');
        expect(container.textContent).toContain('0 / 1 已记录');
        expect(container.textContent).toContain('1 项待保存');
        await scan(job.serial);
        expect(container.querySelector('.st-scanbox > .mes-alert--warning').textContent).toContain('还有 1 项自检未填');
        expect(calls('/station-terminal/inline/inspection/record')).toHaveLength(0);
        expect(calls('/station-terminal/inline/inspection/sign')).toHaveLength(0);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
    });

    it('IPQC 草稿与已保存值仅尾零不同，允许继续签认', async () => {
        const inspection = sheet({ rows: [measurement('21', 'ok')] });
        inspection.sheets[0].parameters.items[0].ipqc_verify = true;
        inspection.ipqc_items = [{ ...measurement('20.000000', 'ok'), recorded_by_name: '专检员甲' }];
        await mountTerminal({ job: { ...jobBase, inspection, mine: false, next: { ...next, can_ipqc: true } } });
        const selector = 'input[aria-label="螺钉 1 扭矩 IPQC复核"]';
        await write(selector, '19..5');
        expect(container.querySelector('.st-inspection-row .st-subpanel .mes-badge').textContent).toBe('格式有误');
        await write(selector, '19.5');
        expect((await button('保存 IPQC 复核')).disabled).toBe(false);
        await write(selector, '20.0');
        expect(container.textContent).not.toContain('保存 IPQC 复核');
    });

    it('非主操的 IPQC 复核人可提交已保存的 NG 冻结', async () => {
        const inspection = sheet({ rows: [measurement('21', 'ok')], gate: { ng_ipqc_items: [reference] } });
        inspection.sheets[0].parameters.items[0].ipqc_verify = true;
        inspection.ipqc_items = [measurement('24', 'ng')];
        await mountTerminal({ job: { ...jobBase, inspection, mine: false, next: { ...next, can_ipqc: true, can_ng_hold: true } } }, (path) => {
            if (path.endsWith('/inspection/ng-hold')) return data({ hold_id: 9 });
        });
        await confirmNgHold();
    });

    it('posts the exact decimal string, shows NG, hides hold button for ordinary operator, and blocks finish rescan', async () => {
        const state = { job: { ...jobBase, inspection: sheet({ gate: { missing_items: [reference] } }) } };
        await mountTerminal(state, (path, options) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/inspection/record')) {
                const entry = JSON.parse(options.body).items[0];
                state.job.inspection = sheet({ rows: [measurement(entry.value, 'ng')], gate: { ng_items: [reference] } });
                return data(state.job.inspection);
            }
        });
        const findButton = (text) => [...container.querySelectorAll('button')].find((el) => el.textContent.trim() === text);
        const field = await write('input[aria-label="螺钉 1 扭矩"]', '17.999999');
        expect(field.type).toBe('text');
        expect(field.inputMode).toBe('decimal');
        expect(container.querySelector('.st-inspection-row .mes-badge').textContent).toBe('不合格');
        expect(findButton('提交 NG 冻结并登记异常')).toBeUndefined();
        expect(container.textContent).toContain('请先保存检验记录并通知质量员现场复判');
        expect((await button('先保存检验记录')).closest('.st-finish')).toBeTruthy();
        await click('先保存检验记录');
        expect(JSON.parse(calls('/station-terminal/inline/inspection/record')[0][1].body)).toMatchObject({
            unit_id: 7, step: 4, cycle: 2, release: 41, action_id: 'sheet',
            items: [{ item_id: 'torque', value: '17.999999', note: null }],
        });
        await until(() => container.textContent.includes('存在 NG，完工已阻止'));
        expect(findButton('提交 NG 冻结并登记异常')).toBeUndefined();
        expect(container.textContent).toContain('已记录 NG 检验结果，请通知质量员现场复判并执行冻结');
        expect(container.textContent).toContain('可点击「异常 / 停工」，或刷卡交接、离岗处理其他任务');
        await scan('SN-1234');
        expect(calls('/station-terminal/scan')).toHaveLength(0);
    });

    it('质检员/管理员持有 can_ng_hold 时可对自检 NG 执行冻结', async () => {
        const state = {
            job: {
                ...jobBase,
                inspection: sheet({ rows: [measurement('17.999999', 'ng')], gate: { ng_items: [reference] } }),
                next: { ...next, can_ng_hold: true },
            },
        };
        await mountTerminal(state, (path) => {
            if (path.endsWith('/inspection/ng-hold')) {
                state.job = { ...state.job, mode: 'inspection_hold', mine: false, next: { kind: 'inspection_hold' } };
                return data({ hold_id: 1 });
            }
        });
        await confirmNgHold();
    });

    it('highlights the exact inspection row when a required photo gap is selected', async () => {
        await mountTerminal({ job: { ...jobBase, inspection: sheet({
            photo: 'required', rows: [measurement('20.000000', 'ok')], gate: { missing_photos: [reference] },
        }) } });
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
        expect(modal.textContent).toContain('当前通过本机地址访问');
        expect(modal.textContent).toContain('手机扫码无法连通本机地址，请改用局域网 IP 或域名打开后再生成二维码。');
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

    it('手录已开测任务按本地秒预填结束时间，刷新保留编辑值，换任务重新预填', async () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        try {
            vi.setSystemTime(new Date(2026, 0, 3, 9, 5, 7));
            const test = { task: 'task-a', can_test: true, mine: true, started: true, reports: [] };
            const state = { job: { ...jobBase, next: { kind: 'test', mode: 'manual', test } } };
            await mountTerminal(state);
            const field = () => container.querySelector('input[name="ended_at"]');
            expect(field().step).toBe('1');
            expect(field().defaultValue).toBe('2026-01-03T09:05:07');
            expect(new Date(field().value).getTime()).toBe(Date.now());
            field().value = '2026-01-03T09:05:15';
            vi.setSystemTime(new Date(2026, 0, 3, 9, 5, 43));
            await act(async () => document.dispatchEvent(new Event('visibilitychange')));
            expect(new Date(field().value).getSeconds()).toBe(15);
            state.job.next.test = { ...test, task: 'task-b' };
            await act(async () => document.dispatchEvent(new Event('visibilitychange')));
            expect(field().defaultValue).toBe('2026-01-03T09:05:43');
            expect(new Date(field().value).getTime()).toBe(Date.now());
        } finally {
            vi.useRealTimers();
        }
    });

    it.each([false, true])('手录设备测试按工艺顺序上传原件与测项，已定义测项为 %s', async (structured) => {
        const definitions = structured ? [{ id: 'left', label: '左侧扭矩', min: 15, unit: 'N·m' }, { id: 'right', label: '右侧扭矩' }] : [];
        await mountTerminal({ job: { ...jobBase, next: { kind: 'test', mode: 'manual', measurement_definitions: definitions, test: {
            task: 'a1c4c432-cd79-4a6a-ad16-9fb400da58c8', can_test: true, mine: true, started: true, reports: [],
        } } } }, (path) => {
            if (path.endsWith('/test/manual')) return data({ id: 99 });
        });
        expect(container.textContent).toContain('获准手录');
        expect(container.textContent).not.toContain('包装入库');
        const form = container.querySelector('input[name="run_key"]').form;
        form.elements.run_key.value = 'RUN-123';
        const endedAt = structured ? '2026-12-06T20:15:37' : '2026-12-06T20:15';
        form.elements.ended_at.value = endedAt;
        if (structured) {
            const fields = form.querySelectorAll('input[name=measurements]');
            expect(fields).toHaveLength(2);
            expect(fields[0].labels[0].textContent).toContain('左侧扭矩 (N·m) · 下限 15');
            fields[0].value = '18.000000';
            fields[1].value = '19.000000';
        } else form.elements.measurements.value = '18.000000\n19.000000';
        form.elements.reason.value = '获准手录';
        const original = new File(['Torque 18, 19'], 'measurements.txt', { type: 'text/plain' });
        Object.defineProperty(form.elements.original, 'files', { value: [original] });
        await act(async () => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
        const body = calls('/station-terminal/inline/test/manual')[0][1].body;
        expect(body).toBeInstanceOf(FormData);
        expect(body.get('original').name).toBe('measurements.txt');
        expect(body.get('ended_at')).toBe(new Date(endedAt).toISOString());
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
    async function selectCameraFile(file) {
        window.history.replaceState(null, '', '/mes/mobile-upload#token=' + photoToken);
        stub((path) => {
            if (path.endsWith('/info')) return data({ remaining_uploads: 4, expires_at: expiry });
            if (path.endsWith('/upload')) return data({ evidence: { id: 3, filename: 'camera.jpg' } });
        });
        await act(async () => root.render(<MobileUploadPage />));
        const camera = await until(() => container.querySelector('input[type="file"]'));
        Object.defineProperty(camera, 'files', { value: [file] });
        await act(async () => camera.dispatchEvent(new Event('change', { bubbles: true })));
    }

    it('rejects undecodable HEIC even with a JPEG MIME type and explains the camera setting', async () => {
        vi.stubGlobal('createImageBitmap', vi.fn().mockRejectedValue(new Error('decode failed')));
        await selectCameraFile(new File(['heic'], 'camera.HEIC', { type: 'image/jpeg' }));
        expect(container.querySelector('[role="alert"]').textContent).toContain(
            '仅支持 JPG、PNG、WebP 照片；若为 iPhone 拍摄的 HEIC 原图，请在“设置 → 相机 → 格式”切换为“兼容性最佳”后重拍。');
        expect(container.querySelector('button[type="submit"]').disabled).toBe(true);
        expect(calls('/api/mes/v1/mobile-upload/upload')).toHaveLength(0);
    });

    it('scales a decoded HEIF to 12 MP, releases the canvas and uploads a JPEG', async () => {
        const bitmap = { width: 8000, height: 6000, close: vi.fn() };
        vi.stubGlobal('createImageBitmap', vi.fn().mockResolvedValue(bitmap));
        const drawImage = vi.fn();
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage });
        const encode = vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done, type) => {
            done(new Blob(['jpeg'], { type }));
        });
        await selectCameraFile(new File(['heif'], 'camera.heif', { type: 'image/heif' }));
        expect(drawImage).toHaveBeenCalledWith(bitmap, 0, 0, 4000, 3000);
        expect(encode.mock.calls[0][1]).toBe('image/jpeg');
        expect(encode.mock.contexts[0]).toMatchObject({ width: 0, height: 0 });
        expect(bitmap.close).toHaveBeenCalledOnce();
        await click('上传照片');
        const photo = calls('/api/mes/v1/mobile-upload/upload')[0][1].body.get('photo');
        expect(photo.name).toBe('camera.jpg');
        expect(photo.type).toBe('image/jpeg');
    });

    it.each(['jpeg', 'png', 'webp'])('压缩超过 8 MiB 的 %s 后再上传并释放图像资源', async (format) => {
        const bitmap = { width: 8000, height: 4000, close: vi.fn() };
        vi.stubGlobal('createImageBitmap', vi.fn().mockResolvedValue(bitmap));
        const drawImage = vi.fn();
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue({ drawImage });
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done, type) => done(new Blob(['jpeg'], { type })));
        const photo = new File(['camera'], 'large.' + format, { type: 'image/' + format });
        Object.defineProperty(photo, 'size', { value: 8 * 1024 * 1024 + 1 });
        await selectCameraFile(photo);
        expect(drawImage).toHaveBeenCalledWith(bitmap, 0, 0, 4000, 2000);
        expect(bitmap.close).toHaveBeenCalledOnce();
        await click('上传照片');
        const uploaded = calls('/api/mes/v1/mobile-upload/upload')[0][1].body.get('photo');
        expect(uploaded.size).toBe(4);
        expect(uploaded.type).toBe('image/jpeg');
    });

    it('普通手机竖拍 JPEG 直传保留 EXIF 交由后端权威扶正，不触发前端画布重绘', async () => {
        const createBitmap = vi.fn();
        vi.stubGlobal('createImageBitmap', createBitmap);
        const direct = new File(['raw-exif-portrait'], 'phone-portrait.jpg', { type: 'image/jpeg' });
        await selectCameraFile(direct);
        expect(createBitmap).not.toHaveBeenCalled();
        await click('上传照片');
        expect(calls('/api/mes/v1/mobile-upload/upload')[0][1].body.get('photo')).toBe(direct);
    });

    it('超大图按 from-image 解码并兼容旧浏览器 TypeError 回退，画布不二次旋转', async () => {
        const portraitBitmap = { width: 2000, height: 4000, close: vi.fn() };
        const fallbackBitmap = vi.fn()
            .mockRejectedValueOnce(new TypeError('from-image unsupported'))
            .mockResolvedValueOnce(portraitBitmap);
        vi.stubGlobal('createImageBitmap', fallbackBitmap);
        const context = { drawImage: vi.fn(), rotate: vi.fn() };
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(context);
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done, type) => done(new Blob(['upright'], { type })));
        const oversized = new File(['big-portrait'], 'big-portrait.jpg', { type: 'image/jpeg' });
        Object.defineProperty(oversized, 'size', { value: 9 * 1024 * 1024 });
        await selectCameraFile(oversized);
        expect(fallbackBitmap).toHaveBeenNthCalledWith(1, oversized, { imageOrientation: 'from-image' });
        expect(fallbackBitmap).toHaveBeenNthCalledWith(2, oversized);
        expect(context.drawImage).toHaveBeenCalledWith(portraitBitmap, 0, 0, 2000, 4000);
        expect(context.rotate).not.toHaveBeenCalled();
        expect(portraitBitmap.close).toHaveBeenCalledOnce();
    });

    it('相机重载后可在同一标签页恢复短期凭证，服务端撤销后立即清理', async () => {
        window.history.replaceState(null, '', '/mes/mobile-upload#token=' + photoToken);
        let revoked = false;
        stub(() => revoked ? Response.json({}, { status: 410 }) : data({ remaining_uploads: 1, expires_at: expiry }));
        await act(async () => root.render(<MobileUploadPage />));
        expect(location.hash).toBe('');
        await act(async () => root.render(<MobileUploadPage key="reloaded" />));
        expect(calls('/api/mes/v1/mobile-upload/info')).toHaveLength(2);
        revoked = true;
        await act(async () => root.render(<MobileUploadPage key="revoked" />));
        expect(container.textContent).toContain('上传链接已失效');
        await act(async () => root.render(<MobileUploadPage key="expired" />));
        expect(calls('/api/mes/v1/mobile-upload/info')).toHaveLength(3);
        expect(container.textContent).toContain('缺少上传凭证');
    });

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
        expect(camera.getAttribute('accept')).toBe('image/jpeg,image/png,image/webp,image/heic,image/heif');
        expect(camera.getAttribute('capture')).toBe('environment');
        expect(container.textContent).toContain('••••1234');
        const picture = new File(['photo'], 'camera.jpg', { type: 'image/jpeg' });
        Object.defineProperty(camera, 'files', { value: [picture] });
        await act(async () => camera.dispatchEvent(new Event('change', { bubbles: true })));
        expect(container.querySelector('.st-mobile-actions button[type="submit"]')).toBe(await button('上传照片'));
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
        expect(container.querySelector('.st-mobile-actions')).toBeNull();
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
    it('专检复核值区分合格与不合格，按精度显示零值并保留空值占位', async () => {
        const inspection = sheet();
        const items = [
            { id: 'surface', label: '外观', type: 'boolean' },
            { id: 'wiring', label: '接线', type: 'boolean' },
            { id: 'offset', label: '偏差', type: 'numeric', precision: 2 },
            { id: 'gap', label: '间隙', type: 'numeric', precision: 2 },
        ];
        inspection.sheets[0].parameters.items = items.map((item) => ({ ...item, ipqc_verify: true, photo_policy: 'none' }));
        inspection.ipqc_items = [
            { text_value: 'true', verdict: 'ok' }, { text_value: 'false', verdict: 'ng' },
            { numeric_value: '0.000000', verdict: 'ok' }, { numeric_value: null, verdict: 'ok' },
        ].map((row, index) => ({ ...row, action_id: 'sheet', item_id: items[index].id }));
        await mountTerminal({ job: { ...jobBase, inspection } });
        const badges = container.querySelectorAll('.st-inspection-row .st-subpanel .mes-badge');
        expect([...badges].map((entry) => entry.textContent)).toEqual(['合格', '不合格', '合格', '合格']);
        const values = container.querySelectorAll('.st-inspection-row .st-subpanel p');
        expect([...values].map((entry) => entry.textContent)).toEqual(['复核值：合格', '复核值：不合格', '复核值：0.00', '复核值：—']);
    });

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
        await until(() => container.textContent.includes('高压危险，必须双人监护'));
        expect(container.textContent).toContain('绝缘手套');
        expect(container.textContent).toContain('兆欧表');
        expect(container.textContent).toContain('热缩管');

        expect(container.querySelector('.st-stepper')).toBeNull();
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

    it('仅含勾选项的工序收起作业指导列，本站作业保留可操作的勾选项', async () => {
        const check = { id: 'seated', kind: 'check_item', name: '检查定位', parameters: { label: '已安装到位' } };
        await mountTerminal({ job: { ...jobBase, actions: [check], next: { kind: 'manual', name: '逐项核对', fields: [check] } } });
        await button('确认作业记录');
        expect(container.querySelector('.st-cockpit-grid > .st-sop-empty').textContent).toBe('本工序未配置作业指导');
        expect(container.querySelector('.st-sop-dock')).toBeNull();
        const field = container.querySelector('.st-work input[name="checks"]');
        expect(field.labels[0].textContent).toContain('已安装到位');
        await act(async () => field.click());
        expect(field.checked).toBe(true);
    });

    it('normalizes multiline string general_standards in SOP without crashing', async () => {
        const stringSopJob = {
            ...jobBase,
            general_standards: "整机无划痕，紧固件扭矩达标\n出厂前完成清洁",
        };
        await mountTerminal({ job: stringSopJob });
        await until(() => container.textContent.includes('通用工艺标准'));
        expect(container.textContent).toContain('整机无划痕，紧固件扭矩达标');
        expect(container.textContent).toContain('出厂前完成清洁');
    });

    it('作业指导可收起再展开，收起时仍提示安全警示和劳保要求', async () => {
        const job = { ...jobBase, sop: '按对角顺序拧紧', safety_notes: '先断电', ppe: ['绝缘手套'] };
        await mountTerminal({ job });
        const toggle = await until(() => container.querySelector('.st-sop-toggle'));
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        await act(async () => toggle.click());
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        const dock = container.querySelector('.st-sop-dock');
        expect(dock.textContent).toContain(job.safety_notes);
        expect(dock.textContent).toContain(job.ppe[0]);
        await act(async () => toggle.click());
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(dock.textContent).toContain(job.sop);
    });

    it('待打标签同时显示在顶栏和更多菜单，展开更多时保留菜单操作焦点', async () => {
        await mountTerminal({ job: { ...jobBase, mode: 'confirm_label', can_print: true, next: null } });
        expect((await button('待打标签 (1)')).closest('.st-top')).toBeTruthy();
        const more = await button('更多');
        await act(async () => { more.focus(); more.click(); });
        expect(container.querySelector('[role="menu"]').textContent).toContain('待打标签 (1)');
        expect(document.activeElement).not.toBe(container.querySelector('#st-scan'));
        expect(document.activeElement.closest('.st-more, [role="menu"]')).toBeTruthy();
    });

    it('等待放行时动作条保留准确指引，不高亮完工或提示回扫完工', async () => {
        const job = { ...jobBase, product: '液冷主机', next: { kind: 'wait', name: '等待主管放行' },
            actions: [{ id: 'sheet', kind: 'inspection_sheet', state: 'done' }, { id: 'finish', kind: 'finish_step', state: 'waiting' }] };
        await mountTerminal({ job });
        const heading = await until(() => container.querySelector('.st-job-heading'));
        expect(heading.textContent).toContain(job.order_no);
        expect(heading.textContent).toContain(job.product);
        expect(heading.textContent).toContain(job.next.name);
        expect(heading.querySelector('.st-actions [aria-current="step"]')).toBeNull();
        expect(container.textContent).not.toContain('回扫整机 SN 完工');
    });

    it('刷卡后等待设备扫码，开工时显示作业操作，完工后清空设备焦点', async () => {
        const state = { job: null, queue: [] };
        const station = { ...session };
        let allowDeskRefresh;
        await mountTerminal(state, (path) => {
            if (path.endsWith('/badge')) return Response.json({ ...session, status: 'not_badge' });
            if (path.endsWith('/scan')) {
                const completed = Boolean(state.job);
                state.job = completed ? null : { ...jobBase, next: { kind: 'finish', name: '回扫完工' } };
                if (completed) state.pendingDesk = new Promise((resolve) => { allowDeskRefresh = resolve; });
                return Response.json({ status: completed ? 'completed' : 'started', unit: jobBase.unit, job: state.job, waiting: null, queue: [] });
            }
        }, station);
        const idle = await until(() => container.querySelector('.st-empty--scan h2'));
        expect(idle.textContent).toBe('请扫描设备 SN 码');
        for (const text of ['待作业', '切换到此作业', '快速报坏件', '待打标签']) {
            expect(container.textContent).not.toContain(text);
        }
        expect(container.textContent).toContain('物料签收');
        expect(container.textContent).not.toContain('换人交接');
        await click('更多');
        expect(container.querySelector('[role="menu"]').textContent).toContain('换人交接');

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
        expect(container.querySelector('.st-empty--scan').textContent).toContain('上一台已完工：SN-1234 · 本班次已完工 1 台');
        station.worker = { ...worker, session_id: 'next-session' };
        await act(async () => document.dispatchEvent(new Event('visibilitychange')));
        expect(container.querySelector('.st-empty--scan').textContent).not.toContain('上一台已完工');
    });

    it('在本站作业内登记最终 SN 并显示待回扫的编号', async () => {
        const state = { job: { ...jobBase, next: { kind: 'bind_final_sn', rescan: true } }, queue: [] };
        await mountTerminal(state, (path, options) => {
            if (!path.endsWith('/action')) return undefined;
            const { code } = JSON.parse(options.body);
            state.job = { ...state.job, next: { ...state.job.next, pending_final_sn: code } };
            return Response.json({ status: 'recorded', job: state.job, waiting: null, queue: [] });
        });
        const field = await write('.st-work input[name="code"]', '最终-SN-01');
        expect(container.textContent).toContain('本工序未配置作业指导');
        await act(async () => field.form.requestSubmit());
        const [, options] = calls('/station-terminal/action')[0];
        expect(JSON.parse(options.body)).toMatchObject({ unit: 7, step: 4, cycle: 2, release: 41, kind: 'bind_final_sn', code: '最终-SN-01' });
        await button('回扫最终 SN');
        expect(container.querySelector('.st-work').textContent).toContain('最终-SN-01');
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

describe('固定工位常驻作业区与扫码流程', () => {
    const media = [
        { id: 1, url: '/station-terminal/sop-media/1?order=20', caption: '定位图' },
        { id: 2, url: '/station-terminal/sop-media/2?order=20', caption: '接线图' },
    ];
    const picture = () => new Response('图片', { headers: { 'Content-Type': 'image/png' } });
    const poll = () => act(async () => document.dispatchEvent(new Event('visibilitychange')));
    const pressKey = (key, target = window) => act(async () =>
        target.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true })));

    it('全屏原位复用预览和缩略图，高清图就绪后替换，退出恢复焦点和窄栏预览', async () => {
        const path = '/station-terminal/sop-media/1';
        const job = { ...jobBase, sop_media: media, doc_code: 'SOP-01', doc_revision: 'B', safety_notes: '先断电', ppe: ['护目镜'] };
        let ready;
        const original = new Promise((resolve) => { ready = resolve; });
        let sequence = 0;
        vi.spyOn(URL, 'createObjectURL').mockImplementation(() => 'blob:photo-' + ++sequence);
        await mountTerminal({ job }, (path, options, url) => url.searchParams.has('thumb') ? picture() : original);
        const dock = container.querySelector('.st-sop-dock');
        const toggle = await button('全屏展开');
        const preview = dock.querySelector('.st-sop-preview img');
        const thumb = preview.src;
        const strip = dock.querySelector('.st-sop-strip');
        const overflow = document.body.style.overflow;
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        expect(calls(path).map(([url]) => url)).toEqual([media[0].url + '&thumb=1']);
        await click('全屏展开');
        expect(container.querySelector('aside[role="dialog"][aria-modal="true"][data-fullscreen="true"]')).toBe(dock);
        expect(dock.getAttribute('aria-label')).toBe('作业指导');
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(dock.querySelector('.st-sop-toggle')).toBeNull();
        expect(dock.querySelector('.st-heading').textContent).toContain(job.step_name);
        expect(dock.querySelector('.st-heading').textContent).toContain('工艺文件 SOP-01 · B');
        expect(dock.querySelector('.st-sop-info').textContent).toContain('先断电');
        expect(dock.querySelector('.st-sop-info').textContent).toContain('护目镜');
        expect(document.body.style.overflow).toBe('hidden');
        expect(calls(path).map(([url]) => url)).toEqual([media[0].url + '&thumb=1', media[0].url]);
        expect(calls('/station-terminal/sop-media/2')).toHaveLength(1);
        expect(dock.querySelectorAll('.st-sop-preview img')).toHaveLength(1);
        expect(dock.querySelector('.st-sop-strip')).toBe(strip);
        expect(dock.querySelectorAll('.st-sop-strip img')).toHaveLength(2);
        expect(preview.src).toBe(thumb);
        await act(async () => ready(picture()));
        expect(preview.src).toBe('blob:photo-3');
        await click('退出全屏');
        expect(dock.hasAttribute('data-fullscreen')).toBe(false);
        expect(dock.hasAttribute('role')).toBe(false);
        expect(dock.hasAttribute('aria-modal')).toBe(false);
        expect(document.body.style.overflow).toBe(overflow);
        expect(document.activeElement).toBe(toggle);
        expect(toggle.textContent).toBe('全屏展开');
        expect(dock.querySelector('.st-sop-preview img')).toBe(preview);
        expect(preview.src).toBe(thumb);
        expect(calls(path)).toHaveLength(2);
    });

    it('全屏方向键切图且不拦截输入控件，灯箱命中原图缓存，Esc 逐层退出', async () => {
        await mountTerminal({ job: { ...jobBase, sop_media: media } }, picture);
        const toggle = await button('全屏展开');
        await click('全屏展开');
        const dock = container.querySelector('.st-sop-dock');
        const preview = dock.querySelector('.st-sop-preview');
        expect(dock.querySelector('.st-sop-info')).toBeNull();
        expect(document.activeElement).toBe(toggle);
        const lastThumb = dock.querySelector('.st-thumbnail:last-child');
        await act(async () => lastThumb.focus());
        await pressKey('Tab', lastThumb);
        expect(document.activeElement).toBe(toggle);
        await act(async () => container.querySelector('#st-scan').focus());
        expect(document.activeElement).toBe(toggle);
        await pressKey('ArrowRight', container.querySelector('#st-scan'));
        expect(preview.querySelector('img').alt).toBe('定位图');
        await pressKey('ArrowRight');
        expect(preview.querySelector('img').alt).toBe('接线图');
        await pressKey('ArrowLeft');
        expect(preview.querySelector('img').alt).toBe('定位图');
        await act(async () => { preview.focus(); preview.click(); });
        expect(container.querySelector('.st-lightbox[open] img').src).toBe(preview.querySelector('img').src);
        expect(calls('/station-terminal/sop-media/1')).toHaveLength(2);
        expect(calls('/station-terminal/sop-media/2')).toHaveLength(2);
        await pressKey('Escape');
        expect(container.querySelector('.st-lightbox')).toBeNull();
        expect(document.activeElement).toBe(preview);
        expect(dock.dataset.fullscreen).toBe('true');
        expect(document.body.style.overflow).toBe('hidden');
        await pressKey('Escape');
        expect(dock.dataset.fullscreen).toBeUndefined();
        expect(document.activeElement).toBe(toggle);
    });

    it('轮询更新工序内容时保持全屏，开关全屏与轮询均保留本站检验输入框和草稿', async () => {
        const state = { job: { ...jobBase, step_no: 4, inspection: sheet(), sop_media: media, sop: '按对角顺序拧紧' } };
        await mountTerminal(state, picture);
        const selector = '.st-work input[aria-label="螺钉 1 扭矩"]';
        const field = await write(selector, '19.60');
        const dock = container.querySelector('.st-sop-dock');
        await click('全屏展开');
        expect(container.querySelector(selector)).toBe(field);
        state.job = { ...state.job, sop: '按对角顺序拧紧并复核' };
        await poll();
        expect(dock.textContent).toContain(state.job.sop);
        expect(dock.dataset.fullscreen).toBe('true');
        expect(container.querySelector(selector)).toBe(field);
        expect(field.value).toBe('19.60');
        await click('退出全屏');
        expect(container.querySelector(selector)).toBe(field);
        expect(field.value).toBe('19.60');
        expect(calls('/station-terminal/inline/inspection/record')).toHaveLength(0);
    });

    it.each([['step_no', 5], ['release', 42], ['order_no', 'WO-21']])('切换 %s 自动退出全屏，新作业只请求缩略图', async (key, value) => {
        const state = { job: { ...jobBase, step_no: 4, sop_media: [media[0]] } };
        const overflow = document.body.style.overflow;
        await mountTerminal(state, picture);
        await click('全屏展开');
        expect(container.querySelector('.st-sop-dock').dataset.fullscreen).toBe('true');
        state.job = { ...state.job, [key]: value, sop_media: [media[1]] };
        await poll();
        expect(container.querySelector('.st-sop-dock').dataset.fullscreen).toBeUndefined();
        expect(document.body.style.overflow).toBe(overflow);
        expect(calls('/station-terminal/sop-media/2').map(([url]) => url)).toEqual([media[1].url + '&thumb=1']);
    });

    it('纯文字工序全屏始终展示要点，退出恢复原折叠状态，卸载恢复原滚动设置', async () => {
        const state = { job: { ...jobBase, sop: '先定位再锁紧' } };
        await mountTerminal(state);
        const dock = container.querySelector('.st-sop-dock');
        const details = dock.querySelector('.st-sop-details');
        await act(async () => details.querySelector('summary').click());
        expect(details.open).toBe(false);
        await click('全屏展开');
        expect(dock.querySelector('.st-sop-visual')).toBeNull();
        expect(dock.querySelector('.st-sop-info').textContent).toContain(state.job.sop);
        expect(details.open).toBe(true);
        await act(async () => details.querySelector('summary').click());
        expect(details.open).toBe(true);
        await click('退出全屏');
        expect(details.open).toBe(false);
        const overflow = document.body.style.overflow;
        try {
            document.body.style.overflow = 'scroll';
            await click('全屏展开');
            state.job = null;
            await poll();
            expect(container.querySelector('.st-sop-dock')).toBeNull();
            expect(document.body.style.overflow).toBe('scroll');
        } finally {
            document.body.style.overflow = overflow;
        }
    });

    it('小屏收起态可直达全屏，缩略图仅切图，返回窄栏后点缩略图仍打开灯箱', async () => {
        vi.stubGlobal('matchMedia', (query) => ({
            matches: query === '(max-width: 1023px)', addListener() {}, removeListener() {},
            addEventListener() {}, removeEventListener() {},
        }));
        await mountTerminal({ job: { ...jobBase, sop_media: media } }, picture);
        const dock = container.querySelector('.st-sop-dock');
        expect(dock.dataset.expanded).toBe('false');
        await click('全屏展开');
        expect(dock.dataset.expanded).toBe('true');
        expect(dock.dataset.fullscreen).toBe('true');
        const thumbs = dock.querySelectorAll('.st-thumbnail');
        await act(async () => { thumbs[1].focus(); thumbs[1].click(); });
        expect(dock.querySelector('.st-sop-preview img').alt).toBe('接线图');
        expect(thumbs[1].getAttribute('aria-pressed')).toBe('true');
        expect(document.activeElement).toBe(thumbs[1]);
        expect(container.querySelector('.st-lightbox')).toBeNull();
        await click('退出全屏');
        await act(async () => thumbs[0].click());
        expect(container.querySelector('.st-lightbox[open] img').alt).toBe('定位图');
    });

    it('同工序轮询移除最后一张图时关闭灯箱，文字指导仍可用 Esc 退出全屏', async () => {
        const state = { job: { ...jobBase, sop: '核对定位孔', sop_media: [media[0]] } };
        await mountTerminal(state, picture);
        await click('全屏展开');
        const dock = container.querySelector('.st-sop-dock');
        await act(async () => dock.querySelector('.st-sop-preview').click());
        expect(dock.querySelector('.st-lightbox[open]')).toBeTruthy();
        state.job.sop_media = [];
        await poll();
        expect(dock.querySelector('.st-lightbox')).toBeNull();
        expect(dock.dataset.fullscreen).toBe('true');
        await pressKey('Escape');
        expect(dock.dataset.fullscreen).toBeUndefined();
    });

    it('全屏原图加载失败时保留缩略图，点击主图重试后与灯箱共用原图', async () => {
        let failed = false;
        let sequence = 0;
        vi.spyOn(URL, 'createObjectURL').mockImplementation(() => 'blob:photo-' + ++sequence);
        await mountTerminal({ job: { ...jobBase, sop_media: [media[0]] } }, (path, options, url) => {
            if (url.searchParams.has('thumb') || failed) return picture();
            failed = true;
            return new Response(null, { status: 503 });
        });
        await click('全屏展开');
        const preview = container.querySelector('.st-sop-preview');
        expect(preview.textContent).toContain('原图加载失败，点击重试');
        expect(preview.querySelector('img').src).toBe('blob:photo-1');
        await act(async () => preview.click());
        expect(container.querySelector('.st-lightbox[open] img').src).toBe('blob:photo-2');
        expect(preview.querySelector('img').src).toBe('blob:photo-2');
        expect(calls('/station-terminal/sop-media/1')).toHaveLength(3);
    });

    it('并发缩略图去重，灯箱切图缩放后还原焦点，轮询保留草稿，离岗释放图片', async () => {
        const station = { ...session };
        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        await mountTerminal({ job: { ...jobBase, inspection: sheet(), sop_media: media, sop: '![示意图](https://example.org/diagram.jpg)' } },
            (path) => {
                if (path.includes('/sop-media/')) return picture();
                if (path.endsWith('/badge')) {
                    station.worker = null;
                    return Response.json({ ...station, status: 'left' });
                }
            }, station);
        const preview = await until(() => container.querySelector('.st-sop-preview img'));
        const selector = 'input[aria-label="螺钉 1 扭矩"]';
        const field = await write(selector, '19.6');
        const trigger = preview.parentElement;
        const first = calls('/station-terminal/sop-media/1');
        expect(first).toHaveLength(1);
        expect(first[0][0]).toBe(media[0].url + '&thumb=1');
        expect(first[0][1].headers['X-Station-Session']).toBe(worker.session_id);
        expect(container.querySelectorAll('.st-sop-strip img')).toHaveLength(3);
        await act(async () => trigger.focus());
        await poll();
        expect(document.activeElement).toBe(trigger);
        await act(async () => trigger.click());
        expect(calls('/station-terminal/sop-media/2').at(-1)[0]).toBe(media[1].url);
        expect(calls('/diagram.jpg')).toHaveLength(0);
        const key = (key) => act(async () => window.dispatchEvent(new KeyboardEvent('keydown', { key })));
        await key('ArrowRight');
        expect(container.querySelector('.st-lightbox img').alt).toBe('接线图');
        await click('放大');
        expect(container.querySelector('output').textContent).toBe('125%');
        await click('重置为 100%');
        await key('ArrowLeft');
        expect(container.querySelector('.st-lightbox img').alt).toBe('定位图');
        await key('Escape');
        expect(document.activeElement).toBe(trigger);
        expect(container.querySelector('.st-sop-preview img')).toBe(preview);
        expect(container.querySelector(selector)).toBe(field);
        expect(field.value).toBe('19.6');
        await scan('离岗卡');
        expect(revoke).toHaveBeenCalledTimes(4);
        expect(container.querySelector('.st-sop-dock')).toBeNull();
    });

    it.each([403, 409])('受控图返回 %i 时撤销已加载图片并中止同会话预取，单图可以重试', async (status) => {
        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        let denied = true;
        let signal;
        await mountTerminal({ job: { ...jobBase, sop_media: media } }, (path, options, url) => {
            if (url.searchParams.has('thumb')) return picture();
            if (path.endsWith('/1')) return denied ? new Response(null, { status }) : picture();
            signal = options.signal;
            return new Promise(() => {});
        });
        await act(async () => container.querySelector('.st-sop-preview').click());
        expect(signal.aborted).toBe(true);
        expect(revoke).toHaveBeenCalledTimes(2);
        expect(container.querySelector('.st-sop-dock img')).toBeNull();
        denied = false;
        await click('原图加载失败，重试');
        expect(container.querySelector('.st-lightbox img').alt).toBe('定位图');
    });

    it('刷新工位返回 409 时撤销缩略图和原图，并中止同会话预取', async () => {
        const state = { job: { ...jobBase, sop_media: media } };
        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        let signal;
        await mountTerminal(state, (path, options, url) => {
            if (url.searchParams.has('thumb') || path.endsWith('/1')) return picture();
            signal = options.signal;
            return new Promise(() => {});
        });
        await act(async () => container.querySelector('.st-sop-preview').click());
        expect(container.querySelector('.st-lightbox img')).toBeTruthy();
        expect(signal.aborted).toBe(false);
        state.workStatus = 409;
        await poll();
        expect(signal.aborted).toBe(true);
        expect(revoke).toHaveBeenCalledTimes(3);
        expect(container.querySelector('.st-sop-dock img')).toBeNull();
    });

    it('会话有效时扫码写入返回 409 不撤销作业图片', async () => {
        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        await mountTerminal({ job: { ...jobBase, sop_media: media } }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/scan')) return Response.json({ message: '当前作业尚未完成。' }, { status: 409 });
            return picture();
        });
        await scan(jobBase.serial);
        expect(container.textContent).toContain('当前作业尚未完成。');
        expect(revoke).not.toHaveBeenCalled();
        expect(container.querySelectorAll('.st-sop-strip img')).toHaveLength(2);
    });

    it('缓存满时优先释放无人查看的图片，全部在用时清空最早图片的所有引用', async () => {
        let sequence = 0;
        vi.spyOn(URL, 'createObjectURL').mockImplementation(() => 'blob:photo-' + ++sequence);
        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        const photos = Array.from({ length: 50 }, (_, id) => ({ id, url: '/station-terminal/sop-media/' + id }));
        const state = { job: { ...jobBase, sop_media: photos.slice(0, 1) } };
        await mountTerminal(state, picture);
        const first = container.querySelector('.st-sop-preview img').getAttribute('src');
        state.job.sop_media = photos.slice(0, 48);
        await poll();
        const unused = container.querySelectorAll('.st-sop-strip img')[47].getAttribute('src');
        state.job.sop_media = [...photos.slice(0, 47), photos[48]];
        await poll();
        expect(revoke).toHaveBeenCalledExactlyOnceWith(unused);
        expect(container.querySelectorAll(`img[src="${first}"]`)).toHaveLength(2);
        state.job.sop_media.push(photos[49]);
        await poll();
        expect(revoke).toHaveBeenLastCalledWith(first);
        expect(container.querySelector(`img[src="${first}"]`)).toBeNull();
        expect(container.querySelectorAll('.st-sop-strip img')).toHaveLength(48);
    });

    it('轮询与灯箱不重置手工记录，切换版本即释放旧图片', async () => {
        const state = { job: { ...jobBase, sop_media: media, next: {
            kind: 'legacy_manual', fields: [{ key: 'length', label: '尺寸' }], checks: ['已核对'],
        } } };
        const revoke = vi.spyOn(URL, 'revokeObjectURL');
        await mountTerminal(state, picture);
        const input = await write('input[name="record:length"]', '12.3');
        await act(async () => container.querySelector('.st-sop-preview').click());
        const next = state.job.next;
        state.job.next = { kind: 'wait', name: '等待复核' };
        await poll();
        state.job.next = next;
        await poll();
        await click('关闭大图');
        expect(container.querySelector('input[name="record:length"]')).toBe(input);
        expect(input.value).toBe('12.3');
        state.job.release++;
        await poll();
        expect(revoke).toHaveBeenCalledTimes(4);
    });

    it('切换作业与后台刷新保留测试文件和专检草稿', async () => {
        const inspection = sheet({ rows: [measurement('20.000000', 'ok')] });
        inspection.sheets[0].parameters.items[0].ipqc_verify = true;
        const test = { kind: 'test', mode: 'manual', test: { task: 'task', started: true, can_test: true, mine: true, reports: [] } };
        const state = { job: { ...jobBase, inspection, next: test, sop_media: media } };
        await mountTerminal(state, picture);
        const input = await write('input[name="run_key"]', '测量一');
        const file = new File(['读数'], '读数.txt');
        Object.defineProperty(input.form.elements.original, 'files', { value: [file] });
        state.job = { ...state.job, mine: false, next: { ...next, needs_ipqc: true, can_ipqc: true, can_supervisor_sign: false } };
        await poll();
        const value = await write('input[aria-label="螺钉 1 扭矩 IPQC复核"]', '20.1');
        await act(async () => container.querySelector('.st-sop-preview').click());
        await poll();
        await click('关闭大图');
        expect(value.value).toBe('20.1');
        expect(container.querySelector('input[aria-label="螺钉 1 扭矩 IPQC复核"]')).toBe(value);
        state.job = { ...state.job, mine: true, next: test };
        await poll();
        expect(container.querySelector('input[name="run_key"]')).toBe(input);
        expect(input.value).toBe('测量一');
        expect(input.form.elements.original.files[0]).toBe(file);
    });

    const pending = { status: 'preparation_required', unit: 7, order_id: 20, release: 41,
        focus: { step: 4, cycle: 2, release: 41 }, job: null, queue: [], waiting: null, continuation_token: '续办一',
        preparation: { id: 'clean', name: '工装清洁', text: '清除夹具表面油污', step_name: '工装准备', step_no: 1,
            station_allowed: true, required_station_names: ['备料工位'] } };
    it('按顺序确认多项准备，仅提交续办凭证和准备字段，随后直接进入作业', async () => {
        const state = { job: null };
        let count = 0;
        await mountTerminal(state, (path) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/scan')) {
                state.job = { ...jobBase, mode: 'preparation_required' };
                return Response.json(pending);
            }
            if (path.endsWith('/action') && ++count === 1) return Response.json({ ...pending,
                preparation: { ...pending.preparation, id: 'verify', name: '复查清洁结果' }, continuation_token: '续办二' });
            state.job = { ...jobBase, inspection: sheet() };
            return Response.json({ status: 'started', job: state.job });
        });
        await scan(jobBase.serial);
        for (const text of ['清除夹具表面油污', '工装准备', jobBase.serial, jobBase.order_no]) expect(container.textContent).toContain(text);
        await click('确认工单准备并继续贴码开工');
        expect(container.textContent).toContain('复查清洁结果');
        await click('确认工单准备并继续贴码开工');
        const actions = calls('/station-terminal/action');
        expect(actions).toHaveLength(2);
        actions.forEach(([, options], index) => {
            expect(options.headers.get('X-Station-Session')).toBe(worker.session_id);
            expect(JSON.parse(options.body)).toEqual({ kind: 'preparation', order_id: 20, release: 41,
                preparation: index ? 'verify' : 'clean', continuation_token: index ? '续办二' : '续办一',
                operation: expect.stringMatching(/^[a-f0-9-]{36}$/) });
        });
        expect(container.querySelector('.st-inspection-row')).toBeTruthy();
        expect(container.textContent).not.toContain('确认工单准备并继续贴码开工');
    });

    it('跨工位准备已记录且本站无作业时关闭准备卡并恢复扫码焦点', async () => {
        await mountTerminal({ job: null }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/scan')) return Response.json(pending);
            if (path.endsWith('/action')) return Response.json({ status: 'recorded', job: null });
        });
        await scan(jobBase.serial);
        const confirm = await button('确认工单准备并继续贴码开工');
        await act(async () => confirm.focus());
        expect(document.activeElement).toBe(confirm);
        await act(async () => confirm.click());
        expect(calls('/station-terminal/action')).toHaveLength(1);
        expect(container.textContent).not.toContain('贴码前工单准备');
        expect(container.querySelector('.st-empty--scan')).toBeTruthy();
        expect(document.activeElement).toBe(container.querySelector('#st-scan'));
    });

    it('准备工位不匹配时只能返回扫码', async () => {
        await mountTerminal({ job: null }, (path) => path.endsWith('/badge') ? Response.json({ status: 'not_badge' })
            : Response.json({ ...pending, preparation: { ...pending.preparation, station_allowed: false } }));
        await scan(jobBase.serial);
        expect(container.textContent).toContain('备料工位');
        expect(container.textContent).not.toContain('确认工单准备并继续贴码开工');
        await click('返回扫码');
        expect(document.activeElement.id).toBe('st-scan');
        expect(calls('/station-terminal/action')).toHaveLength(0);
    });

    it('提前回扫时就地指出未填的自检项，不发起完工也不卸载检验表', async () => {
        const job = { ...jobBase, inspection: sheet({ gate: { missing_items: [reference] } }) };
        await mountTerminal({ job }, (path) => path.endsWith('/badge') ? Response.json({ status: 'not_badge' })
            : Response.json({ status: 'not_ready', message: '请补齐以下待办', blockers: ['登记扭矩', '上传照片'], job }));
        const row = container.querySelector('.st-inspection-row');
        await scan(job.serial);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
        expect(calls('/station-terminal/inline/inspection/record')).toHaveLength(0);
        expect(container.querySelector('.st-scanbox > .mes-alert--warning').textContent).toContain('还有 1 项自检未填：螺钉 1 扭矩');
        expect(container.querySelector('.st-inspection-row')).toBe(row);
        expect(container.textContent).not.toContain('全部条件齐备');
    });

    it('填完后回扫 SN 一次完成：保存自检、本人签认，再发起完工扫码', async () => {
        const job = { ...jobBase, inspection: sheet({ signs: 'self' }) };
        await mountTerminal({ job }, (path) => path.endsWith('/badge') ? Response.json({ status: 'not_badge' })
            : path.includes('/inline/') ? data({ status: 'recorded' })
                : Response.json({ status: 'completed', message: '本工序完工。', job: null }));
        await write('input[aria-label="螺钉 1 扭矩"]', '20');
        expect(container.textContent).toContain('自检：回扫整机 SN 时自动签认');
        expect(container.textContent).toContain('1 / 1 已记录');
        expect(container.textContent).toContain('1 项待保存');
        await scan(job.serial);
        await until(() => calls('/station-terminal/scan').length);
        const order = fetcher.mock.calls.map(([url]) => new URL(url, location.origin).pathname)
            .filter((path) => ['/station-terminal/inline/inspection/record', '/station-terminal/inline/inspection/sign', '/station-terminal/scan'].includes(path));
        expect(order).toEqual(['/station-terminal/inline/inspection/record', '/station-terminal/inline/inspection/sign', '/station-terminal/scan']);
        const record = JSON.parse(calls('/station-terminal/inline/inspection/record')[0][1].body);
        expect(record).toMatchObject({ action_id: 'sheet', items: [{ item_id: 'torque', value: '20', note: null }] });
        const sign = JSON.parse(calls('/station-terminal/inline/inspection/sign')[0][1].body);
        expect(sign).toMatchObject({ action_id: 'sheet', role: 'self', quality_method: 'session' });
    });

    it.each(['required_on_ng', 'required'])('已保存的 NG 更正为合格后按 %s 拍照策略处理回扫完工', async (photo) => {
        const job = { ...jobBase, inspection: sheet({ photo, signs: 'self', rows: [measurement('17', 'ng')],
            gate: { ng_items: [reference], missing_photos: [reference] } }) };
        await mountTerminal({ job }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/inspection/record')) {
                job.inspection = sheet({ photo, signs: 'self', rows: [measurement('20', 'ok')] });
                return data(job.inspection);
            }
            if (path.endsWith('/inspection/sign')) return data({ status: 'signed' });
            if (path.endsWith('/scan')) return Response.json({ status: 'completed', job: null });
        });
        expect(container.textContent).toContain('螺钉 1 扭矩 · 缺少照片');
        await write('input[aria-label="螺钉 1 扭矩"]', '20');
        expect(container.textContent).not.toContain('存在 NG，完工已阻止');
        expect(container.textContent.includes('螺钉 1 扭矩 · 缺少照片')).toBe(photo === 'required');
        await scan(job.serial);
        if (photo === 'required_on_ng') await until(() => calls('/station-terminal/scan').length);
        const writes = fetcher.mock.calls.map(([url]) => new URL(url, location.origin).pathname)
            .filter((path) => path.includes('/inspection/') || path.endsWith('/scan'));
        if (photo === 'required') {
            expect(writes).toEqual([]);
            expect(container.textContent).toContain('需要拍照留证');
        } else {
            expect(writes).toEqual(['/station-terminal/inline/inspection/record', '/station-terminal/inline/inspection/sign', '/station-terminal/scan']);
            expect(JSON.parse(calls(writes[0])[0][1].body).items).toEqual([{ item_id: 'torque', value: '20', note: null }]);
        }
    });

    it.each([false, true])('回扫先保存自检并提示等待 IPQC，服务端已列出缺失复核项为 %s', async (listed) => {
        const inspection = sheet({ signs: 'self', gate: { missing_ipqc_items: listed ? [reference] : [] } });
        inspection.sheets[0].parameters.items[0].ipqc_verify = true;
        // An old OK reading cannot override a fresh server requirement to verify again.
        if (listed) inspection.ipqc_items = [measurement('20', 'ok')];
        await mountTerminal({ job: { ...jobBase, inspection } }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/inspection/record')) {
                inspection.items = [measurement('20', 'ok')];
                return data(inspection);
            }
        });
        await write('input[aria-label="螺钉 1 扭矩"]', '20');
        expect(container.textContent).not.toContain('自检：回扫整机 SN 时自动签认');
        await scan(jobBase.serial);
        const recorded = calls('/station-terminal/inline/inspection/record');
        expect(recorded).toHaveLength(1);
        expect(JSON.parse(recorded[0][1].body)).toMatchObject({ action_id: 'sheet', items: [{ item_id: 'torque', value: '20' }] });
        expect(container.querySelector('.st-scanbox .mes-alert--ok').textContent).toContain('自检记录已保存，请等待质检员（IPQC）复核。');
        expect(calls('/station-terminal/inline/inspection/sign')).toHaveLength(0);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
    });

    it.each(['按钮', '回扫'])('双签表通过%s完成自检签认后才允许互检，不发起完工', async (method) => {
        const inspection = sheet({ signs: 'both' });
        await mountTerminal({ job: { ...jobBase, inspection } }, (path) => {
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.endsWith('/inspection/record')) {
                inspection.items = [measurement('20', 'ok')];
                return data(inspection);
            }
            if (path.endsWith('/inspection/sign')) {
                inspection.signatures = [{ action_id: 'sheet', role_type: 'self', signer_id: worker.user_id }];
                return data(inspection);
            }
        });
        await write('input[aria-label="螺钉 1 扭矩"]', '20');
        expect(container.textContent).not.toContain('自检：回扫整机 SN 时自动签认');
        expect(await button('自检签认')).toBeTruthy();
        expect((await button('互检签认')).disabled).toBe(true);
        expect(container.textContent).toContain('请先完成自检签认');
        if (method === '按钮') {
            await click('保存检验记录');
            expect((await button('互检签认')).disabled).toBe(true);
            await click('自检签认');
        } else {
            await scan(jobBase.serial);
            expect(container.querySelector('.st-scanbox .mes-alert--ok').textContent).toContain('请互检员刷卡签认');
        }
        expect(calls('/station-terminal/inline/inspection/record')).toHaveLength(1);
        const signatures = calls('/station-terminal/inline/inspection/sign');
        expect(signatures).toHaveLength(1);
        expect(JSON.parse(signatures[0][1].body)).toMatchObject({ action_id: 'sheet', role: 'self', quality_method: 'session' });
        expect((await button('互检签认')).disabled).toBe(false);
        expect(container.textContent).not.toContain('请先完成自检签认');
        expect(calls('/station-terminal/scan')).toHaveLength(0);
    });

    it.each([false, true])('检验后仍有设备测试时，回扫只引导继续作业，已有有效自检签认为 %s', async (signed) => {
        const inspection = sheet({ signs: 'self', rows: [measurement('20', 'ok')] });
        if (signed) inspection.signatures = [{ action_id: 'sheet', role_type: 'self', signer_id: worker.user_id }];
        const job = { ...jobBase, inspection, actions: [
            { id: 'sheet', kind: 'inspection_sheet', state: 'ready' },
            { id: 'test', kind: 'device_test', state: 'waiting' },
            { id: 'finish', kind: 'finish_step', state: 'waiting' },
        ] };
        await mountTerminal({ job }, (path) => path.endsWith('/badge') ? Response.json({ status: 'not_badge' }) : data({}));
        if (!signed) expect((await button('自检签认')).disabled).toBe(false);
        await scan(job.serial);
        expect(calls('/station-terminal/inline/inspection/sign')).toHaveLength(signed ? 0 : 1);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
        expect(container.querySelector('.st-scanbox .mes-alert--ok').textContent).toContain('请继续下一步作业');
    });

    it('自检已签但主管签核过期时，回扫提示主管补签，不重复自检或发起完工', async () => {
        const inspection = sheet({ signs: 'self', rows: [measurement('20', 'ok')],
            gate: { stale_signatures: [{ action_id: 'sheet', role_type: 'supervisor' }] } });
        inspection.sheets[0].parameters.supervisor_sign = true;
        inspection.signatures = [
            { action_id: 'sheet', role_type: 'self', signer_id: worker.user_id },
            { action_id: 'sheet', role_type: 'supervisor', signer_id: 9 },
        ];
        await mountTerminal({ job: { ...jobBase, inspection } }, (path) => path.endsWith('/badge') && Response.json({ status: 'not_badge' }));
        await scan(jobBase.serial);
        expect(container.querySelector('.st-scanbox .mes-alert--ok').textContent).toContain('主管');
        expect(calls('/station-terminal/inline/inspection/sign')).toHaveLength(0);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
    });

    it.each([
        ['交接后只有他人的记录', { rows: [{ ...measurement('20', 'ok'), recorded_by: 8 }] }, /原记录人/],
        ['照片无法核验', { rows: [measurement('20', 'ok')], gate: { invalid_evidence: [{ ...reference, evidence_id: 12 }] } }, /有照片无法核验，请作废后重新拍摄/],
    ])('%s时就地警告，不尝试签认或完工', async (_, overrides, warning) => {
        const job = { ...jobBase, inspection: sheet({ signs: 'self', ...overrides }) };
        await mountTerminal({ job }, (path) => path.endsWith('/badge') && Response.json({ status: 'not_badge' }));
        await scan(job.serial);
        expect(container.querySelector('.st-scanbox > .mes-alert--warning').textContent).toMatch(warning);
        expect(calls('/station-terminal/inline/inspection/sign')).toHaveLength(0);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
    });

    it('自检回车跳至下一实测值，最后一项和备注回车都回到扫码框', async () => {
        const inspection = sheet();
        const items = inspection.sheets[0].parameters.items;
        items.push({ ...items[0], id: 'second', label: '螺钉 2 扭矩' });
        await mountTerminal({ job: { ...jobBase, inspection } });
        const first = await write('input[aria-label="螺钉 1 扭矩"]', '20');
        await click('+ 备注');
        const note = await write('input[aria-label="螺钉 1 扭矩备注"]', '复测');
        await pressEnter(note);
        expect(document.activeElement).toBe(container.querySelector('#st-scan'));
        await pressEnter(first);
        const second = container.querySelector('input[aria-label="螺钉 2 扭矩"]');
        expect(document.activeElement).toBe(second);
        await pressEnter(second);
        expect(document.activeElement).toBe(container.querySelector('#st-scan'));
    });

    it('IPQC 回车只在专检实测值间前进，最后一项不抢回扫码焦点', async () => {
        const inspection = sheet({ rows: [measurement('20', 'ok'), { ...measurement('19', 'ok'), id: 12, item_id: 'second' }] });
        const items = inspection.sheets[0].parameters.items;
        items[0].ipqc_verify = true;
        items.push({ ...items[0], id: 'second', label: '螺钉 2 扭矩' });
        await mountTerminal({ job: { ...jobBase, inspection, mine: false, next: { ...next, can_ipqc: true } } });
        const first = await write('input[aria-label="螺钉 1 扭矩 IPQC复核"]', '20');
        await pressEnter(first);
        const second = container.querySelector('input[aria-label="螺钉 2 扭矩 IPQC复核"]');
        expect(document.activeElement).toBe(second);
        await pressEnter(second);
        expect(document.activeElement).not.toBe(container.querySelector('#st-scan'));
    });

    it('连续两次扫码成功且提示相同时也重新显示反馈', async () => {
        await mountTerminal({ job: null }, (path) => path.endsWith('/badge') ? Response.json({ status: 'not_badge' })
            : Response.json({ status: 'recorded', message: '扫码成功。' }));
        await scan('SN-01');
        const first = await until(() => container.querySelector('.st-scanbox .st-toast'));
        await scan('SN-02');
        const second = container.querySelector('.st-scanbox .st-toast');
        expect(calls('/station-terminal/scan')).toHaveLength(2);
        expect(second).not.toBe(first);
        expect(second.querySelector('.mes-alert--ok').textContent).toContain('扫码成功。');
    });

    it('成功提示 3 秒后自动消失；警告保留到关闭', async () => {
        const job = { ...jobBase, inspection: sheet() };
        await mountTerminal({ job }, (path) => path.endsWith('/badge') ? Response.json({ status: 'not_badge' }) : data({}));
        await scan(job.serial);
        const firstWarning = await until(() => container.querySelector('.st-scanbox > .mes-alert--warning'));
        await scan(job.serial);
        const warning = container.querySelector('.st-scanbox > .mes-alert--warning');
        expect(warning).not.toBe(firstWarning);
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 3200)); });
        expect(container.querySelector('.st-scanbox > .mes-alert--warning')).toBe(warning);
        await act(async () => warning.querySelector('[aria-label="关闭提示"]').click());
        expect(container.querySelector('.st-scanbox > .mes-alert--warning')).toBeNull();

        await write('input[aria-label="螺钉 1 扭矩"]', '20');
        fetcher.mockImplementation(async (url) => {
            const path = new URL(url, location.origin).pathname;
            if (path === '/station-terminal/session') return Response.json(session);
            if (path === '/station-terminal/work') return Response.json({ job });
            if (path.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (path.includes('/inline/')) return data({ status: 'recorded' });
            return Response.json({ status: 'recorded', message: '本台已完工。', job });
        });
        await scan(job.serial);
        await until(() => container.querySelector('.st-scanbox .mes-alert--ok'));
        await act(async () => { await new Promise((resolve) => setTimeout(resolve, 3200)); });
        expect(container.querySelector('.st-scanbox .mes-alert--ok')).toBeNull();
    }, 10000);

    it('存在不合格项时回扫不保存也不完工，并定位到该项', async () => {
        const job = { ...jobBase, inspection: sheet() };
        await mountTerminal({ job }, (path) => path.endsWith('/badge') ? Response.json({ status: 'not_badge' }) : data({}));
        await write('input[aria-label="螺钉 1 扭矩"]', '30');
        await scan(job.serial);
        expect(calls('/station-terminal/scan')).toHaveLength(0);
        expect(calls('/station-terminal/inline/inspection/record')).toHaveLength(0);
        expect(container.querySelector('.st-scanbox > .mes-alert--warning').textContent).toContain('「螺钉 1 扭矩」不合格');
    });
});

describe('现场签核不接管主操作人的工位', () => {
    const base = '/station-terminal/inline/secondary-sign/';
    const proof = { challenge: '签认凭证', methods: ['pin'], signer_name: '刘师傅', signer_id: 19, expires_at: expiry };
    const focus = { unit_id: 7, step: 4, cycle: 2, release: 41 };
    const open = { ipqc: '质检员现场复核（IPQC）', supervisor: '主管现场签核', fqc: '终检员现场 FQC 放行' };

    it.each(['ipqc', 'supervisor', 'fqc'])('识别并提交 %s，刷新后保留主操身份', async (kind) => {
        const inspection = sheet({ rows: [measurement('20.000000', 'ok')] });
        inspection.sheets[0].parameters.items[0].ipqc_verify = kind === 'ipqc';
        inspection.sheets[0].parameters.supervisor_sign = kind === 'supervisor';
        const job = kind === 'fqc'
            ? { ...jobBase, mode: 'fqc', next: null, can_fqc: false, needs_fqc: true, checks: ['外观符合要求'] }
            : { ...jobBase, inspection, next: { ...next, can_ipqc: false, can_supervisor_sign: false, independent_available: true,
                needs_ipqc: kind === 'ipqc', needs_supervisor_sign: kind === 'supervisor' } };
        await mountTerminal({ job }, (path) => {
            if (path === base + 'identify') return Response.json(proof);
            if (path === base + 'execute') return Response.json({ status: 'signed', message: '次签已完成。' });
        });
        await click(open[kind]);
        const supervisor = kind === 'supervisor';
        if (supervisor) expect(container.querySelector('dialog').textContent).not.toContain('刷工牌');
        await write('dialog input', supervisor ? 'lead' : 'badge-19');
        await click('识别签核人');
        const context = kind === 'fqc' ? focus : { ...focus, action_id: 'sheet' };
        const identify = calls(base + 'identify')[0][1];
        expect(identify.headers.get('X-Station-Session')).toBe(worker.session_id);
        expect(JSON.parse(identify.body)).toEqual({ ...context, kind, ...(supervisor
            ? { method: 'username', username: 'lead' } : { method: 'badge', badge_code: 'badge-19' }) });
        expect(container.querySelector('dialog').textContent).toContain(proof.signer_name);
        if (kind === 'ipqc') {
            await click('按自检合格值填充');
            const input = 'dialog input[aria-label="螺钉 1 扭矩复核实测值"]';
            expect(container.querySelector(input).value).toBe('20.000000');
            await write(input, '20.4');
        } else if (kind === 'fqc') {
            expect((await button('核验并签认')).disabled).toBe(true);
            await act(async () => container.querySelector('dialog input[type="checkbox"]').click());
        } else {
            expect(container.querySelector('dialog').textContent).toContain('自检 20.000000');
        }
        await write('dialog input[type="password"]', '1234');
        await click('核验并签认');
        const signed = calls(base + 'execute')[0][1];
        expect(signed.headers.get('X-Station-Session')).toBe(worker.session_id);
        expect(JSON.parse(signed.body)).toEqual({ ...context, challenge: proof.challenge, quality_method: 'pin',
            quality_credential: '1234', operation: expect.stringMatching(/^[a-f0-9-]{36}$/),
            ...(kind === 'ipqc' ? { items: [{ item_id: 'torque', value: '20.4', note: null }] } : {}),
            ...(kind === 'fqc' ? { checks: job.checks } : {}) });
        expect(container.querySelector('dialog[open]')).toBeNull();
        expect(container.querySelector('.st-operator').textContent).toContain(worker.name);
        expect(container.textContent).toContain('次签已完成。');
        expect(calls('/station-terminal/badge')).toHaveLength(0);
        expect(calls('/station-terminal/work').length).toBeGreaterThan(1);
    });

    it.each([true, false])('包装工位按终检清单逐项确认并提交，签核凭证提供清单为 %s', async (fromChallenge) => {
        const checks = ['外观符合要求', '铭牌信息正确'];
        const job = { ...jobBase, mode: 'work', needs_fqc: true, next: { kind: 'wait', name: '等待本台 FQC 放行' },
            checks: fromChallenge ? ['包装工位检查项'] : checks };
        await mountTerminal({ job }, (path) => {
            if (path.endsWith('/packaging')) return data({
                unit: { serial_no: jobBase.serial }, package: { state: 'unassigned' }, pallets: [], cartons: [],
            });
            if (path === base + 'identify') return Response.json(fromChallenge ? { ...proof, checks } : proof);
            if (path === base + 'execute') return Response.json({ status: 'signed' });
        });
        await click(open.fqc);
        await write('dialog input', 'badge-19');
        await click('识别签核人');
        const boxes = [...container.querySelectorAll('dialog input[type="checkbox"]')];
        expect(boxes.map((box) => box.parentElement.textContent.trim())).toEqual(checks);
        await write('dialog input[type="password"]', '1234');
        await act(async () => boxes[1].click());
        expect((await button('核验并签认')).disabled).toBe(true);
        await act(async () => boxes[0].click());
        await click('核验并签认');
        const body = JSON.parse(calls(base + 'execute')[0][1].body);
        expect(body).toMatchObject({ unit_id: job.unit, release: job.release, challenge: proof.challenge, checks });
        expect(body).not.toHaveProperty('step');
        expect(body).not.toHaveProperty('cycle');
    });

    it('终检员已登录终检工位时仅显示本人放行入口', async () => {
        await mountTerminal({ job: { ...jobBase, mode: 'fqc', next: null, can_fqc: true, needs_fqc: true, checks: ['核对铭牌'] } });
        expect(await button('发起放行签字核验')).toBeTruthy();
        expect(container.textContent).not.toContain(open.fqc);
    });

    it('空台次签不携带操作员会话头', async () => {
        stub(() => Response.json(proof));
        await stationWrite({ ...session, worker: null }, '/inline/secondary-sign/identify', {
            kind: 'supervisor', method: 'username', username: 'lead', ...focus,
        })();
        expect(calls(base + 'identify')[0][1].headers.has('X-Station-Session')).toBe(false);
    });

    it('未设置签名 PIN 时在弹窗中显示错误，重新刷卡后仅用 PIN 完成互检', async () => {
        let attempt = 0;
        await mountTerminal({ job: { ...jobBase, inspection: sheet({ signs: 'mutual', rows: [measurement('20', 'ok')] }) } },
            (path) => {
                if (path.endsWith('/sign/challenge')) return ++attempt === 1
                    ? Response.json({ message: '互检人尚未设置车间签名 PIN。' }, { status: 422 }) : data(proof);
                if (path.endsWith('/inspection/sign')) return data({ signatures: [] });
            });
        await click('互检签认');
        await write('dialog input', '无核验方式');
        await click('核验工牌');
        expect(container.querySelector('dialog').textContent).toContain('互检人尚未设置车间签名 PIN。');
        await write('dialog input', 'badge-19');
        await click('核验工牌');
        expect(container.querySelector('dialog').textContent).toContain('车间签名 PIN（4–8 位数字）');
        expect(container.querySelector('dialog select')).toBeNull();
        await write('dialog input', '1234');
        await click('核验并签认');
        expect(JSON.parse(calls('/station-terminal/inline/inspection/sign')[0][1].body)).toMatchObject({
            role: 'mutual', quality_method: 'pin', quality_credential: '1234', badge_code: 'badge-19',
        });
    });
});

describe('固定终端作业边界', () => {
    it('重复扫码提示忙碌且只发出一次扫码请求', async () => {
        let finish;
        await mountTerminal({ job: null }, (path) => path.endsWith('/badge') ? Response.json({ status: 'not_badge' })
            : new Promise((resolve) => { finish = () => resolve(Response.json({ status: 'started', job: jobBase })); }));
        await scan(jobBase.serial);
        await scan(jobBase.serial);
        expect(container.textContent).toContain('正在处理上一次扫码，请稍候');
        expect(calls('/station-terminal/scan')).toHaveLength(1);
        await act(async () => finish());
    });

    it('旧版包装路线封箱后仍可移出整机，仅可作废空箱', async () => {
        const path = '/station-terminal/inline/packaging';
        const job = { ...jobBase, next: { kind: 'finish', name: '请回扫本台实物 SN 确认包装完工。' } };
        const packing = { unit: { serial_no: jobBase.serial }, package: { state: 'sealed', carton_id: 3 },
            pallets: [], cartons: [{ id: 4, carton_no: '空箱四', qty: '0' }, { id: 5, carton_no: '箱五', qty: 1 }] };
        await mountTerminal({ job }, (url) => url === path ? data(packing) : data({}));
        await click('作废空箱');
        expect(JSON.parse(calls(path + '/cartons/4/discard')[0][1].body)).toEqual({ unit_id: 7, step: 4, cycle: 2, release: 41 });
        await write('[aria-label="包装入库"] input[name="reason"]', '整机装错箱');
        await click('移出容器');
        expect(JSON.parse(calls(path + '/unpack')[0][1].body)).toMatchObject({ unit_id: 7, reason: '整机装错箱' });
    });

    it('在岗包装从开托开箱到封装回扫与库位入库', async () => {
        const path = '/station-terminal/inline/packaging';
        const state = { job: { ...jobBase, next: { kind: 'wait', name: '等待本台完成包装封装' },
            actions: [{ kind: 'pack_to_stock', state: 'ready' }] } };
        const packing = { unit: { serial_no: jobBase.serial }, package: { state: 'unassigned' }, pallets: [], cartons: [] };
        await mountTerminal(state, (url) => {
            if (url.endsWith('/badge')) return Response.json({ status: 'not_badge' });
            if (url === path) return data(packing);
            if (url.endsWith('/pallets')) {
                packing.pallets.push({ id: 4, pallet_no: '托盘四' });
                return data({ container: { type: 'pallet', id: 4 } });
            }
            if (url.endsWith('/cartons')) {
                packing.cartons.push({ id: 8, carton_no: '箱八' });
                return data({ container: { type: 'carton', id: 8 } });
            }
            if (url.endsWith('/scan-unit')) packing.package = { state: 'open', pallet_id: 4, carton_id: 8, carton_open: true };
            if (url.endsWith('/cartons/8/close')) packing.package.carton_open = false;
            if (url.endsWith('/pallets/4/close')) {
                packing.package.state = 'sealed';
                packing.pallets = [];
                state.job.next = { kind: 'finish' };
            }
            if (url.endsWith('/scan')) {
                state.job.next = { kind: 'store' };
                state.job.finish_requested = true;
                return Response.json({ status: 'pending', job: state.job });
            }
            if (url.endsWith('/bins')) return data({ finished_goods: [{ code: 'FG-22' }] });
            if (url.endsWith('/put-away')) state.job = null;
            return data({ print_jobs: [] });
        });
        await click('开新托');
        await click('开新箱');
        expect(JSON.parse(calls(path + '/cartons')[0][1].body).pallet_id).toBe(4);
        await scan(jobBase.serial);
        expect(JSON.parse(calls(path + '/scan-unit')[0][1].body)).toMatchObject({ carton_id: 8, pallet_id: 4 });
        await click('封箱并排入标签');
        await click('封托并排入标签');
        await scan(jobBase.serial);
        await until(() => container.textContent.includes('FG-22'));
        await scan('FG-22');
        expect(JSON.parse(calls(path + '/put-away')[0][1].body)).toMatchObject({ unit_id: 7, bin: 'FG-22' });
        expect(container.querySelector('.st-empty--scan')).toBeTruthy();
    });
});
