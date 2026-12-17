import React from 'react';
import { CircleAlert, CircleCheck, Info, TriangleAlert } from 'lucide-react';

const icons = { ok: CircleCheck, warning: TriangleAlert, danger: CircleAlert, info: Info };

export default function InlineAlert({ tone = 'info', title, children, actions, className = '', ...props }) {
    const Icon = icons[tone] ?? Info;
    return (
        <div className={`mes-alert mes-alert--${tone} ${className}`.trim()} role={tone === 'danger' ? 'alert' : 'status'} {...props}>
            <Icon size={20} aria-hidden="true" />
            <div className="mes-alert__content">
                {title && <strong>{title}</strong>}
                {children && <div>{children}</div>}
            </div>
            {actions}
        </div>
    );
}
