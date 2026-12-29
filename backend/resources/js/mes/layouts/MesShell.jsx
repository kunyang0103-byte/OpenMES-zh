import React, { useCallback, useEffect, useId, useMemo, useRef, useState } from 'react';
import { AnimatePresence, LayoutGroup, motion, useReducedMotion } from 'motion/react';
import {
    Building2, ChevronDown, ChevronRight, ExternalLink, Keyboard, LogOut, Menu, MonitorSmartphone, PanelLeftClose, PanelLeftOpen, Search,
} from 'lucide-react';
import { Link, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useAuth, roleLabel } from '../lib/auth.jsx';
import { appPath } from '../lib/appPath.js';
import { canAccessPage, canAccessRoute, currentPage, matchesPage, navigationGroups, pages } from '../lib/navigation.js';
import { AnimatedDrawer } from '../components/MotionPrimitives.jsx';
import { accessDeniedTitle } from '../components/ui/AccessDenied.jsx';
import Button from '../components/ui/Button.jsx';
import { useToast } from '../components/ui/ToastProvider.jsx';
import CommandPalette from '../components/workbench/CommandPalette.jsx';
import ShortcutsDialog from '../components/workbench/ShortcutsDialog.jsx';
import { useWorkbench } from '../components/workbench/WorkbenchContext.jsx';

const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform ?? '');

export function Brand({ variant = 'light' }) {
    return (
        <span className="mes-brand">
            <span className="mes-brand__full">
                <img className="mes-brand__logo" src={appPath(variant === 'light' ? '/logo_open_mes.png' : '/logo_open_mes_dark.png')} alt="AxisOne Skip" />
                <small className="mes-brand__sub">生产执行系统</small>
            </span>
            <span className="mes-brand__mark"><img src={appPath('/logo_open_mes_mark.png')} alt="AxisOne Skip" /></span>
        </span>
    );
}

function SidebarLink({ page, pathname, onNavigate }) {
    const active = matchesPage(page, pathname) || (page === pages.orders && matchesPage(pages.order, pathname));
    const Icon = page.icon;
    return (
        <Link
            to={page.path}
            title={page.title}
            className="mes-nav-link"
            aria-current={active ? 'page' : undefined}
            onClick={onNavigate}
        >
            {active && <motion.span className="mes-nav-link__active" layoutId="active-page" transition={{ type: 'spring', damping: 30, stiffness: 420 }} />}
            <Icon size={18} aria-hidden="true" />
            <span className="mes-nav-label">{page.title}</span>
        </Link>
    );
}

function SidebarNav({ onNavigate }) {
    const { home, role, hasAny, user } = useAuth();
    const { pathname } = useLocation();
    const id = useId();
    const visibleGroups = navigationGroups.map((group) => ({
        ...group,
        items: group.items.filter((item) => canAccessPage(item, { hasAny, role, user })),
    })).filter((group) => group.items.length);
    const activeGroup = visibleGroups.find((group) => group.items.some((page) => (
        matchesPage(page, pathname) || (page === pages.orders && matchesPage(pages.order, pathname))
    )))?.id;
    const [expanded, setExpanded] = useState(() => new Set(activeGroup ? [activeGroup] : visibleGroups.map(({ id: key }) => key)));

    useEffect(() => {
        if (activeGroup) setExpanded((previous) => previous.has(activeGroup) ? previous : new Set([...previous, activeGroup]));
    }, [activeGroup]);

    function toggle(groupId) {
        setExpanded((previous) => {
            const next = new Set(previous);
            if (next.has(groupId)) next.delete(groupId);
            else next.add(groupId);
            return next;
        });
    }

    return (
        <LayoutGroup id={id}>
            <nav className="mes-navigation" aria-label="主导航">
                {(home === '/mes' || role === 'supervisor') && canAccessPage(pages.home, { hasAny, role, user }) && (
                    <SidebarLink page={pages.home} pathname={pathname} onNavigate={onNavigate} />
                )}
                {onNavigate && [pages.ipqc, pages.terminal, pages.wallboard].filter((page) => canAccessPage(page, { hasAny, role, user }))
                    .map((page) => <SidebarLink key={page.path} page={page} pathname={pathname} onNavigate={onNavigate} />)}
                {visibleGroups.map(({ id: groupId, title, icon: Icon, items }) => {
                    const open = expanded.has(groupId);
                    const controls = `${id}-${groupId}`;
                    return (
                        <div key={groupId} className="mes-nav-group">
                            <button
                                type="button"
                                className="mes-nav-group__toggle"
                                aria-expanded={open}
                                aria-controls={controls}
                                title={title}
                                onClick={() => toggle(groupId)}
                            >
                                <Icon size={18} aria-hidden="true" />
                                <span className="mes-nav-label">{title}</span>
                                <ChevronDown className="mes-nav-group__chevron" size={15} aria-hidden="true" />
                            </button>
                            <div id={controls} className="mes-nav-group__items" hidden={!open}>
                                <div className="mes-nav-group__inner">
                                    {items.map((page) => <SidebarLink key={page.path} page={page} pathname={pathname} onNavigate={onNavigate} />)}
                                </div>
                            </div>
                        </div>
                    );
                })}
                {canAccessPage(pages.adDirectory, { hasAny, role, user }) && <SidebarLink page={pages.adDirectory} pathname={pathname} onNavigate={onNavigate} />}
                {canAccessPage(pages.settings, { hasAny, role, user }) && <SidebarLink page={pages.settings} pathname={pathname} onNavigate={onNavigate} />}
            </nav>
        </LayoutGroup>
    );
}

