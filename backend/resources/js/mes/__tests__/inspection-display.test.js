import { describe, expect, it } from 'vitest';
import { displayInspectionDecimal } from '../lib/inspectionDisplay.js';

describe('inspection decimal display', () => {
    it.each([
        ['18.000000', undefined, '18.0'],
        ['15.200000', 1, '15.2'],
        ['17.999999', 1, '17.999999'],
        ['18.010000', 3, '18.010'],
        ['18.000000', 0, '18'],
    ])('formats %s at precision %s without rounding', (value, precision, expected) => {
        expect(displayInspectionDecimal(value, precision)).toBe(expected);
    });
});
