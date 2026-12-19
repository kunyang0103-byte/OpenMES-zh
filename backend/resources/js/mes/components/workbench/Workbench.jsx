import React, { useEffect, useId, useRef } from 'react';
import { motion, useReducedMotion } from 'motion/react';
import { Link } from 'react-router-dom';
import { AnimatedTabs } from '../MotionPrimitives.jsx';
import { useWorkbenchCommands } from './WorkbenchContext.jsx';

/** Shared by the workbench and screens with their own persistent tab panels. */
export function useViewShortcuts(views, onViewChange) {
    useEffect(() => {
        if (!views?.length) return undefined;
        function onKeyDown(event) {
            if (!event.altKey || event.ctrlKey || event.metaKey || event.defaultPrevented) return;
            if (event.isComposing || event.keyCode === 229 || event.target.closest?.('input, textarea, select, [contenteditable]')) return;
            if (document.querySelector('dialog[open], [role="dialog"][aria-modal="true"]')) return;
            const digit = Number(event.code?.replace('Digit', '') || event.key);
            if (!Number.isInteger(digit) || digit < 1 || digit > 9 || digit > views.length) return;
            event.preventDefault();
            onViewChange?.(views[digit - 1].value);
        }
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [views, onViewChange]);
}

/**
 * Full-bleed studio frame shared by every OpenMES v2 workspace, modelled on the
 * Route Designer: a white 56px tool bar (mark · title · sub line | view switcher
 * with counts | live state + actions), optional banners, then the working area.
 *
 * Props
 *  - icon, tone ('brand' | 'indigo' | 'amber' | 'sky' | 'violet' | 'slate'), title, subtitle
 *  - views: [{ value, label, icon?, count?, countTone?, title? }], view, onViewChange, viewsLabel
 *    When views are given the children are rendered inside the matching tabpanel
 *    (kept mounted across switches — only the entrance animation replays),
 *    Alt+1…9 switch views and every view is listed in the ⌘K palette.
 *  - live: { state: 'ok' | 'busy' | 'error', label } — the studio's save/sync indicator
 *  - actions: tool bar buttons (right side)
 *  - banners: InlineAlerts shown under the tool bar
 *  - stackViews: put the view switcher on a second row as underline tabs (default: true)
 *  - layout: 'default' | 'narrow' | 'flush'
 *  - back: { to, label } — a back arrow before the mark (detail pages)
 */
export default function Workbench({
    icon: Icon,
    tone = 'brand',
    title,
    subtitle,
    views,
    view,
    onViewChange,
    viewsLabel,
    viewsId,
    live,
    actions,
    banners,
    layout = 'default',
    stackViews,
    back,
    className = '',
    bodyClassName = '',
    children,
}) {
    const generatedId = useId();
    const id = viewsId ?? generatedId;
    const reduced = useReducedMotion();
    const hasViews = Array.isArray(views) && views.length > 0;
    // Views sit as underline tabs on their own row under the title (editorial header);
    // a page may opt back into the inline segmented switcher with stackViews={false}.
    const stacked = hasViews && (stackViews ?? true);
    const panelRef = useRef(null);
    const shownView = useRef(view);

    // Switching views replays the entrance on the same panel instead of remounting it,
    // so state that lives above the per-view content (open dialogs, drafts, fetched
    // headers) survives a view change.
    useEffect(() => {
        if (shownView.current === view) return;
        shownView.current = view;
        if (reduced || typeof panelRef.current?.animate !== 'function') return;
        panelRef.current.animate([
            { opacity: 0, transform: 'translateY(6px)' },
            { opacity: 1, transform: 'none' },
        ], { duration: 200, easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)' });
    }, [view, reduced]);
    const BackIcon = back?.icon;

    useWorkbenchCommands(hasViews ? views.map((item, index) => ({
        id: `view:${item.value}`,
        group: `${title} · 视图`,
        title: `切换到「${item.label}」`,
        hint: item.value === view ? '当前视图' : undefined,
        icon: item.icon ?? Icon,
        keywords: `${item.label} ${index + 1}`,
        run: () => onViewChange?.(item.value),
    })) : []);

    useViewShortcuts(views, onViewChange);

    const bodyClass = [
        'ws-body',
        layout === 'narrow' && 'ws-body--narrow',
        layout === 'flush' && 'ws-body--flush',
        bodyClassName,
    ].filter(Boolean).join(' ');

    const body = hasViews ? (
        <div
            ref={panelRef}
            role="tabpanel"
            id={`${id}-panel-${view}`}
            aria-labelledby={`${id}-tab-${view}`}
            className={bodyClass}
        >
            {children}
        </div>
    ) : <div className={bodyClass}>{children}</div>;

    return (
        <motion.div
            className={`ws-studio ${className}`.trim()}
            initial={reduced ? false : { opacity: 0 }}
            animate={{ opacity: 1 }}
            transition={{ duration: 0.18 }}
        >
            <header className={`ws-topbar${hasViews ? '' : ' ws-topbar--no-views'}${stacked ? ' ws-topbar--stacked' : ''}`}>
                <div className="ws-tb-left">
                    {back && (
                        <Link className="mes-button mes-button--ghost mes-icon-button" to={back.to} aria-label={back.label} title={back.label}>
                            {BackIcon ? <BackIcon size={18} aria-hidden="true" /> : <span aria-hidden="true">←</span>}
                        </Link>
                    )}
                    {Icon && <span className={`ws-mark ws-mark--${tone}`} aria-hidden="true"><Icon size={18} /></span>}
                    <div className="ws-title mes-page-heading">
                        <h1>{title}</h1>
                        {subtitle && <div className="ws-sub">{subtitle}</div>}
                    </div>
                </div>
                {hasViews && (
                    <AnimatedTabs id={id} className="ws-views" tabs={views} value={view} label={viewsLabel ?? `${title}视图`} onChange={onViewChange} />
                )}
                <div className="ws-tb-right">
                    {live && (
                        <span className={`ws-live${live.state && live.state !== 'ok' ? ` ws-live--${live.state}` : ''}`} role="status">
                            <i aria-hidden="true" />{live.label}
                        </span>
                    )}
                    {actions}
                </div>
            </header>
            {banners && <div className="ws-banners">{banners}</div>}
            {body}
        </motion.div>
    );
}

export function WorkbenchSection({ title, description, actions, className = '', children, as: Element = 'section', headingLevel = 2 }) {
    const Heading = `h${headingLevel}`;
    return (
        <Element className={`ws-section ${className}`.trim()}>
            {(title || actions) && (
                <div className="ws-section-h">
                    <div className="ws-grow">
                        {title && <Heading>{title}</Heading>}
                        {description && <p>{description}</p>}
                    </div>
                    {actions}
                </div>
            )}
            {children}
        </Element>
    );
}

/**
 * Figures roll in digit by digit (CSS only — the text content is the final value from the
 * first render, so screen readers and tests never see an intermediate number).
 */
export function RollingValue({ value }) {
    if (typeof value !== 'string' && typeof value !== 'number') return value;
    const text = String(value);
    return (
        <span className="ws-roll" key={text}>
            {Array.from(text).map((char, index) => (
                // eslint-disable-next-line react/no-array-index-key
                <span key={index} style={{ '--i': index }}>{char}</span>
            ))}
        </span>
    );
}

export function WorkbenchStat({ label, value, hint, tone, icon: Icon, to, onClick, className: extra = '' }) {
    const className = `ws-stat${tone ? ` ws-stat--${tone}` : ''}${extra ? ` ${extra}` : ''}`;
    const content = (
        <>
            <span>{label}</span>
            <strong><RollingValue value={value} /></strong>
            {hint && <small>{hint}</small>}
            {Icon && <i className="ws-stat__icon" aria-hidden="true"><Icon size={16} /></i>}
        </>
    );
    if (to) return <Link className={className} to={to}>{content}</Link>;
    if (onClick) return <button type="button" className={className} onClick={onClick} style={{ textAlign: 'left' }}>{content}</button>;
    return <div className={className}>{content}</div>;
}

export function Divider() {
    return <span className="ws-divider-v" aria-hidden="true" />;
}
