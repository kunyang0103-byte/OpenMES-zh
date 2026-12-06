import React from 'react';

export default function Card({ as: Element = 'section', title, actions, className = '', children, ...props }) {
    return (
        <Element className={`mes-card ${className}`} {...props}>
            {(title || actions) && (
                <header className="mes-card__header">
                    {title && <h2>{title}</h2>}
                    {actions}
                </header>
            )}
            {children}
        </Element>
    );
}
