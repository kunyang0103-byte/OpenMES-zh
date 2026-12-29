// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ISSUE_TYPE_FIELDS, SEVERITY_LABELS } from '../../Pages/admin/issue-types/fields.js';
import { loadLocale } from '../../lib/i18n.js';
import { realtimeCollection, refreshRealtimeCollection } from '../../lib/realtimeCollection.js';
import CommandPalette from '../components/workbench/CommandPalette.jsx';
import { WorkbenchProvider } from '../components/workbench/WorkbenchContext.jsx';
import { api, MES_API, SESSION_EXPIRED, setApiSession } from '../lib/api.js';
import { AuthProvider, resolveRoleHome, useAuth } from '../lib/auth.jsx';
import RouteSopMediaSection from '../pages/engineering/RouteSopMediaSection.jsx';
import { computeRouteIssues } from '../pages/engineering/route-designer/routeCatalog.js';
import SecondaryAuthModal from '../pages/quality/SecondaryAuthModal.jsx';
import { actionLabel, auditValue, entityLabel } from '../pages/settings/auditLabels.js';
import ReceivingPage from '../pages/warehouse/ReceivingPage.jsx';

vi.mock('../../lib/echo.js', () => ({ echo: null }));

let root;
let container;

async function mount(content) {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    await act(async () => root.render(<MotionConfig reducedMotion="never">{content}</MotionConfig>));
}

