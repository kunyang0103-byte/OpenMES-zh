import React, { createContext, useCallback, useContext, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { motion } from 'motion/react';
import { X } from 'lucide-react';
import Button from './Button.jsx';
import InlineAlert from './InlineAlert.jsx';

const ToastContext = createContext(null);

function Toast({ id, message, tone, durationMs, dismiss }) {
    useEffect(() => {
        if (durationMs <= 0) return;
        const timer = setTimeout(() => dismiss(id), durationMs);
        return () => clearTimeout(timer);
    }, [durationMs, id, dismiss]);

    return (
        <motion.div initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} transition={{ duration: 0.18 }}>
            <InlineAlert tone={tone} actions={(
                <Button variant="ghost" className="mes-icon-button" aria-label="关闭通知" onClick={() => dismiss(id)}>
                    <X size={18} aria-hidden="true" />
                </Button>
            )}>{message}</InlineAlert>
        </motion.div>
    );
}

export function ToastProvider({ children }) {
    const [messages, setMessages] = useState([]);
    const container = useRef(null);
    const nextId = useRef(0);

    const dismiss = useCallback((id) => {
        setMessages((items) => items.filter((item) => item.id !== id));
    }, []);

    const toast = useCallback((message, { tone = 'info', durationMs = tone === 'danger' ? 6500 : 4500 } = {}) => {
        const id = ++nextId.current;
        setMessages((items) => [...items.slice(-3), { id, message, tone, durationMs }]);
        return id;
    }, []);

    useLayoutEffect(() => {
        const el = container.current;
        if (typeof el?.showPopover !== 'function') return;
        if (!messages.length) {
            try { el.hidePopover(); } catch {}
            return;
        }
        // Reopen even an already visible stack to move it above the latest modal.
        const promote = () => {
            try { el.hidePopover(); } catch {}
            try { el.showPopover(); } catch {}
        };
        promote();

        const onToggle = (event) => {
            if (event.target.matches?.('dialog[open]')) promote();
        };
        // Some browsers open modal dialogs without dispatching a toggle event.
        const observer = new MutationObserver((records) => {
            if (records.some(({ target }) => target.tagName === 'DIALOG' && target.hasAttribute('open'))) promote();
        });
        observer.observe(document.body, { subtree: true, attributes: true, attributeFilter: ['open'] });
        document.addEventListener('toggle', onToggle, true);
        document.addEventListener('fullscreenchange', promote);
        return () => {
            observer.disconnect();
            document.removeEventListener('toggle', onToggle, true);
            document.removeEventListener('fullscreenchange', promote);
        };
    }, [messages]);

    const value = useMemo(() => ({ toast, dismiss }), [toast, dismiss]);
    return (
        <ToastContext.Provider value={value}>
            {children}
            <div className="mes-toasts" ref={container} popover="manual">
                {messages.map((item) => <Toast key={item.id} {...item} dismiss={dismiss} />)}
            </div>
        </ToastContext.Provider>
    );
}

export function useToast() {
    const context = useContext(ToastContext);
    if (!context) throw new Error('useToast requires ToastProvider');
    return context;
}
