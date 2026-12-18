// @vitest-environment jsdom
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import StepStudioDrawer from '../pages/engineering/route-designer/StepStudioDrawer.jsx';
import {
    computeRouteIssues,
    resolvedBomRows,
    validIssueSteps,
} from '../pages/engineering/route-designer/routeCatalog.js';
import {
    mandatoryUpstreamSteps,
    normalizeDesign,
    renameStepReferences,
    sanitizeDesignForSave,
} from '../pages/engineering/routeGraphHelper.js';

let container;
let root;

const catalogData = {
    lines: [{ id: 1, name: 'CDU 装配线' }],
    stations: [
        { id: 101, line_id: 1, code: 'ST-WRAP', name: '板换包棉工位' },
        { id: 102, line_id: 1, code: 'ST-MOUNT', name: '板换装配工位' },
    ],
    capabilities: [],
    crafts: [],
    actions: [
        { id: 1, code: 'LABEL', name: '首次贴码并回扫', version: 1, kind: 'unit_label_confirm' },
        { id: 2, code: 'TIMED', name: '登记开工', version: 1, kind: 'timed_operation' },
        { id: 3, code: 'BIND', name: '物料扫码安装', version: 1, kind: 'material_bind' },
        { id: 4, code: 'FINISH', name: '扫码完工', version: 1, kind: 'finish_step' },
        { id: 5, code: 'PACK', name: '包装入库', version: 1, kind: 'pack_to_stock' },
    ],
    materials: [
        { id: 501, code: 'MAT-HX-01', name: '板式换热器', tracking_type: 'serial' },
    ],
    template_bom: [],
    inspection_presets: [],
};

function buildDesign(bomOverrides = {}) {
    return {
        title: 'CDU 板换跨工序测试路线',
        source: 'trial',
        line_id: 1,
        fqc: ['外观合格'],
        steps: [
            {
                id: 'step_label', number: 10, name: '产品贴码', responsible: '装配员', station_id: 101,
                actions: [{ id: 'a1', action_version_id: 1 }, { id: 'a2', action_version_id: 4 }],
            },
            {
                id: 'step_wrap', number: 20, name: '板换包棉', responsible: '预装员', station_id: 101, stage: 'offline',
                actions: [{ id: 'a3', action_version_id: 2 }, { id: 'a4', action_version_id: 4 }],
            },
            {
                id: 'step_mount', number: 30, name: '板换装配', responsible: '装配员', station_id: 102, stage: 'online',
                actions: [{ id: 'a5', action_version_id: 2 }, { id: 'a6', action_version_id: 3 }, { id: 'a7', action_version_id: 4 }],
            },
        ],
        bom: [{
            id: 501, qty: '1', step_id: 'step_wrap', supply_mode: 'factory_consumable',
            ...bomOverrides,
        }],
        graph: {
            version: 1,
            edges: [
                { from: 'step_label', to: 'step_wrap' },
                { from: 'step_wrap', to: 'step_mount' },
            ],
            options: [],
            conditions: [],
            positions: {},
        },
    };
}

