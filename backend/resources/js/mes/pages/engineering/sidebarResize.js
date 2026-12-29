import { useCallback, useEffect, useRef, useState } from 'react';
import { storageKey as scopedKey } from '../../lib/appPath.js';

export const PRODUCTS_RAIL_STORAGE_KEY = 'openmes.products.railWidth';
export const PRODUCTS_RAIL_DEFAULT = 288;
export const PRODUCTS_RAIL_MIN = 240;
export const PRODUCTS_RAIL_MAX = 560;
export const PRODUCTS_RAIL_MIN_MAIN = 420;
const KEYBOARD_STEP = 16;

export function maxSidebarWidth(containerWidth, {
    minWidth = PRODUCTS_RAIL_MIN,
    maxWidth = PRODUCTS_RAIL_MAX,
    minMainWidth = PRODUCTS_RAIL_MIN_MAIN,
} = {}) {
    if (Number.isFinite(containerWidth) && containerWidth > 0) {
        return Math.max(minWidth, Math.min(maxWidth, Math.floor(containerWidth - minMainWidth)));
    }
    return maxWidth;
}

export function clampSidebarWidth(value, containerWidth, options = {}) {
    const {
        defaultWidth = PRODUCTS_RAIL_DEFAULT,
        minWidth = PRODUCTS_RAIL_MIN,
        maxWidth = PRODUCTS_RAIL_MAX,
        minMainWidth = PRODUCTS_RAIL_MIN_MAIN,
    } = options;
    const numeric = Number(value);
    if (!Number.isFinite(numeric) || numeric <= 0) {
        return Math.min(maxSidebarWidth(containerWidth, { minWidth, maxWidth, minMainWidth }), Math.max(minWidth, defaultWidth));
    }
    const upper = maxSidebarWidth(containerWidth, { minWidth, maxWidth, minMainWidth });
    return Math.round(Math.min(upper, Math.max(minWidth, numeric)));
}

export function readStoredSidebarWidth(storageKey = PRODUCTS_RAIL_STORAGE_KEY, options = {}) {
    const defaultWidth = options.defaultWidth ?? PRODUCTS_RAIL_DEFAULT;
    try {
        if (typeof window === 'undefined' || !window.localStorage) return defaultWidth;
        const raw = window.localStorage.getItem(scopedKey(storageKey));
        if (raw === null || raw.trim() === '') return defaultWidth;
        const parsed = Number(raw);
        if (!Number.isFinite(parsed) || parsed <= 0) return defaultWidth;
        return clampSidebarWidth(parsed, null, options);
    } catch {
        return defaultWidth;
    }
}

export function writeStoredSidebarWidth(width, storageKey = PRODUCTS_RAIL_STORAGE_KEY) {
    try {
        if (typeof window === 'undefined' || !window.localStorage) return;
        window.localStorage.setItem(scopedKey(storageKey), String(Math.round(width)));
    } catch {
        // Ignore storage errors (private browsing / quota / restricted storage).
    }
}

export function useResizableSidebar({
    storageKey = PRODUCTS_RAIL_STORAGE_KEY,
    defaultWidth = PRODUCTS_RAIL_DEFAULT,
    minWidth = PRODUCTS_RAIL_MIN,
    maxWidth = PRODUCTS_RAIL_MAX,
    minMainWidth = PRODUCTS_RAIL_MIN_MAIN,
} = {}) {
    const containerRef = useRef(null);
    const options = { defaultWidth, minWidth, maxWidth, minMainWidth };
    const [width, setWidth] = useState(() => readStoredSidebarWidth(storageKey, options));
    const [containerWidth, setContainerWidth] = useState(0);
    const [isResizing, setIsResizing] = useState(false);
    const widthRef = useRef(width);
    widthRef.current = width;

    const measureContainer = useCallback(() => {
        const rect = containerRef.current?.getBoundingClientRect?.();
        const measured = rect?.width && rect.width > 0 ? rect.width : 0;
        setContainerWidth(measured);
        return measured;
    }, []);

    useEffect(() => {
        measureContainer();
        function handleResize() {
            const measured = measureContainer();
            if (measured > 0) {
                setWidth((current) => clampSidebarWidth(current, measured, options));
            }
        }
        window.addEventListener('resize', handleResize);
        return () => window.removeEventListener('resize', handleResize);
    }, [measureContainer, defaultWidth, minWidth, maxWidth, minMainWidth]);

    const effectiveMax = maxSidebarWidth(containerWidth, options);
    const effectiveWidth = clampSidebarWidth(width, containerWidth, options);

    const resetWidth = useCallback(() => {
        const measured = measureContainer();
        const next = clampSidebarWidth(defaultWidth, measured, options);
        widthRef.current = next;
        setWidth(next);
        writeStoredSidebarWidth(next, storageKey);
    }, [defaultWidth, maxWidth, measureContainer, minMainWidth, minWidth, storageKey]);

    const startResize = useCallback((event) => {
        if (event.button !== 0) return;
        event.preventDefault();
        const measured = measureContainer();
        const startX = event.clientX;
        const startWidth = clampSidebarWidth(widthRef.current, measured, options);

        setIsResizing(true);
        document.body.classList.add('ws-resizing-col');

        function handleMove(moveEvent) {
            const delta = moveEvent.clientX - startX;
            const liveContainerWidth = containerRef.current?.getBoundingClientRect?.().width || measured;
            const next = clampSidebarWidth(startWidth + delta, liveContainerWidth, options);
            widthRef.current = next;
            setWidth(next);
        }

        function stopResize() {
            window.removeEventListener('mousemove', handleMove);
            window.removeEventListener('mouseup', stopResize);
            window.removeEventListener('blur', stopResize);
            document.body.classList.remove('ws-resizing-col');
            setIsResizing(false);
            writeStoredSidebarWidth(widthRef.current, storageKey);
        }

        window.addEventListener('mousemove', handleMove);
        window.addEventListener('mouseup', stopResize);
        window.addEventListener('blur', stopResize);
    }, [defaultWidth, maxWidth, measureContainer, minMainWidth, minWidth, storageKey]);

    useEffect(() => () => {
        document.body.classList.remove('ws-resizing-col');
    }, []);

    const handleKeyDown = useCallback((event) => {
        const measured = measureContainer();
        if (event.key === 'ArrowRight') {
            event.preventDefault();
            const next = clampSidebarWidth(widthRef.current + KEYBOARD_STEP, measured, options);
            widthRef.current = next;
            setWidth(next);
            writeStoredSidebarWidth(next, storageKey);
        } else if (event.key === 'ArrowLeft') {
            event.preventDefault();
            const next = clampSidebarWidth(widthRef.current - KEYBOARD_STEP, measured, options);
            widthRef.current = next;
            setWidth(next);
            writeStoredSidebarWidth(next, storageKey);
        } else if (event.key === 'Home' || event.key === 'Enter') {
            event.preventDefault();
            resetWidth();
        }
    }, [defaultWidth, maxWidth, measureContainer, minMainWidth, minWidth, resetWidth, storageKey]);

    return {
        containerRef,
        width: effectiveWidth,
        isResizing,
        resetWidth,
        handleProps: {
            role: 'separator',
            'aria-orientation': 'vertical',
            'aria-label': '调整产品列表侧边栏宽度',
            'aria-valuemin': minWidth,
            'aria-valuemax': effectiveMax,
            'aria-valuenow': effectiveWidth,
            tabIndex: 0,
            title: '拖动调整宽度，双击恢复默认',
            onMouseDown: startResize,
            onDoubleClick: resetWidth,
            onKeyDown: handleKeyDown,
        },
    };
}
