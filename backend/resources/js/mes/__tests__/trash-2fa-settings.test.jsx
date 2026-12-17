// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import TrashTab from '../pages/settings/TrashTab.jsx';
import TwoFactorCard from '../pages/settings/TwoFactorCard.jsx';

vi.mock('../lib/api.js', () => ({ api: vi.fn(), MES_API: '/api/mes/v1' }));
vi.mock('../lib/auth.jsx', () => ({ useAuth: vi.fn() }));

const trash = '/api/mes/v1/settings/trash';
const twoFactor = '/api/mes/v1/settings/two-factor';
const row = { type: 'lines', id: 7, type_label: '产线', label: '装配线', deleted_by: '李工', deleted_at: '2026-12-01T10:00:00+08:00' };
const listing = { data: { items: [row], counts: { lines: 1, shifts: 2 }, type_labels: { lines: '产线', shifts: '班次' } } };
const disabled = { data: { enabled: false, pending_setup: false, recovery_codes_remaining: 0 } };
const setup = { data: { secret: 'TESTKEY', otpauth_url: 'otpauth://totp/MES:test?secret=TESTKEY' } };
const codes = Array.from({ length: 8 }, (_, index) => `original0${index}`);
const newCodes = Array.from({ length: 8 }, (_, index) => `replaced0${index}`);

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
    useAuth.mockReturnValue({ user: { id: 1, tenant_id: 2, account_type: 'user' } });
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

