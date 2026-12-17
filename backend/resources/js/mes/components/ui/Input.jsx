import React, { useId } from 'react';

export default function Input({ label, hint, error, id, className = '', wrapperClassName = '', scanner = false, trailing, ...props }) {
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const describedBy = [props['aria-describedby'], hint && `${inputId}-hint`, error && `${inputId}-error`].filter(Boolean).join(' ');
    const input = (
        <input
            {...props}
            id={inputId}
            className={`mes-input ${scanner ? 'mes-input--scanner' : ''} ${className}`}
            aria-invalid={error ? true : props['aria-invalid']}
            aria-describedby={describedBy || undefined}
        />
    );

    return (
        <div className={`mes-field ${wrapperClassName}`.trim()}>
            {label && <label htmlFor={inputId}>{label}</label>}
            {trailing ? <div className="mes-input-group">{input}{trailing}</div> : input}
            {hint && <span className="mes-muted" id={`${inputId}-hint`}>{hint}</span>}
            {error && <span className="mes-field__error" id={`${inputId}-error`}>{error}</span>}
        </div>
    );
}
