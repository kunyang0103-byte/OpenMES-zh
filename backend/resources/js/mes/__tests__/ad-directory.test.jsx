// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { MemoryRouter } from 'react-router-dom';
import { MotionConfig } from 'motion/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ToastProvider } from '../components/ui/ToastProvider.jsx';
import { api } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import { canAccessPage, currentPage, pages } from '../lib/navigation.js';
import AdDirectoryPage from '../pages/ad/AdDirectoryPage.jsx';
import LoginPage from '../pages/LoginPage.jsx';
import SettingsPage from '../pages/settings/SettingsPage.jsx';
import { actionLabel, entityLabel, fieldLabel } from '../pages/settings/auditLabels.js';

vi.mock('../lib/api.js', async (load) => ({ ...await load(), api: vi.fn() }));
vi.mock('../lib/auth.jsx', async (load) => ({ ...await load(), useAuth: vi.fn() }));

const endpoint = '/api/mes/v1/settings/ad-directory';
const person = {
    id: 2, name: '测试员工', employee_no: 'E1001', ad_account: 'entry-a', ad_dept_path: '集团/制造',
    ad_company: '示例集团', ad_title: '装配', ad_manager_name: '测试主管', email: 'staff@example.invalid',
    ad_disabled: false, workbench_login_enabled: true, role_ids: [1], line_ids: [], lines: [],
    workbench_permissions: [], ad_rights_customized: false, ad_matched_rule: null,
};
const plant = '示例制造部/示例一厂';
const organization = {
    protocol: 'ldaps', sync_base_dn: 'DC=example,DC=invalid', total_active_employees: 12,
    items: [
        { path: plant, dn: 'OU=示例一厂,OU=示例制造部,DC=example,DC=invalid', direct_active_count: 2, subtree_active_count: 9 },
        { path: '示例研发部', dn: 'OU=示例研发部,DC=example,DC=invalid', direct_active_count: 3, subtree_active_count: 3 },
    ],
};
const run = {
    id: 5, status: 'partial', trigger: 'manual', actor: { name: '测试管理员' }, started_at: '2026-12-29T02:00:00Z', duration_ms: 120,
    synced_count: 2, updated_count: 1, created_count: 1, linked_count: 0, disabled_count: 0, reenabled_count: 0,
    skipped_non_employee_count: 1, conflict_count: 1, error_samples: [{ employee_no: 'E***21', reason: '工号重复' }],
};
const overview = {
    config: {
        default_line_assignment: 'none', default_line_ids: [], default_workbench_permissions: [], role_mapping_rules: [],
        login_access_policy: 'all', allowed_dept_prefixes: [], default_workbench_login_enabled: true,
        is_enabled: true, server: 'ldaps://ad.example.invalid', config_source: 'database', default_role_name: 'Operator',
        has_bind_password: true, has_ca_cert_pem: true, sync_cron: '0 2 * * *', auto_sync_enabled: true, require_employee_id: true,
    },
    stats: { total_ad_users: 12, active_ad_users: 10, disabled_ad_users: 2, workbench_enabled_users: 9, department_count: 3 },
    roles: [{ id: 1, name: 'Operator' }, { id: 2, name: 'After Sales' }, { id: 3, name: 'Admin' }, { id: 4, name: 'Supervisor' }],
    lines: [{ id: 7, code: 'L01', name: '装配线' }], recent_runs: [run],
};
const meta = { page: 1, last_page: 2, total: 27, per_page: 25 };
let root;
let container;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    useAuth.mockReturnValue({ user: { id: 1, tenant_id: null }, role: 'admin', can: () => true });
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    api.mockImplementation(async (url) => {
        if (url === endpoint) return { data: overview };
        if (url === endpoint + '/apply-role-rules') return { data: { applied_count: 8, skipped_customized_count: 0, skipped_admin_count: 1 } };
        if (url === endpoint + '/ous') return { data: organization };
        if (url.startsWith(`${endpoint}/users?`)) return { data: { items: [person], departments: ['集团/制造'] }, meta };
        if (url.startsWith(`${endpoint}/runs?`)) return { data: [run], meta };
        if (url === `${endpoint}/test-connection`) return { data: { ok: true, message: '连接正常', ou_count: 5, sample_active_employees: 10 } };
        if (url === `${endpoint}/sync`) return { data: { run } };
        return { data: {} };
    });
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.restoreAllMocks();
    vi.resetAllMocks();
    vi.unstubAllGlobals();
});

