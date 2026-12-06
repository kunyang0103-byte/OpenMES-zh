import { describe, expect, it } from 'vitest';
import { resolveRoleHome } from '../lib/auth.jsx';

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
        ['operator', '/mes/terminal'],
        ['tester', '/mes/terminal'],
        ['admin', '/mes'],
    ])('resolves %s to %s', (role, destination) => {
        expect(resolveRoleHome(role)).toBe(destination);
    });

    it('normalizes role names and gives multi-role users one deterministic home', () => {
        expect(resolveRoleHome([{ name: 'After Sales' }])).toBe('/mes/trace');
        expect(resolveRoleHome(['Operator', 'Admin'])).toBe('/mes');
        expect(resolveRoleHome(['Admin', 'Operator'])).toBe('/mes');
    });
});
