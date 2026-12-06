import React, { lazy, Suspense } from 'react';
import { BrowserRouter, Navigate, Outlet, Route, Routes, useLocation } from 'react-router-dom';
import { AuthProvider, useAuth } from './lib/auth.jsx';
import { currentPage, pages, toMesRoute } from './lib/navigation.js';
import { PageTransition } from './components/MotionPrimitives.jsx';
import AccessDenied from './components/ui/AccessDenied.jsx';
import Button from './components/ui/Button.jsx';
import InlineAlert from './components/ui/InlineAlert.jsx';
import { ToastProvider } from './components/ui/ToastProvider.jsx';
import MesShell from './layouts/MesShell.jsx';

const LoginPage = lazy(() => import('./pages/LoginPage.jsx'));
const HomePage = lazy(() => import('./pages/HomePage.jsx'));
const TerminalPage = lazy(() => import('./pages/TerminalPage.jsx'));
const WallboardPage = lazy(() => import('./pages/WallboardPage.jsx'));
const MobileUploadPage = lazy(() => import('./pages/MobileUploadPage.jsx'));
const NotFoundPage = lazy(() => import('./pages/NotFoundPage.jsx'));
const domain = (name) => lazy(() => import('./pages/DomainPages.jsx').then((module) => ({ default: module[name] })));

const domainRoutes = [
    [pages.products, domain('ProductsPage')], [pages.routes, domain('RoutesPage')], [pages.lines, domain('LinesPage')],
    [pages.planning, domain('PlanningPage')], [pages.receiving, domain('ReceivingPage')],
    [pages.issues, domain('IssuesPage')], [pages.inventory, domain('InventoryPage')],
    [pages.orders, domain('OrdersPage')], [pages.order, domain('OrderPage')], [pages.preassembly, domain('PreassemblyPage')],
    [pages.quality, domain('QualityPage')], [pages.shipping, domain('ShippingPage')], [pages.trace, domain('TracePage')],
    [pages.settings, domain('SettingsPage')],
];

function Loading() {
    return <div className="mes-loading" role="status">正在加载…</div>;
}

function RequireSession({ children }) {
    const { status, error, refresh } = useAuth();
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
        return <Navigate to="/login" replace state={{ from: location.pathname === '/' ? undefined : `${location.pathname}${location.search}${location.hash}` }} />;
    }
    return children;
}

function RequirePermission({ page, children }) {
    const { hasAny } = useAuth();
    if (hasAny(page.permissions)) return children;
    return (
        <PageTransition className="mes-stack">
            <header className="mes-page-heading"><h1>{page.title}</h1></header>
            <AccessDenied title={page.title} />
        </PageTransition>
    );
}

function HomeEntry() {
    const { home, role } = useAuth();
    if (home !== '/mes' && role !== 'supervisor') return <Navigate to={toMesRoute(home)} replace />;
    return <RequirePermission page={pages.home}><HomePage /></RequirePermission>;
}

function Workspace() {
    const { status } = useAuth();
    const { pathname } = useLocation();
    if (status !== 'authenticated' && !currentPage(pathname)) return <Outlet />;
    return <RequireSession><MesShell /></RequireSession>;
}

function RouteContent({ children }) {
    return <Suspense fallback={<Loading />}>{children}</Suspense>;
}

export function MesRoutes() {
    const { pathname } = useLocation();
    const standaloneGrant = ['/mobile-upload', '/mobile-photo'].includes(pathname) || pathname.startsWith('/mobile-upload/');

    return (
        <AuthProvider enabled={!standaloneGrant && pathname !== '/terminal'}>
            <ToastProvider>
                <Routes>
                    <Route path="/login" element={<RouteContent><LoginPage /></RouteContent>} />
                    <Route path="/terminal" element={<RouteContent><TerminalPage /></RouteContent>} />
                    <Route path="/wallboard" element={<RequireSession><RouteContent><RequirePermission page={pages.wallboard}><WallboardPage /></RequirePermission></RouteContent></RequireSession>} />
                    <Route path="/mobile-upload/:token?" element={<RouteContent><MobileUploadPage /></RouteContent>} />
                    <Route path="/mobile-photo" element={<RouteContent><MobileUploadPage /></RouteContent>} />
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
    return <BrowserRouter basename="/mes"><MesRoutes /></BrowserRouter>;
}
