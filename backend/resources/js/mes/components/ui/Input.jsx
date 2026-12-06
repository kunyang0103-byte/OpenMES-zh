import React, { useId } from 'react';

export default function Input({ label, hint, error, id, className = '', scanner = false, ...props }) {
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const description = error || hint;
    const describedBy = [props['aria-describedby'], description && `${inputId}-description`].filter(Boolean).join(' ');

    return (
        <div className="mes-field">
            {label && <label htmlFor={inputId}>{label}</label>}
            <input
                {...props}
                id={inputId}
                className={`mes-input ${scanner ? 'mes-input--scanner' : ''} ${className}`}
                aria-invalid={error ? true : props['aria-invalid']}
                aria-describedby={describedBy || undefined}
            />
            {description && <span className={error ? 'mes-field__error' : 'mes-muted'} id={`${inputId}-description`}>{description}</span>}
        </div>
    );
}
