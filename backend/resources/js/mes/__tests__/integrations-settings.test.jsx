// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import ApiKeysTab from '../pages/settings/ApiKeysTab.jsx';
import WebhooksTab from '../pages/settings/WebhooksTab.jsx';

vi.mock('../lib/api.js', () => ({ api: vi.fn(), MES_API: '/api/mes/v1' }));
vi.mock('../lib/auth.jsx', () => ({ useAuth: vi.fn() }));

const hooks = '/api/mes/v1/settings/webhooks';
const keys = '/api/mes/v1/settings/api-keys';
const hook = {
    id: 3, name: '工单通知', url: 'https://receiver.example.com/events', events: ['work_order.created'],
    is_active: true, legacy_signature: false, deliveries_count: 2,
};
const hookList = { data: {
    items: [hook], events: [{ key: 'work_order.created', label: '工单创建' }],
    can_edit_allowlist: true, allowlist: ['10.0.0.5/32'],
} };
const key = {
    id: 6, name: '生产查询', key_prefix: 'omk_example1', scopes: ['erp:production:read'], is_active: true,
    ip_allowlist: ['192.0.2.10'], integration_config_id: 2, integration_config_name: '测试集成',
    expires_at: '2023-03-01T02:30:47.000000Z', is_expired: true,
};
const keyList = { data: {
    items: [key], integration_configs: [{ id: 2, system_name: '测试集成' }],
    scopes: [{ value: 'erp:production:read', label: '读取生产数据', description: '导出工单完工数量与时间。' }],
} };

let root;
let container;
let originalShow;
let originalClose;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    originalShow = HTMLDialogElement.prototype.showModal;
    originalClose = HTMLDialogElement.prototype.close;
    HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
    HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); };
    useAuth.mockReturnValue({ user: { id: 1, tenant_id: null } });
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    if (originalShow) HTMLDialogElement.prototype.showModal = originalShow;
    else delete HTMLDialogElement.prototype.showModal;
    if (originalClose) HTMLDialogElement.prototype.close = originalClose;
    else delete HTMLDialogElement.prototype.close;
    vi.restoreAllMocks();
    vi.resetAllMocks();
    vi.unstubAllGlobals();
});

async function render(component) {
    await act(async () => root.render(<MotionConfig reducedMotion="always">{component}</MotionConfig>));
}

async function click(label) {
    const button = [...container.querySelectorAll('button')].find((item) => item.textContent.trim() === label);
    expect(button, label).toBeTruthy();
    await act(async () => { button.click(); });
}

