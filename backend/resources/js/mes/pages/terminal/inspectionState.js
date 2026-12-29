const entries = ['missing_items', 'missing_photos', 'invalid_evidence', 'ng_items', 'missing_signatures', 'stale_signatures', 'missing_ipqc_items', 'ng_ipqc_items'];

export function scaledDecimal(value, precision = 6) {
    const parts = /^(-?)(\d{1,12})(?:\.(\d{1,6}))?$/.exec(String(value).trim());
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

// Keep an edited decimal as typed until refresh, but compare its exact scaled
// value for dirty flags. Empty text is distinct from a recorded zero.
export function matchesSavedDraft(item, row, draft) {
    const saved = itemValue(item, row);
    if ((row?.note ?? '') !== (draft.note ?? '').trim()) return false;
    if (draft.value === '') return saved === '';
    if (draft.value === saved) return true;
    if (item.type !== 'numeric') return false;
    const scaled = scaledDecimal(draft.value, item.precision);
    return scaled !== null && scaled === scaledDecimal(saved);
}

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
            if (draft && !matchesSavedDraft(item, saved, draft)) {
                model.unrecorded.push(ref);
                if (verdict === 'invalid') model.invalid_values.push(ref);
                model.ng_items = model.ng_items.filter((row) => row.action_id !== sheet.id || row.item_id !== item.id);
                if (verdict === 'ng') model.ng_items.push(ref);
                if (item.photo_policy === 'required_on_ng' && verdict === 'ok') {
                    model.missing_photos = model.missing_photos.filter((row) => row.action_id !== sheet.id || row.item_id !== item.id);
                }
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
                if (ipqcDraft && !matchesSavedDraft(item, ipqcSaved, ipqcDraft)) {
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

// The panel and the scanner must agree on what a rescan can finish. A new
// measurement invalidates previous signatures, including those of other roles.
export function inspectionWorkflow(job, model, id, worker) {
    const sheet = model.sheets.find((entry) => entry.id === id)?.parameters;
    if (!sheet) return null;
    const roles = inspectionRoles(sheet);
    const changed = model.unrecorded.filter((ref) => ref.action_id === id);
    const signed = (role) => !changed.length
        && !model.stale_signatures.some((ref) => ref.action_id === id && ref.role_type === role)
        && job.inspection.signatures.find((row) => row.action_id === id && row.role_type === role && !row.invalidated_at);
    const pendingRole = roles.find((role) => role !== 'self' && !signed(role));
    const checks = sheet.items.filter((item) => item.ipqc_verify);
    const missingIpqc = model.missing_ipqc_items.some((ref) => ref.action_id === id)
        || checks.some((item) => model.ipqcItems[itemKey(id, item.id)]?.saved?.verdict !== 'ok');
    const actions = job.actions ?? [];
    const index = actions.findIndex((row) => row.id === id);
    const following = actions.slice(index + 1).some((row) => row.state !== 'done'
        && (row.kind !== 'finish_step' || row.pending_signers?.length))
        || Boolean(actions[index]?.pending_signers?.length);
    const autoRescan = roles.length === 1 && roles[0] === 'self' && !checks.length && !following;
    const recorders = job.inspection.items.filter((row) => row.action_id === id && row.recorded_by != null && row.verdict !== 'pending');
    const handover = !changed.length && roles.includes('self') && !signed('self') && recorders.length > 0
        && !recorders.some((row) => String(row.recorded_by) === String(worker?.user_id));
    return { sheet, roles, changed, signed, pendingRole, missingIpqc, following, autoRescan, handover };
}
