import React, { lazy, Suspense, useEffect } from 'react';
import { BrowserRouter, Navigate, Outlet, Route, Routes, useLocation } from 'react-router-dom';
import { appPath } from './lib/appPath.js';
import { AuthProvider, useAuth } from './lib/auth.jsx';
import { canAccessRoute, currentPage, pages, toMesRoute } from './lib/navigation.js';
import { PageTransition } from './components/MotionPrimitives.jsx';
import MesErrorBoundary from './components/MesErrorBoundary.jsx';
import AccessDenied, { accessDeniedTitle } from './components/ui/AccessDenied.jsx';
import Button from './components/ui/Button.jsx';
import InlineAlert from './components/ui/InlineAlert.jsx';
import { ToastProvider } from './components/ui/ToastProvider.jsx';
import { WorkbenchProvider } from './components/workbench/WorkbenchContext.jsx';
import MesShell from './layouts/MesShell.jsx';

const LoginPage = lazy(() => import('./pages/LoginPage.jsx'));
const HomeOverviewPage = lazy(() => import('./pages/home/HomeOverviewPage.jsx'));
const TerminalPage = lazy(() => import('./pages/terminal/TerminalPage.jsx'));
const IpqcTabletPage = lazy(() => import('./pages/quality/IpqcTabletPage.jsx'));
const WallboardPage = lazy(() => import('./pages/wallboard/WallboardPage.jsx'));
const MobileUploadPage = lazy(() => import('./pages/terminal/MobileUploadPage.jsx'));
const NotFoundPage = lazy(() => import('./pages/NotFoundPage.jsx'));

const domainRoutes = [
    [pages.products, lazy(() => import('./pages/engineering/ProductsPage.jsx'))],
    [pages.materials, lazy(() => import('./pages/engineering/MaterialsPage.jsx'))],
    [pages.routes, lazy(() => import('./pages/engineering/RouteDesignerPage.jsx'))],
    [pages.lines, lazy(() => import('./pages/engineering/LinesWorkstationsPage.jsx'))],
    [pages.maintenance, lazy(() => import('./pages/maintenance/MaintenancePage.jsx'))],
    [pages.planning, lazy(() => import('./pages/planning/PlanningPage.jsx'))],
    [pages.receiving, lazy(() => import('./pages/warehouse/ReceivingPage.jsx'))],
    [pages.issues, lazy(() => import('./pages/warehouse/MaterialVouchersPage.jsx'))],
    [pages.inventory, lazy(() => import('./pages/warehouse/InventoryErpPage.jsx'))],
    [pages.orders, lazy(() => import('./pages/orders/OrdersListPage.jsx'))],
    [pages.order, lazy(() => import('./pages/orders/OrderTravelerPage.jsx'))],
    [pages.preassembly, lazy(() => import('./pages/preassembly/PreassemblyPage.jsx'))],
    [pages.lineside, lazy(() => import('./pages/lineside/LinesideWarehousePage.jsx'))],
    [pages.connectivity, lazy(() => import('./pages/connectivity/ConnectivityPage.jsx'))],
    [pages.quality, lazy(() => import('./pages/quality/QualityPage.jsx'))],
    [pages.shipping, lazy(() => import('./pages/shipping/ShippingPage.jsx'))],
    [pages.trace, lazy(() => import('./pages/trace/TracePage.jsx'))],
    [pages.adDirectory, lazy(() => import('./pages/ad/AdDirectoryPage.jsx'))],
    [pages.settings, lazy(() => import('./pages/settings/SettingsPage.jsx'))],
];

function Loading() {
    return <div className="mes-loading" role="status">正在加载…</div>;
}

function RouteTitle({ standaloneGrant }) {
    const auth = useAuth();
    const { pathname, search } = useLocation();
    const page = currentPage(pathname);
    const denied = auth.status === 'authenticated' && page && !canAccessRoute(page, auth, search);
    let title = page?.title ?? '页面不存在';
    if (standaloneGrant) title = '上传检验照片';
    else if (auth.status === 'loading') title = '正在加载';
    else if (auth.status === 'password-change') title = '更改初始密码';
    else if (pathname.replace(/\/$/, '') === '/login') title = '登录生产工作台';
    useEffect(() => {
        document.title = denied ? accessDeniedTitle : `${title} · AxisOne Skip 生产执行系统`;
    }, [denied, title]);
    return null;
}

