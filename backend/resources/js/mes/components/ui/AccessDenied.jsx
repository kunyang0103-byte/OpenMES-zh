import React from 'react';
import { Link, useLocation } from 'react-router-dom';
import { useAuth } from '../../lib/auth.jsx';
import { canAccessHome, toMesRoute } from '../../lib/navigation.js';
import InlineAlert from './InlineAlert.jsx';

export const accessDeniedTitle = '访问受限';

function ReturnLink({ home }) {
    const auth = useAuth();
    const { pathname } = useLocation();
    if (home && !canAccessHome(home, auth)) return null;
    const to = home ? toMesRoute(home) : '/login';
    const samePage = to.split(/[?#]/, 1)[0].replace(/\/$/, '') === pathname.replace(/\/$/, '');
    if (samePage) return null;
    return <Link className="mes-button mes-button--primary" to={to}>{home ? '返回工作台' : '前往登录'}</Link>;
}

export default function AccessDenied({ title, home }) {
    return (
        <InlineAlert tone="warning" title="无权访问" actions={home !== undefined && <ReturnLink home={home} />}>
            当前账号无权访问{title ? `「${title}」` : '此页面'}。如需访问，请联系管理员。
        </InlineAlert>
    );
}
