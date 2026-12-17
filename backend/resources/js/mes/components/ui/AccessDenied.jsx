import React from 'react';
import { Link } from 'react-router-dom';
import { toMesRoute } from '../../lib/navigation.js';
import InlineAlert from './InlineAlert.jsx';

export const accessDeniedTitle = '访问受限';

export default function AccessDenied({ title, home }) {
    return (
        <InlineAlert tone="warning" title="无权访问" actions={home !== undefined && (
            <Link className="mes-button mes-button--primary" to={home ? toMesRoute(home) : '/login'}>
                {home ? '返回工作台' : '前往登录'}
            </Link>
        )}>
            当前账号无权访问{title ? `「${title}」` : '此页面'}。如需访问，请联系管理员。
        </InlineAlert>
    );
}
