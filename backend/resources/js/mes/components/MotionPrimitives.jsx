import React, { useEffect, useId, useLayoutEffect, useRef } from 'react';
import {
    AnimatePresence, LayoutGroup, motion, useMotionValue, useMotionValueEvent, useReducedMotion, useSpring,
} from 'motion/react';
import { CircleAlert, CircleCheck, X } from 'lucide-react';

const quick = { duration: 0.18, ease: 'easeOut' };
const spring = { type: 'spring', damping: 30, stiffness: 420 };
const entrance = { hidden: { opacity: 0, y: 6 }, visible: { opacity: 1, y: 0 } };

export function PageTransition({ children, className = '' }) {
    return (
        <motion.div className={className} initial="hidden" animate="visible" variants={entrance} transition={quick}>
            {children}
        </motion.div>
    );
}

export function StaggerList({ children, className = '', stagger = 0.035 }) {
    return (
        <motion.div
            className={className}
            initial="hidden"
            animate="visible"
            variants={{ visible: { transition: { staggerChildren: stagger } } }}
        >
            {children}
        </motion.div>
    );
}

export function StaggerItem({ children, className = '', delay }) {
    return <motion.div className={className} variants={entrance} transition={delay === undefined ? quick : { ...quick, delay }}>{children}</motion.div>;
}

export function ScanFeedbackBanner({ status, message, feedbackId }) {
    const reduced = useReducedMotion();
    const success = status === 'success' || status === 'ok';
    const Icon = success ? CircleCheck : CircleAlert;

    return (
        <div role={success ? 'status' : 'alert'} aria-atomic="true">
            {message && (
                <motion.div
                    key={feedbackId ?? `${status}:${message}`}
                    className={`mes-alert mes-alert--${success ? 'ok' : 'danger'}`}
                    initial={false}
                    animate={reduced ? {} : success
                        ? { backgroundColor: ['#DCFCE7', '#BBF7D0', '#DCFCE7'] }
                        : { x: [0, -5, 5, -3, 0] }}
                    transition={{ duration: 0.2 }}
                >
                    <Icon size={20} aria-hidden="true" />
                    <div className="mes-alert__content">{message}</div>
                </motion.div>
            )}
        </div>
    );
}

export function AnimatedProgressBar({ value, max, label = '完成进度' }) {
    const limit = Number.isFinite(max) && max > 0 ? max : 1;
    const progress = Number.isFinite(value) ? Math.min(limit, Math.max(0, value)) : 0;
    return (
        <div className="mes-progress" role="progressbar" aria-label={label} aria-valuenow={progress} aria-valuemax={limit}>
            <motion.div initial={false} animate={{ scaleX: progress / limit }} transition={spring} />
        </div>
    );
}

export function AnimatedTabs({ tabs, value, onChange, label, id: providedId }) {
    const generatedId = useId();
    const id = providedId ?? generatedId;

    const onKeyDown = (event, index) => {
        const indices = {
            ArrowLeft: (index - 1 + tabs.length) % tabs.length,
            ArrowRight: (index + 1) % tabs.length,
            Home: 0,
            End: tabs.length - 1,
        };
        if (!Object.hasOwn(indices, event.key)) return;
        event.preventDefault();
        const next = indices[event.key];
        onChange(tabs[next].value);
        event.currentTarget.parentElement.children[next]?.focus();
    };

    return (
        <LayoutGroup id={id}>
            <div className="mes-tabs" role="tablist" aria-label={label}>
                {tabs.map((tab, index) => {
                    const active = tab.value === value;
                    return (
                        <button
                            key={tab.value}
                            id={`${id}-tab-${tab.value}`}
                            type="button"
                            role="tab"
                            aria-selected={active}
                            aria-controls={`${id}-panel-${tab.value}`}
                            tabIndex={active ? 0 : -1}
                            onClick={() => onChange(tab.value)}
                            onKeyDown={(event) => onKeyDown(event, index)}
                        >
                            {active && <motion.span className="mes-tab-indicator" layoutId="tab" transition={spring} />}
                            <span>{tab.label}</span>
                        </button>
                    );
                })}
            </div>
        </LayoutGroup>
    );
}

function OverlayContent({ title, children, onClose, drawer, size = 'md' }) {
    const ref = useRef(null);
    const titleId = useId();

    useLayoutEffect(() => {
        const dialog = ref.current;
        dialog.showModal();
        return () => dialog.close();
    }, []);

    return (
        <motion.dialog
            ref={ref}
            className={`mes-overlay${drawer ? ' mes-overlay--drawer' : ''}`}
            aria-labelledby={titleId}
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            transition={quick}
            onCancel={(event) => { event.preventDefault(); onClose(); }}
            onClick={(event) => { if (event.target === event.currentTarget) onClose(); }}
        >
            <motion.section
                className={`mes-overlay__panel${size === 'lg' || size === 'xl' ? ` mes-overlay__panel--${size}` : ''}`}
                initial={drawer ? { x: '100%' } : { scale: 0.98, y: 6 }}
                animate={drawer ? { x: 0 } : { scale: 1, y: 0 }}
                exit={drawer ? { x: '100%' } : { scale: 0.98, y: 6 }}
                transition={spring}
            >
                <header className="mes-overlay__header">
                    <h2 id={titleId}>{title}</h2>
                    <button type="button" className="mes-button mes-button--ghost mes-icon-button" aria-label="关闭" onClick={onClose}>
                        <X size={20} aria-hidden="true" />
                    </button>
                </header>
                <div className="mes-overlay__body">{children}</div>
            </motion.section>
        </motion.dialog>
    );
}

export function AnimatedDrawer({ open, ...props }) {
    return <AnimatePresence>{open && <OverlayContent key="drawer" drawer {...props} />}</AnimatePresence>;
}

export function AnimatedModal({ open, ...props }) {
    return <AnimatePresence>{open && <OverlayContent key="modal" {...props} />}</AnimatePresence>;
}

const formatInteger = new Intl.NumberFormat('zh-CN');
const formatCount = (number) => formatInteger.format(Math.round(number));

export function AnimatedNumber({ value, format = formatCount }) {
    const ref = useRef(null);
    const initialLabel = useRef(format(value));
    const reduced = useReducedMotion();
    const target = useMotionValue(value);
    const animated = useSpring(target, spring);

    useMotionValueEvent(animated, 'change', (number) => {
        if (ref.current && !reduced) ref.current.textContent = format(number);
    });
    useEffect(() => {
        target.set(value);
        if (ref.current && reduced) ref.current.textContent = format(value);
    }, [value, format, reduced, target]);

    return <span className="mes-numeric" aria-label={format(value)}><span ref={ref} aria-hidden="true">{initialLabel.current}</span></span>;
}
