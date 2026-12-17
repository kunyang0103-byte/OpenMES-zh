import { describe, expect, it } from 'vitest';
import { resolveRoleHome } from '../lib/auth.jsx';
import { canAccessPage, navigationGroups, pages } from '../lib/navigation.js';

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
    });
});
