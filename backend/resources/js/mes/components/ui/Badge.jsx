import React from 'react';

export default function Badge({ tone = 'neutral', className = '', children, ...props }) {
    return <span className={`mes-badge mes-badge--${tone} ${className}`} {...props}>{children}</span>;
}
