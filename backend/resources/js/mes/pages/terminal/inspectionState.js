const entries = ['missing_items', 'missing_photos', 'invalid_evidence', 'ng_items', 'missing_signatures', 'stale_signatures', 'missing_ipqc_items', 'ng_ipqc_items'];

export function scaledDecimal(value, precision = 6) {
    const parts = /^(-?)(\d{1,12})(?:\.(\d{1,6}))?$/.exec(String(value));
    if (!parts || (parts[3]?.length ?? 0) > precision) return null;
    return BigInt(parts[1] + parts[2] + (parts[3] ?? '').padEnd(6, '0'));
}

export function verdictFor(item, value) {
    if (value == null || (typeof value === 'string' && !value.trim())) return 'pending';
    if (item.type === 'boolean') return value === true ? 'ok' : 'ng';
    if (item.type === 'enum') return item.ok_values.includes(value) ? 'ok' : 'ng';
    if (item.type !== 'numeric') return 'ok';
    const scaled = scaledDecimal(value, item.precision);
    if (scaled === null) return 'invalid';
    const min = item.min == null ? null : scaledDecimal(item.min);
    const max = item.max == null ? null : scaledDecimal(item.max);
    const minFail = min != null && (item.min_inclusive === false ? scaled <= min : scaled < min);
    const maxFail = max != null && (item.max_inclusive === false ? scaled >= max : scaled > max);
    return minFail || maxFail ? 'ng' : 'ok';
}

export function itemValue(item, row) {
    if (!row || row.verdict === 'pending') return '';
    if (item.type === 'numeric') return row.numeric_value;
    if (item.type === 'boolean') return row.text_value === 'true';
    return row.text_value ?? '';
}

export const itemKey = (action, item) => action + ':' + item;

export function inspectionRowId(action, item) {
    return 'st-inspection-' + action + (item ? '-' + item : '-signatures');
}

export function inspectionModel(state, drafts = {}, ipqcDrafts = {}) {
    const sheets = state?.sheets ?? [];
    const serverGate = state?.gate ?? {};
    const model = Object.fromEntries(entries.map((key) => [key, [...(serverGate[key] ?? [])]]));
    model.unrecorded = [];
    model.invalid_values = [];
    model.ipqc_unrecorded = [];
    model.ipqc_invalid_values = [];
    const items = {};
    const ipqcItems = {};
    const ipqcRows = state?.ipqc_items ?? [];
    for (const sheet of sheets) {
        for (const item of sheet.parameters.items) {
            const key = itemKey(sheet.id, item.id);
            const ref = { action_id: sheet.id, item_id: item.id };
            const saved = state.items.find((row) => row.action_id === sheet.id && row.item_id === item.id);
            const draft = drafts[key];
            const value = draft ? draft.value : itemValue(item, saved);
            const note = draft ? draft.note : saved?.note ?? '';
            const verdict = draft ? verdictFor(item, value) : saved?.verdict ?? 'pending';
            const photos = state.evidences.filter((photo) => photo.action_id === sheet.id && photo.item_id === item.id && !photo.invalidated_at);
            items[key] = { value, note, verdict, saved, photos };
            if (draft) {
                model.unrecorded.push(ref);
                if (verdict === 'invalid') model.invalid_values.push(ref);
                model.ng_items = model.ng_items.filter((row) => row.action_id !== sheet.id || row.item_id !== item.id);
                if (verdict === 'ng') model.ng_items.push(ref);
                if (item.photo_policy === 'required_on_ng' && verdict === 'ng' && photos.length === 0
                    && !model.missing_photos.some((row) => row.action_id === sheet.id && row.item_id === item.id)) {
                    model.missing_photos.push(ref);
                }
            }
            if (item.ipqc_verify) {
                const ipqcSaved = ipqcRows.find((row) => row.action_id === sheet.id && row.item_id === item.id);
                const ipqcDraft = ipqcDrafts[key];
                const ipqcVal = ipqcDraft ? ipqcDraft.value : itemValue(item, ipqcSaved);
                const ipqcNote = ipqcDraft ? ipqcDraft.note : ipqcSaved?.note ?? '';
                const ipqcVerdict = ipqcDraft ? verdictFor(item, ipqcVal) : ipqcSaved?.verdict ?? 'pending';
                ipqcItems[key] = { value: ipqcVal, note: ipqcNote, verdict: ipqcVerdict, saved: ipqcSaved };
                if (ipqcDraft) {
                    model.ipqc_unrecorded.push(ref);
                    if (ipqcVerdict === 'invalid') model.ipqc_invalid_values.push(ref);
                    model.ng_ipqc_items = model.ng_ipqc_items.filter((row) => row.action_id !== sheet.id || row.item_id !== item.id);
                    if (ipqcVerdict === 'ng') model.ng_ipqc_items.push(ref);
                }
            }
        }
    }
    return { ...model, items, ipqcItems, sheets };
}

export const roleName = (role) => role === 'self' ? '自检' : role === 'supervisor' ? '主管' : '互检';

export function inspectionRoles(sheet) {
    const policies = [sheet.sign_policy, ...sheet.items.map((item) => item.sign_policy)];
    const roles = ['self', 'mutual'].filter((role) => policies.includes(role) || policies.includes('both'));
    if (sheet.supervisor_sign) roles.push('supervisor');
    return roles;
}
