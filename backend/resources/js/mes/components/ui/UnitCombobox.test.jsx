// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import UnitCombobox, { DEFAULT_UNITS, mergeUnitOptions, UNIT_HINTS } from './UnitCombobox.jsx';

let container;
let root;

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

const render = (ui) => act(async () => root.render(ui));

async function typeInto(input, value) {
    await act(async () => {
        Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(input, value);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });
}

describe('UnitCombobox', () => {
    it('deduplicates canonical and tenant units case-insensitively while preserving canonical order', () => {
        const merged = mergeUnitOptions(['PCS', '套', 'kg', '卷', '  ', '台'], '套');
        expect(merged.slice(0, DEFAULT_UNITS.length).map((item) => item.value)).toEqual(DEFAULT_UNITS);
        expect(merged.slice(DEFAULT_UNITS.length)).toEqual([
            { value: '套', hint: '' },
            { value: '卷', hint: '' },
            { value: '台', hint: '' },
        ]);
        expect(merged[0]).toEqual({ value: 'pcs', hint: UNIT_HINTS.pcs });
    });

    it('shows all canonical and tenant units with Chinese hints when opening with defaultValue="pcs" and highlights pcs', async () => {
        await render(
            <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue="pcs" units={['pcs', '套', '卷']} />,
        );

        const input = container.querySelector('input[name="unit_of_measure"]');
        expect(input.value).toBe('pcs');
        expect(container.querySelector('[role="listbox"]')).toBeNull();

        // Click dropdown toggle chevron
        const toggle = container.querySelector('button[aria-label="展开计量单位选项"]');
        await act(async () => toggle.click());

        const listbox = container.querySelector('[role="listbox"]');
        expect(listbox).not.toBeNull();
        const options = [...listbox.querySelectorAll('[role="option"]')];
        expect(options).toHaveLength(DEFAULT_UNITS.length + 2);
        expect(listbox.textContent).toContain('pcs');
        expect(listbox.textContent).toContain('个 / 件');
        expect(listbox.textContent).toContain('kg');
        expect(listbox.textContent).toContain('千克');
        expect(listbox.textContent).toContain('套');
        expect(listbox.textContent).toContain('卷');

        const selected = options.find((opt) => opt.getAttribute('aria-selected') === 'true');
        expect(selected.textContent).toContain('pcs');
        expect(selected.querySelector('svg')).not.toBeNull();
    });

    it('selects canonical or custom tenant units on click and submits via native FormData', async () => {
        const submitted = [];
        await render(
            <form onSubmit={(event) => {
                event.preventDefault();
                submitted.push(Object.fromEntries(new FormData(event.currentTarget)));
            }}>
                <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue="pcs" units={['套', '卷']} />
                <button type="submit">保存</button>
            </form>,
        );

        const form = container.querySelector('form');
        const input = form.elements.unit_of_measure;

        await act(async () => input.focus());
        const kgOption = [...container.querySelectorAll('[role="option"]')].find((opt) => opt.textContent.includes('千克'));
        await act(async () => kgOption.click());
        expect(input.value).toBe('kg');
        expect(container.querySelector('[role="listbox"]')).toBeNull();

        await act(async () => form.requestSubmit());
        expect(submitted[0]).toEqual({ unit_of_measure: 'kg' });

        // Re-open via chevron and pick tenant custom unit 「套」
        await act(async () => container.querySelector('.mes-combobox__toggle').click());
        const taoOption = [...container.querySelectorAll('[role="option"]')].find((opt) => opt.textContent.trim() === '套');
        await act(async () => taoOption.click());
        expect(input.value).toBe('套');

        await act(async () => form.requestSubmit());
        expect(submitted[1]).toEqual({ unit_of_measure: '套' });
    });

    it('filters options when typing and offers custom unit entry for unknown units', async () => {
        const submitted = [];
        await render(
            <form onSubmit={(event) => {
                event.preventDefault();
                submitted.push(Object.fromEntries(new FormData(event.currentTarget)));
            }}>
                <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue="pcs" units={['套']} />
            </form>,
        );

        const form = container.querySelector('form');
        const input = form.elements.unit_of_measure;

        await act(async () => input.focus());
        await typeInto(input, '千克');
        let options = [...container.querySelectorAll('[role="option"]')];
        expect(options.map((opt) => opt.textContent)).toEqual(['kg千克', '使用自定义单位「千克」']);

        await typeInto(input, '箱');
        options = [...container.querySelectorAll('[role="option"]')];
        expect(options).toHaveLength(1);
        expect(options[0].textContent).toBe('使用自定义单位「箱」');

        await act(async () => options[0].click());
        expect(input.value).toBe('箱');
        expect(container.querySelector('[role="listbox"]')).toBeNull();

        await act(async () => form.requestSubmit());
        expect(submitted[0]).toEqual({ unit_of_measure: '箱' });

        // Typing a custom value and submitting directly without clicking option keeps typed value
        await typeInto(input, '桶');
        await act(async () => form.requestSubmit());
        expect(submitted[1]).toEqual({ unit_of_measure: '桶' });
    });

    it('supports keyboard navigation with ArrowDown, ArrowUp, Enter and Escape', async () => {
        await render(
            <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue="pcs" units={['套']} />,
        );

        const input = container.querySelector('input[name="unit_of_measure"]');
        await act(async () => input.focus());
        expect(container.querySelector('[role="listbox"]')).not.toBeNull();

        // Currently active index starts at pcs (0); ArrowDown moves to kg (1), Enter selects kg
        await act(async () => input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true })));
        expect(container.querySelector('.mes-combobox__option--active')?.textContent).toContain('kg');

        await act(async () => input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })));
        expect(input.value).toBe('kg');
        expect(container.querySelector('[role="listbox"]')).toBeNull();

        // ArrowDown re-opens, Escape closes without bubbling to close a parent dialog
        await act(async () => input.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true })));
        expect(container.querySelector('[role="listbox"]')).not.toBeNull();

        const escapeEvent = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        await act(async () => input.dispatchEvent(escapeEvent));
        expect(escapeEvent.defaultPrevented).toBe(true);
        expect(container.querySelector('[role="listbox"]')).toBeNull();
    });

    it('portals dropdown into parent dialog to avoid modal overflow clipping and respects disabled fieldset & form.reset()', async () => {
        await render(
            <dialog open>
                <form>
                    <fieldset>
                        <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue="pcs" units={['卷']} />
                    </fieldset>
                </form>
            </dialog>,
        );

        const dialogEl = container.querySelector('dialog');
        const form = dialogEl.querySelector('form');
        const input = form.elements.unit_of_measure;

        await act(async () => input.focus());
        const listbox = dialogEl.querySelector('[role="listbox"]');
        expect(listbox).not.toBeNull();
        expect(listbox.parentElement).toBe(dialogEl);
        expect(listbox.className).toContain('mes-combobox__menu--fixed');

        const rollOption = [...listbox.querySelectorAll('[role="option"]')].find((opt) => opt.textContent.trim() === '卷');
        await act(async () => rollOption.click());
        expect(input.value).toBe('卷');

        await act(async () => form.reset());
        expect(input.value).toBe('pcs');

        // Disabled fieldset prevents opening dropdown
        await render(
            <dialog open>
                <form>
                    <fieldset disabled>
                        <UnitCombobox label="计量单位" name="unit_of_measure" defaultValue="pcs" units={['卷']} />
                    </fieldset>
                </form>
            </dialog>,
        );
        const disabledInput = container.querySelector('input[name="unit_of_measure"]');
        await act(async () => disabledInput.focus());
        expect(container.querySelector('[role="listbox"]')).toBeNull();
    });
});