function Shortcut({ page, onNavigate }) {
    const Icon = page.icon;
    return (
        <div className="mes-shortcut" role="none">
            <Link className="mes-button mes-button--ghost" role="menuitem" to={page.path} title={`当前标签页打开${page.title}`} onClick={onNavigate}>
                <span className="mes-shortcut__icon" aria-hidden="true"><Icon size={16} /></span><span>{page.title}</span>
            </Link>
            <Link
                className="mes-button mes-button--ghost mes-icon-button"
                role="menuitem"
                to={page.path}
                target="_blank"
                rel="noopener noreferrer"
                title={`在新标签页打开${page.title}`}
                aria-label={`在新标签页打开${page.title}`}
                onClick={onNavigate}
            >
                <ExternalLink size={15} aria-hidden="true" />
            </Link>
        </div>
    );
}

/** One "现场终端" button in the top bar instead of three pills: opens a small menu of the shop-floor screens. */
function TerminalMenu({ items }) {
    const [open, setOpen] = useState(false);
    const ref = useRef(null);
    const id = useId();
    useEffect(() => {
        if (!open) return undefined;
        const onPointer = (event) => { if (!ref.current?.contains(event.target)) setOpen(false); };
        const onKey = (event) => {
            if (event.key !== 'Escape') return;
            setOpen(false);
            ref.current?.querySelector('button')?.focus();
        };
        document.addEventListener('pointerdown', onPointer);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('pointerdown', onPointer);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);
    if (!items.length) return null;
    return (
        <div className="mes-terminals" ref={ref}>
            <button type="button" className="mes-terminals__trigger" aria-haspopup="menu" aria-expanded={open} aria-controls={id}
                onClick={() => setOpen((value) => !value)}>
                <MonitorSmartphone size={16} aria-hidden="true" />
                <span>现场终端</span>
                <ChevronDown className="mes-terminals__chevron" size={14} aria-hidden="true" />
            </button>
            <AnimatePresence>
                {open && (
                    <motion.div
                        id={id}
                        role="menu"
                        aria-label="现场终端"
                        className="mes-terminals__menu"
                        initial={{ opacity: 0, y: -6, scale: 0.97 }}
                        animate={{ opacity: 1, y: 0, scale: 1 }}
                        exit={{ opacity: 0, y: -4, scale: 0.98, transition: { duration: 0.12 } }}
                        transition={{ type: 'spring', damping: 26, stiffness: 420 }}
                    >
                        <p className="mes-terminals__label">在当前或新标签页打开现场终端</p>
                        {items.map((page) => <Shortcut key={page.path} page={page} onNavigate={() => setOpen(false)} />)}
                    </motion.div>
                )}
            </AnimatePresence>
        </div>
    );
}

const routeEase = [0.2, 0.8, 0.2, 1];

export default function MesShell() {
    const { user, role, home, org, hasAny, logout } = useAuth();
    const { pathname, search, key } = useLocation();
    const navigate = useNavigate();
    const { toast } = useToast();
    const [collapsed, setCollapsed] = useState(() => typeof window !== 'undefined'
        && typeof window.matchMedia === 'function' && window.matchMedia('(max-width: 1024px)').matches);
    const [mobileOpen, setMobileOpen] = useState(false);
    const [signingOut, setSigningOut] = useState(false);
    const page = currentPage(pathname);
    const denied = page && !canAccessRoute(page, { hasAny, role, user }, search);
    const group = navigationGroups.find(({ items }) => items.includes(page === pages.order ? pages.orders : page));
    const orgName = (typeof org === 'string' ? org : org?.name ?? org?.code) || '默认组织';
    const collapseLabel = collapsed ? '展开侧栏' : '收起侧栏';
    const workbench = useWorkbench();
    const displayName = user?.name ?? user?.username ?? '';
    const mainRef = useRef(null);
    const shownPath = useRef(pathname);
    const reduced = useReducedMotion();
    const terminals = [pages.ipqc, pages.terminal, pages.wallboard].filter((item) => canAccessPage(item, { hasAny, role, user }));

    // Page changes glide in (Web Animations API: nothing is left on the element afterwards,
    // so fixed-position children such as the batch bar keep the viewport as containing block).
    useEffect(() => {
        if (shownPath.current === pathname) return;
        shownPath.current = pathname;
        const element = mainRef.current;
        if (reduced || !element || typeof element.animate !== 'function') return;
        element.animate([
            { opacity: 0, transform: 'translateY(10px)' },
            { opacity: 1, transform: 'none' },
        ], { duration: 380, easing: `cubic-bezier(${routeEase.join(',')})` });
    }, [pathname, reduced]);

    const signOut = useCallback(async () => {
        setSigningOut(true);
        try {
            await logout(key);
            navigate('/login', { replace: true, state: null });
        } catch (error) {
            toast(error.message, { tone: 'danger' });
        } finally {
            setSigningOut(false);
        }
    }, [key, logout, navigate, toast]);

    const paletteItems = useMemo(() => {
        const access = { hasAny, role, user };
        const items = [];
        if ((home === '/mes' || role === 'supervisor') && canAccessPage(pages.home, access)) {
            items.push({ id: 'page:home', group: '页面', title: pages.home.title, icon: pages.home.icon, run: () => navigate('/') });
        }
        for (const navGroup of navigationGroups) {
            for (const item of navGroup.items) {
                if (!canAccessPage(item, access)) continue;
                items.push({
                    id: `page:${item.path}`, group: '页面', title: item.title, hint: navGroup.title, icon: item.icon,
                    keywords: item.path, run: () => navigate(item.path),
                });
            }
        }
        for (const item of [pages.settings, pages.adDirectory, pages.ipqc, pages.terminal, pages.wallboard]) {
            if (!canAccessPage(item, access)) continue;
            items.push({ id: `page:${item.path}`, group: '页面', title: item.title, hint: [pages.settings, pages.adDirectory].includes(item) ? undefined : '现场终端', icon: item.icon, run: () => navigate(item.path) });
        }
        const pageCommands = workbench.commands.map((command) => ({ ...command, group: command.group ?? '当前页面' }));
        return [
            ...pageCommands,
            ...items,
            { id: 'shell:sidebar', group: '工作台', title: collapseLabel, icon: collapsed ? PanelLeftOpen : PanelLeftClose, run: () => setCollapsed((value) => !value) },
            { id: 'shell:keys', group: '工作台', title: '查看键盘快捷键', icon: Keyboard, shortcut: '?', run: workbench.openShortcuts },
            { id: 'shell:logout', group: '工作台', title: '退出登录', icon: LogOut, run: signOut },
        ];
    }, [hasAny, role, home, user, navigate, signOut, workbench.commands, workbench.openShortcuts, collapsed, collapseLabel]);

    useEffect(() => {
        setMobileOpen(false);
    }, [pathname, search]);

    useEffect(() => {
        if (!mobileOpen) return;
        const closeOnDesktop = () => {
            if (window.innerWidth > 760) setMobileOpen(false);
        };
        window.addEventListener('resize', closeOnDesktop);
        return () => window.removeEventListener('resize', closeOnDesktop);
    }, [mobileOpen]);

    return (
        <div className={`mes-shell ${collapsed ? 'mes-shell--collapsed' : ''}`}>
            <a className="mes-skip-link" href="#mes-content">跳转到内容</a>
            <aside className="mes-sidebar">
                <Brand variant="dark" />
                <SidebarNav />
                <div className="mes-sidebar__footer">
                    <Button variant="ghost" aria-label={collapseLabel} title={collapseLabel} aria-expanded={!collapsed} onClick={() => setCollapsed((value) => !value)}>
                        {collapsed ? <PanelLeftOpen size={18} aria-hidden="true" /> : <PanelLeftClose size={18} aria-hidden="true" />}
                        <span className="mes-nav-label">{collapseLabel}</span>
                    </Button>
                </div>
            </aside>
            <AnimatedDrawer open={mobileOpen} side="left" className="mes-mobile-nav" title={<><span className="sr-only">主导航</span><Brand /></>} onClose={() => setMobileOpen(false)}>
                <div className="mes-mobile-nav__account">
                    <span>{user?.name ?? user?.username} · {roleLabel(role)}</span>
                    <span>{orgName}</span>
                </div>
                <SidebarNav onNavigate={() => setMobileOpen(false)} />
            </AnimatedDrawer>
            <div className="mes-workspace">
                <header className="mes-topbar">
                    <Button variant="ghost" className="mes-icon-button mes-mobile-menu" aria-label="打开主导航" aria-expanded={mobileOpen} onClick={() => setMobileOpen(true)}>
                        <Menu size={21} aria-hidden="true" />
                    </Button>
                    <nav className="mes-breadcrumb" aria-label="页面位置">
                        {!denied && group && <><span>{group.title}</span><ChevronRight size={14} aria-hidden="true" /></>}
                        {!denied && page === pages.order && canAccessPage(pages.orders, { hasAny, role, user }) && <>
                            <Link to={pages.orders.path}>{pages.orders.title}</Link><ChevronRight size={14} aria-hidden="true" />
                        </>}
                        <span aria-current="page">{denied ? accessDeniedTitle : page?.title ?? '页面不存在'}</span>
                    </nav>
                    <div className="mes-topbar__controls">
                        <button type="button" className="mes-command-trigger" aria-label="搜索页面与命令" aria-keyshortcuts={isMac ? 'Meta+K' : 'Control+K'}
                            title={`搜索页面与命令（${isMac ? '⌘' : 'Ctrl'}+K）`} onClick={workbench.openPalette}>
                            <Search size={15} aria-hidden="true" />
                            <span>搜索页面与命令…</span>
                            <kbd className="mes-kbd">{isMac ? '⌘K' : 'Ctrl K'}</kbd>
                        </button>
                        <TerminalMenu items={terminals} />
                        <div className="mes-account">
                            <span className="mes-avatar" aria-hidden="true">{displayName.slice(0, 1).toUpperCase() || '·'}<i /></span>
                            <span className="mes-account__who">
                                <span className="mes-account__name" title={displayName}>{displayName}<em>{roleLabel(role)}</em></span>
                                <span className="mes-account__org" title={orgName}><Building2 size={12} aria-hidden="true" /><span className="mes-org">{orgName}</span></span>
                            </span>
                            <Button variant="ghost" className="mes-icon-button" aria-label="退出登录" title="退出登录" disabled={signingOut} onClick={signOut}>
                                <LogOut size={18} aria-hidden="true" />
                            </Button>
                        </div>
                    </div>
                </header>
                <main id="mes-content" className="mes-content" tabIndex={-1} ref={mainRef}><Outlet /></main>
            </div>
            <CommandPalette items={paletteItems} />
            <ShortcutsDialog />
        </div>
    );
}
