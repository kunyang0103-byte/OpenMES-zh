import React, { useId } from 'react';
import { ChevronDown } from 'lucide-react';

export default function Select({ label, hint, error, id, options, children, className = '', wrapperClassName = '', ...props }) {
    const generatedId = useId();
    const selectId = id ?? generatedId;
    const describedBy = [props['aria-describedby'], hint && `${selectId}-hint`, error && `${selectId}-error`].filter(Boolean).join(' ');

    return (
        <div className={`mes-field ${wrapperClassName}`.trim()}>
            {label && <label htmlFor={selectId}>{label}</label>}
            <div className="mes-select">
                <select
                    {...props}
                    id={selectId}
                    className={`mes-input ${className}`}
                    aria-invalid={error ? true : props['aria-invalid']}
                    aria-describedby={describedBy || undefined}
                >
                    {options?.map(({ value, label: optionLabel, disabled }) => (
                        <option key={value} value={value} disabled={disabled}>{optionLabel}</option>
                    ))}
                    {children}
                </select>
                <ChevronDown size={16} aria-hidden="true" />
            </div>
            {hint && <span className="mes-muted" id={`${selectId}-hint`}>{hint}</span>}
            {error && <span className="mes-field__error" id={`${selectId}-error`}>{error}</span>}
        </div>
    );
}