function RequireSession({ children }) {
    const { status, error, refresh, signedOutKey } = useAuth();
    const location = useLocation();
    if (status === 'loading') return <Loading />;
    if (status === 'error') return (
        <div className="mes-standalone-message">
            <InlineAlert
                tone="danger"
                title="无法读取登录状态"
                actions={<Button variant="secondary" onClick={() => refresh().catch(() => {})}>重试</Button>}
            >{error.message}</InlineAlert>
        </div>
    );
    if (status !== 'authenticated') {
        // A logout can publish the guest session before the shell's navigation commits.
        const state = signedOutKey === location.key || location.pathname === '/'
            ? null : { from: `${location.pathname}${location.search}${location.hash}` };
        return <Navigate to="/login" replace state={state} />;
    }
    return children;
}

function RequirePermission({ page, children, allowGuest = false }) {
    const auth = useAuth();
    const { search } = useLocation();
    const view = page === pages.trace ? new URLSearchParams(search).get('view') : null;
    const allowed = (allowGuest && auth.status === 'guest') || canAccessRoute(page, auth, search);
    if (allowed) return children;
    const title = view === 'internal' ? '内部追溯' : page.title;
    const standalone = [pages.terminal, pages.ipqc, pages.wallboard].includes(page);
    return (
        <PageTransition className={standalone ? 'mes-standalone-message' : 'mes-stack'}>
            <header className="mes-page-heading"><h1>{accessDeniedTitle}</h1></header>
            <AccessDenied title={title} home={auth.status === 'authenticated' ? auth.home : null} />
        </PageTransition>
    );
}

function HomeEntry() {
    const { home, role } = useAuth();
    if (home !== '/mes' && role !== 'supervisor') return <Navigate to={toMesRoute(home)} replace />;
    return <RequirePermission page={pages.home}><HomeOverviewPage /></RequirePermission>;
}

function Workspace() {
    const { status, signedOutKey } = useAuth();
    const { pathname, key } = useLocation();
    if (status === 'guest' && signedOutKey !== key && !currentPage(pathname)) return <Outlet />;
    return <RequireSession><WorkbenchProvider><MesShell /></WorkbenchProvider></RequireSession>;
}

function RouteContent({ children }) {
    const { pathname } = useLocation();
    return <MesErrorBoundary key={pathname}><Suspense fallback={<Loading />}>{children}</Suspense></MesErrorBoundary>;
}

function TerminalEntry() {
    const auth = useAuth();
    const { status, role } = auth;
    // A bound station uses badge authentication independently of personal login.
    if (!['guest', 'authenticated'].includes(status)) return <RequireSession />;
    if (status === 'authenticated' && role !== 'after-sales' && !canAccessRoute(pages.terminal, auth)) {
        return <RouteContent><TerminalPage restricted={<RequirePermission page={pages.terminal} />} /></RouteContent>;
    }
    return <RequirePermission page={pages.terminal} allowGuest><RouteContent><TerminalPage /></RouteContent></RequirePermission>;
}

export function MesRoutes() {
    const { pathname } = useLocation();
    const standaloneGrant = pathname === '/mobile-upload' || pathname === '/mobile-upload/';

    return (
        <AuthProvider enabled={!standaloneGrant}>
            <ToastProvider>
                <RouteTitle standaloneGrant={standaloneGrant} />
                <Routes>
                    <Route path="/login" element={<RouteContent><LoginPage /></RouteContent>} />
                    <Route path="/terminal" element={<TerminalEntry />} />
                    <Route path="/ipqc" element={<RequireSession><RouteContent><RequirePermission page={pages.ipqc}><IpqcTabletPage /></RequirePermission></RouteContent></RequireSession>} />
                    <Route path="/wallboard" element={<RequireSession><RouteContent><RequirePermission page={pages.wallboard}><WallboardPage /></RequirePermission></RouteContent></RequireSession>} />
                    <Route path="/mobile-upload" caseSensitive element={<RouteContent><MobileUploadPage /></RouteContent>} />
                    <Route element={<Workspace />}>
                        <Route index element={<RouteContent><HomeEntry /></RouteContent>} />
                        {domainRoutes.map(([page, Page]) => (
                            <Route key={page.path} path={page.pattern ?? page.path} element={(
                                <RouteContent><RequirePermission page={page}><Page /></RequirePermission></RouteContent>
                            )} />
                        ))}
                        <Route path="*" element={<RouteContent><NotFoundPage /></RouteContent>} />
                    </Route>
                </Routes>
            </ToastProvider>
        </AuthProvider>
    );
}

export default function MesRouter() {
    return <BrowserRouter basename={appPath('/mes')}><MesRoutes /></BrowserRouter>;
}