afterEach(async () => {
    if (root) {
        await act(async () => root.unmount());
        container.remove();
        root = null;
    }
    setApiSession();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function enter(input, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

async function click(text) {
    const button = [...container.querySelectorAll('button')].find((element) => element.textContent.trim() === text);
    expect(button).toBeTruthy();
    await act(async () => button.click());
}

describe('二次核验与登录会话', () => {
    const endpoint = `${MES_API}/quality/fqc`;
    const message = '个人凭据核验未通过。';
    const rejected = () => Response.json({
        ok: false, code: 'UNAUTHENTICATED', message, errors: { quality_credential: [message] },
    }, { status: 401 });
    let expired;

    beforeEach(() => {
        setApiSession({ user: { id: 7 }, tenant_id: 1 });
        expired = vi.fn();
        window.addEventListener(SESSION_EXPIRED, expired);
    });

    afterEach(() => window.removeEventListener(SESSION_EXPIRED, expired));

    it.each([
        ['password', message],
        ['pin', 'PIN核验未通过，请重新输入。'],
    ])('签署时 %s 输入错误只清空凭据，保留表单和挑战', async (method, expected) => {
        const onClose = vi.fn();
        const onVerified = vi.fn();
        const challenge = crypto.randomUUID();
        const fetcher = vi.fn()
            .mockResolvedValueOnce(Response.json({ data: {
                challenge, methods: [method], expires_at: new Date(Date.now() + 60_000).toISOString(),
            } }))
            .mockResolvedValueOnce(method === 'password' ? rejected() : Response.json({}, { status: 401 }))
            .mockResolvedValueOnce(Response.json({ data: { verified: true } }));
        vi.stubGlobal('fetch', fetcher);
        await mount(<SecondaryAuthModal open title="终检放行" summary="核对铭牌" endpoint={endpoint}
            payload={{ unit_id: 9 }} onClose={onClose} onVerified={onVerified} />);
        const input = container.querySelector('dialog[open] input[type="password"]');
        await enter(input, '模拟错误输入');
        await click('确认签署');
        expect(expired).not.toHaveBeenCalled();
        expect(onClose).not.toHaveBeenCalled();
        expect(onVerified).not.toHaveBeenCalled();
        expect(container.querySelector('dialog[open]').textContent).toContain('核对铭牌');
        expect(input.value).toBe('');
        expect(input.getAttribute('aria-invalid')).toBe('true');
        expect(document.getElementById(input.getAttribute('aria-describedby')).textContent).toBe(expected);
        expect(fetcher.mock.calls[1][1]).not.toHaveProperty('skipSessionExpiry');

        await enter(input, '模拟重新输入');
        await click('确认签署');
        expect(fetcher).toHaveBeenCalledTimes(3);
        expect(JSON.parse(fetcher.mock.calls[2][1].body)).toMatchObject({
            unit_id: 9, quality_method: method, quality_challenge: challenge,
        });
        expect(onVerified).toHaveBeenCalledWith({ verified: true });
    });

    it('未显式声明的核验错误也保留登录，后续普通 401 仍使会话过期', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(rejected()).mockResolvedValueOnce(Response.json({}, { status: 401 })));
        await expect(api(endpoint, { method: 'POST', body: {} })).rejects.toMatchObject({
            status: 401, details: { errors: { quality_credential: [message] } },
        });
        expect(expired).not.toHaveBeenCalled();
        await expect(api(`${MES_API}/orders`)).rejects.toMatchObject({ status: 401 });
        expect(expired).toHaveBeenCalledOnce();
    });
});

it.each([
    ['/mes/engineering/products', ['execution.engineer']],
    ['/mes/warehouse/receiving', ['receiving.receive']],
    ['/mes/wallboard', []],
])('主管优先进入服务端指定且已授权的首页 %s', (home, grants) => {
    const auth = { role: 'supervisor', hasAny: (keys) => keys.some((key) => grants.includes(key)) };
    expect(resolveRoleHome(['Supervisor'], home, 'user', auth)).toBe(home);
});

it('主管无权打开指定首页时回到大屏', () => {
    const auth = { role: 'supervisor', hasAny: () => false };
    expect(resolveRoleHome('Supervisor', '/mes/engineering/products', 'user', auth)).toBe('/mes/wallboard');
});

it.each([true, false])('命令面板按 Escape 立即释放输入焦点和遮罩，原焦点可恢复为 %s', async (hasTrigger) => {
    await mount(<WorkbenchProvider>
        <button type="button">工作台</button>
        <CommandPalette items={[]} />
    </WorkbenchProvider>);
    const origin = hasTrigger ? container.querySelector('button') : document.body;
    if (hasTrigger) origin.focus();
    const press = (target, key) => act(() => {
        target.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
    });
    press(origin, '/');
    const overlay = container.querySelector('.ws-palette-overlay');
    const input = overlay.querySelector('[role="combobox"]');
    expect(overlay.style.pointerEvents).toBe('auto');
    await vi.waitFor(() => expect(document.activeElement).toBe(input));
    const blur = vi.spyOn(input, 'blur');
    press(input, 'Escape');
    expect(blur).toHaveBeenCalledOnce();
    expect(document.activeElement).toBe(origin);
    expect(overlay.hasAttribute('inert')).toBe(true);
    expect(overlay.style.pointerEvents).toBe('none');
    expect(overlay.querySelector('[aria-modal="true"]')).toBeNull();
});

it('审计对象、业务操作和 AD 策略按中文显示', () => {
    expect(entityLabel('execution_craft')).toBe('特殊技能');
    expect(actionLabel('material.tracking_type_changed')).toBe('物料追溯方式变更');
    expect(actionLabel('stock_document.manual_reconcile')).toBe('库存人工对账');
    expect(['none', 'all_lines', 'selected_lines', 'dept_whitelist', 'all_ad_users', 'disabled'].map(auditValue))
        .toEqual(['不自动分配', '全部产线', '指定产线', '按部门白名单', '全部在职 AD 员工', '已停用']);
});

it('语言包加载后列表和表单均使用中文严重程度', async () => {
    const severity = ISSUE_TYPE_FIELDS.find((field) => field.name === 'severity');
    await loadLocale('zh-CN');
    try {
        const labels = ['低', '中', '高', '严重'];
        expect(Object.values(SEVERITY_LABELS)).toEqual(labels);
        expect(severity.options.map(({ label }) => label)).toEqual(labels);
    } finally {
        await loadLocale('en');
    }
});

it('实时推送关闭时只刷新指定的批次集合，卸载后不再请求', async () => {
    let status = 'received';
    const fetcher = vi.fn(async () => Response.json({ rows: [{ id: 1, status }] }));
    const lots = realtimeCollection('material_lots', undefined, { fetch: fetcher, fallbackMs: 0 });
    const subscription = lots.subscribeChanges(() => {});
    try {
        await lots.stateWhenReady();
        expect(lots.get(1).status).toBe('received');
        refreshRealtimeCollection('materials');
        expect(fetcher).toHaveBeenCalledTimes(1);
        for (status of ['quarantine', 'released']) {
            refreshRealtimeCollection('material_lots');
            await vi.waitFor(() => expect(lots.get(1).status).toBe(status));
        }
    } finally {
        subscription.unsubscribe();
        await lots.cleanup();
    }
    refreshRealtimeCollection('material_lots');
    expect(fetcher).toHaveBeenCalledTimes(3);
});

it('未知单号显示查单指引，最后一行移除后仍可撤销', async () => {
    function Intake() {
        return useAuth().status === 'authenticated' ? <ReceivingPage /> : null;
    }
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    vi.stubGlobal('fetch', vi.fn(async (url) => {
        const path = url.split('?')[0];
        if (path.endsWith('/me')) return Response.json({ data: { id: 7, permissions: ['receiving.receive'] } });
        if (path.endsWith('/receipts') || path.endsWith('/purchase-lines')) return Response.json({ data: [] });
        if (path.endsWith('/delivery')) return Response.json({ message: '未找到请求的记录或资源。' }, { status: 404 });
        throw new Error(`未预期的请求 ${path}`);
    }));
    await mount(<MemoryRouter><AuthProvider><Intake /></AuthProvider></MemoryRouter>);
    const scanner = container.querySelector('#receiving-panel-intake .mes-input--scanner');
    await enter(scanner, 'PO-404');
    await click('查单');
    expect(container.querySelector('[role="alert"]').textContent).toContain('未找到采购单或电子送货单「PO-404」');
    await enter(scanner, JSON.stringify({
        header: { supplier_code: 'SUP-1', delivery_no: 'DN-1' },
        row: { delivery_line_no: '10', order_no: 'PO-1', material_code: 'MAT-1', received_qty: '2' },
    }));
    await click('查单');
    await click('移除');
    expect(container.querySelector('[aria-label="收货暂存明细"]')).toBeNull();
    await click('撤销移除');
    expect(container.querySelector('[aria-label="收货暂存明细"]').textContent).toContain('MAT-1');
    expect(container.querySelector('[aria-label="第 1 行实收数量"]').value).toBe('2');
});

it('只读工序点击缩略图后展示原图，取消预览保留缩略图', async () => {
    const photo = { id: 4, caption: '接线示意图', thumb_url: '/sop/4?thumb=1', download_url: '/sop/4' };
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(Response.json({ data: [photo] })));
    await mount(<RouteSopMediaSection readOnly revisionId={7} stepId="fit" selectedIds={[4]} />);
    const thumbnail = container.querySelector('img');
    expect(thumbnail.getAttribute('src')).toBe(photo.thumb_url);
    await act(async () => thumbnail.click());
    const dialog = container.querySelector('dialog[open]');
    const image = dialog.querySelector('img');
    expect(image.getAttribute('src')).toBe(photo.download_url);
    expect(image.alt).toBe(photo.caption);
    expect(dialog.querySelector('button[aria-label="关闭"]')).toBeTruthy();
    await act(async () => { dialog.dispatchEvent(new Event('cancel', { cancelable: true })); });
    expect(container.querySelector('dialog[open]:not([inert])')).toBeNull();
    expect(thumbnail.isConnected).toBe(true);
});

