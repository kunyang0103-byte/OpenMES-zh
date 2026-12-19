import React, {
    createContext, useCallback, useContext, useEffect, useId, useMemo, useRef, useState,
} from 'react';

/**
 * Workbench-wide interaction state shared by the shell and every page:
 * the command palette (⌘K / Ctrl+K), the shortcut sheet (?) and the commands
 * that the current page registers with useWorkbenchCommands().
 *
 * Mirrors the Route Designer studio, which keeps its own palette: while a
 * .rd2-studio is on screen the global shortcuts step aside.
 */
const WorkbenchContext = createContext(null);

function typingTarget(target) {
    if (!(target instanceof Element)) return false;
    return Boolean(target.closest('input, textarea, select, [contenteditable]'));
}

function studioOwnsShortcuts() {
    return typeof document !== 'undefined' && Boolean(document.querySelector('.rd2-studio'));
}

export function WorkbenchProvider({ children }) {
    const [paletteOpen, setPaletteOpen] = useState(false);
    const [shortcutsOpen, setShortcutsOpen] = useState(false);
    const [registry, setRegistry] = useState(() => new Map());

    const register = useCallback((key, commands) => {
        setRegistry((previous) => {
            const next = new Map(previous);
            if (commands?.length) next.set(key, commands);
            else next.delete(key);
            return next;
        });
    }, []);

    const commands = useMemo(() => [...registry.values()].flat(), [registry]);

    useEffect(() => {
        function onKeyDown(event) {
            if (event.defaultPrevented || event.isComposing || event.keyCode === 229 || studioOwnsShortcuts()) return;
            if (document.querySelector('dialog[open]')) return;
            const mod = event.ctrlKey || event.metaKey;
            if (mod && !event.altKey && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                setShortcutsOpen(false);
                if (!event.repeat) setPaletteOpen((open) => !open);
                return;
            }
            if (mod || event.altKey || typingTarget(event.target)) return;
            if (paletteOpen || shortcutsOpen || event.repeat) return;
            if (event.key === '?' || (event.key === '/' && event.shiftKey)) {
                event.preventDefault();
                setShortcutsOpen(true);
            } else if (event.key === '/') {
                event.preventDefault();
                setPaletteOpen(true);
            } else if (!event.shiftKey) {
                const command = commands.find((item) => item.shortcut && item.shortcut.toLowerCase() === event.key.toLowerCase() && !item.disabled);
                if (command) {
                    event.preventDefault();
                    command.run();
                }
            }
        }
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [commands, paletteOpen, shortcutsOpen]);

    const value = useMemo(() => ({
        commands,
        register,
        paletteOpen,
        shortcutsOpen,
        openPalette: () => { setShortcutsOpen(false); setPaletteOpen(true); },
        closePalette: () => setPaletteOpen(false),
        openShortcuts: () => { setPaletteOpen(false); setShortcutsOpen(true); },
        closeShortcuts: () => setShortcutsOpen(false),
    }), [commands, register, paletteOpen, shortcutsOpen]);

    return <WorkbenchContext.Provider value={value}>{children}</WorkbenchContext.Provider>;
}

const fallback = {
    commands: [],
    register: () => {},
    paletteOpen: false,
    shortcutsOpen: false,
    openPalette: () => {},
    closePalette: () => {},
    openShortcuts: () => {},
    closeShortcuts: () => {},
};

/** Pages rendered outside the shell (tests, standalone screens) get a no-op workbench. */
export function useWorkbench() {
    return useContext(WorkbenchContext) ?? fallback;
}

/**
 * Register commands for the command palette while the calling component is mounted.
 * Each command: { id, title, group?, hint?, icon?, shortcut?, disabled?, run }.
 * `run` always sees the latest render's closure.
 */
export function useWorkbenchCommands(commands) {
    const { register } = useWorkbench();
    const key = useId();
    const latest = useRef(commands);
    latest.current = commands;
    const signature = (commands ?? []).filter(Boolean)
        .map((command) => `${command.id}|${command.title}|${command.hint ?? ''}|${command.disabled ? 1 : 0}|${command.shortcut ?? ''}`)
        .join('\n');

    useEffect(() => {
        const list = (latest.current ?? []).filter(Boolean).map((command) => ({
            ...command,
            run: (...args) => latest.current.find((item) => item?.id === command.id)?.run?.(...args),
        }));
        register(key, list);
    }, [key, register, signature]);

    useEffect(() => () => register(key, null), [key, register]);
}
