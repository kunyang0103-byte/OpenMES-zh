// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import TestLogImportModal from '../pages/orders/TestLogImportModal.jsx';
import ConnectivityPage from '../pages/connectivity/ConnectivityPage.jsx';

const actor = vi.hoisted(() => ({ id: 8, tenant_id: 5 }));
vi.mock('../lib/auth.jsx', () => ({ useAuth: () => ({ user: actor }) }));

const base = '/api/mes/v1/connectivity';
const stations = [{ id: 4, name: '气密工位', line_id: 1 }];
const mqtt = { id: 1, protocol: 'mqtt', name: '总线', is_active: true, status: 'connected', has_password: true, mqtt: { broker_host: '10.0.0.5' } };
const opc = { id: 2, protocol: 'opcua', name: '装配站', has_client_key: true, opcua: { endpoint_url: 'opc.tcp://10.0.0.6:4840' } };
let root;
let host;
let restore;
let writes;

beforeEach(() => {
    actor.tenant_id = 5;
    writes = [];
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    const proto = HTMLDialogElement.prototype;
    const saved = Object.getOwnPropertyDescriptors(proto);
    Object.defineProperties(proto, {
        showModal: { configurable: true, value() { this.setAttribute('open', ''); } },
        close: { configurable: true, value() { this.removeAttribute('open'); } },
    });
    restore = () => {
        for (const name of ['showModal', 'close']) {
            if (saved[name]) Object.defineProperty(proto, name, saved[name]);
            else delete proto[name];
        }
    };
    host = document.createElement('div');
    document.body.appendChild(host);
    root = createRoot(host);
});

afterEach(async () => {
    await act(async () => root.unmount());
    host.remove();
    restore();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function render(element) {
    await act(async () => root.render(element));
}

async function click(label, index = 0) {
    const button = [...host.querySelectorAll('button')].filter((el) => el.textContent.trim() === label)[index];
    expect(button, label).toBeTruthy();
    await act(async () => { button.click(); });
}

function field(name) {
    return host.querySelector(`[name="${name}"]`);
}

async function change(name, value) {
    const input = field(name);
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(input), 'value').set.call(input, value);
        input.dispatchEvent(new Event(input.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

async function mount({ admin = true, manage = true, overrides = {} } = {}) {
    const rows = {
        '/options': { is_admin: admin, can_manage: manage, lines: [{ id: 1, name: '装配线' }], workstations: stations, steps: [], sources: [{ type: 'tag', id: 9, label: '良品' }] },
        '/connections': [mqtt, opc],
        '/connections/1/topics': [{ id: 7, topic_pattern: 'test/line', mappings: [{ id: 8, action_type: 'count_step', is_active: true }] }],
        '/connections/1/messages': [{ id: 9, topic: 'test/message', processing_status: 'ok' }],
        '/connections/2/tags': [{ id: 9, name: '良品', address: 'ns=1;s=Count', signal_type: 'good_count' }],
        '/connections/2/messages': [],
        '/counters': [{ id: 3, label: '良品', mode: 'cumulative', kind: 'good', configured_at: '2026-01-01', workstation_id: 4 }],
        '/counters/3/readings': [{ id: 12, status: 'unassigned', delta: 2, applied_qty: 0 }],
        '/monitor': [{ ...stations[0], state: 'IDLE', availability: 75, quality: 98.5 }],
        '/gateway-tokens': [{ id: 11, name: '网关甲' }],
        ...overrides,
    };
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        const path = url.slice(base.length).split('?')[0];
        if (!options.method) return Response.json({ ok: true, data: rows[path],
            meta: path.endsWith('/messages') ? { page: Number(new URL(url, 'https://example.test').searchParams.get('page')), total: 32, last_page: 2 } : undefined,
        });
        const body = options.body ? JSON.parse(options.body) : null;
        writes.push([path, options.method, body]);
        if (path === '/monitor/workstations/4/state') rows['/monitor'][0].state = body.state;
        const issued = path === '/gateway-tokens' && options.method === 'POST';
        return Response.json({ ok: true, data: issued ? { plain_text_token: 'once-only-example' } : {} });
    }));
    await render(<ConnectivityPage />);
}

describe('测试台日志', () => {
    it.each(['粘贴', '上传'])('%s多轮日志并显示导入和重复结果', async (method) => {
        const onImported = vi.fn();
        const jsonl = '{"serial_no":"A"}\n{"serial_no":"B"}';
        const request = vi.fn(async () => Response.json({ ok: true, data: {
            total: 2, imported: 1, duplicates: 1, failed: 0,
            results: [{ line: 1, serial_no: 'A', run_id: '001', status: 'imported' }, { line: 2, serial_no: 'B', run_id: '002', status: 'duplicate' }],
        } }));
        vi.stubGlobal('fetch', request);
        await render(<TestLogImportModal open workOrderId={5} stations={stations} defaultStationId={4} unitId={9} stepNumber={2} onImported={onImported} onClose={vi.fn()} />);
        if (method === '粘贴') await change('jsonl', jsonl);
        else Object.defineProperty(field('file'), 'files', { value: [new File([jsonl], 'run.ndjson')] });
        await click('开始导入');
        const [url, { body }] = request.mock.calls[0];
        expect(url).toBe('/api/mes/v1/orders/5/testing/import-jsonl');
        expect(body.get('station_id')).toBe('4');
        expect(body.get('unit_id')).toBe('9');
        expect(body.get('step')).toBe('2');
        if (method === '粘贴') expect(body.get('jsonl')).toBe(jsonl);
        else expect(body.get('file').name).toBe('run.ndjson');
        expect(host.textContent).toContain('总计 2');
        expect(host.textContent).toContain('重复 1');
        expect(host.querySelectorAll('tbody tr')).toHaveLength(2);
        expect(onImported).toHaveBeenCalledTimes(1);
    });

    it('保留输入并显示带行号的结构错误', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => Response.json({ errors: { jsonl: ['第 2 行的 JSON 格式错误。'] } }, { status: 422 })));
        await render(<TestLogImportModal open workOrderId={5} stations={stations} onClose={vi.fn()} />);
        await change('jsonl', '{}\n{');
        await click('开始导入');
        expect(host.querySelector('[role="alert"]').textContent).toContain('第 2 行');
        expect(field('jsonl').value).toBe('{}\n{');
    });
});

