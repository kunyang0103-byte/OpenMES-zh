// @vitest-environment jsdom
import React, { act, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import StepStudioDrawer from './StepStudioDrawer.jsx';

let container;
let root;

const baseData = {
    lines: [{ id: 1, name: '一号装配线' }],
    stations: [
        { id: 101, line_id: 1, code: 'ST-01', name: '总装一号工位' },
        { id: 102, line_id: 1, code: 'ST-02', name: '气密测试工位' },
        { id: 201, line_id: 2, code: 'ST-OTHER', name: '二线工位' },
    ],
    capabilities: [
        { id: 11, code: 'CAP-ASM', name: '总装能力' },
        { id: 12, code: 'CAP-TEST', name: '耐压测试能力' },
    ],
    crafts: [{ id: 5, code: 'CR-01', name: '高压电工' }],
    actions: [
        { id: 1, code: 'UNIT-LABEL', name: '首次贴码并回扫', version: 1, kind: 'unit_label_confirm' },
        { id: 2, code: 'CHECK-ITEM', name: '工序检查项', version: 1, kind: 'check_item', parameters: { label: '确认接地' } },
        { id: 3, code: 'FINISH', name: '扫码完工', version: 1, kind: 'finish_step' },
    ],
    materials: [],
    template_bom: [],
    inspection_presets: [],
};

function makeDesign(stepOverrides = {}, extra = {}) {
    const stepA = {
        id: 'step_a',
        number: 10,
        name: '上线贴码',
        responsible: '装配员',
        station_id: 101,
        actions: [{ id: 'act_label', action_version_id: 1 }],
    };
    const stepB = {
        id: 'step_b',
        number: 20,
        name: '前置装配',
        responsible: '装配员',
        station_id: 101,
        actions: [{ id: 'act_finish_b', action_version_id: 3 }],
    };
    const targetStep = {
        id: 'step_c',
        number: 30,
        name: '过程检验',
        responsible: '质检员',
        actions: [{ id: 'act_chk', action_version_id: 2 }],
        ...stepOverrides,
    };
    return {
        title: '测试工艺路线',
        source: 'trial',
        line_id: 1,
        steps: [stepA, stepB, targetStep],
        bom: [],
        fqc: [],
        graph: {
            edges: [
                { from: 'step_a', to: 'step_c' },
                { from: 'step_b', to: 'step_c' },
            ],
            conditions: [],
            options: [],
            positions: {},
        },
        ...extra,
    };
}

function Harness({ initialStep, initialTab = 'basic', extraDesign = {}, dataOverrides = {}, stepBOverrides = {}, readOnly = false, onStepSnapshot, onCloseRequest }) {
    const [design, setDesign] = useState(() => {
        const d = makeDesign(initialStep, extraDesign);
        if (Object.keys(stepBOverrides).length > 0) {
            d.steps = d.steps.map((s) => (s.id === 'step_b' ? { ...s, ...stepBOverrides } : s));
        }
        return d;
    });
    const [selectedId, setSelectedId] = useState('step_c');
    const [tab, setTab] = useState(initialTab);
    const currentStep = selectedId ? design.steps.find((s) => s.id === selectedId) ?? null : null;

    onStepSnapshot?.(currentStep);

    const handleChangeStep = (updater) => {
        setDesign((curr) => ({
            ...curr,
            steps: curr.steps.map((s) => (s.id === selectedId ? (typeof updater === 'function' ? updater(s) : updater) : s)),
        }));
    };

    return (
        <StepStudioDrawer
            step={currentStep}
            revisionId={34}
            design={design}
            data={{ ...baseData, ...dataOverrides }}
            readOnly={readOnly}
            tab={tab}
            onTabChange={setTab}
            onSelectStep={setSelectedId}
            onChangeStep={handleChangeStep}
            onClose={() => {
                onCloseRequest?.();
                setSelectedId(null);
            }}
        />
    );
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

function findButton(text, scope = container) {
    const match = [...scope.querySelectorAll('button')].find((btn) => btn.textContent.trim() === text);
    if (!match) throw new Error(`Missing exact button: ${text}`);
    return match;
}

function findButtonContaining(text, scope = container) {
    const match = [...scope.querySelectorAll('button')].find((btn) => btn.textContent.includes(text));
    if (!match) throw new Error(`Missing button containing: ${text}`);
    return match;
}

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.unstubAllGlobals();
});