async function render(component = <AdDirectoryPage />, path = '/settings?tab=security') {
    await act(async () => root.render(<MemoryRouter initialEntries={[path]}>
        <MotionConfig reducedMotion="always"><ToastProvider>{component}</ToastProvider></MotionConfig>
    </MemoryRouter>));
}

async function toggle(label, scope = container) {
    const input = Array.from(scope.querySelectorAll('label')).find((node) => node.textContent.trim() === label)?.querySelector('input');
    expect(input, label).toBeTruthy();
    await act(async () => input.click());
}

async function click(label, scope = container) {
    const button = Array.from(scope.querySelectorAll('button')).find((item) => item.textContent.trim() === label);
    expect(button, label).toBeTruthy();
    await act(async () => button.click());
}

async function change(selector, value) {
    const node = container.querySelector(selector);
    await act(async () => {
        Object.getOwnPropertyDescriptor(Object.getPrototypeOf(node), 'value').set.call(node, value);
        node.dispatchEvent(new Event(node.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    });
}

describe('集团 AD 管理', () => {
    it('只有管理员可进入独立页面，审计记录有中文标签', () => {
        expect(currentPage('/ad-directory')).toBe(pages.adDirectory);
        expect(canAccessPage(pages.adDirectory, { role: 'admin', hasAny: () => false })).toBe(true);
        expect(canAccessPage(pages.adDirectory, { role: 'supervisor', hasAny: () => true })).toBe(false);
        for (const role of ['operator', 'after-sales', 'workstation']) {
            expect(canAccessPage(pages.adDirectory, { role, hasAny: () => true })).toBe(false);
        }
        expect(canAccessPage(pages.adDirectory, { role: 'admin', user: { account_type: 'workstation' }, hasAny: () => true })).toBe(false);
        expect(entityLabel('App\\Models\\AdSyncRun')).toBe('集团 AD 同步任务');
        expect(actionLabel('ad_user_updated')).toBe('更新集团 AD 人员权限');
        expect(actionLabel('ad_role_rules_applied')).toBe('按集团 AD 规则重算权限');
        expect(fieldLabel('ad_rights_customized')).toBe('手动调整权限');
        expect(fieldLabel('role_mapping_rules')).toBe('角色映射规则');
        expect(fieldLabel('conflict_count')).toBe('冲突数');
        expect(fieldLabel('login_access_policy')).toBe('登录准入范围');
        expect(fieldLabel('allowed_dept_prefixes')).toBe('部门白名单');
        expect(fieldLabel('ad_login_override')).toBe('个人登录例外');
        expect(fieldLabel('ad_login_override_reason')).toBe('例外原因');
    });

    it('租户管理员只能粘贴 CA 证书，不能填写服务器文件路径', async () => {
        useAuth.mockReturnValue({ user: { id: 1, tenant_id: 2 }, role: 'admin', can: () => true });
        await render();
        await click('连接与同步配置');
        expect(container.querySelector('[name="ca_file"]')).toBeNull();
        expect(container.querySelector('[name="ca_cert_pem"]')).toBeTruthy();
    });

    it('展示统计、人员与部门，搜索和分页由服务端处理', async () => {
        await render();
        for (const label of ['集团 AD 已启用', 'LDAPS', '每天 02:00', '覆盖部门数', 'E1001', '测试主管', '现场操作员']) {
            expect(container.textContent).toContain(label);
        }
        await change('input[name="q"]', 'E1001');
        await click('搜索');
        await change('select', 'active');
        await click('下一页');
        const url = new URL(api.mock.calls.at(-1)[0], 'https://ad.example.invalid');
        expect(url.searchParams.get('q')).toBe('E1001');
        expect(url.searchParams.get('status')).toBe('active');
        expect(url.searchParams.get('page')).toBe('2');
        await click('同步记录');
        await click('目录人员');
        expect(container.querySelector('input[name="q"]').value).toBe('E1001');
    });

    it('岗位映射使用十项业务预设并独立保存默认权限与启用产线，不带连接草稿', async () => {
        await render();
        await click('连接与同步配置');
        expect(container.querySelector('[name="ca_file"]')).toBeTruthy();
        await change('[name="server"]', 'ldaps://other.example.invalid');
        await click('角色映射规则');
        const presets = [...container.querySelectorAll('button[aria-pressed].mes-check-pill')];
        expect(presets).toHaveLength(12);
        expect(presets.filter((button) => !button.disabled)).toHaveLength(10);
        expect(presets.filter((button) => button.disabled).map((button) => button.textContent)).toEqual(['售后追溯', '系统管理员']);
        await click('生产主管');
        await toggle('查看工单');
        await change('[name="default_line_assignment"]', 'selected_lines');
        await toggle('L01 · 装配线');
        await click('保存规则并自动应用');
        expect(api).toHaveBeenCalledWith(endpoint + '/config', { method: 'PUT', body: {
            default_role_name: 'Supervisor', default_workbench_permissions: ['execution.supervise', 'view work orders'],
            default_line_assignment: 'selected_lines', default_line_ids: [7],
        } });
        await click('连接与同步配置');
        expect(container.querySelector('[name="server"]').value).toBe('ldaps://other.example.invalid');
    });

    it('默认分配只列出启用产线，原有失效选项可明确移除', async () => {
        const configured = { ...overview, config: { ...overview.config, default_line_assignment: 'selected_lines', default_line_ids: [7, 8] },
            lines: [...overview.lines, { id: 8, name: '已停用示例线', code: 'L02', is_active: false }] };
        api.mockImplementation(async (url) => url === endpoint ? { data: configured } : { data: { items: [], departments: [] }, meta });
        await render();
        await click('角色映射规则');
        expect(container.textContent).not.toContain('已停用示例线');
        expect(container.textContent).toContain('默认产线中有 1 条已停用或删除');
        await click('移除失效产线');
        await click('保存规则并自动应用');
        expect(api).toHaveBeenCalledWith(endpoint + '/config', { method: 'PUT', body: { default_line_ids: [7] } });
    });

    it('新增规则要求有效条件，部门可从目录选择，关键字按顺序去重并支持模块细调', async () => {
        await render();
        await click('角色映射规则');
        await click('新增规则');
        const dialog = container.querySelector('dialog');
        expect(dialog.querySelector('datalist option').value).toBe('集团/制造');
        expect(dialog.querySelectorAll('button.mes-check-pill:enabled')).toHaveLength(10);
        await change('[name="rule_name"]', ' 工艺工程师 ');
        await change('[name="dept_prefix"]', ' / ');
        await click('确定规则', dialog);
        expect(dialog.textContent).toContain('请至少填写一个部门前缀或岗位关键字');
        await change('[name="dept_prefix"]', ' /制造部/示例一厂/ ');
        await change('[name="title_keywords"]', '工艺工程师, 工艺技术员， 工艺工程师');
        await click('工艺工程师', dialog);
        await toggle('创建工单', dialog);
        await toggle('L01 · 装配线', dialog);
        await click('确定规则', dialog);
        expect(container.querySelector('ol').textContent).toContain('工艺技术员');
        expect(container.querySelector('ol').textContent).toContain('工作台权限 3 项');
        await click('按规则重算全部人员（含手动调整）');
        expect(container.querySelector('[role="alertdialog"]')).toBeNull();
        await click('保存规则并自动应用');
        expect(api).toHaveBeenCalledWith(endpoint + '/config', { method: 'PUT', body: { role_mapping_rules: [{
            name: '工艺工程师', dept_prefix: '制造部/示例一厂', title_keywords: ['工艺工程师', '工艺技术员'], role_name: 'Operator',
            workbench_permissions: ['execution.engineer', 'view work orders', 'create work orders'], line_ids: [7],
        }] } });
    });

    it('映射规则支持上移下移、编辑、删除，提交顺序与页面优先级一致', async () => {
        const rules = ['甲', '乙', '丙'].map((name) => ({
            name, dept_prefix: '制造部', title_keywords: [], role_name: 'Operator', workbench_permissions: [], line_ids: [],
        }));
        const configured = { ...overview, config: { ...overview.config, role_mapping_rules: rules } };
        api.mockImplementation(async (url) => url === endpoint ? { data: configured } : { data: { items: [], departments: [] }, meta });
        await render();
        await click('角色映射规则');
        const row = (i) => container.querySelectorAll('ol > li')[i];
        await click('上移', row(1));
        expect(row(0).textContent).toContain('1. 乙');
        await click('下移', row(1));
        expect(row(2).textContent).toContain('3. 甲');
        await click('编辑', row(0));
        await change('[name="rule_name"]', '乙优先');
        await click('确定规则');
        await click('删除', row(2));
        await click('目录人员');
        await click('角色映射规则');
        expect(container.querySelectorAll('ol > li')).toHaveLength(2);
        await click('保存规则并自动应用');
        expect(api).toHaveBeenCalledWith(endpoint + '/config', { method: 'PUT', body: {
            role_mapping_rules: [{ ...rules[1], name: '乙优先' }, rules[2]],
        } });
    });

    it('批量覆盖手动分配必须二次确认并反馈人数', async () => {
        await render();
        await click('角色映射规则');
        await click('按规则重算全部人员（含手动调整）');
        expect(container.querySelector('[role="alertdialog"]').textContent).toContain('清除手动调整');
        await click('取消');
        expect(api.mock.calls.some(([url]) => url.endsWith('/apply-role-rules'))).toBe(false);
        await click('按规则重算全部人员（含手动调整）');
        await click('确认重算');
        expect(api).toHaveBeenCalledWith(endpoint + '/apply-role-rules', { method: 'POST', body: { include_customized: true } });
        expect(container.textContent).toContain('已更新 8 人，跳过管理员 1 人');
    });

    it('个人配置提供完整十二项岗位预设并展示来源和权限数，登录例外与权限可一起修改', async () => {
        const target = { ...person, ad_matched_rule: '工艺工程师', workbench_permissions: ['execution.engineer'] };
        api.mockImplementation(async (url) => url === endpoint ? { data: overview } : { data: { items: [target] }, meta });
        await render();
        expect(container.querySelector('table').textContent).toContain('规则：工艺工程师');
        expect(container.querySelector('table').textContent).toContain('工作台直接权限 1 项');
        await click('配置权限与登录例外');
        const dialog = container.querySelector('dialog');
        expect(dialog.querySelectorAll('button.mes-check-pill:enabled')).toHaveLength(12);
        await click('生产主管', dialog);
        await toggle('查看工单', dialog);
        await toggle('L01 · 装配线', dialog);
        await change('[name="ad_login_override"]', 'deny');
        await click('保存权限');
        expect(api).toHaveBeenCalledWith(endpoint + '/users/2', { method: 'PATCH', body: {
            role_ids: [4], workbench_permissions: ['execution.supervise', 'view work orders'], line_ids: [7],
            ad_login_override: 'deny', ad_login_override_reason: null,
        } });
    });

    it('手动调整可恢复规则分配，管理员没有恢复入口', async () => {
        const items = [{ ...person, ad_rights_customized: true }, { ...person, id: 3, role_ids: [3], ad_rights_customized: true }];
        api.mockImplementation(async (url) => url === endpoint ? { data: overview } : { data: { items }, meta });
        await render();
        const rows = () => container.querySelectorAll('tbody tr');
        expect(rows()[0].textContent).toContain('手动调整');
        await click('配置权限与登录例外', rows()[0]);
        await click('恢复按规则自动分配');
        expect(api).toHaveBeenCalledWith(endpoint + '/users/2', { method: 'PATCH', body: { reset_rights_to_rules: true } });
        await click('配置权限与登录例外', rows()[1]);
        expect(container.querySelector('dialog').textContent).not.toContain('恢复按规则自动分配');
    });

    it('已混用售后和内部角色的记录须先解除冲突才能保存', async () => {
        const items = [{ ...person, role_ids: [1, 2] }];
        api.mockImplementation(async (url) => url === endpoint ? { data: overview } : { data: { items }, meta });
        await render();
        await click('配置权限与登录例外');
        await toggle('L01 · 装配线');
        expect(container.textContent).toContain('售后账号必须单独使用售后角色');
        expect(container.querySelector('dialog button[type="submit"]').disabled).toBe(true);
        await toggle('售后追溯');
        expect(container.querySelector('dialog button[type="submit"]').disabled).toBe(false);
    });

    it('工作台登录开关、角色互斥与产线弹窗提交最小变更', async () => {
        await render();
        await click('已开启');
        expect(api).toHaveBeenCalledWith(`${endpoint}/users/2`, { method: 'PATCH', body: { workbench_login_enabled: false } });
        await click('配置权限与登录例外');
        const dialog = container.querySelector('dialog');
        expect(dialog.querySelector('button[type="submit"]').disabled).toBe(true);
        await toggle('售后追溯', dialog);
        expect(dialog.textContent).toContain('售后追溯账号仅可查看售后追溯资料');
        expect([...dialog.querySelectorAll('input[type="checkbox"]:checked')].map((box) => box.parentElement.textContent)).toEqual(['售后追溯']);
        await toggle('现场操作员', dialog);
        await toggle('L01 · 装配线', dialog);
        await click('保存权限');
        expect(api).toHaveBeenCalledWith(`${endpoint}/users/2`, { method: 'PATCH', body: { line_ids: [7] } });
    });

    it('角色与产线保存失败时只在弹窗中提示一次', async () => {
        await render();
        await click('配置权限与登录例外');
        await toggle('L01 · 装配线');
        const reason = '角色权限已发生变化';
        api.mockRejectedValueOnce(new Error(reason));
        await click('保存权限');
        expect(container.querySelector('dialog').textContent).toContain(reason);
        expect(container.textContent.split(reason)).toHaveLength(2);
    });

    it('本人及已停用账号的开关禁用，关闭态明确说明开启操作', async () => {
        const items = [{ ...person, id: 1 }, { ...person, ad_disabled: true, workbench_login_enabled: false },
            { ...person, id: 3, workbench_login_enabled: false }];
        api.mockImplementation(async (url) => url === endpoint ? { data: overview } : { data: { items, departments: [] }, meta });
        await render();
        const switches = [...container.querySelectorAll('[role="switch"]')];
        expect(switches.map((node) => node.disabled)).toEqual([true, true, false]);
        expect(switches[2].title).toBe('点击后允许该员工登录工作台');
        await act(async () => { switches[0].click(); switches[1].click(); });
        expect(api.mock.calls.some(([, options]) => options?.method === 'PATCH')).toBe(false);
    });

    it('空草稿不能测试，清空证书时禁用输入并按空端口提交', async () => {
        await render();
        await click('连接与同步配置');
        const draftTest = [...container.querySelectorAll('button')].find((button) => button.textContent === '使用当前草稿测试连通性');
        expect(draftTest.disabled).toBe(true);
        await click('使用当前草稿测试连通性');
        expect(api.mock.calls.some(([url]) => url.endsWith('test-connection'))).toBe(false);
        await change('[name="port"]', '636');
        await change('[name="port"]', '');
        await change('[name="ca_cert_pem"]', '示例证书');
        const clear = [...container.querySelectorAll('label')].find((node) => node.textContent.includes('清空已保存的 PEM')).querySelector('input');
        await act(async () => clear.click());
        const pem = container.querySelector('[name="ca_cert_pem"]');
        expect(pem.value).toBe('');
        expect(pem.disabled).toBe(true);
        expect(draftTest.disabled).toBe(false);
        await click('使用当前草稿测试连通性');
        expect(api).toHaveBeenCalledWith(endpoint + '/test-connection', {
            method: 'POST', body: { port: null, clear_ca_cert_pem: true, ca_cert_pem: '' },
        });
        await act(async () => clear.click());
        expect(pem.disabled).toBe(false);
    });

    it('区分草稿测试与已保存配置，密码和证书不回显，保存后清除输入', async () => {
        await render();
        await click('连接与同步配置');
        const password = container.querySelector('[name="bind_password"]');
        expect(password.type).toBe('password');
        expect(password.value).toBe('');
        expect(password.placeholder).toContain('留空保持不变');
        expect(container.querySelector('[name="ca_cert_pem"]').value).toBe('');
        expect(container.querySelector('option[value="Admin"]')).toBeNull();
        await change('[name="port"]', '636');
        await click('使用当前草稿测试连通性');
        expect(api).toHaveBeenCalledWith(`${endpoint}/test-connection`, { method: 'POST', body: { port: 636 } });
        expect(container.textContent).toContain('组织单元 5 个');
        await click('测试 AD 连通性');
        expect(api).toHaveBeenCalledWith(`${endpoint}/test-connection`, { method: 'POST', body: {} });
        const value = crypto.randomUUID();
        await change('[name="bind_password"]', value);
        await click('保存配置');
        expect(api).toHaveBeenCalledWith(`${endpoint}/config`, { method: 'PUT', body: { port: 636, bind_password: value } });
        expect(password.value).toBe('');
        expect(container.textContent).not.toContain(value);
    });

    it('按草稿浏览组织单元，筛选、勾选和手动添加白名单，按需设置同步范围', async () => {
        await render();
        expect(container.textContent).toContain('全员可登录');
        await click('连接与同步配置');
        await change('[name="login_access_policy"]', 'dept_whitelist');
        expect(container.textContent).toContain('当前未勾选任何允许登录部门，保存后除单人放行外，所有 AD 人员将无法登录工作台。');
        await click('从 AD 读取组织架构');
        expect(api).toHaveBeenCalledWith(endpoint + '/ous', { method: 'POST', body: { login_access_policy: 'dept_whitelist' } });
        expect(container.textContent).toContain('在职员工 12 人');
        expect(container.textContent).toContain('直属 2 人 · 含子部门 9 人');
        await change('[name="ou_search"]', '示例一厂');
        const list = container.querySelector('[aria-label="组织单元"]');
        expect(list.querySelectorAll('li')).toHaveLength(1);
        expect(list.textContent).not.toContain('示例研发部');
        const check = list.querySelector('input');
        await act(async () => check.click());
        expect(container.textContent).not.toContain('当前未勾选');
        await act(async () => check.click());
        expect(container.textContent).toContain('当前未勾选');
        await act(async () => check.click());
        await change('[name="manual_dept_path"]', ' /示例研发部/ ');
        await click('添加部门');
        const selected = container.querySelector('[aria-label="已选部门"]');
        expect(selected.textContent).toContain('示例研发部');
        await change('[name="manual_dept_path"]', '示例研发部');
        await click('添加部门');
        expect(container.textContent).toContain('该部门已在白名单中');
        await act(async () => selected.querySelector('[aria-label="移除部门 示例研发部"]').click());
        await click('设为同步范围');
        expect(container.querySelector('[name="sync_base_dn"]').value).toBe(organization.items[0].dn);
        await click('保存配置');
        expect(api).toHaveBeenCalledWith(endpoint + '/config', { method: 'PUT', body: {
            login_access_policy: 'dept_whitelist', allowed_dept_prefixes: [plant], sync_base_dn: organization.items[0].dn,
        } });
    });

    it('可读取已保存的组织架构，草稿连接失败时只显示一条错误', async () => {
        api.mockImplementation(async (url) => {
            if (url === endpoint) return { data: { ...overview, config: {
                ...overview.config, login_access_policy: 'dept_whitelist', allowed_dept_prefixes: [plant],
            } } };
            if (url === endpoint + '/ous') return { data: organization };
            return { data: { items: [], departments: [] }, meta };
        });
        await render();
        expect(container.textContent).toContain('部门白名单（已选 1 个部门）');
        await click('连接与同步配置');
        await click('从 AD 读取组织架构');
        expect(api).toHaveBeenCalledWith(endpoint + '/ous', { method: 'POST', body: {} });
        expect(container.querySelector('[aria-label="组织单元"] input').checked).toBe(true);
        await change('[name="server"]', 'ldaps://other.example.invalid');
        expect(container.querySelector('[aria-label="组织单元"]')).toBeNull();
        const reason = '必须重新填写只读账号密码';
        api.mockRejectedValueOnce(new Error(reason));
        await click('从 AD 读取组织架构');
        expect(container.textContent.split(reason)).toHaveLength(2);
        expect(api).toHaveBeenCalledWith(endpoint + '/ous', { method: 'POST', body: { server: 'ldaps://other.example.invalid' } });
    });

    it('目录筛选与登录来源标签可区分白名单和个人例外', async () => {
        const items = ['whitelist', 'outside_whitelist', 'override_allow', 'override_deny', 'ad_disabled'].map((source, index) => ({
            ...person, id: 10 + index, login_policy_source: source, ad_disabled: source === 'ad_disabled',
            ad_login_override_reason: source === 'override_allow' ? '跨部门协作' : null,
        }));
        api.mockImplementation(async (url) => url === endpoint ? { data: overview } : { data: { items, departments: [] }, meta });
        await render();
        for (const label of ['白名单放行', '白名单外', '个人放行', '个人禁止', 'AD 已停用', '跨部门协作']) {
            expect(container.querySelector('table').textContent).toContain(label);
        }
        for (const status of ['whitelisted', 'outside_whitelist', 'override']) {
            await change('[name="status"]', status);
            expect(api.mock.calls.at(-1)[0]).toContain('status=' + status);
        }
    });

    it.each(['allow', 'deny'])('配置个人登录例外与原因 %s', async (override) => {
        await render();
        await click('配置权限与登录例外');
        expect(container.querySelector('[name="ad_login_override_reason"]')).toBeNull();
        await change('[name="ad_login_override"]', override);
        await change('[name="ad_login_override_reason"]', ' 跨部门协作 ');
        await click('保存权限');
        expect(api).toHaveBeenCalledWith(endpoint + '/users/2', { method: 'PATCH', body: {
            ad_login_override: override, ad_login_override_reason: '跨部门协作',
        } });
    });

    it('AD 停用后不可选择放行，恢复继承时显式提交空值', async () => {
        const target = { ...person, ad_disabled: true, workbench_login_enabled: false, ad_login_override: 'deny', ad_login_override_reason: '权限调整' };
        api.mockImplementation(async (url) => url === endpoint ? { data: overview } : { data: { items: [target], departments: [] }, meta });
        await render();
        await click('配置权限与登录例外');
        expect(container.querySelector('[name="ad_login_override"] option[value="allow"]').disabled).toBe(true);
        expect(container.querySelector('[name="ad_login_override_reason"]').value).toBe('权限调整');
        await change('[name="ad_login_override"]', '');
        expect(container.querySelector('[name="ad_login_override_reason"]')).toBeNull();
        await click('保存权限');
        expect(api).toHaveBeenCalledWith(endpoint + '/users/2', { method: 'PATCH', body: {
            ad_login_override: null,
        } });
    });

    it('同步 503 与最近执行记录的相同报错只显示一次', async () => {
        const message = '集团目录连接或查询失败';
        const failed = { ...run, status: 'failed', error_message: message };
        api.mockImplementation(async (url) => {
            if (url === endpoint + '/sync') throw Object.assign(new Error(message), { status: 503 });
            if (url === endpoint) return { data: { ...overview, recent_runs: [failed] } };
            return { data: { items: [person] }, meta };
        });
        await render();
        await click('立即同步目录');
        expect(container.textContent.split(message)).toHaveLength(2);
    });

    it('同步冲突反馈、记录明细及翻页可用', async () => {
        await render();
        api.mockRejectedValueOnce(new Error('集团 AD 同步正在进行中，请稍后再试。'));
        await click('立即同步目录');
        expect(container.textContent).toContain('集团 AD 同步正在进行中');
        await click('立即同步目录');
        expect(container.textContent).toContain('冲突 1');
        await click('同步记录');
        expect(container.textContent).toContain('测试管理员');
        expect(container.querySelector('details').textContent).toContain('E***21 · 工号重复');
        await click('下一页');
        expect(api.mock.calls.at(-1)[0]).toContain('/runs?page=2');
    });

    it.each([true, false])('登录页按集团 AD 开关显示工号提示 %s', async (enabled) => {
        useAuth.mockReturnValue({ status: 'guest' });
        api.mockResolvedValue({ data: { ad_enabled: enabled, pin_enabled: false } });
        await render(<LoginPage />);
        expect(container.querySelector('[name="username"]').labels[0].textContent).toBe(enabled ? '工号 / 账号' : '账号');
        expect(container.textContent.includes('支持集团工号与域密码登录')).toBe(enabled);
    });

    it.each([false, true])('通用用户编辑不显示或提交 AD 密码字段，域停用状态为 %s', async (disabled) => {
        const profile = { ...person, username: 'E1001', roles: [overview.roles[0]], account_type: 'user', auth_source: 'ad',
            workbench_login_enabled: !disabled, ad_disabled: disabled };
        api.mockImplementation(async (url) => {
            if (url.includes('/roles?')) return { data: overview.roles };
            if (url.endsWith('/terminals')) return { data: { lines: overview.lines, stations: [] } };
            if (url.includes('/users?')) return { data: [profile], meta };
            return { data: profile };
        });
        await render(<SettingsPage />, '/settings?tab=users');
        await click('编辑');
        const editor = container.querySelector('dialog');
        expect(editor.textContent).toContain('集团 AD 账号密码由集团域控管理');
        expect(editor.querySelector('[name="password"]')).toBeNull();
        expect(editor.querySelector('[name="force_password_change"]')).toBeNull();
        expect(editor.textContent).not.toContain('下次登录时更新密码');
        expect(editor.querySelector('select').disabled).toBe(true);
        const login = [...editor.querySelectorAll('label')].find((node) => node.textContent.includes('允许密码登录工作台'));
        expect(login.querySelector('input').disabled).toBe(disabled);
        await click('保存用户');
        const patch = api.mock.calls.find(([, options]) => options?.method === 'PATCH');
        expect(patch[1].body).toMatchObject({ username: 'E1001', account_type: 'user' });
        expect(patch[1].body).not.toHaveProperty('password');
        expect(patch[1].body).not.toHaveProperty('force_password_change');
    });

    it('域账号保留 PIN 与双因素设置并隐藏本地改密表单', async () => {
        useAuth.mockReturnValue({ user: { id: 2, auth_source: 'ad' }, role: 'operator', can: () => false });
        await render(<SettingsPage />);
        expect(container.textContent).toContain('请通过集团域账号系统修改');
        expect(container.querySelector('[name="new_password"]')).toBeNull();
        expect(container.textContent).toContain('PIN');
        expect(container.textContent).toContain('双因素');
    });
});