async function fill(selector, value) {
    const input = container.querySelector(selector);
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(input), 'value').set.call(input, value);
        input.dispatchEvent(new Event(input.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('Webhook 通知', () => {
    it('创建时提交订阅事件和请求头，复制并隐藏一次性签名密钥', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        api.mockResolvedValue(hookList);
        await render(<WebhooksTab />);
        expect(container.textContent).toContain(hook.name);
        expect(container.textContent).toContain(hook.url);
        await click('新建 Webhook');
        await fill('[name="name"]', '新通知');
        await fill('[name="url"]', hook.url);
        await act(async () => { container.querySelector('dialog input[type="checkbox"]').click(); });
        await click('添加请求头');
        await fill('dialog input[maxlength="100"]', 'X-Site');
        await fill('dialog input[maxlength="1024"]', 'east');
        api.mockResolvedValueOnce({ data: { signing_secret_once: 'generated-once' } });
        await click('保存 Webhook');
        expect(api).toHaveBeenCalledWith(hooks, { method: 'POST', body: {
            name: '新通知', url: hook.url, events: hook.events, secret: null, headers: { 'X-Site': 'east' },
            is_active: true, legacy_signature: false,
        } });
        expect(container.textContent).toContain('签名密钥仅展示一次');
        expect(container.textContent).toContain('generated-once');
        await click('复制密钥');
        expect(writeText).toHaveBeenCalledWith('generated-once');
        await click('已保存，隐藏密钥');
        await click('刷新');
        expect(container.textContent).not.toContain('generated-once');
    });

    it('切换状态后提交测试推送，刷新并翻页查看独立投递日志', async () => {
        api.mockResolvedValue(hookList);
        await render(<WebhooksTab />);
        api.mockResolvedValueOnce({ data: {} }).mockResolvedValueOnce({ data: {
            ...hookList.data, items: [{ ...hook, is_active: false }],
        } });
        await click('停用');
        expect(api).toHaveBeenCalledWith(`${hooks}/3/toggle`, { method: 'POST' });
        expect(container.textContent).toContain('已停用');
        await click('测试推送');
        expect(api).not.toHaveBeenCalledWith(`${hooks}/3/test`, expect.anything());
        await click('启用');
        api.mockResolvedValueOnce({ data: {}, message: '测试推送已加入队列。' });
        await click('测试推送');
        expect(api).toHaveBeenCalledWith(`${hooks}/3/test`, { method: 'POST' });
        expect(container.textContent).toContain('测试推送已加入队列。');
        api.mockResolvedValue({
            data: { items: [{ id: 7, status: 'failed', event_type: 'webhook.test', attempts: 3, response_code: 503, error: '服务暂不可用' }] },
            meta: { page: 1, last_page: 2, total: 21 },
        });
        await click('投递日志');
        expect(container.querySelector('dialog').textContent).toContain('投递失败');
        expect(container.querySelector('dialog').textContent).toContain('服务暂不可用');
        await click('刷新投递日志');
        expect(api).toHaveBeenLastCalledWith(`${hooks}/3/deliveries?page=1`, expect.anything());
        await click('下一页');
        expect(api).toHaveBeenLastCalledWith(`${hooks}/3/deliveries?page=2`, expect.anything());
    });

    it('按服务器权限显示白名单，保存前去掉空行并在切换租户后隐藏', async () => {
        api.mockResolvedValue(hookList);
        await render(<WebhooksTab />);
        expect(container.querySelector('[name="entries"]').value).toBe('10.0.0.5/32');
        await fill('[name="entries"]', ' 10.0.0.6 \n\n erp.example ');
        api.mockResolvedValueOnce({ data: {}, message: '已更新白名单。' });
        await click('保存内网白名单');
        const card = container.querySelector('[name="entries"]').closest('.mes-card');
        expect(card.textContent).toContain('已更新白名单。');
        expect(container.querySelector('.mes-card').textContent).not.toContain('已更新白名单。');
        api.mockRejectedValueOnce({ details: { errors: { entries: ['请核对地址。'] } } });
        await click('保存内网白名单');
        expect(card.textContent).toContain('请核对地址。');
        expect(api).toHaveBeenCalledWith(`${hooks}/allowlist`, { method: 'PUT', body: { entries: ['10.0.0.6', 'erp.example'] } });
        useAuth.mockReturnValue({ user: { id: 1, tenant_id: 3 } });
        api.mockResolvedValue({ data: { ...hookList.data, can_edit_allowlist: false } });
        await render(<WebhooksTab />);
        expect(container.textContent).not.toContain('内网白名单');
        expect(container.querySelector('[name="entries"]')).toBeNull();
    });

    it('同步测试推送失败显示错误，按订阅数量排序', async () => {
        const item = hookList.data.items[0];
        api.mockResolvedValue({ data: { ...hookList.data, items: [
            { ...item, name: '两项', is_active: true, events: ['created', 'deleted'] },
            { ...item, id: 22, name: '一项', is_active: true, events: ['updated'] },
        ] } });
        await render(<WebhooksTab />);
        await click('订阅事件');
        expect(container.querySelector('tbody tr').textContent).toContain('一项');
        api.mockResolvedValueOnce({ data: { delivery: { status: 'failed' } }, message: '测试推送已发送，目标返回错误：HTTP 405' });
        await click('测试推送');
        expect(container.querySelector('[role="alert"]').textContent).toContain('HTTP 405');
    });

    it('编辑保留旧签名密钥并在弹窗内展示校验错误', async () => {
        api.mockResolvedValue(hookList);
        await render(<WebhooksTab />);
        await click('编辑');
        expect(container.querySelector('[name="secret"]').value).toBe('');
        api.mockRejectedValueOnce({ details: { errors: { name: ['该 Webhook 名称已存在。'] } } });
        await click('保存 Webhook');
        expect(api).toHaveBeenCalledWith(`${hooks}/3`, { method: 'PATCH', body: expect.objectContaining({ secret: null }) });
        expect(container.querySelector('dialog [role="alert"]').textContent).toContain('该 Webhook 名称已存在。');
    });
});

describe('API 密钥', () => {
    it('按前缀搜索，选择集成和授权范围创建密钥，切换用户清除明文', async () => {
        api.mockResolvedValue(keyList);
        await render(<ApiKeysTab />);
        expect(container.textContent).toContain('omk_example1…');
        expect(container.textContent).toContain('已过期');
        expect(container.textContent).toContain('测试集成');
        await fill('[name="q"]', 'omk_example1');
        await click('搜索');
        expect(api).toHaveBeenLastCalledWith(`${keys}?page=1&q=omk_example1`, expect.anything());
        await click('新建 API 密钥');
        await fill('[name="name"]', '生产数据');
        await fill('[name="integration_config_id"]', '2');
        expect(container.textContent).toContain('导出工单完工数量与时间。');
        await act(async () => { container.querySelector('[name="scopes"]').click(); });
        await fill('[name="ip_allowlist"]', '192.0.2.10\n\n 192.0.2.11 ');
        api.mockResolvedValueOnce({ data: { plaintext_key: 'one-time-value' } });
        await click('保存密钥');
        expect(api).toHaveBeenCalledWith(keys, { method: 'POST', body: {
            name: '生产数据', integration_config_id: 2, scopes: key.scopes, ip_allowlist: ['192.0.2.10', '192.0.2.11'],
            expires_at: null, is_active: true,
        } });
        expect(container.textContent).toContain('明文密钥仅展示一次');
        expect(container.textContent).toContain('one-time-value');
        useAuth.mockReturnValue({ user: { id: 9, tenant_id: null } });
        await render(<ApiKeysTab />);
        expect(container.textContent).not.toContain('one-time-value');
    });

    it('编辑时保留已过期的原始时间', async () => {
        api.mockResolvedValue(keyList);
        await render(<ApiKeysTab />);
        await click('编辑');
        await fill('[name="name"]', '更新后的查询');
        await click('保存密钥');
        expect(api).toHaveBeenCalledWith(`${keys}/6`, { method: 'PATCH', body: expect.objectContaining({
            expires_at: key.expires_at, name: '更新后的查询', integration_config_id: 2,
        }) });
    });

    it('切换状态，只有二次确认后才吊销删除', async () => {
        api.mockResolvedValue(keyList);
        await render(<ApiKeysTab />);
        await click('停用');
        expect(api).toHaveBeenCalledWith(`${keys}/6/toggle`, { method: 'POST' });
        await click('吊销删除');
        expect(container.querySelector('dialog').textContent).toContain('关联的 Webhook 也会停用');
        expect(api.mock.calls.some(([, options]) => options.method === 'DELETE')).toBe(false);
        api.mockResolvedValueOnce({ data: {} }).mockResolvedValue({ data: { ...keyList.data, items: [] } });
        await click('确认吊销删除');
        expect(api).toHaveBeenCalledWith(`${keys}/6`, { method: 'DELETE' });
        expect(container.querySelector('table').textContent).not.toContain(key.name);
    });
});
