// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import TerminalJob from '../pages/terminal/TerminalJob.jsx';

let container;
let root;
let checkin;

beforeEach(() => {
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    checkin = vi.fn().mockResolvedValue({ crew_checkins: [] });
});

afterEach(async () => {
    await act(async () => root.unmount());
    container.remove();
    vi.unstubAllGlobals();
});

async function openCheckin(candidates) {
    const job = { unit: 7, serial: 'QC-CREW-07', step: 2, step_name: '协同装配', mode: 'work', mine: true,
        min_operators: 2, crew_candidates: candidates, next: { kind: 'wait' } };
    await act(async () => root.render(<TerminalJob job={job} worker={{ session_id: 'test-crew' }}
        materials={[]} packing={{ enabled: false }} crewCheckin={checkin} />));
    const open = [...container.querySelectorAll('button')].find((button) => button.textContent === '协作者签到');
    await act(async () => open.click());
    return container.querySelector('dialog form');
}

async function change(field, value) {
    const select = field instanceof HTMLSelectElement;
    const prototype = select ? HTMLSelectElement.prototype : HTMLInputElement.prototype;
    await act(async () => {
        Object.getOwnPropertyDescriptor(prototype, 'value').set.call(field, value);
        field.dispatchEvent(new Event(select ? 'change' : 'input', { bubbles: true }));
    });
}

describe('工位协同签到', () => {
    it('提示主管改用个人凭据，按姓名和工号选择监护人并提交 PIN', async () => {
        const form = await openCheckin([
            { id: 42, name: '演练质检员', worker_code: 'QC-W01', username: 'qc-test' },
            { id: 43, name: '演练主管', worker_code: null, username: 'lead-test' },
        ]);
        expect(form.textContent).toContain('注：主管/管理员账号请切至「个人 PIN」或「个人密码」签到。');
        await change(form.elements.role, 'guardian');
        await change(form.elements.method, 'pin');
        expect(form.textContent).not.toContain('协同人员用户 ID');
        expect(form.querySelector('input[type="number"]')).toBeNull();
        const select = form.elements.user_id;
        expect(select).toBeInstanceOf(HTMLSelectElement);
        expect(select.labels[0].textContent).toContain('协同人员');
        expect([...select.options].map((option) => option.textContent)).toEqual([
            '请选择协同人员', '演练质检员 (QC-W01)', '演练主管 (lead-test)',
        ]);
        const submit = form.querySelector('button[type="submit"]');
        await change(form.elements.credential, '0456');
        expect(submit.disabled).toBe(true);
        await change(select, '42');
        expect(submit.disabled).toBe(false);
        await act(async () => submit.click());
        expect(checkin).toHaveBeenCalledWith({ method: 'pin', user_id: 42, credential: '0456', role: 'guardian' });
    });

    it.each([
        [' QC-W01 ', [], { identifier: 'QC-W01' }],
        ['lead-test', undefined, { identifier: 'lead-test' }],
        ['25056', [], { identifier: '25056' }],
    ])('无候选名单时允许手填工号或用户名 %s', async (input, candidates, expected) => {
        const form = await openCheckin(candidates);
        await change(form.elements.method, 'password');
        expect(form.textContent).toContain('协同人员工号 / 用户名');
        expect(form.textContent).not.toContain('协同人员用户 ID');
        expect(form.elements.identifier.type).toBe('text');
        await change(form.elements.identifier, input);
        await change(form.elements.credential, 'test-crew-password');
        await act(async () => form.querySelector('button[type="submit"]').click());
        expect(checkin).toHaveBeenCalledWith({ method: 'password', ...expected, credential: 'test-crew-password', role: 'assistant' });
    });
});
