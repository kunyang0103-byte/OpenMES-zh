import React from 'react';

export default function Badge({ tone = 'neutral', className = '', children }) {
    return <span className={`mes-badge mes-badge--${tone} ${className}`}>{children}</span>;
}
