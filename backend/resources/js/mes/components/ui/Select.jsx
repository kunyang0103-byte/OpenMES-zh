import React, { useId } from 'react';
import { ChevronDown } from 'lucide-react';

export default function Select({ label, hint, error, id, options, children, className = '', ...props }) {
    const generatedId = useId();
    const selectId = id ?? generatedId;
    const description = error || hint;
    const describedBy = [props['aria-describedby'], description && `${selectId}-description`].filter(Boolean).join(' ');

    return (
        <div className="mes-field">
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
            {description && <span className={error ? 'mes-field__error' : 'mes-muted'} id={`${selectId}-description`}>{description}</span>}
        </div>
    );
}
