import React from 'react';
import InlineAlert from './InlineAlert.jsx';

export const accessDeniedTitle = '访问受限';

export default function AccessDenied({ title }) {
    return (
        <InlineAlert tone="warning" title="无权访问">
            当前账号无权访问{title ? `「${title}」` : '此页面'}。如需访问，请联系管理员。
        </InlineAlert>
    );
}
