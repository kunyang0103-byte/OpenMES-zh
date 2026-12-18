import React, { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Check, ChevronDown } from 'lucide-react';
import { api, MES_API } from '../../lib/api.js';

export const CANONICAL_UNITS = [
    { value: 'pcs', hint: '个 / 件' },
    { value: 'kg', hint: '千克' },
    { value: 'g', hint: '克' },
    { value: 't', hint: '吨' },
    { value: 'l', hint: '升' },
    { value: 'ml', hint: '毫升' },
    { value: 'm', hint: '米' },
    { value: 'mm', hint: '毫米' },
    { value: 'cm', hint: '厘米' },
    { value: 'm2', hint: '平方米' },
    { value: 'm3', hint: '立方米' },
    { value: 'h', hint: '小时' },
    { value: 'min', hint: '分钟' },
];

export const DEFAULT_UNITS = CANONICAL_UNITS.map((item) => item.value);

export const UNIT_HINTS = Object.fromEntries(CANONICAL_UNITS.map((item) => [item.value, item.hint]));

export function mergeUnitOptions(units = [], currentValue = '') {
    const seen = new Set();
    const result = [];

    const push = (rawValue, explicitHint) => {
        if (typeof rawValue !== 'string') return;
        const trimmed = rawValue.trim();
        if (!trimmed) return;
        const key = trimmed.toLowerCase();
        if (seen.has(key)) return;
        seen.add(key);
        result.push({
            value: trimmed,
            hint: explicitHint ?? UNIT_HINTS[key] ?? '',
        });
    };

    for (const item of CANONICAL_UNITS) push(item.value, item.hint);
    if (Array.isArray(units)) {
        for (const unit of units) push(unit);
    }
    push(currentValue);

    return result;
}

export function useKnownUnits({ enabled = true } = {}) {
    const [serverUnits, setServerUnits] = useState([]);
    const [extraUnits, setExtraUnits] = useState([]);
    const [generation, setGeneration] = useState(0);

    useEffect(() => {
        if (!enabled) return;
        const controller = new AbortController();

        api(`${MES_API}/engineering/unit-aliases?per_page=1`, { signal: controller.signal })
            .then((response) => {
                if (controller.signal.aborted) return;
                const known = response?.meta?.known_units;
                if (Array.isArray(known)) {
                    setServerUnits(known.filter((unit) => typeof unit === 'string' && unit.trim() !== ''));
                }
            })
            .catch(() => {
                // Non-blocking enrichment: silently fall back to canonical DEFAULT_UNITS.
            });

        return () => controller.abort();
    }, [enabled, generation]);

    const remember = useCallback((unit) => {
        if (typeof unit !== 'string') return;
        const trimmed = unit.trim();
        if (!trimmed) return;
        setExtraUnits((previous) => (
            previous.some((item) => item.toLowerCase() === trimmed.toLowerCase())
                ? previous
                : [...previous, trimmed]
        ));
    }, []);

    const reload = useCallback(() => {
        setGeneration((value) => value + 1);
    }, []);

    const units = useMemo(
        () => mergeUnitOptions([...serverUnits, ...extraUnits]).map((item) => item.value),
        [serverUnits, extraUnits],
    );

    return { units, remember, reload };
}