describe('跨工序「前序领料、后序绑码」前端逻辑与原地交互', () => {
    beforeEach(() => {
        globalThis.IS_REACT_ACT_ENVIRONMENT = true;
        container = document.createElement('div');
        document.body.appendChild(container);
        root = createRoot(container);
    });

    afterEach(async () => {
        await act(async () => root.unmount());
        container.remove();
        document.querySelectorAll('.rd2-pop, .rd2-overlay').forEach((el) => el.remove());
    });

    it('DAG 必经前置算法正确处理 all 合流、any 汇合与选配覆盖', () => {
        const steps = [
            { id: 's1', number: 10, name: '贴码', actions: [{ id: 'a1', action_version_id: 1 }] },
            { id: 's2', number: 20, name: '支线A', actions: [{ id: 'a2', action_version_id: 4 }] },
            { id: 's3', number: 30, name: '支线B', actions: [{ id: 'a3', action_version_id: 4 }] },
            { id: 's4', number: 40, name: '总装', join_mode: 'all', actions: [{ id: 'a4', action_version_id: 3 }] },
        ];
        const edges = [
            { from: 's1', to: 's2' },
            { from: 's1', to: 's3' },
            { from: 's2', to: 's4' },
            { from: 's3', to: 's4' },
        ];
        expect([...mandatoryUpstreamSteps(steps, edges, 's4')].sort()).toEqual(['s1', 's2', 's3']);
        expect([...mandatoryUpstreamSteps(steps, edges, 's3')]).toEqual(['s1']);

        const anySteps = steps.map((s) => (s.id === 's4' ? { ...s, join_mode: 'any' } : s));
        expect([...mandatoryUpstreamSteps(anySteps, edges, 's4')]).toEqual(['s1']);

        const catalogMap = new Map(catalogData.actions.map((a) => [a.id, a]));
        const design = {
            steps,
            graph: {
                edges,
                conditions: [{ step_id: 's2', option: 'opt', equals: 'pro' }],
            },
        };
        expect(validIssueSteps(design, 's4', catalogMap).map((s) => s.id)).toEqual(['s1', 's3']);
    });

    it('resolvedBomRows、sanitizeDesignForSave、renameStepReferences 与 computeRouteIssues 正确处理 issue_step_id', () => {
        const design = buildDesign({ step_id: 'step_mount', issue_step_id: 'step_wrap', supply_mode: 'factory_bind' });
        const rows = resolvedBomRows(design, catalogData);
        expect(rows[0].stepId).toBe('step_mount');
        expect(rows[0].issueStepId).toBe('step_wrap');
        expect(computeRouteIssues(design, catalogData)).toEqual([]);

        const renamed = renameStepReferences(design, 'step_wrap', 'step_hx_wrap');
        expect(renamed.bom[0].issue_step_id).toBe('step_hx_wrap');

        const cleaned = sanitizeDesignForSave({
            ...design,
            bom: [
                { id: 501, qty: '1', step_id: 'step_mount', issue_step_id: 'step_mount', supply_mode: 'factory_bind' },
                { id: 502, qty: '0', step_id: 'step_mount', issue_step_id: 'step_wrap', supply_mode: 'supplier_provided' },
            ],
        });
        expect(cleaned.bom[0]).not.toHaveProperty('issue_step_id');
        expect(cleaned.bom[1]).not.toHaveProperty('issue_step_id');

        const normalized = normalizeDesign({
            ...design,
            steps: design.steps.filter((s) => s.id !== 'step_wrap'),
        });
        expect(normalized.bom[0]).not.toHaveProperty('issue_step_id');
    });

    it('在「物料扫码安装」动作卡片原地一键选用前序已领物料，并在前序工序显示代领清单', async () => {
        function Harness() {
            const [design, setDesign] = useState(() => buildDesign());
            const [selectedId, setSelectedId] = useState('step_mount');
            const [tab, setTab] = useState('actions');
            const step = design.steps.find((s) => s.id === selectedId);

            const onUpdateBom = (type, payload) => {
                const rows = resolvedBomRows(design, catalogData);
                if (type === 'adoptPreIssued') {
                    setDesign((curr) => ({
                        ...curr,
                        bom: rows.map((row) => (row.uid === payload.uid ? {
                            ...row.entry,
                            step_id: payload.bindStepId,
                            issue_step_id: row.issueStepId ?? row.stepId,
                            supply_mode: 'factory_bind',
                        } : row.entry)),
                    }));
                } else if (type === 'setIssueStep') {
                    const uidSet = new Set(payload.uids);
                    setDesign((curr) => ({
                        ...curr,
                        bom: rows.map((row) => {
                            if (!uidSet.has(row.uid)) return row.entry;
                            const next = { ...row.entry };
                            if (!payload.issueStepId) delete next.issue_step_id;
                            else next.issue_step_id = payload.issueStepId;
                            return next;
                        }),
                    }));
                }
            };

            return (
                <>
                    <button type="button" data-testid="switch-wrap" onClick={() => { setSelectedId('step_wrap'); setTab('mats'); }}>
                        切到包棉
                    </button>
                    <StepStudioDrawer
                        step={step}
                        revisionId={1}
                        design={design}
                        data={catalogData}
                        tab={tab}
                        onTabChange={setTab}
                        onSelectStep={setSelectedId}
                        onUpdateBom={onUpdateBom}
                    />
                </>
            );
        }

        await act(async () => {
            root.render(<Harness />);
        });

        const pickBtn = [...container.querySelectorAll('button')].find((b) => b.textContent.includes('选用前序已领物料'));
        expect(pickBtn).toBeTruthy();
        await act(async () => {
            pickBtn.click();
        });

        const option = [...document.querySelectorAll('[role="option"]')].find((el) => el.textContent.includes('板式换热器'));
        expect(option).toBeTruthy();
        await act(async () => {
            option.click();
        });

        expect(container.textContent).toContain('板式换热器');
        expect(container.textContent).toContain('工序20领料');

        // 切换到前序工序「板换包棉」的物料页签，应展示本工序提前领料分组并可取消
        const switchBtn = container.querySelector('[data-testid="switch-wrap"]');
        await act(async () => {
            switchBtn.click();
        });
        expect(container.textContent).toContain('本工序提前领料 · 1 项');
        expect(container.textContent).toContain('→ 工序 30 板换装配 绑码');

        const cancelBtn = [...container.querySelectorAll('button')].find((b) => b.textContent.includes('取消提前领料'));
        expect(cancelBtn).toBeTruthy();
        await act(async () => {
            cancelBtn.click();
        });
        expect(container.textContent).not.toContain('本工序提前领料');
    });
});
