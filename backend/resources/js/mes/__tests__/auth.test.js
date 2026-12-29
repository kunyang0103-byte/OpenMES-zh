import { describe, expect, it } from 'vitest';
import { resolveRoleHome } from '../lib/auth.jsx';
import { canAccessPage, navigationGroups, pages } from '../lib/navigation.js';

function access(permissions, role = 'custom') {
    return { user: { id: 7 }, role, hasAny: (grants) => grants.some((grant) => permissions.includes(grant)) };
}

describe('MES role destinations', () => {
    it.each([
        ['after-sales', '/mes/trace'],
        ['engineer', '/mes/engineering/products'],
        ['pmc', '/mes/planning'],
        ['receiving', '/mes/warehouse/issues'],
        ['warehouse', '/mes/warehouse/issues'],
        ['quality', '/mes/quality'],
        ['fqc', '/mes/quality'],
        ['shipping', '/mes/shipping'],
        ['supervisor', '/mes/wallboard'],
        ['operator', '/mes/orders'],
        ['tester', '/mes/orders'],
        ['admin', '/mes'],
    ])('resolves %s to %s', (role, destination) => {
        expect(resolveRoleHome(role)).toBe(destination);
    });

    it('normalizes role names and gives multi-role users one deterministic home', () => {
        expect(resolveRoleHome([{ name: 'After Sales' }])).toBe('/mes/trace');
        expect(resolveRoleHome(['Operator', 'Admin'])).toBe('/mes');
        expect(resolveRoleHome(['Admin', 'Operator'])).toBe('/mes');
    });

    it.each([
        ['Receiving', 'user', '/mes/warehouse/receiving'],
        ['Custom', 'user', '/mes/quality?tab=analytics'],
        ['Operator', 'workstation', '/mes/terminal'],
        [[], 'workstation', '/mes/terminal'],
    ])('uses an assigned workspace for %j (%s)', (roles, accountType, destination) => {
        expect(resolveRoleHome(roles, destination, accountType)).toBe(destination);
    });

    it.each(['/mes/login', '/mes/../login', '/mes//outside', '/mes/unknown', 'https://example.invalid/mes/terminal'])(
        'ignores invalid server homes such as %s', (home) => {
            expect(resolveRoleHome('Operator', home)).toBe('/mes/orders');
        },
    );

    it.each([
        ['tab:materials', '/mes/engineering/materials'],
        ['execution.route.edit_quality', '/mes/engineering/routes/42'],
        ['execution.route.edit_ehs', '/mes/engineering/routes'],
        ['execution.route.edit_tools', '/mes/engineering/routes'],
        ['tab:structure', '/mes/engineering/lines'],
        ['tab:warehouse', '/mes/warehouse/issues'],
        ['warehouse.issue', '/mes/warehouse/issues'],
        ['warehouse.inventory', '/mes/warehouse/inventory'],
        ['tab:connectivity', '/mes/connectivity'],
        ['tab:machine_counters', '/mes/connectivity'],
    ])('自定义角色可通过 %s 打开指定工作台', (permission, home) => {
        expect(resolveRoleHome('Custom', home, 'user', access([permission]))).toBe(home);
    });

    it('角色默认页或服务端地址不可用时选择可访问的工作台', () => {
        expect(resolveRoleHome('Engineer', '/mes/engineering/materials', 'user', access(['tab:materials'], 'engineer')))
            .toBe('/mes/engineering/materials');
        for (const home of [undefined, '/mes', '/mes/orders', '/mes/trace?view=internal', '/mes/unknown']) {
            expect(resolveRoleHome('Custom', home, 'user', access(['trace.after-sales']))).toBe('/mes/settings');
        }
        expect(resolveRoleHome('Operator', '/mes/orders', 'workstation', access(['view work orders']))).toBe('/mes/terminal');
    });

    it.each(['create work orders', 'edit work orders', 'approve work order changes', 'execution.supervise'])(
        '仅授予 %s 时可以查看变更队列，不能进入工单详情或预装工作台', (grant) => {
            const auth = access([grant]);
            expect(canAccessPage(pages.orders, auth)).toBe(true);
            expect(canAccessPage(pages.order, auth)).toBe(false);
            expect(canAccessPage(pages.preassembly, auth)).toBe(false);
        },
    );

    it.each(['admin', 'supervisor'])('%s 缺少工单查看权限时仍能处理变更队列', (role) => {
        const auth = access([], role);
        expect(canAccessPage(pages.orders, auth)).toBe(true);
        expect(canAccessPage(pages.order, auth)).toBe(false);
        expect(canAccessPage(pages.preassembly, auth)).toBe(false);
    });

    it.each(['admin', 'supervisor', 'operator', 'tester', 'warehouse-manager', 'custom'])(
        '%s 的工单查看权限独立于预装计划权限', (role) => {
            const auth = access(['view work orders'], role);
            expect(canAccessPage(pages.orders, auth)).toBe(true);
            expect(canAccessPage(pages.order, auth)).toBe(true);
            expect(canAccessPage(pages.preassembly, auth)).toBe(false);
            for (const grant of ['create work orders', 'edit work orders', 'execution.supervise']) {
                expect(canAccessPage(pages.preassembly, access([grant, 'view work orders'], role))).toBe(true);
            }
        },
    );

    it.each(['execution.operate', 'execution.quality'])('仅授予 %s 仍可作业和检验预装件', (grant) => {
        expect(canAccessPage(pages.preassembly, access([grant]))).toBe(true);
        expect(canAccessPage(pages.preassembly, access([grant], 'after-sales'))).toBe(false);
    });

    it('uses a distinct icon for each sidebar group and page', () => {
        const icons = [...navigationGroups, ...Object.values(pages)].map((item) => item.icon);
        expect(new Set(icons).size).toBe(icons.length);
    });

    it.each([
        ['execution.quality', true, true],
        ['tab:production', true, true],
        ['tab:product_engineering', true, false],
        ['tab:structure', false, true],
    ])('aligns the engineering links with %s', (grant, products, lines) => {
        const auth = { hasAny: (permissions) => permissions.includes(grant) };
        expect(canAccessPage(pages.products, auth)).toBe(products);
        expect(canAccessPage(pages.lines, auth)).toBe(lines);
    });

    it('limits workstation accounts to the terminal, even with overlapping grants', () => {
        const auth = { role: 'operator', hasAny: () => true, user: { id: 7, account_type: 'workstation' } };
        expect(canAccessPage(pages.terminal, auth)).toBe(true);
        expect(canAccessPage(pages.settings, auth)).toBe(false);
        expect(canAccessPage(pages.materials, auth)).toBe(false);
        expect(canAccessPage(pages.preassembly, auth)).toBe(false);
        expect(canAccessPage(pages.orders, auth)).toBe(false);
    });
});