describe('试制物料分配', () => {
    const design = {
        source: 'trial', line_id: 1, title: '试制路线', bom: [],
        steps: [{ id: 'fit', name: '安装', number: 1, station_id: 9, responsible: '装配员', actions: [{ kind: 'unit_label_confirm' }] }],
    };
    const row = { id: 4, step_id: 'fit', qty: '1', supply_mode: 'factory_consumable' };
    const message = '试制工艺路线至少需要分配一项物料清单。';

    it('空清单、未分配和指向已删除工序均阻止发布并定位物料分配', () => {
        for (const bom of [[], [{ ...row, step_id: null }], [{ ...row, step_id: 'removed' }]]) {
            const issues = computeRouteIssues({ ...design, bom }, {});
            expect(issues).toContainEqual(expect.objectContaining({ lv: 'err', t: message, go: { bom: 'all' } }));
        }
        expect(computeRouteIssues({ ...design, bom: [row] }, {})).toEqual([]);
        expect(computeRouteIssues(design, {}, [], true)).toEqual([]);
        expect(computeRouteIssues({ ...design, source: 'erp', fqc: ['核对铭牌'] }, {})).toEqual([]);
    });

    it('服务端执行错误只在涉及物料清单时定位物料分配', () => {
        const issues = computeRouteIssues({ ...design, bom: [row] }, {}, [
            { field: 'execution', message: '试制须使用独立产品版本并填写完整物料清单。' },
            { field: 'execution', message: '请选择工位。', stepId: 'fit' },
        ]);
        expect(issues.map((issue) => issue.go)).toEqual([{ bom: 'all' }, { step: 'fit', tab: 'basic' }]);
    });
});
