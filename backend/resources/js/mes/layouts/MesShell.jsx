import React, { useEffect, useId, useState } from 'react';
import { LayoutGroup, motion } from 'motion/react';
import {
    Building2, ChevronDown, ChevronRight, ExternalLink, LogOut, Menu, PanelLeftClose, PanelLeftOpen,
} from 'lucide-react';
import { Link, Outlet, useLocation, useNavigate } from 'react-router-dom';
import { useAuth, roleLabel } from '../lib/auth.jsx';
import { canAccessPage, canAccessRoute, currentPage, matchesPage, navigationGroups, pages } from '../lib/navigation.js';
import { AnimatedDrawer } from '../components/MotionPrimitives.jsx';
import { accessDeniedTitle } from '../components/ui/AccessDenied.jsx';
import Badge from '../components/ui/Badge.jsx';
import Button from '../components/ui/Button.jsx';
import { useToast } from '../components/ui/ToastProvider.jsx';

export function Brand({ variant = 'dark' }) {
    return (
        <span className="mes-brand">
            <span className="mes-brand__full">
                <img className="mes-brand__logo" src={variant === 'light' ? '/logo_open_mes.png' : '/logo_open_mes_dark.png'} alt="AxisOne Skip" />
                <small className="mes-brand__sub">生产执行系统</small>
            </span>
            <span className="mes-brand__mark"><img src="/logo_open_mes_mark.png" alt="AxisOne Skip" /></span>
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
                                {items.map((page) => <SidebarLink key={page.path} page={page} pathname={pathname} onNavigate={onNavigate} />)}
                            </div>
                        </div>
                    );
                })}
                {canAccessPage(pages.settings, { hasAny, role, user }) && <SidebarLink page={pages.settings} pathname={pathname} onNavigate={onNavigate} />}
            </nav>
        </LayoutGroup>
    );
}

function Shortcut({ page }) {
    const Icon = page.icon;
    return (
        <div className="mes-shortcut">
            <Link className="mes-button mes-button--ghost" to={page.path} title={`当前标签页打开${page.title}`}>
                <Icon size={17} aria-hidden="true" /><span>{page.title}</span>
            </Link>
            <Link
                className="mes-button mes-button--ghost mes-icon-button"
                to={page.path}
                target="_blank"
                rel="noopener noreferrer"
                title={`在新标签页打开${page.title}`}
                aria-label={`在新标签页打开${page.title}`}
            >
                <ExternalLink size={15} aria-hidden="true" />
            </Link>
        </div>
    );
}

export default function MesShell() {
    const { user, role, org, hasAny, logout } = useAuth();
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

    async function signOut() {
        setSigningOut(true);
        try {
            await logout(key);
            navigate('/login', { replace: true, state: null });
        } catch (error) {
            toast(error.message, { tone: 'danger' });
        } finally {
            setSigningOut(false);
        }
    }

    return (
        <div className={`mes-shell ${collapsed ? 'mes-shell--collapsed' : ''}`}>
            <a className="mes-skip-link" href="#mes-content">跳转到内容</a>
            <aside className="mes-sidebar">
                <Brand />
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
                        {canAccessPage(pages.ipqc, { hasAny, role, user }) && <Shortcut page={pages.ipqc} />}
                        {canAccessPage(pages.terminal, { hasAny, role, user }) && <Shortcut page={pages.terminal} />}
                        {canAccessPage(pages.wallboard, { hasAny, role, user }) && <Shortcut page={pages.wallboard} />}
                        <Badge className="mes-org" title={orgName}><Building2 size={14} aria-hidden="true" /><span>{orgName}</span></Badge>
                        <div className="mes-account">
                            <span className="mes-account__name" title={user?.name ?? user?.username}>{user?.name ?? user?.username}</span>
                            <Badge tone="teal">{roleLabel(role)}</Badge>
                            <Button variant="ghost" className="mes-icon-button" aria-label="退出登录" title="退出登录" disabled={signingOut} onClick={signOut}>
                                <LogOut size={18} aria-hidden="true" />
                            </Button>
                        </div>
                    </div>
                </header>
                <main id="mes-content" className="mes-content" tabIndex={-1}><Outlet /></main>
            </div>
        </div>
    );
}
