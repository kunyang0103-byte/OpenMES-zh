import React, { useEffect, useState } from 'react';
import { FileSpreadsheet } from 'lucide-react';
import { AnimatedModal, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { hasErpBom } from './routeGraphHelper.js';

const importTabs = [
    { value: 'inspection', label: '巡检标准表 (.xlsx)' },
    { value: 'picking', label: '领料清单 (.xlsx)' },
    { value: 'staffing', label: '定员定岗表 (.xlsx)' },
];

const endpoints = {
    inspection: `${MES_API}/engineering/import/inspection-excel`,
    picking: `${MES_API}/engineering/import/picking-excel`,
    staffing: `${MES_API}/engineering/import/staffing-excel`,
};

const limitText = (value, max) => Array.from(String(value ?? '').trim()).slice(0, max).join('');
const cleanName = (value) => String(value ?? '').replace(/[\s（）()·_-]/g, '').toLowerCase();

function matchStep(steps, name) {
    const target = cleanName(name);
    if (!target) return null;
    return steps.find((step) => cleanName(step.name) === target)
        ?? steps.find((step) => cleanName(step.name) && (cleanName(step.name).includes(target) || target.includes(cleanName(step.name))))
        ?? null;
}

function bomKey(row) {
    return JSON.stringify([String(row.id), row.step_id ?? null]);
}

function formatQty(value) {
    const number = Number(value);
    return Number.isFinite(number) ? String(Number(number.toFixed(3))) : '0';
}

function mergeConsumable(list, entry) {
    const index = list.findIndex((row) => entry.code && row.code
        ? row.code.trim().toUpperCase() === entry.code.trim().toUpperCase()
        : row.name?.trim() === entry.name?.trim());
    if (index !== -1) {
        list[index] = { ...list[index], ...entry };
        return index;
    }
    if (list.length >= 40) return -1;
    return list.push(entry) - 1;
}

function mergePicking(design, sheet, materials) {
    const materialByCode = new Map(materials.map((item) => [String(item.code).trim().toUpperCase(), item]));
    // ERP rows only contain snapshot keys and cannot be used as trial materials.
    const rows = new Map();
    for (const row of design.bom ?? []) {
        if (row.id != null) rows.set(bomKey(row), row);
        else if (design.source !== 'erp') rows.set(row, row);
    }
    const originalKeys = new Set(rows.keys());
    const updated = new Set();
    const stepConsumables = new Map();
    let unmatched = 0;
    const written = new Set();
    for (const item of sheet.items ?? []) {
        const step = matchStep(design.steps, item.step_name);
        if (item.supply_mode === 'factory_consumable') {
            if (!step) { unmatched++; continue; }
            const list = stepConsumables.get(step.id) ?? [];
            const code = limitText(item.material_code, 80);
            const name = limitText(item.material_name, 120) || code;
            if (!name) { unmatched++; continue; }
            const entry = { ...(code && { code }), name, ...(item.qty_note && { qty_note: limitText(item.qty_note, 80) }) };
            if (!stepConsumables.has(step.id)) {
                for (const existing of step.consumables ?? []) mergeConsumable(list, existing);
                stepConsumables.set(step.id, list);
            }
            const index = mergeConsumable(list, entry);
            if (index === -1) { unmatched++; continue; }
            written.add(`${step.id}:${index}`);
            continue;
        }
        const material = materialByCode.get(String(item.material_code ?? '').trim().toUpperCase());
        if (!material) { unmatched++; continue; }
        const general = material.tracking_type === 'batch' || material.tracking_type === 'none';
        const entry = {
            id: material.id, step_id: step?.id ?? null,
            supply_mode: general && item.supply_mode !== 'supplier_provided'
                ? 'factory_consumable' : item.supply_mode ?? 'factory_bind',
            qty: formatQty(item.qty ?? 0),
            ...(item.supplier_qty != null && (item.supplier_qty > 0 || item.supply_mode === 'supplier_provided')
                ? { supplier_qty: formatQty(item.supplier_qty) } : {}),
        };
        const key = bomKey(entry);
        if (originalKeys.has(key)) updated.add(key);
        rows.set(key, { ...rows.get(key), ...entry });
    }
    const steps = design.steps.map((step) => stepConsumables.has(step.id)
        ? { ...step, consumables: stepConsumables.get(step.id) }
        : step);
    return { steps, bom: [...rows.values()], added: rows.size - originalKeys.size, updated: updated.size, unmatched, consumables: written.size };
}

export default function ExcelImportModal({ open, design, data, onClose, onApply }) {
    const [tab, setTab] = useState('inspection');
    const [sheetFilter, setSheetFilter] = useState('');
    const [file, setFile] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [preview, setPreview] = useState(null);
    const [chosenSheet, setChosenSheet] = useState(0);

    const [confirmed, setConfirmed] = useState(false);
    const erpBlocked = tab === 'picking' && hasErpBom(data);
    const needsConfirmation = !erpBlocked && tab === 'picking' && design?.source === 'erp';
    const emptyTemplate = (data?.template_bom?.length ?? 0) === 0;
    const [syncTemplateBom, setSyncTemplateBom] = useState(emptyTemplate);

    useEffect(() => {
        if (open && tab === 'picking') setSyncTemplateBom(emptyTemplate);
    }, [open, tab, emptyTemplate]);

    async function handleParse(event) {
        event.preventDefault();
        if (!file || busy) return;
        const body = new FormData();
        body.append('file', file);
        const query = sheetFilter.trim() ? `?${new URLSearchParams({ sheet: sheetFilter.trim() })}` : '';
        setBusy(true);
        setError('');
        setNotice('');
        setPreview(null);
        setConfirmed(false);
        try {
            const { data: result } = await api(endpoints[tab] + query, { method: 'POST', body });
            setPreview(result);
            setChosenSheet(0);
        } catch (failure) {
            setError(failure.message);
        } finally {
            setBusy(false);
        }
    }

    function applyToDraft() {
        if (erpBlocked || !preview?.sheets?.length || (needsConfirmation && !confirmed)) return;
        const sheet = preview.sheets[chosenSheet] ?? preview.sheets[0];
        if (!sheet) return;
        setError('');
        setNotice('');
        const inspectionVersion = (data?.actions ?? []).find((action) => action.kind === 'inspection_sheet');

        if (tab === 'inspection') {
            if (!inspectionVersion) {
                setError('标准动作库中缺少「过程检验表」动作版本，请先新增后再导入。');
                return;
            }
            let updatedSteps = 0;
            let addedSteps = 0;
            const finishIds = new Set((data?.actions ?? []).filter((entry) => entry.kind === 'finish_step')
                .map((entry) => String(entry.id ?? entry.action_version_id)));
            const nextSteps = [...design.steps];
            let nextNumber = Math.max(0, ...nextSteps.map((step) => Number(step.number ?? 0))) + 1;
            for (const draftSheet of sheet.drafts ?? []) {
                const existing = matchStep(nextSteps, draftSheet.step_name);
                const action = {
                    id: 'act_' + newOperationId().replaceAll('-', ''),
                    action_version_id: inspectionVersion.id,
                    parameters: draftSheet.parameters,
                };
                if (existing) {
                    const idx = nextSteps.findIndex((entry) => entry.id === existing.id);
                    const actions = [...(existing.actions ?? [])];
                    const finish = actions.findIndex((entry) => finishIds.has(String(entry.action_version_id)));
                    actions.splice(finish < 0 ? actions.length : finish, 0, action);
                    nextSteps[idx] = { ...existing, actions };
                    updatedSteps++;
                } else if (nextSteps.length < 60) {
                    nextSteps.push({
                        id: 'step_' + newOperationId().replaceAll('-', ''),
                        name: draftSheet.step_name,
                        number: nextNumber++,
                        responsible: '装配与检验',
                        actions: [action],
                    });
                    addedSteps++;
                }
            }
            onApply((current) => ({ ...current, steps: nextSteps }));
            setNotice(`已导入「${sheet.name}」：追加到已有工序 ${updatedSteps} 处，新建工序 ${addedSteps} 道（请保存草稿生效）。`);
            return;
        }

        if (tab === 'picking') {
            const { steps, bom, added, updated, unmatched, consumables } = mergePicking(design, sheet, data?.materials ?? []);
            onApply((current) => ({ ...current, source: 'trial', bom, steps }), { syncTemplateBom });
            setNotice(`已导入「${sheet.name}」：新增 ${added} 项，更新 ${updated} 项，未匹配 ${unmatched} 项，写入辅料清单 ${consumables} 项。`);
            return;
        }

        if (tab === 'staffing') {
            const posts = (sheet.posts ?? []).filter((row) => cleanName(row.post_name));
            let updatedPosts = 0;
            const steps = design.steps.map((step) => {
                const name = cleanName(step.name);
                if (!name) return step;
                const post = posts.find((row) => cleanName(row.post_name) === name)
                    ?? posts.find((row) => name.includes(cleanName(row.post_name)) || cleanName(row.post_name).includes(name));
                if (!post) return step;
                updatedPosts++;
                const certifications = [...new Set([...(step.required_certifications ?? []), ...(post.required_certifications ?? [])])];
                const ppe = [...new Set([...(step.ppe ?? []), ...(post.ppe ?? [])])];
                const notes = [...new Set([step.safety_notes, post.safety_notes].filter(Boolean))].join('\n');
                return {
                    ...step,
                    ...(post.min_operators > 1 ? { min_operators: post.min_operators } : {}),
                    ...(post.role_headcount ? { role_headcount: post.role_headcount } : {}),
                    ...(certifications.length && { required_certifications: certifications }),
                    ...(ppe.length && { ppe }),
                    ...(notes && { safety_notes: notes }),
                };
            });
            if (steps.some((step) => Array.from(step.safety_notes ?? '').length > 2000
                || step.required_certifications?.length > 10 || step.ppe?.length > 20)) {
                setError('合并后单道工序的安全注意事项不得超过 2000 字，资质证书最多 10 项，防护用品最多 20 项。请调整后重新导入。');
                return;
            }
            if (updatedPosts) onApply((current) => ({ ...current, steps }));
            setNotice(`已匹配并更新 ${updatedPosts} 道工序的定员、持证与 PPE 安全配置（请保存草稿生效）。`);
        }
    }

    const sheets = preview?.sheets ?? [];
    const activeSheet = sheets[chosenSheet] ?? sheets[0];

    return (
        <AnimatedModal open={open} size="lg" title="Excel 工艺与标准表导入" busy={busy} onClose={onClose}>
            {open && <div className="rd-fields">
                <AnimatedTabs id="excel-import" label="Excel 类型" tabs={importTabs} value={tab} onChange={(next) => {
                    if (busy) return;
                    setConfirmed(false);
                    setTab(next);
                    setPreview(null);
                    setError('');
                    setNotice('');
                }} />
                <form className="rd-fields" onSubmit={handleParse}>
                    <div className="rd-grid">
                        <label className="mes-field">选择 .xlsx 工作簿
                            <input type="file" accept=".xlsx" className="mes-input" disabled={busy}
                                onChange={(event) => {
                                    const picked = event.target.files?.[0] ?? null;
                                    event.target.value = '';
                                    setError('');
                                    setFile(picked);
                                    setPreview(null);
                                    setConfirmed(false);
                                    setNotice('');
                                }} />
                            {file && <span className="mes-muted" role="status">已选择 {file.name}</span>}
                        </label>
                        <Input label="指定工作表名称（可选）" maxLength={100} value={sheetFilter}
                            onChange={(event) => setSheetFilter(event.target.value)} placeholder="留空解析全部工作表" />
                    </div>
                    <div className="mes-button-row">
                        <Button type="submit" disabled={!file || busy}><FileSpreadsheet size={16} />{busy ? '正在解析…' : '解析预览'}</Button>
                    </div>
                </form>
                {erpBlocked && <InlineAlert tone="warning">此产品版本已关联 ERP BOM，不能切换为试制 BOM。请使用独立的试制产品版本。</InlineAlert>}
                {tab === 'picking' && !erpBlocked && <label className="rd-check">
                    <input type="checkbox" checked={syncTemplateBom} onChange={(event) => setSyncTemplateBom(event.target.checked)} />
                    保存草稿时同步导入明细到模板 BOM
                </label>}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
                {preview && <div className="rd-box rd-fields">
                    <div className="rd-row">
                        <strong>解析汇总</strong>
                        <Badge tone="teal">{preview.summary?.sheet_count ?? sheets.length} 个工作表</Badge>
                    </div>
                    {sheets.length > 1 && (
                        <Select label="选择预览工作表" value={chosenSheet} onChange={(event) => {
                            setChosenSheet(Number(event.target.value));
                            setConfirmed(false);
                            setNotice('');
                        }}
                            options={sheets.map((item, idx) => ({ value: idx, label: item.name }))} />
                    )}
                    {activeSheet && tab === 'inspection' && <p className="text-sm">
                        工作表「{activeSheet.name}」：识别 {activeSheet.drafts?.length ?? 0} 个检验工序，共 {activeSheet.item_count} 个检验项。
                    </p>}
                    {activeSheet && tab === 'picking' && <p className="text-sm">
                        工作表「{activeSheet.name}」：共 {activeSheet.item_count} 条领料/随件/辅料记录
                        {activeSheet.unquantified_material_count > 0 ? `（另有 ${activeSheet.unquantified_material_count} 项用量为 0 已跳过）` : ''}。
                    </p>}
                    {activeSheet && tab === 'staffing' && <p className="text-sm">
                        工作表「{activeSheet.name}」：识别 {activeSheet.post_count ?? activeSheet.posts?.length ?? 0} 个岗位配置。
                    </p>}
                    {activeSheet && needsConfirmation && <InlineAlert tone="warning" title="当前路线使用 ERP BOM，导入将切换为试制 BOM">
                        <label><input type="checkbox" checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)} />
                            确认将本路线物料来源切换为试制 BOM</label>
                    </InlineAlert>}
                    <div className="mes-button-row">
                        <Button onClick={applyToDraft} disabled={busy || erpBlocked || !activeSheet || (needsConfirmation && !confirmed)}>应用到当前草稿</Button>
                    </div>
                </div>}
            </div>}
        </AnimatedModal>
    );
}