export default function UnitCombobox({
    label,
    hint,
    error,
    id,
    name,
    value,
    defaultValue,
    units = DEFAULT_UNITS,
    maxLength = 20,
    placeholder = '选择或输入单位，如 pcs、kg',
    disabled = false,
    readOnly = false,
    required = false,
    className = '',
    wrapperClassName = '',
    onChange,
    onValueChange,
    onFocus,
    onBlur,
    onKeyDown,
    ...props
}) {
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const listboxId = `${inputId}-listbox`;
    const isControlled = value !== undefined;
    const initialText = isControlled ? (value ?? '') : (defaultValue ?? '');

    const rootRef = useRef(null);
    const inputRef = useRef(null);
    const menuRef = useRef(null);

    const [draft, setDraft] = useState(initialText);
    const [committedValue, setCommittedValue] = useState(initialText);
    const [open, setOpen] = useState(false);
    const [filtering, setFiltering] = useState(false);
    const [activeIndex, setActiveIndex] = useState(-1);
    const [portalTarget, setPortalTarget] = useState(null);
    const [menuStyle, setMenuStyle] = useState(null);

    const currentValue = isControlled ? (value ?? '') : draft;
    const trimmedCurrent = currentValue.trim();
    const lowerCurrent = trimmedCurrent.toLowerCase();

    useEffect(() => {
        if (isControlled) {
            setCommittedValue(value ?? '');
        }
    }, [isControlled, value]);

    // Stay in sync when a parent form calls form.reset().
    useEffect(() => {
        const form = inputRef.current?.form;
        if (!form) return;
        const handleReset = () => {
            const resetVal = defaultValue ?? '';
            if (!isControlled) setDraft(resetVal);
            setCommittedValue(resetVal);
            setOpen(false);
            setFiltering(false);
            setActiveIndex(-1);
        };
        form.addEventListener('reset', handleReset);
        return () => form.removeEventListener('reset', handleReset);
    }, [defaultValue, isControlled]);

    const allOptions = useMemo(
        () => mergeUnitOptions(units, isControlled ? (value ?? '') : committedValue),
        [units, isControlled, value, committedValue],
    );

    const items = useMemo(() => {
        const visible = filtering && trimmedCurrent
            ? allOptions.filter((option) => (
                option.value.toLowerCase().includes(lowerCurrent)
                || (option.hint && option.hint.toLowerCase().includes(lowerCurrent))
            ))
            : allOptions;

        const hasExactMatch = trimmedCurrent
            ? allOptions.some((option) => option.value.toLowerCase() === lowerCurrent)
            : true;

        if (trimmedCurrent && !hasExactMatch) {
            return [...visible, { value: trimmedCurrent, custom: true, hasDivider: visible.length > 0 }];
        }
        return visible;
    }, [allOptions, filtering, trimmedCurrent, lowerCurrent]);

    const isInteractive = useCallback(() => {
        if (disabled || readOnly) return false;
        const input = inputRef.current;
        if (!input) return true;
        if (input.disabled || input.readOnly) return false;
        if (typeof input.matches === 'function' && input.matches(':disabled')) return false;
        return true;
    }, [disabled, readOnly]);

    const syncFromDom = useCallback(() => {
        if (!isControlled && inputRef.current) {
            const domValue = inputRef.current.value;
            setDraft(domValue);
            setCommittedValue(domValue);
            return domValue;
        }
        return currentValue;
    }, [isControlled, currentValue]);

    const openMenu = useCallback((shouldFilter = false) => {
        if (!isInteractive()) return;
        const synced = syncFromDom();
        setFiltering(shouldFilter);
        setOpen(true);
        const normalized = synced.trim().toLowerCase();
        const matchIndex = normalized
            ? allOptions.findIndex((option) => option.value.toLowerCase() === normalized)
            : -1;
        setActiveIndex(matchIndex);
    }, [isInteractive, syncFromDom, allOptions]);

    const closeMenu = useCallback(() => {
        setOpen(false);
        setFiltering(false);
        setActiveIndex(-1);
    }, []);

    const selectOption = useCallback((nextValue) => {
        if (!isInteractive()) return;
        const input = inputRef.current;
        if (!isControlled && input) {
            input.value = nextValue;
            setDraft(nextValue);
        }
        setCommittedValue(nextValue);
        closeMenu();
        onValueChange?.(nextValue);
        if (onChange) {
            if (isControlled) {
                onChange({ target: { name, value: nextValue }, currentTarget: input });
            } else if (input) {
                onChange({ target: input, currentTarget: input });
            }
        }
        input?.focus?.();
    }, [isInteractive, isControlled, closeMenu, onValueChange, onChange, name]);

    // Compute fixed position when inside a <dialog> so modal/drawer overflow never clips the menu.
    const updatePosition = useCallback(() => {
        const trigger = rootRef.current;
        if (!trigger) return;
        const dialog = trigger.closest('dialog');
        setPortalTarget(dialog);
        if (!dialog) {
            setMenuStyle(null);
            return;
        }
        const rect = trigger.getBoundingClientRect();
        const viewportHeight = window.innerHeight || 800;
        const spaceBelow = viewportHeight - rect.bottom - 8;
        const spaceAbove = rect.top - 8;
        const openUpward = spaceBelow < 200 && spaceAbove > spaceBelow;
        const width = rect.width > 0 ? rect.width : undefined;

        setMenuStyle({
            left: rect.left,
            width,
            minWidth: width ?? '12rem',
            maxHeight: Math.min(280, Math.max(140, openUpward ? spaceAbove : spaceBelow)),
            ...(openUpward
                ? { bottom: Math.max(8, viewportHeight - rect.top + 4), top: 'auto' }
                : { top: rect.bottom + 4, bottom: 'auto' }),
        });
    }, []);

    useLayoutEffect(() => {
        if (!open) return;
        updatePosition();
    }, [open, updatePosition, items.length]);

    useEffect(() => {
        if (!open) return;

        const handlePointerDown = (event) => {
            const target = event.target;
            if (rootRef.current?.contains(target) || menuRef.current?.contains(target)) return;
            closeMenu();
        };

        const handleResize = () => updatePosition();
        const handleScroll = (event) => {
            if (event.target && menuRef.current?.contains(event.target)) return;
            updatePosition();
        };

        document.addEventListener('mousedown', handlePointerDown);
        window.addEventListener('resize', handleResize);
        window.addEventListener('scroll', handleScroll, true);

        return () => {
            document.removeEventListener('mousedown', handlePointerDown);
            window.removeEventListener('resize', handleResize);
            window.removeEventListener('scroll', handleScroll, true);
        };
    }, [open, closeMenu, updatePosition]);

    useEffect(() => {
        if (!open || activeIndex < 0) return;
        const optionEl = document.getElementById(`${listboxId}-opt-${activeIndex}`);
        optionEl?.scrollIntoView?.({ block: 'nearest' });
    }, [open, activeIndex, listboxId]);

    function handleInputFocus(event) {
        openMenu(false);
        onFocus?.(event);
    }

    function handleInputClick() {
        if (!open) openMenu(false);
    }

    function handleInputBlur(event) {
        const nextFocus = event.relatedTarget;
        if (!rootRef.current?.contains(nextFocus) && !menuRef.current?.contains(nextFocus)) {
            if (!isControlled && inputRef.current) {
                setCommittedValue(inputRef.current.value);
            }
            closeMenu();
        }
        onBlur?.(event);
    }

    function handleInputChange(event) {
        const next = event.target.value;
        if (!isControlled) setDraft(next);
        setFiltering(true);
        setOpen(true);
        setActiveIndex(0);
        onValueChange?.(next);
        onChange?.(event);
    }

    function handleInputKeyDown(event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (!open) {
                openMenu(false);
                setActiveIndex(0);
            } else if (items.length > 0) {
                setActiveIndex((previous) => (previous + 1) % items.length);
            }
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            if (!open) {
                openMenu(false);
                setActiveIndex(Math.max(0, allOptions.length - 1));
            } else if (items.length > 0) {
                setActiveIndex((previous) => (previous <= 0 ? items.length - 1 : previous - 1));
            }
        } else if (event.key === 'Enter') {
            if (open && activeIndex >= 0 && activeIndex < items.length) {
                event.preventDefault();
                selectOption(items[activeIndex].value);
            } else if (open) {
                closeMenu();
            }
        } else if (event.key === 'Escape') {
            if (open) {
                event.preventDefault();
                event.stopPropagation();
                closeMenu();
            }
        } else if (event.key === 'Tab') {
            if (open) closeMenu();
        }
        onKeyDown?.(event);
    }

    function handleToggleClick() {
        if (!isInteractive()) return;
        if (open) {
            closeMenu();
        } else {
            openMenu(false);
            inputRef.current?.focus?.();
        }
    }

    const describedBy = [props['aria-describedby'], hint && `${inputId}-hint`, error && `${inputId}-error`].filter(Boolean).join(' ');

    const menuNode = open ? (
        <div
            ref={menuRef}
            id={listboxId}
            role="listbox"
            aria-label={label ? `${label}选项` : '计量单位选项'}
            className={`mes-combobox__menu${portalTarget ? ' mes-combobox__menu--fixed' : ''}`}
            style={portalTarget ? menuStyle ?? undefined : undefined}
        >
            {items.length > 0 ? items.map((item, index) => {
                const isSelected = !item.custom && lowerCurrent !== '' && item.value.toLowerCase() === lowerCurrent;
                const isActive = index === activeIndex;
                return (
                    <button
                        key={item.custom ? `custom:${item.value}` : item.value}
                        id={`${listboxId}-opt-${index}`}
                        type="button"
                        role="option"
                        aria-selected={isSelected}
                        className={[
                            'mes-combobox__option',
                            isActive && 'mes-combobox__option--active',
                            isSelected && 'mes-combobox__option--selected',
                            item.custom && 'mes-combobox__option--custom',
                            item.hasDivider && 'mes-combobox__option--divider',
                        ].filter(Boolean).join(' ')}
                        onMouseDown={(event) => event.preventDefault()}
                        onMouseEnter={() => setActiveIndex(index)}
                        onClick={() => selectOption(item.value)}
                    >
                        {item.custom ? (
                            <span>使用自定义单位「{item.value}」</span>
                        ) : (
                            <>
                                <span className="mes-combobox__option-main">
                                    <span className="mes-combobox__option-code">{item.value}</span>
                                    {item.hint && <span className="mes-combobox__option-hint">{item.hint}</span>}
                                </span>
                                {isSelected && <Check size={15} className="mes-combobox__check" aria-hidden="true" />}
                            </>
                        )}
                    </button>
                );
            }) : (
                <div className="mes-combobox__empty">直接输入即可使用自定义单位</div>
            )}
        </div>
    ) : null;

    return (
        <div className={`mes-field ${wrapperClassName}`.trim()}>
            {label && <label htmlFor={inputId}>{label}</label>}
            <div ref={rootRef} className="mes-combobox">
                <div className="mes-combobox__control">
                    <input
                        {...props}
                        ref={inputRef}
                        id={inputId}
                        name={name}
                        type="text"
                        role="combobox"
                        autoComplete="off"
                        aria-autocomplete="list"
                        aria-expanded={open}
                        aria-controls={open ? listboxId : undefined}
                        aria-activedescendant={open && activeIndex >= 0 && items[activeIndex] ? `${listboxId}-opt-${activeIndex}` : undefined}
                        aria-invalid={error ? true : props['aria-invalid']}
                        aria-describedby={describedBy || undefined}
                        className={`mes-input ${className}`.trim()}
                        maxLength={maxLength}
                        placeholder={placeholder}
                        disabled={disabled}
                        readOnly={readOnly}
                        required={required}
                        {...(isControlled ? { value: currentValue } : { defaultValue: defaultValue ?? '' })}
                        onFocus={handleInputFocus}
                        onClick={handleInputClick}
                        onBlur={handleInputBlur}
                        onChange={handleInputChange}
                        onKeyDown={handleInputKeyDown}
                    />
                    <button
                        type="button"
                        className="mes-combobox__toggle"
                        tabIndex={-1}
                        disabled={disabled || readOnly}
                        aria-label={open ? '收起计量单位选项' : '展开计量单位选项'}
                        aria-expanded={open}
                        aria-controls={open ? listboxId : undefined}
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={handleToggleClick}
                    >
                        <ChevronDown size={16} aria-hidden="true" />
                    </button>
                </div>
                {portalTarget ? createPortal(menuNode, portalTarget) : menuNode}
            </div>
            {hint && <span className="mes-muted" id={`${inputId}-hint`}>{hint}</span>}
            {error && <span className="mes-field__error" id={`${inputId}-error`}>{error}</span>}
        </div>
    );
}
