import { describe, expect, it } from 'vitest';
import { connectionProblem, routeGraph, simulateRoute, terminalSteps } from './routeGraph';

const steps = ['label', 'assembly', 'test', 'final'].map((id) => ({ id }));
const edges = [
    { from: 'label', to: 'assembly' }, { from: 'label', to: 'test' },
    { from: 'assembly', to: 'final' }, { from: 'test', to: 'final' },
];

describe('route canvas', () => {
    it('shows implicit legacy sequencing without changing an explicit empty graph', () => {
        expect(routeGraph({ steps }).edges).toEqual([
            { from: 'label', to: 'assembly' }, { from: 'assembly', to: 'test' }, { from: 'test', to: 'final' },
        ]);
        expect(routeGraph({ steps, graph: { version: 1, edges: [] } }).edges).toEqual([]);
    });

    it('rejects cyclic and duplicate links and ignores the link under reconnection', () => {
        expect(connectionProblem(steps, edges, { from: 'final', to: 'label' })).toContain('循环');
        expect(connectionProblem(steps, edges, edges[0])).toContain('已存在');
        expect(connectionProblem(steps, edges, edges[0], 'label--assembly')).toBe('');
        expect(connectionProblem(steps, edges, { from: 'test', to: 'assembly' })).toBe('');
    });

    it('waits for both parallel branches at a join', () => {
        const graph = routeGraph({ steps, graph: { edges } });
        const afterLabel = simulateRoute(steps, graph, {}, new Set(['label']));
        expect(afterLabel.assembly.status).toBe('ready');
        expect(afterLabel.test.status).toBe('ready');
        expect(afterLabel.final.waiting).toEqual(['assembly', 'test']);
        const afterAssembly = simulateRoute(steps, graph, {}, new Set(['label', 'assembly']));
        expect(afterAssembly.final.waiting).toEqual(['test']);
        const afterBoth = simulateRoute(steps, graph, {}, new Set(['label', 'assembly', 'test']));
        expect(afterBoth.final.status).toBe('ready');
    });

    it('contracts consecutive skipped nodes onto the next applicable operation', () => {
        const graph = routeGraph({ steps, graph: {
            edges: routeGraph({ steps }).edges,
            options: [{ id: 'fixture', selected: 'standard' }],
            conditions: ['assembly', 'test'].map((step_id) => ({ step_id, option: 'fixture', equals: 'premium' })),
        } });
        const initial = simulateRoute(steps, graph, {}, new Set());
        expect(initial.test.status).toBe('skipped');
        expect(initial.final.waiting).toEqual(['label']);
        const continued = simulateRoute(steps, graph, {}, new Set(['label']));
        expect(continued.final.status).toBe('ready');
        expect(terminalSteps(steps, continued).map(({ id }) => id)).toEqual(['final']);
    });

    it('keeps separate applicable ends visible until they all finish', () => {
        const branchSteps = steps.slice(0, 3);
        const graph = routeGraph({ steps: branchSteps, graph: { edges: edges.slice(0, 2) } });
        const simulation = simulateRoute(branchSteps, graph, {}, new Set(['label', 'assembly']));
        expect(terminalSteps(branchSteps, simulation).map(({ id }) => id)).toEqual(['assembly', 'test']);
        expect(simulation.assembly.status).toBe('done');
        expect(simulation.test.status).toBe('ready');
    });
});