describe('StepStudioDrawer — 工位绑定方式与 patchClean 重置行为', () => {
    it('每日首件独立启用，切换每 N 台时保持选中，只读时禁用', async () => {
        let step;
        await act(async () => root.render(<Harness initialStep={{}} onStepSnapshot={(value) => { step = value; }} />));
        const daily = () => [...container.querySelectorAll('label')].find((label) => label.textContent.trim() === '每日首件必检').control;
        expect(daily().checked).toBe(false);
        await act(async () => daily().click());
        expect(step.ipqc_daily_first).toBe(true);
        expect(step.ipqc_every ?? 0).toBe(0);
        await act(async () => findButton('每 5 台').click());
        expect(step).toMatchObject({ ipqc_every: 5, ipqc_daily_first: true });
        await act(async () => root.render(<Harness initialStep={{}} readOnly />));
        expect(daily().disabled).toBe(true);
    });

    it('supports bidirectional switching of 工位绑定方式 when neither, capability, or station is set and filters picker by mode', async () => {
        let latestStep;
        await act(async () => {
            root.render(<Harness initialStep={{}} onStepSnapshot={(s) => { latestStep = s; }} />);
        });

        const capBtn = () => findButton('按工位设备能力映射');
        const stBtn = () => findButton('指定具体工位');
        const pickerTrigger = () => container.querySelector('.rd2-combo-trigger');

        // 1. Neither set: defaults to capability, can switch to station and stay on station
        expect(capBtn().classList.contains('on')).toBe(true);
        expect(stBtn().classList.contains('on')).toBe(false);
        expect(pickerTrigger().textContent).toContain('未选择设备能力');

        await act(async () => stBtn().click());
        expect(stBtn().classList.contains('on')).toBe(true);
        expect(capBtn().classList.contains('on')).toBe(false);
        expect(pickerTrigger().textContent).toContain('未选择具体工位');

        // Picker in station mode should list only line 1 stations (no capabilities, no line 2 station)
        await act(async () => pickerTrigger().click());
        let options = [...container.querySelectorAll('.rd2-combo-opt')].map((el) => el.textContent);
        expect(options.some((t) => t.includes('总装一号工位'))).toBe(true);
        expect(options.some((t) => t.includes('气密测试工位'))).toBe(true);
        expect(options.some((t) => t.includes('总装能力'))).toBe(false);
        expect(options.some((t) => t.includes('二线工位'))).toBe(false);

        // Pick a station -> sets station_id and clears capability_id
        await act(async () => container.querySelectorAll('.rd2-combo-opt')[0].click());
        expect(latestStep.station_id).toBe(101);
        expect(latestStep.capability_id).toBeNull();
        expect(stBtn().classList.contains('on')).toBe(true);
        expect(pickerTrigger().textContent).toContain('工位 · 总装一号工位');

        // 2. When station is set: switch to capability -> clears station_id and stays in capability mode
        await act(async () => capBtn().click());
        expect(latestStep.station_id).toBeNull();
        expect(latestStep.capability_id).toBeNull();
        expect(capBtn().classList.contains('on')).toBe(true);
        expect(stBtn().classList.contains('on')).toBe(false);

        // Picker in capability mode should list only capabilities
        await act(async () => pickerTrigger().click());
        options = [...container.querySelectorAll('.rd2-combo-opt')].map((el) => el.textContent);
        expect(options.some((t) => t.includes('总装能力'))).toBe(true);
        expect(options.some((t) => t.includes('耐压测试能力'))).toBe(true);
        expect(options.some((t) => t.includes('总装一号工位'))).toBe(false);

        // Pick a capability -> sets capability_id and clears station_id
        await act(async () => container.querySelectorAll('.rd2-combo-opt')[1].click());
        expect(latestStep.capability_id).toBe(12);
        expect(latestStep.station_id).toBeNull();
        expect(capBtn().classList.contains('on')).toBe(true);
        expect(pickerTrigger().textContent).toContain('能力 · 耐压测试能力');

        // 3. When capability is set: switch to station -> clears capability_id and stays in station mode
        await act(async () => stBtn().click());
        expect(latestStep.capability_id).toBeNull();
        expect(latestStep.station_id).toBeNull();
        expect(stBtn().classList.contains('on')).toBe(true);
        expect(capBtn().classList.contains('on')).toBe(false);

        // 4. Switching back to capability when both null works too
        await act(async () => capBtn().click());
        expect(capBtn().classList.contains('on')).toBe(true);
        expect(stBtn().classList.contains('on')).toBe(false);

        // 5. Navigating to another step resets local bindingPref to reflect that step's binding
        await act(async () => stBtn().click());
        expect(stBtn().classList.contains('on')).toBe(true);
        const prevBtn = container.querySelector('button[title="上一道工序 ["]');
        await act(async () => prevBtn.click());
        expect(latestStep.id).toBe('step_b');
        expect(latestStep.station_id).toBe(101);
        expect(stBtn().classList.contains('on')).toBe(true);
        const nextBtn = container.querySelector('button[title="下一道工序 ]"]');
        await act(async () => nextBtn.click());
        expect(latestStep.id).toBe('step_c');
        // step_c has neither capability nor station; bindingPref was reset so default is capability
        expect(capBtn().classList.contains('on')).toBe(true);
    });

    it('handles legacy steps that have both capability_id and station_id set when toggling binding mode', async () => {
        let latestStep;
        await act(async () => {
            root.render(
                <Harness
                    initialStep={{ capability_id: 11, station_id: 101 }}
                    onStepSnapshot={(s) => { latestStep = s; }}
                />,
            );
        });

        const capBtn = () => findButton('按工位设备能力映射');
        const stBtn = () => findButton('指定具体工位');

        expect(capBtn().classList.contains('on')).toBe(true);
        await act(async () => stBtn().click());
        expect(latestStep.capability_id).toBeNull();
        expect(latestStep.station_id).toBe(101);
        expect(stBtn().classList.contains('on')).toBe(true);
    });

    it('switches 工序类型 (stage) between 在线工序 and 线下预装 and deletes stage key on reset', async () => {
        let latestStep;
        await act(async () => {
            root.render(<Harness initialStep={{}} onStepSnapshot={(s) => { latestStep = s; }} />);
        });

        // Switch via basic tab segmented control
        const segBtns = [...container.querySelectorAll('.rd2-seg button')];
        const onlineBtn = segBtns.find((b) => b.textContent.trim() === '在线工序');
        const offlineBtn = segBtns.find((b) => b.textContent.trim() === '线下预装');

        expect(onlineBtn.classList.contains('on')).toBe(true);
        expect('stage' in latestStep).toBe(false);

        await act(async () => offlineBtn.click());
        expect(latestStep.stage).toBe('offline');
        expect(offlineBtn.classList.contains('on')).toBe(true);

        await act(async () => onlineBtn.click());
        expect('stage' in latestStep).toBe(false);
        expect(onlineBtn.classList.contains('on')).toBe(true);

        // Switch via drawer header quick button
        const headerStageBtn = container.querySelector('button[title="点击切换在线 / 线下预装"]');
        expect(headerStageBtn.textContent.trim()).toBe('在线工序');
        await act(async () => headerStageBtn.click());
        expect(latestStep.stage).toBe('offline');
        expect(headerStageBtn.textContent.trim()).toBe('线下预装');
        await act(async () => headerStageBtn.click());
        expect('stage' in latestStep).toBe(false);
        expect(headerStageBtn.textContent.trim()).toBe('在线工序');
    });

    it('adds and clears 上岗必持资质证书 (required_certifications) down to empty', async () => {
        let latestStep;
        await act(async () => {
            root.render(<Harness initialStep={{ required_certifications: ['电工证'] }} onStepSnapshot={(s) => { latestStep = s; }} />);
        });

        expect(latestStep.required_certifications).toEqual(['电工证']);

        // Add another preset cert
        await act(async () => findButtonContaining('焊工证').click());
        expect(latestStep.required_certifications).toEqual(['电工证', '焊工证']);

        // Remove both -> key must be deleted
        await act(async () => findButtonContaining('焊工证').click());
        expect(latestStep.required_certifications).toEqual(['电工证']);
        await act(async () => findButtonContaining('电工证').click());
        expect('required_certifications' in latestStep).toBe(false);

        // Add custom certification via Enter, then remove -> key deleted
        const customInput = container.querySelector('input[placeholder="自定义证书，回车添加"]');
        await enter(customInput, '高压入网证');
        await act(async () => {
            customInput.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        });
        expect(latestStep.required_certifications).toEqual(['高压入网证']);
        await act(async () => findButtonContaining('高压入网证').click());
        expect('required_certifications' in latestStep).toBe(false);
    });

    it('updates and clears 岗位定编人数 (role_headcount) on empty string, 0, and negative values', async () => {
        let latestStep;
        await act(async () => {
            root.render(<Harness initialStep={{ role_headcount: 3 }} onStepSnapshot={(s) => { latestStep = s; }} />);
        });

        const input = container.querySelector('#rd2-f-headcount');
        expect(input.value).toBe('3');

        // Clear to '' -> deletes key
        await enter(input, '');
        expect('role_headcount' in latestStep).toBe(false);
        expect(input.value).toBe('');

        // Set to 4
        await enter(input, '4');
        expect(latestStep.role_headcount).toBe(4);

        // Enter 0 -> deletes key
        await enter(input, '0');
        expect('role_headcount' in latestStep).toBe(false);
        expect(input.value).toBe('');

        // Set to 2, then enter negative -> deletes key
        await enter(input, '2');
        expect(latestStep.role_headcount).toBe(2);
        await enter(input, '-5');
        expect('role_headcount' in latestStep).toBe(false);
        expect(input.value).toBe('');
    });

    it('updates and resets 最少上岗人数 (min_operators) across 10 -> 2 -> 1 and empty input', async () => {
        let latestStep;
        await act(async () => {
            root.render(<Harness initialStep={{ min_operators: 10 }} onStepSnapshot={(s) => { latestStep = s; }} />);
        });

        const input = container.querySelector('#rd2-f-min-op');
        expect(input.value).toBe('10');

        await enter(input, '2');
        expect(latestStep.min_operators).toBe(2);
        expect(input.value).toBe('2');

        await enter(input, '1');
        expect('min_operators' in latestStep).toBe(false);
        expect(input.value).toBe('1');

        // Set to 3 then clear to '' -> deletes key and displays 1
        await enter(input, '3');
        expect(latestStep.min_operators).toBe(3);
        await enter(input, '');
        expect('min_operators' in latestStep).toBe(false);
        expect(input.value).toBe('1');

        // Set to 2 then enter 0 -> deletes key and displays 1
        await enter(input, '2');
        expect(latestStep.min_operators).toBe(2);
        await enter(input, '0');
        expect('min_operators' in latestStep).toBe(false);
        expect(input.value).toBe('1');
    });

    it('clears join_mode, failure_routing, and cross_role_stations back to empty/default', async () => {
        let latestStep;
        await act(async () => {
            root.render(
                <Harness
                    initialStep={{
                        join_mode: 'any',
                        failure_routing: { mode: 'quality_review', allow_concession: true },
                        cross_role_stations: ['预装岗'],
                    }}
                    onStepSnapshot={(s) => { latestStep = s; }}
                />,
            );
        });

        // join_mode -> all deletes key
        const joinSelect = container.querySelector('select[aria-label="前置汇聚方式"]');
        expect(joinSelect.value).toBe('any');
        await selectValue(joinSelect, 'all');
        expect('join_mode' in latestStep).toBe(false);
        expect(joinSelect.value).toBe('all');

        // failure_routing -> '' deletes key
        const ngSelect = container.querySelector('#rd2-f-ng-mode');
        expect(ngSelect.value).toBe('quality_review');
        await selectValue(ngSelect, '');
        expect('failure_routing' in latestStep).toBe(false);
        expect(ngSelect.value).toBe('');

        // cross_role_stations -> remove last chip deletes key
        const chipRemoveBtn = container.querySelector('.rd2-opt-chip button');
        await act(async () => chipRemoveBtn.click());
        expect('cross_role_stations' in latestStep).toBe(false);
    });

    it('clears SOP tab fields: 劳保用品 (ppe), safety_notes, tools, and consumables down to empty', async () => {
        let latestStep;
        await act(async () => {
            root.render(
                <Harness
                    initialTab="sop"
                    initialStep={{
                        safety_notes: '严禁带电作业',
                        ppe: ['绝缘手套'],
                        tools: [{ name: '扭矩扳手', quantity: 1 }],
                        consumables: [{ name: '无尘布' }],
                    }}
                    onStepSnapshot={(s) => { latestStep = s; }}
                />,
            );
        });

        // Clear safety_notes
        const safetyTextarea = container.querySelector('#rd2-f-safety');
        expect(safetyTextarea.value).toBe('严禁带电作业');
        await enter(safetyTextarea, '');
        expect('safety_notes' in latestStep).toBe(false);

        // Toggle PPE off -> deletes key
        await act(async () => findButtonContaining('绝缘手套').click());
        expect('ppe' in latestStep).toBe(false);

        // Add PPE then remove again -> deletes key
        await act(async () => findButtonContaining('安全帽').click());
        expect(latestStep.ppe).toEqual(['安全帽']);
        await act(async () => findButtonContaining('安全帽').click());
        expect('ppe' in latestStep).toBe(false);

        // Remove last tool -> deletes tools key
        const tables = container.querySelectorAll('.rd2-mini-table');
        const toolDeleteBtn = tables[0].querySelector('tbody button');
        await act(async () => toolDeleteBtn.click());
        expect('tools' in latestStep).toBe(false);

        // Remove last consumable -> deletes consumables key
        const consumableDeleteBtn = container.querySelector('.rd2-mini-table tbody button');
        await act(async () => consumableDeleteBtn.click());
        expect('consumables' in latestStep).toBe(false);
    });
});

