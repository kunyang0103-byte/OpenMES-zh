import React, { useCallback, useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { Check, ChevronDown, Package, Sparkles } from 'lucide-react';
import { HighlightText, OverlayPortal } from './RoutePopovers.jsx';

export default function ConsumableCombobox({
    value = '',
    selectedCode = '',
    materials = [],
    disabled = false,
    placeholder = '选择辅料或自由输入',
    ariaLabel = '辅料名称',
    onNameChange,
    onSelectMaterial,
}) {
    const generatedId = useId();
    const listboxId = `${generatedId}-listbox`;

    const rootRef = useRef(null);
    const inputRef = useRef(null);
    const menuRef = useRef(null);

    const [open, setOpen] = useState(false);
    const [scope, setScope] = useState('auxiliary');
    const [filtering, setFiltering] = useState(false);
    const [activeIndex, setActiveIndex] = useState(-1);
    const [menuStyle, setMenuStyle] = useState(null);

    const rawValue = String(value ?? '');
    const trimmedQuery = rawValue.trim();
    const lowerQuery = trimmedQuery.toLowerCase();
    const activeQuery = filtering ? trimmedQuery : '';

    const auxiliaryMaterials = useMemo(
        () => materials.filter((item) => item?.material_type_code === 'auxiliary'),
        [materials],
    );

    const matchesText = useCallback((item, q) => {
        if (!q) return true;
        const name = String(item?.name ?? '').toLowerCase();
        const code = String(item?.code ?? '').toLowerCase();
        return name.includes(q) || code.includes(q);
    }, []);

    const scopedMaterials = scope === 'auxiliary' ? auxiliaryMaterials : materials;

    const visibleMaterials = useMemo(() => {
        if (!filtering || !lowerQuery) return scopedMaterials;
        return scopedMaterials.filter((item) => matchesText(item, lowerQuery));
    }, [scopedMaterials, filtering, lowerQuery, matchesText]);

    const allMatchCount = useMemo(() => {
        if (scope !== 'auxiliary' || !filtering || !lowerQuery) return 0;
        return materials.filter((item) => matchesText(item, lowerQuery)).length;
    }, [scope, filtering, lowerQuery, materials, matchesText]);

    const hasExactVisibleMatch = useMemo(() => {
        if (!trimmedQuery) return true;
        return visibleMaterials.some((item) => String(item?.name ?? '').trim().toLowerCase() === lowerQuery);
    }, [visibleMaterials, trimmedQuery, lowerQuery]);

    const showCustomOption = Boolean(trimmedQuery && !hasExactVisibleMatch);

    const optionEntries = useMemo(() => {
        const list = visibleMaterials.map((material) => ({
            type: 'material',
            key: `mat:${material.id ?? material.code ?? material.name}`,
            material,
        }));
        if (showCustomOption) {
            list.push({
                type: 'custom',
                key: `custom:${trimmedQuery}`,
                label: trimmedQuery,
            });
        }
        return list;
    }, [visibleMaterials, showCustomOption, trimmedQuery]);

    const closeMenu = useCallback(() => {
        setOpen(false);
        setFiltering(false);
        setActiveIndex(-1);
    }, []);

    const openMenu = useCallback((shouldFilter = false) => {
        if (disabled) return;
        setScope('auxiliary');
        setFiltering(shouldFilter);
        setOpen(true);
        setActiveIndex(-1);
    }, [disabled]);

    const updatePosition = useCallback(() => {
        const anchor = rootRef.current;
        if (!anchor) return;
        const rect = anchor.getBoundingClientRect();
        const drawerBody = anchor.closest('.rd2-dr-body');
        if (drawerBody) {
            const bodyRect = drawerBody.getBoundingClientRect();
            if (bodyRect.height > 0 && rect.height > 0 && (rect.bottom < bodyRect.top || rect.top > bodyRect.bottom)) {
                closeMenu();
                return;
            }
        }

        const winW = window.innerWidth || 1280;
        const winH = window.innerHeight || 800;
        const desiredWidth = Math.max(336, rect.width || 0);
        const width = Math.min(desiredWidth, Math.max(240, winW - 24));
        const left = Math.max(12, Math.min(rect.left, winW - width - 12));
        const spaceBelow = winH - rect.bottom - 12;
        const spaceAbove = rect.top - 12;
        const openUpward = spaceBelow < 230 && spaceAbove > spaceBelow;
        const maxHeight = Math.min(340, Math.max(170, openUpward ? spaceAbove : spaceBelow));

        setMenuStyle({
            left,
            width,
            maxHeight,
            ...(openUpward
                ? { bottom: Math.max(12, winH - rect.top + 4), top: 'auto' }
                : { top: Math.max(12, rect.bottom + 4), bottom: 'auto' }),
        });
    }, [closeMenu]);

    useLayoutEffect(() => {
        if (!open) return;
        updatePosition();
    }, [open, scope, optionEntries.length, updatePosition]);

    useEffect(() => {
        if (!open) return;
        const handleOutsideMouseDown = (event) => {
            const target = event.target;
            if (rootRef.current?.contains(target) || menuRef.current?.contains(target)) return;
            closeMenu();
        };
        const handleResize = () => updatePosition();
        const handleScroll = (event) => {
            if (event.target && menuRef.current?.contains(event.target)) return;
            updatePosition();
        };
        document.addEventListener('mousedown', handleOutsideMouseDown, true);
        window.addEventListener('resize', handleResize);
        window.addEventListener('scroll', handleScroll, true);
        return () => {
            document.removeEventListener('mousedown', handleOutsideMouseDown, true);
            window.removeEventListener('resize', handleResize);
            window.removeEventListener('scroll', handleScroll, true);
        };
    }, [open, closeMenu, updatePosition]);

    useEffect(() => {
        if (!open || activeIndex < 0) return;
        const optionEl = document.getElementById(`${listboxId}-opt-${activeIndex}`);
        optionEl?.scrollIntoView?.({ block: 'nearest' });
    }, [open, activeIndex, listboxId]);

    const handlePickEntry = useCallback((entry) => {
        if (!entry) return;
        if (entry.type === 'material') {
            onSelectMaterial?.(entry.material);
        } else if (entry.type === 'custom') {
            onSelectMaterial?.({ name: entry.label, code: '', material_id: null });
        }
        closeMenu();
        inputRef.current?.focus?.();
    }, [onSelectMaterial, closeMenu]);

    function handleInputFocus() {
        if (!open) openMenu(false);
    }

    function handleInputClick() {
        if (!open) openMenu(false);
    }

    function handleInputBlur(event) {
        const nextFocus = event.relatedTarget;
        if (rootRef.current?.contains(nextFocus) || menuRef.current?.contains(nextFocus)) {
            return;
        }
        closeMenu();
    }

    function handleInputChange(event) {
        const next = event.target.value;
        onNameChange?.(next);
        if (!open) {
            setScope('auxiliary');
            setOpen(true);
        }
        setFiltering(true);
        setActiveIndex(-1);
    }

    function handleKeyDown(event) {
        if (disabled) return;
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            if (!open) {
                openMenu(false);
                if (optionEntries.length > 0) setActiveIndex(0);
            } else if (optionEntries.length > 0) {
                setActiveIndex((prev) => (prev + 1) % optionEntries.length);
            }
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            if (!open) {
                openMenu(false);
                if (optionEntries.length > 0) setActiveIndex(optionEntries.length - 1);
            } else if (optionEntries.length > 0) {
                setActiveIndex((prev) => (prev <= 0 ? optionEntries.length - 1 : prev - 1));
            }
        } else if (event.key === 'Enter') {
            if (open && activeIndex >= 0 && activeIndex < optionEntries.length) {
                event.preventDefault();
                handlePickEntry(optionEntries[activeIndex]);
            } else if (open && showCustomOption) {
                event.preventDefault();
                handlePickEntry(optionEntries.at(-1));
            } else if (open) {
                event.preventDefault();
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
    }

    function handleChevronClick(event) {
        event.preventDefault();
        if (disabled) return;
        if (open) {
            closeMenu();
        } else {
            openMenu(false);
            inputRef.current?.focus?.();
        }
    }

    function switchScope(nextScope) {
        setScope(nextScope);
        setActiveIndex(-1);
    }

    const isSelectedMaterial = (material) => {
        if (selectedCode && material.code && String(selectedCode).trim().toLowerCase() === String(material.code).trim().toLowerCase()) {
            return true;
        }
        return Boolean(
            trimmedQuery
            && material.name
            && String(material.name).trim().toLowerCase() === lowerQuery
            && (!selectedCode || !material.code),
        );
    };

    const renderEmptyState = () => {
        if (scope === 'auxiliary' && auxiliaryMaterials.length === 0) {
            return (
                <div className="rd2-ccombo-empty">
                    <div>物料主数据「辅料」分类下暂无记录，可切换到全部物料，或直接输入自定义辅料名。</div>
                    {materials.length > 0 && (
                        <button
                            type="button"
                            className="rd2-btn rd2-btn-soft rd2-btn-xs"
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => switchScope('all')}
                        >
                            切换到全部物料 ({materials.length})
                        </button>
                    )}
                </div>
            );
        }

        if (materials.length === 0) {
            return (
                <div className="rd2-ccombo-empty">
                    <div>物料主数据暂无可选物料，可直接输入自定义辅料名。</div>
                </div>
            );
        }

        if (scope === 'auxiliary' && filtering && lowerQuery && allMatchCount > 0) {
            return (
                <div className="rd2-ccombo-empty">
                    <div>「辅料」分类下未找到匹配「{trimmedQuery}」的物料</div>
                    <button
                        type="button"
                        className="rd2-btn rd2-btn-soft rd2-btn-xs"
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() => switchScope('all')}
                    >
                        在全部物料中查看 ({allMatchCount})
                    </button>
                </div>
            );
        }

        return (
            <div className="rd2-ccombo-empty">
                <div>
                    {filtering && trimmedQuery
                        ? `未找到匹配「${trimmedQuery}」的物料，可直接回车或失焦保留为自定义辅料。`
                        : '当前分类下暂无可选物料，可直接输入自定义辅料名。'}
                </div>
            </div>
        );
    };

    return (
        <div ref={rootRef} className="rd2-ccombo">
            <input
                ref={inputRef}
                type="text"
                role="combobox"
                autoComplete="off"
                aria-label={ariaLabel}
                aria-autocomplete="list"
                aria-expanded={open}
                aria-controls={open ? listboxId : undefined}
                aria-activedescendant={open && activeIndex >= 0 && optionEntries[activeIndex] ? `${listboxId}-opt-${activeIndex}` : undefined}
                className="rd2-input rd2-input-sm rd2-input-ghost rd2-ccombo-input"
                disabled={disabled}
                value={rawValue}
                placeholder={placeholder}
                onFocus={handleInputFocus}
                onClick={handleInputClick}
                onBlur={handleInputBlur}
                onChange={handleInputChange}
                onKeyDown={handleKeyDown}
            />
            <span
                className={`rd2-ccombo-chev ${open ? 'open' : ''} ${disabled ? 'disabled' : ''}`}
                aria-hidden="true"
                onMouseDown={(e) => e.preventDefault()}
                onClick={handleChevronClick}
            >
                <ChevronDown size={13} />
            </span>

            {open && !disabled && (
                <OverlayPortal>
                    <div
                        ref={menuRef}
                        id={listboxId}
                        role="listbox"
                        aria-label="辅料主数据候选列表"
                        className="rd2-pop rd2-ccombo-pop"
                        style={menuStyle ?? undefined}
                        onMouseDown={(e) => e.stopPropagation()}
                    >
                        <div className="rd2-ccombo-head">
                            <div className="rd2-ccombo-tabs" role="tablist" aria-label="物料筛选范围">
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={scope === 'auxiliary'}
                                    className={`rd2-ccombo-tab ${scope === 'auxiliary' ? 'on' : ''}`}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => switchScope('auxiliary')}
                                >
                                    辅料 ({auxiliaryMaterials.length})
                                </button>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={scope === 'all'}
                                    className={`rd2-ccombo-tab ${scope === 'all' ? 'on' : ''}`}
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => switchScope('all')}
                                >
                                    全部物料 ({materials.length})
                                </button>
                            </div>
                        </div>

                        <div className="rd2-ccombo-list">
                            {visibleMaterials.length === 0 ? (
                                renderEmptyState()
                            ) : (
                                visibleMaterials.map((material, idx) => {
                                    const isAux = material.material_type_code === 'auxiliary';
                                    const isSelected = isSelectedMaterial(material);
                                    const isHi = idx === activeIndex;
                                    const typeLabel = material.material_type_name || (isAux ? '辅料' : '未分类');
                                    const typeCls = isAux ? 'rd2-b-teal' : (material.material_type_name ? '' : 'rd2-b-none');

                                    return (
                                        <div
                                            key={material.id ?? `${material.code}-${idx}`}
                                            id={`${listboxId}-opt-${idx}`}
                                            role="option"
                                            aria-selected={isSelected}
                                            className={`rd2-combo-opt ${isHi ? 'hi' : ''} ${isSelected ? 'cur' : ''}`}
                                            onMouseDown={(e) => e.preventDefault()}
                                            onMouseMove={() => { if (activeIndex !== idx) setActiveIndex(idx); }}
                                            onClick={() => handlePickEntry(optionEntries[idx])}
                                        >
                                            <span
                                                className="rd2-ccombo-av"
                                                style={isAux
                                                    ? { background: 'var(--rd-teal-50)', color: 'var(--rd-teal-700)' }
                                                    : { background: 'var(--rd-surface-3)', color: 'var(--rd-ink-3)' }}
                                            >
                                                <Package size={13} />
                                            </span>
                                            <div className="main">
                                                <b><HighlightText text={material.name ?? ''} query={activeQuery} /></b>
                                                <span className="rd2-mono"><HighlightText text={material.code || '—'} query={activeQuery} /></span>
                                            </div>
                                            <span className={`rd2-badge ${typeCls}`.trim()}>{typeLabel}</span>
                                            {isSelected && <Check size={14} style={{ color: 'var(--rd-brand)', flex: 'none' }} aria-hidden="true" />}
                                        </div>
                                    );
                                })
                            )}

                            {showCustomOption && (() => {
                                const customIdx = visibleMaterials.length;
                                const isHi = customIdx === activeIndex;
                                return (
                                    <div
                                        id={`${listboxId}-opt-${customIdx}`}
                                        role="option"
                                        aria-selected={false}
                                        className={`rd2-combo-opt rd2-ccombo-custom ${isHi ? 'hi' : ''}`}
                                        onMouseDown={(e) => e.preventDefault()}
                                        onMouseMove={() => { if (activeIndex !== customIdx) setActiveIndex(customIdx); }}
                                        onClick={() => handlePickEntry(optionEntries[customIdx])}
                                    >
                                        <span className="rd2-ccombo-av" style={{ background: 'var(--rd-amber-50)', color: 'var(--rd-amber-700)' }}>
                                            <Sparkles size={13} />
                                        </span>
                                        <div className="main">
                                            <b>使用自定义辅料「{trimmedQuery}」</b>
                                            <span>保留当前手输内容，不绑定物料编码</span>
                                        </div>
                                        <span className="rd2-badge rd2-b-amber">自由输入</span>
                                    </div>
                                );
                            })()}
                        </div>

                        <div className="rd2-combo-foot">
                            <span><span className="rd2-kbd">↑</span><span className="rd2-kbd">↓</span>选择</span>
                            <span><span className="rd2-kbd">↵</span>确认</span>
                            <span><span className="rd2-kbd">Esc</span>关闭</span>
                            <span style={{ marginLeft: 'auto' }}>支持自由输入</span>
                        </div>
                    </div>
                </OverlayPortal>
            )}
        </div>
    );
}
