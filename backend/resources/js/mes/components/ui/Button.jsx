import React from 'react';

export default function Button({ variant = 'primary', type = 'button', className = '', children, ...props }) {
    return <button type={type} className={`mes-button mes-button--${variant} ${className}`} {...props}>{children}</button>;
}
