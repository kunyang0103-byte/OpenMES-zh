import React, { useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { AnimatePresence, motion, useIsPresent } from 'motion/react';
import { ArrowDown, ArrowUp, CornerDownLeft, Search, Zap } from 'lucide-react';
import { useWorkbench } from './WorkbenchContext.jsx';

function Highlight({ text, query }) {
    if (!query) return text;
    const index = text.toLowerCase().indexOf(query.toLowerCase());
    if (index < 0) return text;
    return <>{text.slice(0, index)}<mark>{text.slice(index, index + query.length)}</mark>{text.slice(index + query.length)}</>;
}

function PaletteOverlay({ children, onClose }) {
    // AnimatePresence retains the last open render until the exit finishes.
    const present = useIsPresent();
    return (
        <motion.div
            className="ws-palette-overlay"
            inert={!present}
            style={{ pointerEvents: present ? 'auto' : 'none' }}
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0, transition: { duration: 0.1 } }}
            transition={{ duration: 0.14 }}
            onMouseDown={(event) => { if (present && event.target === event.currentTarget) onClose(); }}
        >
            <motion.div
                className="ws-palette"
                role="dialog"
                aria-modal={present}
                aria-label="命令面板"
                initial={{ opacity: 0, y: 10, scale: 0.985 }}
                animate={{ opacity: 1, y: 0, scale: 1 }}
                exit={{ opacity: 0, y: 6, scale: 0.985, transition: { duration: 0.1 } }}
                transition={{ type: 'spring', damping: 30, stiffness: 420 }}
            >
                {children}
            </motion.div>
        </motion.div>
    );
}

/**
 * ⌘K palette in the Route Designer's style: grouped results, arrow keys + Enter,
 * highlighted matches. `items` are { id, title, group, hint?, icon?, keywords?, run }.
 */
export default function CommandPalette({ items }) {
    const { paletteOpen, closePalette } = useWorkbench();
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const inputRef = useRef(null);
    const listRef = useRef(null);
    const returnFocus = useRef(null);
    const listId = useId();

    const releaseFocus = () => {
        if (document.activeElement === inputRef.current) {
            inputRef.current?.blur();
        }
        const target = returnFocus.current;
        if (target instanceof HTMLElement && target !== document.body && target.isConnected && document.activeElement !== target) {
            target.focus({ preventScroll: true });
        }
    };

    const dismiss = () => {
        releaseFocus();
        closePalette();
    };

    useLayoutEffect(() => {
        if (!paletteOpen) return undefined;
        returnFocus.current = document.activeElement;
        setQuery('');
        setActive(0);
        const timer = setTimeout(() => inputRef.current?.focus(), 10);
        return () => {
            clearTimeout(timer);
            releaseFocus();
        };
    }, [paletteOpen]);

    useEffect(() => {
        if (!paletteOpen) return undefined;
        function onEscape(event) {
            if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing || event.keyCode === 229) return;
            event.preventDefault();
            dismiss();
        }
        window.addEventListener('keydown', onEscape);
        return () => window.removeEventListener('keydown', onEscape);
    }, [paletteOpen, closePalette]);

    const results = useMemo(() => {
        const needle = query.trim().toLowerCase();
        const list = items.filter((item) => !item.disabled);
        if (!needle) return list;
        return list.filter((item) => `${item.title} ${item.hint ?? ''} ${item.group ?? ''} ${item.keywords ?? ''}`.toLowerCase().includes(needle));
    }, [items, query]);

    useEffect(() => { setActive(0); }, [query]);

    useEffect(() => {
        listRef.current?.querySelector('[aria-selected="true"]')?.scrollIntoView?.({ block: 'nearest' });
    }, [active]);

    function run(item) {
        dismiss();
        // Let the palette unmount before the command opens dialogs or navigates.
        setTimeout(() => item.run(), 0);
    }

    function onKeyDown(event) {
        if (event.nativeEvent?.isComposing || event.isComposing || event.keyCode === 229) return;
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActive((index) => (results.length ? (index + 1) % results.length : 0));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((index) => (results.length ? (index - 1 + results.length) % results.length : 0));
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (results[active]) run(results[active]);
        } else if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            dismiss();
        }
    }

    let lastGroup = null;
    return (
        <AnimatePresence>
            {paletteOpen && (
                <PaletteOverlay key="palette" onClose={dismiss}>
                    <div className="ws-palette-search">
                        <Search size={17} aria-hidden="true" />
                        <input
                            ref={inputRef}
                            role="combobox"
                            aria-expanded="true"
                            aria-controls={listId}
                            aria-activedescendant={results[active] ? `${listId}-${active}` : undefined}
                            aria-label="搜索页面与命令"
                            placeholder="搜索页面、视图与命令…"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            onKeyDown={onKeyDown}
                        />
                        <kbd className="mes-kbd">Esc</kbd>
                    </div>
                    <div className="ws-palette-list" id={listId} role="listbox" aria-label="搜索结果" ref={listRef}>
                        {results.length === 0 && (
                            <div className="ws-palette-empty">
                                没有找到“{query.trim()}”相关的页面或命令，换个关键词试试。
                            </div>
                        )}
                        {results.map((item, index) => {
                            const Icon = item.icon ?? Zap;
                            const header = item.group !== lastGroup ? item.group : null;
                            lastGroup = item.group;
                            return (
                                <React.Fragment key={item.id}>
                                    {header && <div className="ws-palette-group" role="presentation">{header}</div>}
                                    <button
                                        type="button"
                                        id={`${listId}-${index}`}
                                        role="option"
                                        aria-selected={index === active}
                                        className="ws-palette-opt"
                                        tabIndex={-1}
                                        onMouseMove={() => setActive(index)}
                                        onClick={() => run(item)}
                                    >
                                        <span className={`av${item.tone === 'brand' ? ' brand' : ''}`}><Icon size={15} aria-hidden="true" /></span>
                                        <span className="main">
                                            <b><Highlight text={item.title} query={query.trim()} /></b>
                                            {item.hint && <span>{item.hint}</span>}
                                        </span>
                                        {item.shortcut && <kbd className="mes-kbd">{item.shortcut.toUpperCase()}</kbd>}
                                    </button>
                                </React.Fragment>
                            );
                        })}
                    </div>
                    <div className="ws-palette-foot" aria-hidden="true">
                        <span><ArrowUp size={12} /><ArrowDown size={12} />选择</span>
                        <span><CornerDownLeft size={12} />打开</span>
                        <span><kbd className="mes-kbd">?</kbd>快捷键</span>
                    </div>
                </PaletteOverlay>
            )}
        </AnimatePresence>
    );
}
