// @vitest-environment jsdom
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import StepInspectorDrawer from './StepInspectorDrawer.jsx';

let container;
let root;

const baseData = {
    selected_version: 0,
    stations: [
        { id: 101, line_id: 1, code: 'ST-01', name: '总装一号工位' },
    ],
    capabilities: [
        { id: 11, code: 'CAP-ASM', name: '总装能力' },
    ],
    crafts: [],
    actions: [
        { id: 2, code: 'CHECK-ITEM', name: '工序检查项', version: 1, kind: 'check_item', parameters: { label: '确认接地' } },
    ],
    inspection_presets: [],
};

function Harness({ initialStep, onStepSnapshot }) {
    const [design, setDesign] = useState(() => ({
        title: '旧版抽屉测试',
        line_id: 1,
        steps: [
            {
                id: 'step_c',
                number: 10,
                name: '过程检验',
                responsible: '质检员',
                actions: [{ id: 'act_chk', action_version_id: 2 }],
                ...initialStep,
            },
        ],
        graph: { edges: [], conditions: [], options: [] },
    }));

    const step = design.steps[0];
    onStepSnapshot?.(step);

    const handleChange = (updater) => {
        setDesign((curr) => ({
            ...curr,
            steps: curr.steps.map((s) => (s.id === step.id ? (typeof updater === 'function' ? updater(s) : updater) : s)),
        }));
    };

    return (
        <StepInspectorDrawer
            step={step}
            revisionId={34}
            data={baseData}
            design={design}
            problems={[]}
            readOnly={false}
            busy={false}
            onClose={() => {}}
            onChange={handleChange}
            onRename={() => {}}
            onRemove={() => {}}
            onCondition={() => {}}
            onSaveTemplate={() => {}}
        />
    );
}

function fieldByLabel(labelText) {
    const label = [...container.querySelectorAll('label')].find((el) => el.textContent.trim().startsWith(labelText));
    if (!label) throw new Error(`Missing label: ${labelText}`);
    return label.control ?? label.querySelector('input, select, textarea');
}

async function enter(input, value) {
    await act(async () => {
        const proto = input instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
        Object.getOwnPropertyDescriptor(proto, 'value').set.call(input, String(value));
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

async function selectValue(select, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set.call(select, String(value));
        select.dispatchEvent(new Event('change', { bubbles: true }));
    });
}

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.stubGlobal('matchMedia', () => ({
        matches: false,
        addEventListener() {},
        removeEventListener() {},
        addListener() {},
        removeListener() {},
    }));
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.unstubAllGlobals();
});

describe('StepInspectorDrawer — patchClean, role_headcount, and binding symmetry', () => {
    it('独立切换每日首件必检并保留每 N 台频次', async () => {
        let step;
        await act(async () => root.render(<Harness initialStep={{ ipqc_every: 3 }} onStepSnapshot={(value) => { step = value; }} />));
        await act(async () => fieldByLabel('每日首件必检').click());
        expect(step).toMatchObject({ ipqc_every: 3, ipqc_daily_first: true });
        await act(async () => fieldByLabel('每日首件必检').click());
        expect(step).toMatchObject({ ipqc_every: 3, ipqc_daily_first: false });
    });

    it('deletes empty keys via patchClean and normalizes role_headcount <= 0 to deleted', async () => {
        let latestStep;
        await act(async () => {
            root.render(
                <Harness
                    initialStep={{
                        stage: 'offline',
                        join_mode: 'any',
                        safety_notes: '注意安全',
                        ppe: ['绝缘手套'],
                        required_certifications: ['电工证'],
                        role_headcount: 3,
                        min_operators: 2,
                    }}
                    onStepSnapshot={(s) => { latestStep = s; }}
                />,
            );
        });

        await selectValue(fieldByLabel('生产阶段'), 'online');
        expect('stage' in latestStep).toBe(false);

        await selectValue(fieldByLabel('前置汇聚方式'), 'all');
        expect('join_mode' in latestStep).toBe(false);

        await enter(fieldByLabel('安全注意事项'), '');
        expect('safety_notes' in latestStep).toBe(false);

        await act(async () => container.querySelector('button[aria-label="移除 绝缘手套"]').click());
        expect('ppe' in latestStep).toBe(false);

        await act(async () => container.querySelector('button[aria-label="移除 电工证"]').click());
        expect('required_certifications' in latestStep).toBe(false);

        const headcountInput = fieldByLabel('岗位定编人数（可选）');
        await enter(headcountInput, '0');
        expect('role_headcount' in latestStep).toBe(false);
        await enter(headcountInput, '5');
        expect(latestStep.role_headcount).toBe(5);
        await enter(headcountInput, '');
        expect('role_headcount' in latestStep).toBe(false);

        const minOpInput = fieldByLabel('最少上岗人数（双人监护设为 2）');
        await enter(minOpInput, '1');
        expect('min_operators' in latestStep).toBe(false);
    });

    it('maintains capability/station binding symmetry when switching binding mode and picking options', async () => {
        let latestStep;
        await act(async () => {
            root.render(<Harness initialStep={{ capability_id: 11 }} onStepSnapshot={(s) => { latestStep = s; }} />);
        });

        const modeSelect = fieldByLabel('工位绑定方式');
        expect(modeSelect.value).toBe('capability');

        await selectValue(modeSelect, 'station');
        expect(modeSelect.value).toBe('station');
        expect(latestStep.capability_id).toBeNull();

        await selectValue(fieldByLabel('指定工位'), '101');
        expect(latestStep.station_id).toBe(101);
        expect(latestStep.capability_id).toBeNull();

        await selectValue(modeSelect, 'capability');
        expect(modeSelect.value).toBe('capability');
        expect(latestStep.station_id).toBeNull();

        await selectValue(fieldByLabel('工位设备能力（匹配产线工位）'), '11');
        expect(latestStep.capability_id).toBe(11);
        expect(latestStep.station_id).toBeNull();
    });
});
