import {
    Boxes, CalendarDays, ClipboardCheck, ClipboardList, Cog, Cpu, Factory, FileText, FolderSync, Forklift, GitBranch, HardHat,
    LayoutDashboard, ListChecks, Monitor, Package, PackageCheck, PackageOpen, ScanBarcode, Search, Settings,
    ShieldCheck, ShoppingCart, Truck, Warehouse, Workflow, Wrench,
} from 'lucide-react';
import { matchPath, parsePath } from 'react-router-dom';
import { appPath } from './appPath.js';

const operate = 'execution.operate';
const materialSign = 'execution.material_sign';
const engineer = 'execution.engineer';
const supervise = 'execution.supervise';
const quality = 'execution.quality';
const fqc = 'execution.fqc';
const receive = 'receiving.receive';
const disposition = 'inspections.disposition';
const warehouse = 'tab:warehouse';
const planning = 'create work orders';
const ship = 'execution.ship';

export const tracePermissions = {
    internal: ['view work orders'],
    'after-sales': ['trace.after-sales'],
};

/** @typedef {{path: string, title: string, icon: React.ComponentType, permissions: string[], id?: string, pattern?: string, roles?: string[]}} MesPage */

/** @type {Record<string, MesPage>} */
export const pages = {
    home: { path: '/', title: '生产总览', icon: LayoutDashboard, permissions: [supervise, 'manage system settings'], roles: ['admin', 'supervisor'] },
    products: { path: '/engineering/products', title: '产品主数据', icon: Boxes, permissions: [engineer, quality, 'tab:production', 'tab:product_engineering'] },
    materials: { id: 'materials', path: '/engineering/materials', title: '物料主数据', icon: Package, permissions: [engineer, quality, 'tab:materials'] },
    routes: { path: '/engineering/routes', pattern: '/engineering/routes/:revisionId?', title: '工艺路线', icon: GitBranch, permissions: [engineer, quality,
        'execution.route.edit_quality', 'execution.route.edit_ehs', 'execution.route.edit_tools'] },
    lines: { path: '/engineering/lines', title: '产线与工位', icon: Factory, permissions: [engineer, quality, 'tab:production', 'tab:structure'] },
    maintenance: { path: '/maintenance', title: '工装与维保', icon: Wrench, permissions: [engineer, supervise, quality, 'manage system settings'], roles: ['admin', 'supervisor'] },
    planning: { path: '/planning', title: '生产计划', icon: CalendarDays, permissions: [planning, 'edit work orders'] },
    receiving: { path: '/warehouse/receiving', title: '来料接收', icon: PackageCheck, permissions: [receive, 'receiving.close', disposition, quality] },
    issues: { path: '/warehouse/issues', title: '领退料单', icon: PackageOpen,
        permissions: [warehouse, 'warehouse.issue', receive, planning, 'edit work orders', operate, materialSign, engineer, quality] },
    inventory: { path: '/warehouse/inventory', title: '库存查询', icon: Warehouse,
        permissions: [warehouse, 'warehouse.inventory', receive, disposition, ship], roles: ['warehouse-manager'] },
    // The workspace includes a change queue. Listing orders and opening travelers require the read grant.
    orders: { path: '/orders', title: '生产工单', icon: ClipboardList,
        permissions: [supervise, planning, 'edit work orders', 'view work orders', 'approve work order changes'], roles: ['admin', 'supervisor'] },
    order: { path: '/orders/:orderId', title: '工单详情', icon: FileText, permissions: ['view work orders'] },
    preassembly: { path: '/preassembly', title: '半成品与预装工作台', icon: Workflow, permissions: [operate, quality] },
    lineside: { path: '/lineside', title: '线边仓', icon: Forklift,
        permissions: [operate, materialSign, supervise, 'view work orders', planning, 'edit work orders', 'manage system settings'] },
    connectivity: { path: '/connectivity', title: '设备联网', icon: Cpu, permissions: ['manage system settings', 'tab:connectivity', 'tab:machine_counters', supervise], roles: ['admin', 'supervisor'] },
    quality: { path: '/quality', title: '质量管理', icon: ShieldCheck, permissions: [quality, fqc, supervise, 'inspections.perform', disposition], roles: ['admin', 'supervisor'] },
    ipqc: { path: '/ipqc', title: '平板过程巡检', icon: ClipboardCheck, permissions: [quality] },
    shipping: { path: '/shipping', title: '发运管理', icon: Truck, permissions: [ship] },
    trace: { path: '/trace', title: '序列号追溯', icon: Search, permissions: [...tracePermissions.internal, ...tracePermissions['after-sales']] },
    terminal: { path: '/terminal', title: '固定工位终端', icon: ScanBarcode, permissions: [operate, materialSign, 'execution.device', supervise], roles: ['operator'] },
    wallboard: { path: '/wallboard', title: '电视大屏', icon: Monitor, permissions: [supervise], roles: ['supervisor'] },
    adDirectory: { path: '/ad-directory', title: '集团 AD 管理', icon: FolderSync, permissions: [], roles: ['admin'] },
    settings: { path: '/settings', title: '系统设置', icon: Settings, permissions: ['manage system settings', supervise], roles: ['admin', 'supervisor'] },
};

export const navigationGroups = [
    { id: 'engineering', title: '工艺与主数据', icon: Cog, items: [pages.products, pages.materials, pages.routes, pages.lines, pages.maintenance] },
    { id: 'planning', title: '计划与物料', icon: ShoppingCart, items: [pages.planning, pages.receiving, pages.issues, pages.inventory] },
    { id: 'execution', title: '现场执行', icon: HardHat, items: [pages.orders, pages.preassembly, pages.lineside, pages.connectivity] },
    { id: 'delivery', title: '质量与交付', icon: ListChecks, items: [pages.quality, pages.shipping, pages.trace] },
];

export function matchesPage(page, pathname) {
    return Boolean(matchPath(page.pattern ?? page.path, pathname));
}

export function currentPage(pathname) {
    return Object.values(pages).find((page) => matchesPage(page, pathname));
}

export function canAccessPage(page, { hasAny, role, user }) {
    if (role === 'after-sales' && page !== pages.trace) return false;
    if (user?.account_type === 'workstation') return page === pages.terminal;
    if (page === pages.settings && user?.id) return true;
    if (page === pages.preassembly) {
        return hasAny(page.permissions) || (hasAny(['view work orders']) && hasAny([planning, 'edit work orders', supervise]));
    }
    if (page === pages.adDirectory) return role === 'admin';
    return hasAny(page.permissions) || Boolean(page.roles?.includes(role));
}

export function canAccessRoute(page, auth, search) {
    const view = page === pages.trace ? new URLSearchParams(search).get('view') : null;
    return canAccessPage(page, auth) && (!Object.hasOwn(tracePermissions, view) || auth.hasAny(tracePermissions[view]));
}

export function canAccessHome(home, auth) {
    if (typeof home !== 'string') return false;
    const { pathname, search } = parsePath(home);
    if (home !== '/mes' && !/^\/mes\/[a-z0-9-]+(?:\/[a-z0-9-]+)*\/?$/.test(pathname)) return false;
    const page = currentPage(toMesRoute(pathname));
    return Boolean(page && (!auth || canAccessRoute(page, auth, search)));
}

export function toMesRoute(path) {
    const route = path.slice('/mes'.length);
    return route.startsWith('/') ? route : '/' + route;
}

export function openBoundTerminal() {
    window.location.assign(appPath('/mes/terminal'));
}
