export function displayInspectionDecimal(value, precision = 1) {
    if (value == null || value === '') return value;
    const text = String(value);
    const match = /^(-?\d+)(?:\.(\d+))?$/.exec(text);
    if (!match) return text;
    const fraction = (match[2] ?? '').replace(/0+$/, '').padEnd(precision ?? 1, '0');
    return fraction ? `${match[1]}.${fraction}` : match[1];
}
