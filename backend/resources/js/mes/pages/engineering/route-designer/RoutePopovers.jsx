import React, { createContext, useContext, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Check, Search, X } from 'lucide-react';

export const OverlayRootContext = createContext(null);

export function OverlayPortal({ children }) {
    const rootRef = useContext(OverlayRootContext);
    if (rootRef?.current) return createPortal(children, rootRef.current);
    return children;
}

export function HighlightText({ text, query }) {
    const raw = String(text ?? '');
    const q = String(query ?? '').trim();
    if (!q) return raw;
    const idx = raw.toLowerCase().indexOf(q.toLowerCase());
    if (idx < 0) return raw;
    return (
        <>
            {raw.slice(0, idx)}
            <mark>{raw.slice(idx, idx + q.length)}</mark>
            {raw.slice(idx + q.length)}
        </>
    );
}

function usePopoverPosition(anchorRect, width, dir) {
    const popRef = useRef(null);
    const [pos, setPos] = useState({ left: 16, top: 64, ready: false });

    useLayoutEffect(() => {
        if (!anchorRect) return;
        const winW = window.innerWidth || 1280;
        const winH = window.innerHeight || 800;
        const w = Math.min(width, winW - 24);
        let left = anchorRect.alignRight
            ? anchorRect.right - w
            : anchorRect.left;
        left = Math.max(12, Math.min(left, winW - w - 12));
        const h = popRef.current?.offsetHeight || 260;
        let top;
        if (dir === 'up' || (anchorRect.bottom + h + 12 > winH && anchorRect.top - h - 6 > 12)) {
            top = Math.max(12, anchorRect.top - h - 6);
        } else {
            top = Math.max(12, Math.min(anchorRect.bottom + 6, winH - h - 12));
        }
        setPos({ left, top, width: w, ready: true });
    }, [anchorRect, width, dir]);

    return { popRef, pos };
}

export function PopoverBox({ anchorRect, width = 340, dir = 'down', className = '', onClose, children }) {
    const { popRef, pos } = usePopoverPosition(anchorRect, width, dir);

    useEffect(() => {
        function onMouseDown(event) {
            if (popRef.current && !popRef.current.contains(event.target)) {
                onClose?.();
            }
        }
        function onKeyDown(event) {
            if (event.key === 'Escape') {
                event.stopPropagation();
                onClose?.();
            }
        }
        document.addEventListener('mousedown', onMouseDown, true);
        document.addEventListener('keydown', onKeyDown, true);
        return () => {
            document.removeEventListener('mousedown', onMouseDown, true);
            document.removeEventListener('keydown', onKeyDown, true);
        };
    }, [onClose, popRef]);

    if (!anchorRect) return null;
    return (
        <OverlayPortal>
            <div
                ref={popRef}
                className={`rd2-pop ${className}`}
                style={{ left: pos.left, top: pos.top, width: pos.width ?? width }}
                onMouseDown={(e) => e.stopPropagation()}
            >
                {children}
            </div>
        </OverlayPortal>
    );
}

