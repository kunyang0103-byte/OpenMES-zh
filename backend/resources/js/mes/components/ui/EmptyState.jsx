import React from 'react';
import { Inbox } from 'lucide-react';

export default function EmptyState({ title = '暂无记录', description, actions, icon: Icon = Inbox }) {
    return (
        <div className="mes-empty">
            <span className="mes-empty__icon"><Icon size={22} aria-hidden="true" /></span>
            <h2>{title}</h2>
            {description && <p>{description}</p>}
            {actions && <div>{actions}</div>}
        </div>
    );
}
