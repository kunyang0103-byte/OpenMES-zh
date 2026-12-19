import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

/**
 * Right-click / Shift+F10 menu in the Route Designer's style.
 *
 *   const menu = useContextMenu();
 *   <tr onContextMenu={(e) => menu.open(e, items)} onKeyDown={menu.keyboard(items)} />
 *   <ContextMenu {...menu.props} />
 *
 * items: { label: string } | '-' | { t, Icon?, r?, danger?, disabled?, onClick }
 */
export function useContextMenu() {
    const [state, setState] = useState(null);
    const close = useCallback(() => setState(null), []);
    const open = useCallback((event, items) => {
        if (!items?.length) return;
        event.preventDefault();
        const rect = event.currentTarget.getBoundingClientRect?.();
        const x = event.clientX || (rect ? rect.left + 24 : 0);
        const y = event.clientY || (rect ? rect.top + rect.height / 2 : 0);
        setState({ x, y, items, origin: event.currentTarget });
    }, []);
    const keyboard = useCallback((items) => (event) => {
        if ((event.key === 'F10' && event.shiftKey) || event.key === 'ContextMenu') open(event, items);
    }, [open]);
    return { open, close, keyboard, props: { state, onClose: close } };
}

export default function ContextMenu({ state, onClose }) {
    const ref = useRef(null);
    const [position, setPosition] = useState(null);

    useLayoutEffect(() => {
        if (!state || !ref.current) { setPosition(null); return; }
        const { width, height } = ref.current.getBoundingClientRect();
        const left = Math.max(8, Math.min(state.x, window.innerWidth - width - 8));
        const top = state.y + height > window.innerHeight - 8 ? Math.max(8, state.y - height) : state.y;
        setPosition({ left, top });
        ref.current.querySelector('button:not(:disabled)')?.focus({ preventScroll: true });
    }, [state]);

    useEffect(() => {
        if (!state) return undefined;
        const origin = state.origin;
        function dismiss(event) {
            if (event.type === 'keydown') {
                if (event.key !== 'Escape') return;
                event.preventDefault();
                event.stopPropagation();
            }
            if (event.type === 'pointerdown' && ref.current?.contains(event.target)) return;
            onClose();
            if (event.type === 'keydown' && origin instanceof HTMLElement) origin.focus?.({ preventScroll: true });
        }
        const closeNow = () => onClose();
        document.addEventListener('pointerdown', dismiss, true);
        document.addEventListener('keydown', dismiss, true);
        window.addEventListener('resize', closeNow);
        window.addEventListener('scroll', closeNow, true);
        return () => {
            document.removeEventListener('pointerdown', dismiss, true);
            document.removeEventListener('keydown', dismiss, true);
            window.removeEventListener('resize', closeNow);
            window.removeEventListener('scroll', closeNow, true);
        };
    }, [state, onClose]);

    if (!state || typeof document === 'undefined') return null;

    function onKeyDown(event) {
        if (!['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();
        const buttons = [...ref.current.querySelectorAll('button:not(:disabled)')];
        const index = buttons.indexOf(document.activeElement);
        const next = {
            ArrowDown: (index + 1) % buttons.length,
            ArrowUp: (index - 1 + buttons.length) % buttons.length,
            Home: 0,
            End: buttons.length - 1,
        }[event.key];
        buttons[next]?.focus();
    }

    return createPortal(
        <div
            ref={ref}
            className="ws-pop ws-menu"
            role="menu"
            style={{ left: position?.left ?? state.x, top: position?.top ?? state.y, visibility: position ? 'visible' : 'hidden' }}
            onKeyDown={onKeyDown}
            onContextMenu={(event) => event.preventDefault()}
        >
            {state.items.map((item, index) => {
                if (item === '-') return <div key={`sep-${index}`} className="ws-menu-sep" role="separator" />;
                if (item.label) return <div key={`label-${index}`} className="ws-menu-label">{item.label}</div>;
                const Icon = item.Icon;
                return (
                    <button
                        key={`item-${index}`}
                        type="button"
                        role="menuitem"
                        className={`ws-menu-item${item.danger ? ' danger' : ''}`}
                        disabled={item.disabled}
                        title={item.title}
                        onClick={() => { onClose(); item.onClick?.(); }}
                    >
                        {Icon ? <Icon size={14} aria-hidden="true" /> : <span style={{ width: 14 }} />}
                        <span>{item.t}</span>
                        {item.r && <span className="r">{item.r}</span>}
                    </button>
                );
            })}
        </div>,
        state.origin?.closest?.('dialog') ?? document.body,
    );
}