export function SearchableCombo({
    anchorRect,
    width = 360,
    dir = 'down',
    placeholder = '搜索…',
    emptyText = '',
    value,
    items = [],
    onPick,
    onClose,
}) {
    const [q, setQ] = useState('');
    const [hi, setHi] = useState(0);
    const inputRef = useRef(null);
    const listRef = useRef(null);

    const filtered = useMemo(() => {
        const ql = q.trim().toLowerCase();
        if (!ql) return items;
        return items.filter((it) => String(it.q ?? `${it.main} ${it.sub ?? ''}`).toLowerCase().includes(ql));
    }, [items, q]);

    useEffect(() => {
        setHi(0);
    }, [q]);

    useEffect(() => {
        const timer = setTimeout(() => inputRef.current?.focus(), 10);
        return () => clearTimeout(timer);
    }, []);

    useEffect(() => {
        listRef.current?.querySelector('.hi')?.scrollIntoView?.({ block: 'nearest' });
    }, [hi]);

    function handleKeyDown(event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setHi((prev) => Math.min(Math.max(0, filtered.length - 1), prev + 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setHi((prev) => Math.max(0, prev - 1));
        } else if (event.key === 'Enter') {
            event.preventDefault();
            const item = filtered[hi];
            if (item && !item.dis) {
                onClose?.();
                onPick?.(item.v, item);
            }
        } else if (event.key === 'Escape') {
            event.preventDefault();
            onClose?.();
        }
    }

    let lastGroup = null;
    return (
        <PopoverBox anchorRect={anchorRect} width={width} dir={dir} onClose={onClose}>
            <div className="rd2-combo-search">
                <Search size={15} className="rd2-faint" />
                <input
                    ref={inputRef}
                    value={q}
                    placeholder={placeholder}
                    onChange={(e) => setQ(e.target.value)}
                    onKeyDown={handleKeyDown}
                />
                <span className="rd2-kbd">Esc</span>
            </div>
            <div ref={listRef} className="rd2-combo-list">
                {filtered.length === 0 ? (
                    <div className="rd2-empty-state" style={{ padding: '26px 10px' }}>
                        <Search size={18} className="rd2-faint" style={{ margin: '0 auto 6px' }} />
                        <div>{q.trim() ? `没有匹配「${q}」的结果` : (emptyText || '没有可选项')}</div>
                    </div>
                ) : filtered.map((it, idx) => {
                    const showGroup = it.g && it.g !== lastGroup;
                    if (it.g !== lastGroup) lastGroup = it.g;
                    const isCur = value !== undefined && value !== null && String(value) === String(it.v);
                    return (
                        <React.Fragment key={`${it.v}-${idx}`}>
                            {showGroup && <div className="rd2-combo-group">{it.g}</div>}
                            <div
                                role="option"
                                aria-selected={isCur}
                                className={`rd2-combo-opt ${idx === hi ? 'hi' : ''} ${it.dis ? 'dis' : ''} ${isCur ? 'cur' : ''}`}
                                onMouseMove={() => { if (hi !== idx) setHi(idx); }}
                                onClick={() => {
                                    if (it.dis) return;
                                    onClose?.();
                                    onPick?.(it.v, it);
                                }}
                            >
                                {it.av}
                                <div className="main">
                                    <b><HighlightText text={it.main} query={q} /></b>
                                    {it.sub && <span><HighlightText text={it.sub} query={q} /></span>}
                                </div>
                                {it.badge}
                                {isCur && <Check size={14} style={{ color: 'var(--rd-brand)', flex: 'none' }} />}
                            </div>
                        </React.Fragment>
                    );
                })}
            </div>
            <div className="rd2-combo-foot">
                <span><span className="rd2-kbd">↑</span><span className="rd2-kbd">↓</span>选择</span>
                <span><span className="rd2-kbd">↵</span>确认</span>
                <span><span className="rd2-kbd">Esc</span>关闭</span>
                <span style={{ marginLeft: 'auto' }}>{filtered.length} 项</span>
            </div>
        </PopoverBox>
    );
}

export function ContextMenu({ anchorRect, items = [], width = 236, dir = 'down', onClose }) {
    return (
        <PopoverBox anchorRect={anchorRect} width={width} dir={dir} className="rd2-menu" onClose={onClose}>
            {items.map((it, idx) => {
                if (it === '-') return <div key={`sep-${idx}`} className="rd2-menu-sep" />;
                if (it.label) return <div key={`lbl-${idx}`} className="rd2-menu-label">{it.label}</div>;
                const Icon = it.Icon;
                return (
                    <div key={`item-${idx}`} className="rd2-row" style={{ gap: 2 }}>
                        <button
                            type="button"
                            className={`rd2-menu-item ${it.danger ? 'danger' : ''}`}
                            disabled={it.disabled}
                            title={it.title}
                            onClick={() => {
                                onClose?.();
                                it.onClick?.();
                            }}
                        >
                            {Icon ? <Icon size={14} /> : <span style={{ width: 14, flex: 'none' }} />}
                            <span style={{ flex: 1, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{it.t}</span>
                            {it.r && <span className="r">{it.r}</span>}
                            {it.on && <Check size={14} className="ck-mark" />}
                        </button>
                        {it.extraAction && (
                            <button
                                type="button"
                                className="rd2-btn rd2-btn-danger-ghost rd2-btn-icon rd2-btn-xs"
                                title={it.extraAction.title}
                                aria-label={it.extraAction.ariaLabel}
                                onClick={(e) => {
                                    e.stopPropagation();
                                    onClose?.();
                                    it.extraAction.onClick?.();
                                }}
                            >
                                <it.extraAction.Icon size={13} />
                            </button>
                        )}
                    </div>
                );
            })}
        </PopoverBox>
    );
}

export function RouteModal({ open, size = '', busy = false, onClose, children }) {
    useEffect(() => {
        if (!open) return;
        function onKey(event) {
            if (event.key === 'Escape' && !busy) {
                event.stopPropagation();
                onClose?.();
            }
        }
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [open, busy, onClose]);

    if (!open) return null;
    return (
        <OverlayPortal>
            <div
                className="rd2-overlay"
                role="dialog"
                aria-modal="true"
                onMouseDown={(e) => {
                    if (e.target === e.currentTarget && !busy) onClose?.();
                }}
            >
                <div className={`rd2-modal ${size}`} onMouseDown={(e) => e.stopPropagation()}>
                    {children}
                </div>
            </div>
        </OverlayPortal>
    );
}

export function rectFromElement(el, alignRight = false) {
    if (!el) return null;
    const r = el.getBoundingClientRect();
    return { left: r.left, right: r.right, top: r.top, bottom: r.bottom, width: r.width, alignRight };
}

export function rectFromPoint(x, y) {
    return { left: x, right: x, top: y, bottom: y, width: 1, alignRight: false };
}

export function ModalCloseButton({ busy, onClose }) {
    return (
        <button type="button" className="rd2-btn rd2-btn-ghost rd2-btn-icon" aria-label="关闭" disabled={busy} onClick={onClose}>
            <X size={16} />
        </button>
    );
}
