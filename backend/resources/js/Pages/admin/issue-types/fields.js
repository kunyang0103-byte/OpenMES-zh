import { __ } from '../../../lib/i18n';

// The shared field descriptors can be imported before the locale has loaded.
export const SEVERITY_LABELS = {
    get LOW() { return __('Low'); },
    get MEDIUM() { return __('Medium'); },
    get HIGH() { return __('High'); },
    get CRITICAL() { return __('Critical'); },
};

export const ISSUE_TYPE_FIELDS = [
    { name: 'code', get label() { return __('Code'); }, required: true },
    { name: 'name', get label() { return __('Name'); }, required: true },
    {
        name: 'severity',
        get label() { return __('Severity'); },
        type: 'select',
        required: true,
        get options() {
            return Object.entries(SEVERITY_LABELS).map(([value, label]) => ({ value, label }));
        },
    },
    { name: 'is_blocking', get label() { return __('Blocking'); }, type: 'checkbox' },
    { name: 'is_active', get label() { return __('Active'); }, type: 'checkbox' },
];

/**
 * A record as form values, and with no record an empty form.
 *
 * One definition shared by Create.jsx, Edit.jsx and the list's create/edit
 * drawer, so the three can't drift on what a blank field is or how a stored
 * value is coerced for the input that shows it.
 */
export function issueTypeInitial(record) {
    if (!record) {
        return { code: '', name: '', severity: 'MEDIUM', is_blocking: false, is_active: true };
    }

    return {
        code: record.code ?? '',
        name: record.name ?? '',
        severity: record.severity ?? 'MEDIUM',
        is_blocking: !!record.is_blocking,
        is_active: !!record.is_active,
    };
}
