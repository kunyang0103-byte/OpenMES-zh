import React from 'react';
import Button from '../../components/ui/Button.jsx';
import { displayInspectionDecimal } from '../../lib/inspectionDisplay.js';

export function InspectionInput({ item, row, edited, editable, update, inputClassName, booleanLabels = ['OK', 'NG'] }) {
    if (item.type === 'boolean' || item.type === 'enum') {
        const options = item.type === 'boolean' ? [[true, booleanLabels[0]], [false, booleanLabels[1]]] : item.options.map((option) => [option, option]);
        return <div role="group" aria-label={item.label} className="mes-button-row">
            {options.map(([value, label]) => <Button key={String(value)} aria-pressed={row.value === value}
                variant={row.value === value ? (row.verdict === 'ng' ? 'danger' : 'primary') : 'secondary'}
                disabled={!editable} onClick={() => update(value, row.note)}>{label}</Button>)}
        </div>;
    }
    return <input type="text" className={inputClassName} inputMode={item.type === 'numeric' ? 'decimal' : undefined}
        maxLength={item.type === 'numeric' ? 20 : 2000} autoComplete="off"
        aria-label={item.label} aria-invalid={row.verdict === 'invalid'} disabled={!editable}
        value={item.type === 'numeric' && !edited ? displayInspectionDecimal(row.value, item.precision) : row.value}
        onChange={(event) => update(event.target.value, row.note)} />;
}

export function formatNumericSpec(item) {
    const min = displayInspectionDecimal(item.min, item.precision);
    const max = displayInspectionDecimal(item.max, item.precision);
    const nominal = displayInspectionDecimal(item.nominal, item.precision);
    const tol = displayInspectionDecimal(item.tolerance, item.precision);
    const minOp = item.min_inclusive === false ? '>' : '≥';
    const maxOp = item.max_inclusive === false ? '<' : '≤';
    let range = '实测值';
    if (min != null && max != null) {
        range = item.min_inclusive === false || item.max_inclusive === false
            ? `${minOp} ${min} 且 ${maxOp} ${max}`
            : `${min}–${max}`;
    } else if (min != null) {
        range = `${minOp} ${min}`;
    } else if (max != null) {
        range = `${maxOp} ${max}`;
    }
    const target = nominal != null ? `（名义 ${nominal}${tol != null ? ` ± ${tol}` : ''}）` : '';
    return `${range}${item.unit ? ' ' + item.unit : ''}${target}`;
}
