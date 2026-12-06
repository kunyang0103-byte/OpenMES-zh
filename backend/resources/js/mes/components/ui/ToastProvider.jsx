import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { AnimatePresence, motion } from 'motion/react';
import { X } from 'lucide-react';
import Button from './Button.jsx';
import InlineAlert from './InlineAlert.jsx';

const ToastContext = createContext(null);

export function ToastProvider({ children }) {
    const [messages, setMessages] = useState([]);
    const timers = useRef(new Map());
    const nextId = useRef(0);

    const dismiss = useCallback((id) => {
        clearTimeout(timers.current.get(id));
        timers.current.delete(id);
        setMessages((items) => items.filter((item) => item.id !== id));
    }, []);

    const toast = useCallback((message, { tone = 'info', durationMs = 4500 } = {}) => {
        const id = ++nextId.current;
        setMessages((items) => [...items, { id, message, tone }]);
        if (durationMs > 0) timers.current.set(id, setTimeout(() => dismiss(id), durationMs));
        return id;
    }, [dismiss]);

    useEffect(() => {
        const activeTimers = timers.current;
        return () => activeTimers.forEach(clearTimeout);
    }, []);

    const value = useMemo(() => ({ toast, dismiss }), [toast, dismiss]);
    return (
        <ToastContext.Provider value={value}>
            {children}
            <div className="mes-toasts">
                <AnimatePresence initial={false}>
                    {messages.map(({ id, message, tone }) => (
                        <motion.div key={id} initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} exit={{ opacity: 0 }} transition={{ duration: 0.18 }}>
                            <InlineAlert tone={tone} actions={(
                                <Button variant="ghost" className="mes-icon-button" aria-label="关闭通知" onClick={() => dismiss(id)}><X size={18} /></Button>
                            )}>{message}</InlineAlert>
                        </motion.div>
                    ))}
                </AnimatePresence>
            </div>
        </ToastContext.Provider>
    );
}

export function useToast() {
    const context = useContext(ToastContext);
    if (!context) throw new Error('useToast requires ToastProvider');
    return context;
}
