import React, { useId } from 'react';
import { ChevronDown } from 'lucide-react';

export default function Select({ label, id, options, children, className = '', ...props }) {
    const generatedId = useId();
    const selectId = id ?? generatedId;
    return (
        <div className="mes-field">
            {label && <label htmlFor={selectId}>{label}</label>}
            <div className="mes-select">
                <select id={selectId} className={`mes-input ${className}`} {...props}>
                    {options?.map(({ value, label: optionLabel, disabled }) => (
                        <option key={value} value={value} disabled={disabled}>{optionLabel}</option>
                    ))}
                    {children}
                </select>
                <ChevronDown size={16} aria-hidden="true" />
            </div>
        </div>
    );
}