describe('工业设备联网', () => {
    it('连接增删改和启停均走独立路径，密钥留空', async () => {
        await mount();
        expect(host.querySelectorAll('[role="tab"]')).toHaveLength(4);
        await click('新增连接');
        await change('name', '新增总线');
        await change('broker_host', '192.168.1.20');
        await click('保存');
        expect(writes[0]).toEqual(['/connections', 'POST', expect.objectContaining({ name: '新增总线', protocol: 'mqtt' })]);
        await click('编辑');
        expect(field('password').placeholder).toBe('留空保持现有密文');
        await click('保存');
        expect(writes[1][2].mqtt.password).toBe('');
        expect(writes[1][2].mqtt.clear_password).toBe(false);
        await click('编辑', 1);
        expect(field('client_key').placeholder).toBe('留空保持现有密文');
        await click('保存');
        expect(writes[2][2].opcua.client_key).toBe('');
        await click('停用');
        await click('确认');
        await click('删除');
        await click('确认');
        expect(writes.slice(3).map(([path, method]) => [path, method])).toEqual([['/connections/1/toggle', 'POST'], ['/connections/1', 'DELETE']]);
    });

    it('展示心跳时长和证书状态，主动清除并限制端口', async () => {
        await mount({ overrides: { '/connections': [{ ...mqtt, has_ca_cert: true, heartbeat_seconds: 7320 }, { ...opc, has_client_cert: true }] } });
        expect(host.querySelector('header.mes-page-heading').textContent).toContain('工业设备联网');
        expect(host.textContent).toContain('2 小时前');
        await click('编辑');
        expect(field('broker_port').min).toBe('1');
        expect(field('broker_port').max).toBe('32767');
        await act(async () => field('clear_ca_cert').click());
        expect(field('ca_cert').disabled).toBe(true);
        await click('保存');
        expect(writes[0][2].mqtt.clear_ca_cert).toBe(true);
        expect(writes[0][2].mqtt).not.toHaveProperty('ca_cert');
        await click('编辑', 1);
        await act(async () => field('clear_client_cert').click());
        await click('保存');
        expect(writes[1][2].opcua.clear_client_cert).toBe(true);
    });

    it('无计数来源禁止注册，按点位和产线筛选工位，非良品仅能忽略', async () => {
        await mount({ overrides: {
            '/options': { lines: [], workstations: [...stations, { id: 5, line_id: 1, name: '其他点位' }, { id: 6, line_id: 2, name: '其他产线' }], steps: [], sources: [] },
            '/counters': [{ id: 3, label: '计数', mode: 'cumulative', kind: 'good', line_id: 1, machine_tag_id: 9, tag_workstation_id: 4 }],
            '/counters/3/readings': [{ id: 12, kind: 'reject', status: 'unassigned', delta: 2, applied_qty: 0 }],
        } });
        await click('注册计数器');
        expect(host.querySelector('dialog button[type="submit"]').disabled).toBe(true);
        await click('取消');
        await click('配置');
        expect([...field('workstation_id').options].map((option) => option.value)).toEqual(['', '4']);
        await click('取消');
        await click('查看读数');
        await click('复核');
        expect(field('decision').textContent).not.toContain('补记合格数');
        expect(writes).toHaveLength(0);
    });

    it('主题抽屉支持八种动作和报文记录', async () => {
        await mount();
        await click('详情');
        expect(host.textContent).toContain('test/message');
        await click('下一页');
        expect(fetch).toHaveBeenCalledWith(`${base}/connections/1/messages?page=2`, expect.anything());
        expect(host.textContent).toContain('工位工序计数');
        await click('新增动作映射');
        expect(field('action_type').options).toHaveLength(8);
        await change('action_type', 'webhook_forward');
        await change('action_params', '{"url":"https://example.org/receiver"}');
        await click('保存');
        expect(writes[0]).toEqual(['/connections/1/topics/7/mappings', 'POST', expect.objectContaining({ action_params: { url: 'https://example.org/receiver' } })]);
    });

    it('点位抽屉显示节点并允许添加点位', async () => {
        await mount();
        await click('详情', 1);
        expect(host.textContent).toContain('ns=1;s=Count');
        await click('新增点位');
        await change('name', '状态');
        await change('address', 'ns=1;s=State');
        await click('保存');
        expect(writes[0][0]).toBe('/connections/2/tags');
    });

    it('主管可注册计数器并复核读数，真实设备不提供模拟入口', async () => {
        await mount({ admin: false, manage: false });
        expect(host.querySelectorAll('[role="tab"]')).toHaveLength(2);
        expect(host.textContent).not.toContain('模拟脉冲');
        await click('注册计数器');
        await click('保存');
        expect(writes[0]).toEqual(['/counters/register', 'POST', { source_type: 'tag', source_id: '9' }]);
        await click('查看读数');
        await click('复核');
        await change('note', '测试数据');
        await click('保存');
        expect(writes[1]).toEqual(['/counters/3/readings/12/review', 'POST', { decision: 'dismiss', note: '测试数据' }]);
    });

    it('状态切换后刷新可用率与合格率', async () => {
        await mount();
        await click('产线设备监控');
        expect(host.textContent).toContain('空闲');
        expect(host.textContent).toContain('98.5%');
        await click('手动切换状态');
        await change('state', 'RUNNING');
        await click('保存');
        expect(writes[0][0]).toBe('/monitor/workstations/4/state');
        expect(host.textContent).toContain('运行中');
    });

    it('网关令牌只在签发后展示，关闭或更换租户后清空', async () => {
        await mount();
        await click('网关令牌');
        await click('签发令牌');
        await change('name', '网关甲');
        await click('签发');
        await act(async () => host.querySelector('input[readonly]').closest('dialog').dispatchEvent(new Event('cancel', { cancelable: true })));
        expect(host.querySelector('input[readonly]').value).toBe('once-only-example');
        await click('已保存，关闭');
        expect(host.querySelector('input[readonly]')).toBeNull();
        await click('吊销');
        await click('确认吊销');
        expect(writes[1][0]).toBe('/gateway-tokens/11');
        await click('签发令牌');
        await change('name', '网关乙');
        await click('签发');
        actor.tenant_id = 6;
        await render(<ConnectivityPage />);
        expect(host.querySelector('input[readonly]')).toBeNull();
    });
});
