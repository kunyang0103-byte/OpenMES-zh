import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { api, MES_API, SESSION_EXPIRED, setApiSession } from './api.js';
import { canAccessHome } from './navigation.js';

const AuthContext = createContext(null);

const roleHomes = {
    admin: ['/mes', '管理员'],
    supervisor: ['/mes/wallboard', '生产主管'],
    'after-sales': ['/mes/trace', '售后'],
    engineer: ['/mes/engineering/products', '工艺工程师'],
    pmc: ['/mes/planning', '计划员'],
    receiving: ['/mes/warehouse/issues', '收货员'],
    warehouse: ['/mes/warehouse/issues', '仓管员'],
    'warehouse-manager': ['/mes/warehouse/inventory', '仓库主管'],
    quality: ['/mes/quality', '质检员'],
    fqc: ['/mes/quality', '终检员'],
    shipping: ['/mes/shipping', '发货员'],
    operator: ['/mes/orders', '操作员'],
    tester: ['/mes/orders', '测试员'],
};

function roleName(role) {
    return (typeof role === 'string' ? role : role?.key ?? role?.slug ?? role?.name ?? '')
        .trim().toLowerCase().replace(/[\s_]+/g, '-');
}

export function resolvePrimaryRole(roles) {
    const names = (Array.isArray(roles) ? roles : [roles]).map(roleName);
    return Object.keys(roleHomes).find((role) => names.includes(role)) ?? names.find(Boolean) ?? '';
}

export function resolveRoleHome(roles, serverHome, accountType, auth) {
    const role = resolvePrimaryRole(roles);
    if (role === 'after-sales') return roleHomes[role][0];
    if (accountType === 'workstation') return '/mes/terminal';
    const roleHome = Object.hasOwn(roleHomes, role) ? roleHomes[role][0] : null;
    const preferServer = !roleHome || ['operator', 'tester', 'receiving', 'supervisor'].includes(role);
    const candidates = preferServer ? [serverHome, roleHome] : [roleHome, serverHome];
    return candidates.find((home) => canAccessHome(home, auth)) ?? (canAccessHome('/mes', auth) ? '/mes' : '/mes/settings');
}

export function roleLabel(role) {
    return Object.hasOwn(roleHomes, role) ? roleHomes[role][1] : role || '已登录';
}

export function can(permission, permissions) {
    return Boolean(permission && (permissions?.has(permission) || permissions?.has('*')));
}

export function hasAny(perms, permissions) {
    return perms.some((permission) => can(permission, permissions));
}

function normalizeSession(response) {
    const data = response?.data ?? response;
    const user = data?.user ?? data;
    if (!user?.id) return { status: 'guest', user: null };

    const roles = data.roles ?? user.roles ?? data.role ?? user.role;
    const afterSales = data.is_after_sales || user.is_after_sales || (Array.isArray(roles) ? roles : [roles]).some((role) => roleName(role) === 'after-sales');
    const role = afterSales ? 'after-sales' : resolvePrimaryRole(roles);
    const serverHome = data.default_home ?? data.default_path ?? user.default_home ?? user.default_path;
    const permissions = new Set((data.permissions ?? user.permissions ?? []).map((permission) => (
        typeof permission === 'string' ? permission : permission?.key ?? permission?.name
    )).filter((permission) => permission && (!afterSales || permission === 'trace.after-sales')));
    const home = resolveRoleHome(role, serverHome, user.account_type ?? data.account_type, {
        role, user, hasAny: (grants) => hasAny(grants, permissions),
    });
    return {
        status: data.force_password_change || user.force_password_change ? 'password-change' : 'authenticated',
        user,
        role,
        home,
        resumePath: data.resume_path,
        org: data.tenant_name ?? user.tenant_name ?? data.organization ?? data.org ?? data.tenant ?? user.organization ?? user.org ?? user.tenant
            ?? (data.tenant_id ? `组织 #${data.tenant_id}` : null),
        permissions,
    };
}

const guestSession = { status: 'guest', user: null };

export function AuthProvider({ children, enabled = true }) {
    const [session, setSession] = useState({ status: 'loading', user: null });
    const request = useRef(null);

    const acceptSession = useCallback((response) => {
        request.current?.abort();
        const result = normalizeSession(response);
        setApiSession(response);
        setSession(result);
        return result;
    }, []);

    const refresh = useCallback(async () => {
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        try {
            const response = await api(`${MES_API}/me`, { signal: controller.signal });
            const result = normalizeSession(response);
            if (!controller.signal.aborted) {
                setApiSession(response);
                setSession(result);
            }
            return result;
        } catch (error) {
            if (controller.signal.aborted) return null;
            setApiSession(error.status === 401 ? null : undefined);
            if (error.status === 401) {
                setSession(guestSession);
                return guestSession;
            }
            if (error.details?.force_password_change || error.details?.data?.force_password_change) {
                const result = { status: 'password-change', user: null };
                setSession(result);
                return result;
            }
            setSession({ status: 'error', error, user: null });
            throw error;
        }
    }, []);

    useEffect(() => {
        if (!enabled) return;
        function expired(event) {
            request.current?.abort();
            setSession({ ...guestSession, expiredFrom: event.detail.source });
        }
        window.addEventListener(SESSION_EXPIRED, expired);
        refresh().catch(() => {});
        return () => {
            window.removeEventListener(SESSION_EXPIRED, expired);
            request.current?.abort();
            setApiSession();
        };
    }, [enabled, refresh]);

    const requirePasswordChange = useCallback(() => {
        request.current?.abort();
        setApiSession();
        setSession({ status: 'password-change', user: null });
    }, []);

    const logout = useCallback(async (sourceKey) => {
        try {
            await api(`${MES_API}/auth/logout`, { method: 'POST', body: {} });
        } catch (error) {
            if (![401, 409].includes(error.status)) throw error;
        }
        request.current?.abort();
        setApiSession(null);
        setSession(sourceKey ? { ...guestSession, signedOutKey: sourceKey } : guestSession);
    }, []);

    const value = useMemo(() => ({
        ...session,
        can: (permission) => can(permission, session.permissions),
        hasAny: (perms) => hasAny(perms, session.permissions),
        refresh,
        acceptSession,
        requirePasswordChange,
        logout,
    }), [session, refresh, acceptSession, requirePasswordChange, logout]);

    return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth() {
    const context = useContext(AuthContext);
    if (!context) throw new Error('useAuth requires AuthProvider');
    return context;
}