describe('StepStudioDrawer — 安全定岗与持证门禁折叠卡片状态控制', () => {
    const staffingToggle = () => findButtonContaining('安全定岗与持证门禁');

    it('stays expanded when clearing the last remaining staffing field (role_headcount / required_certifications / min_operators / cross_role_stations)', async () => {
        let latestStep;

        // 1. Clearing sole role_headcount keeps card open
        await act(async () => {
            root.render(<Harness initialStep={{ role_headcount: 2 }} onStepSnapshot={(s) => { latestStep = s; }} />);
        });
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        await enter(container.querySelector('#rd2-f-headcount'), '');
        expect('role_headcount' in latestStep).toBe(false);
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelector('#rd2-f-headcount')).not.toBeNull();

        // 2. Removing last required_certifications keeps card open
        await act(async () => root.unmount());
        root = createRoot(container);
        await act(async () => {
            root.render(<Harness initialStep={{ required_certifications: ['电工证'] }} onStepSnapshot={(s) => { latestStep = s; }} />);
        });
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        await act(async () => findButtonContaining('电工证').click());
        expect('required_certifications' in latestStep).toBe(false);
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelector('#rd2-f-min-op')).not.toBeNull();

        // 3. Lowering sole min_operators from 2 back to 1 keeps card open
        await act(async () => root.unmount());
        root = createRoot(container);
        await act(async () => {
            root.render(<Harness initialStep={{ min_operators: 2 }} onStepSnapshot={(s) => { latestStep = s; }} />);
        });
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        await enter(container.querySelector('#rd2-f-min-op'), '1');
        expect('min_operators' in latestStep).toBe(false);
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelector('#rd2-f-min-op').value).toBe('1');

        // 4. Removing last cross_role_stations keeps card open
        await act(async () => root.unmount());
        root = createRoot(container);
        await act(async () => {
            root.render(<Harness initialStep={{ cross_role_stations: ['预装岗'] }} onStepSnapshot={(s) => { latestStep = s; }} />);
        });
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        await act(async () => container.querySelector('.rd2-opt-chip button').click());
        expect('cross_role_stations' in latestStep).toBe(false);
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelector('input[placeholder="输入岗位回车添加"]')).not.toBeNull();
    });

    it('toggles cleanly on manual click, stays expanded after editing on an initially empty step, and preserves state across tab switches', async () => {
        let latestStep;
        await act(async () => {
            root.render(<Harness initialStep={{}} onStepSnapshot={(s) => { latestStep = s; }} />);
        });

        // Initially collapsed when no staffing config exists
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('false');
        expect(container.querySelector('#rd2-f-min-op')).toBeNull();

        // Manual expand
        await act(async () => staffingToggle().click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelector('#rd2-f-headcount')).not.toBeNull();

        // Edit and clear while expanded -> stays open
        await enter(container.querySelector('#rd2-f-headcount'), '3');
        expect(latestStep.role_headcount).toBe(3);
        await enter(container.querySelector('#rd2-f-headcount'), '');
        expect('role_headcount' in latestStep).toBe(false);
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');

        // Switch tab to SOP and back to 基础与工位 -> preserves expanded state
        await act(async () => findButtonContaining('SOP 与工装').click());
        expect(container.querySelector('#rd2-f-safety')).not.toBeNull();
        await act(async () => findButtonContaining('基础与工位').click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');

        // Manual collapse and verify tab switch preserves collapsed state too
        await act(async () => staffingToggle().click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('false');
        await act(async () => findButtonContaining('SOP 与工装').click());
        await act(async () => findButtonContaining('基础与工位').click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('false');
    });

    it('re-initializes expanded state when switching steps and avoids collapsing during drawer close animation', async () => {
        await act(async () => {
            root.render(
                <Harness
                    initialStep={{}}
                    stepBOverrides={{ required_certifications: ['焊工证'] }}
                />,
            );
        });

        // step_c has no staffing config -> collapsed
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('false');

        // Switch to step_b which has required_certifications -> auto-expanded
        await act(async () => container.querySelector('button[title="上一道工序 ["]').click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelector('#rd2-f-min-op')).not.toBeNull();

        // Close drawer -> during closingStep animation, card must NOT flash-collapse
        await act(async () => container.querySelector('button[aria-label="关闭工序属性"]').click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelector('#rd2-f-min-op')).not.toBeNull();

        // Re-open on step_c without closing -> switch directly from step_b to step_c resets to collapsed
        await act(async () => root.unmount());
        root = createRoot(container);
        await act(async () => {
            root.render(
                <Harness
                    initialStep={{}}
                    stepBOverrides={{ min_operators: 2 }}
                />,
            );
        });
        await act(async () => container.querySelector('button[title="上一道工序 ["]').click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        await act(async () => container.querySelector('button[title="下一道工序 ]"]').click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('false');
    });

    it('allows expanding and collapsing the staffing card in readOnly mode while keeping inputs disabled', async () => {
        await act(async () => {
            root.render(<Harness initialStep={{}} readOnly />);
        });

        expect(staffingToggle().disabled).toBe(false);
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('false');

        await act(async () => staffingToggle().click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('true');
        expect(container.querySelector('#rd2-f-min-op').disabled).toBe(true);
        expect(container.querySelector('#rd2-f-headcount').disabled).toBe(true);

        await act(async () => staffingToggle().click());
        expect(staffingToggle().getAttribute('aria-expanded')).toBe('false');
    });
});

describe('StepStudioDrawer — SOP 辅料清单渐进式 Combobox', () => {
    const sampleMaterials = [
        { id: 1, code: 'AUX-704', name: '导热硅脂 704', tracking_type: 'none', material_type_id: 4, material_type_code: 'auxiliary', material_type_name: '辅料' },
        { id: 2, code: 'AUX-243', name: '螺纹防松胶 243', tracking_type: 'batch', material_type_id: 4, material_type_code: 'auxiliary', material_type_name: '辅料' },
        { id: 3, code: 'RAW-PUMP', name: '主循环水泵', tracking_type: 'serial', material_type_id: 1, material_type_code: 'raw_material', material_type_name: '原材料' },
        { id: 4, code: 'MAT-MISC', name: '通用扎带', tracking_type: 'none', material_type_id: null, material_type_code: null, material_type_name: null },
    ];

    const consumableInput = () => container.querySelector('input[role="combobox"][aria-label="辅料名称"]');
    const codeInput = () => container.querySelector('input[aria-label="辅料物料编码"]');
    const listbox = () => container.querySelector('[role="listbox"][aria-label="辅料主数据候选列表"]');

    it('prioritizes auxiliary materials by default, switches to all materials, and auto-fills name & code on selection while keeping code editable', async () => {
        let latestStep;
        await act(async () => {
            root.render(
                <Harness
                    initialTab="sop"
                    initialStep={{ consumables: [{ name: '', qty_note: '按需' }] }}
                    dataOverrides={{ materials: sampleMaterials }}
                    onStepSnapshot={(s) => { latestStep = s; }}
                />,
            );
        });

        // Open combobox on focus -> defaults to auxiliary tab (2) and hides non-auxiliary items
        await act(async () => { consumableInput().focus(); });
        expect(listbox()).not.toBeNull();
        expect(findButton('辅料 (2)', listbox()).getAttribute('aria-selected')).toBe('true');
        expect(findButton('全部物料 (4)', listbox()).getAttribute('aria-selected')).toBe('false');

        let options = [...listbox().querySelectorAll('[role="option"]')].map((el) => el.textContent);
        expect(options).toHaveLength(2);
        expect(options[0]).toContain('导热硅脂 704');
        expect(options[0]).toContain('AUX-704');
        expect(options[0]).toContain('辅料');
        expect(options.some((text) => text.includes('主循环水泵'))).toBe(false);

        // One-click switch to 全部物料 reveals all 4 materials with category badges
        await act(async () => findButton('全部物料 (4)', listbox()).click());
        expect(findButton('全部物料 (4)', listbox()).getAttribute('aria-selected')).toBe('true');
        options = [...listbox().querySelectorAll('[role="option"]')].map((el) => el.textContent);
        expect(options).toHaveLength(4);
        expect(options.some((text) => text.includes('主循环水泵') && text.includes('RAW-PUMP') && text.includes('原材料'))).toBe(true);
        expect(options.some((text) => text.includes('通用扎带') && text.includes('未分类'))).toBe(true);

        // Search by code and pick an auxiliary material -> auto-fills both name & code while preserving qty_note
        await act(async () => findButton('辅料 (2)', listbox()).click());
        await enter(consumableInput(), '243');
        const matchedOptions = [...listbox().querySelectorAll('[role="option"]')];
        expect(matchedOptions[0].textContent).toContain('螺纹防松胶 243');
        await act(async () => matchedOptions[0].click());

        expect(latestStep.consumables).toEqual([{ name: '螺纹防松胶 243', code: 'AUX-243', qty_note: '按需' }]);
        expect(consumableInput().value).toBe('螺纹防松胶 243');
        expect(codeInput().value).toBe('AUX-243');
        expect(listbox()).toBeNull();

        // Code field remains editable and clearable after auto-fill
        await enter(codeInput(), '');
        expect(latestStep.consumables).toEqual([{ name: '螺纹防松胶 243', qty_note: '按需' }]);
        expect('code' in latestStep.consumables[0]).toBe(false);
    });

    it('preserves free-text uncatalogued consumables on Enter and blur without clearing or blocking', async () => {
        let latestStep;
        await act(async () => {
            root.render(
                <Harness
                    initialTab="sop"
                    initialStep={{ consumables: [{ name: '' }] }}
                    dataOverrides={{ materials: sampleMaterials }}
                    onStepSnapshot={(s) => { latestStep = s; }}
                />,
            );
        });

        const input = consumableInput();
        await act(async () => { input.focus(); });
        await enter(input, '防松标记笔');
        expect(listbox()).not.toBeNull();
        expect(listbox().textContent).toContain('使用自定义辅料「防松标记笔」');

        // Pressing Enter preserves custom text and closes dropdown
        await act(async () => {
            input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        });
        expect(listbox()).toBeNull();
        expect(latestStep.consumables).toEqual([{ name: '防松标记笔' }]);
        expect(input.value).toBe('防松标记笔');

        // Typing another custom consumable and blurring preserves value intact
        await act(async () => { input.focus(); });
        await enter(input, '酒精棉');
        await act(async () => { input.blur(); });
        expect(listbox()).toBeNull();
        expect(latestStep.consumables).toEqual([{ name: '酒精棉' }]);
        expect(input.value).toBe('酒精棉');
    });

    it('shows friendly guidance and a quick switch to all materials when auxiliary category is empty', async () => {
        let latestStep;
        const nonAuxOnly = sampleMaterials.filter((m) => m.material_type_code !== 'auxiliary');
        await act(async () => {
            root.render(
                <Harness
                    initialTab="sop"
                    initialStep={{ consumables: [{ name: '' }] }}
                    dataOverrides={{ materials: nonAuxOnly }}
                    onStepSnapshot={(s) => { latestStep = s; }}
                />,
            );
        });

        await act(async () => { consumableInput().focus(); });
        expect(listbox()).not.toBeNull();
        expect(listbox().textContent).toContain('辅料 (0)');
        expect(listbox().textContent).toContain('物料主数据「辅料」分类下暂无记录');

        // Quick action button inside empty state switches to all materials
        await act(async () => findButton('切换到全部物料 (2)', listbox()).click());
        expect(findButton('全部物料 (2)', listbox()).getAttribute('aria-selected')).toBe('true');
        const options = [...listbox().querySelectorAll('[role="option"]')];
        expect(options).toHaveLength(2);
        await act(async () => options[0].click());
        expect(latestStep.consumables).toEqual([{ name: '主循环水泵', code: 'RAW-PUMP' }]);
    });

    it('keeps consumable combobox disabled and closed in readOnly mode', async () => {
        await act(async () => {
            root.render(
                <Harness
                    initialTab="sop"
                    initialStep={{ consumables: [{ name: '无纺布', code: 'AUX-WIPE' }] }}
                    dataOverrides={{ materials: sampleMaterials }}
                    readOnly
                />,
            );
        });

        expect(consumableInput().disabled).toBe(true);
        await act(async () => { consumableInput().click(); });
        expect(listbox()).toBeNull();
    });
});