async function fill(selector, value, index = 0) {
    const input = container.querySelectorAll(selector)[index];
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

describe('回收站', () => {
    it('按类型、关键字筛选，确认后恢复并刷新列表', async () => {
        api.mockResolvedValue(listing);
        await render(<TrashTab />);
        expect(container.textContent).toContain('装配线');
        expect(container.textContent).toContain('李工');
        await click('产线 1');
        expect(api).toHaveBeenLastCalledWith(`${trash}?type=lines`, expect.anything());
        await fill('[name="q"]', 'A B');
        await click('搜索');
        const path = `${trash}?type=lines&q=A+B`;
        expect(api).toHaveBeenLastCalledWith(path, expect.anything());
        await click('刷新');
        expect(api).toHaveBeenLastCalledWith(path, expect.anything());
        await click('恢复');
        expect(container.querySelector('dialog').textContent).toContain('关联子记录');
        expect(api.mock.calls.some(([, options]) => options.method === 'POST')).toBe(false);
        api.mockResolvedValueOnce({ data: { id: 7 } }).mockResolvedValue({ data: { ...listing.data, items: [], counts: {} } });
        await click('确认恢复');
        expect(api).toHaveBeenCalledWith(`${trash}/lines/7/restore`, { method: 'POST' });
        expect(api).toHaveBeenLastCalledWith(path, expect.anything());
        expect(container.textContent).toContain('已恢复「装配线」');
        expect(container.querySelector('table').textContent).not.toContain('装配线');
    });

    it('恢复冲突时保留原记录并在对话框提示原因', async () => {
        const message = '恢复失败：当前已存在相同编码或名称的有效记录，请先处理冲突后再恢复。';
        api.mockResolvedValueOnce(listing).mockRejectedValueOnce({ status: 422, details: { errors: { _: [message] } } });
        await render(<TrashTab />);
        await click('恢复');
        await click('确认恢复');
        expect(container.querySelector('dialog [role="alert"]').textContent).toContain(message);
        expect(container.querySelector('table').textContent).toContain('装配线');
    });
});

describe('个人双因素认证', () => {
    it('绑定二维码、保留验证码前导零、复制并轮换恢复码，确认后才停用', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal('navigator', { clipboard: { writeText } });
        api.mockResolvedValueOnce(disabled).mockResolvedValueOnce(setup)
            .mockResolvedValueOnce({ data: { enabled: true, recovery_codes: codes } })
            .mockResolvedValueOnce({ data: { recovery_codes: newCodes, recovery_codes_remaining: 8 } })
            .mockResolvedValueOnce(disabled);
        await render(<TwoFactorCard />);
        await click('开启双因素认证');
        expect(api).toHaveBeenLastCalledWith(`${twoFactor}/setup`, expect.objectContaining({ method: 'POST' }));
        expect(container.querySelector('svg[aria-label="双因素认证绑定二维码"] path')).toBeTruthy();
        expect(container.textContent).toContain(setup.data.secret);
        await fill('[name="code"]', '012345');
        await click('确认启用');
        expect(api).toHaveBeenLastCalledWith(`${twoFactor}/confirm`, { method: 'POST', body: { code: '012345' } });
        expect(container.textContent).not.toContain(setup.data.secret);
        expect([...container.querySelectorAll('li')].map((li) => li.textContent)).toEqual(codes);
        expect(container.textContent).toContain('剩余可用恢复码 8 个');
        await click('复制全部恢复码');
        expect(writeText).toHaveBeenCalledWith(codes.join('\n'));
        await fill('[name="current_password"]', 'first');
        await click('重新生成恢复码');
        expect(api).toHaveBeenLastCalledWith(`${twoFactor}/recovery-codes`, { method: 'POST', body: { current_password: 'first' } });
        expect([...container.querySelectorAll('li')].map((li) => li.textContent)).toEqual(newCodes);
        await fill('[name="current_password"]', 'second', 1);
        await click('停用双因素认证');
        expect(api).toHaveBeenCalledTimes(4);
        await click('确认停用');
        expect(api).toHaveBeenLastCalledWith(twoFactor, { method: 'DELETE', body: { current_password: 'second' } });
        expect(container.textContent).toContain('双因素认证已停用');
        expect(container.textContent).not.toContain(newCodes[0]);
    });

    it('停用密码错误后返回密码框，可更正后重新确认', async () => {
        api.mockResolvedValueOnce({ data: { enabled: true, recovery_codes_remaining: 8 } })
            .mockRejectedValueOnce({ status: 422, details: { errors: { current_password: ['当前密码错误。'] } } })
            .mockResolvedValueOnce(disabled);
        await render(<TwoFactorCard />);
        await fill('[name="current_password"]', 'wrong', 1);
        await click('停用双因素认证');
        await click('确认停用');
        const input = container.querySelectorAll('[name="current_password"]')[1];
        expect(input.value).toBe('');
        expect(input.closest('.mes-field').textContent).toContain('当前密码错误。');
        expect(input.disabled).toBe(false);
        await fill('[name="current_password"]', 'second', 1);
        await click('停用双因素认证');
        await click('确认停用');
        expect(container.textContent).toContain('双因素认证已停用');
    });

    it('无效验证码允许重试，切换账号后清除密钥和恢复码', async () => {
        api.mockResolvedValueOnce(disabled).mockResolvedValueOnce(setup)
            .mockRejectedValueOnce({ status: 422, details: { errors: { code: ['动态验证码无效。'] } } })
            .mockResolvedValueOnce({ data: { enabled: true, recovery_codes: codes } })
            .mockResolvedValueOnce(disabled);
        await render(<TwoFactorCard />);
        await click('开启双因素认证');
        await fill('[name="code"]', '111111');
        await click('确认启用');
        expect(container.textContent).toContain('动态验证码无效。');
        expect(container.textContent).toContain(setup.data.secret);
        await fill('[name="code"]', '222222');
        await click('确认启用');
        expect(container.textContent).toContain(codes[0]);
        useAuth.mockReturnValue({ user: { id: 2, tenant_id: 2 } });
        await render(<TwoFactorCard />);
        expect(container.textContent).not.toContain(codes[0]);
        expect(container.textContent).toContain('开启双因素认证');
    });

    it('工位账号不渲染个人认证设置', async () => {
        useAuth.mockReturnValue({ user: { id: 3, account_type: 'workstation' } });
        await render(<TwoFactorCard />);
        expect(container.textContent).toBe('');
        expect(api).not.toHaveBeenCalled();
    });
});
