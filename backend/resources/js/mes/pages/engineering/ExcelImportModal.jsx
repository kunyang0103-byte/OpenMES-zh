import React, { useState } from 'react';
import { FileSpreadsheet } from 'lucide-react';
import { AnimatedModal, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';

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

const cleanName = (value) => String(value ?? '').replace(/[\s（）()·_-]/g, '').toLowerCase();

function matchStep(steps, name) {
    const target = cleanName(name);
    if (!target) return null;
    return steps.find((step) => cleanName(step.name) === target)
        ?? steps.find((step) => cleanName(step.name).includes(target) || target.includes(cleanName(step.name)))
        ?? null;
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
        if (!preview?.sheets?.length) return;
        const sheet = preview.sheets[chosenSheet] ?? preview.sheets[0];
        if (!sheet) return;
        const inspectionVersion = (data?.actions ?? []).find((action) => action.kind === 'inspection_sheet');
        const materialByCode = new Map((data?.materials ?? []).map((item) => [String(item.code ?? '').trim().toUpperCase(), item]));

        if (tab === 'inspection') {
            if (!inspectionVersion) {
                setError('标准动作库中缺少「过程检验表」动作版本，请先新增后再导入。');
                return;
            }
            let updatedSteps = 0;
            let addedSteps = 0;
            onApply((current) => {
                const nextSteps = [...current.steps];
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
                        nextSteps[idx] = { ...existing, actions: [...existing.actions, action] };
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
                return { ...current, steps: nextSteps };
            });
            setNotice(`已导入「${sheet.name}」：追加到已有工序 ${updatedSteps} 处，新建工序 ${addedSteps} 道（请保存草稿生效）。`);
            return;
        }

        if (tab === 'picking') {
            let matchedBom = 0;
            let unmatchedBom = 0;
            let consumableCount = 0;
            onApply((current) => {
                const nextBom = [...(current.bom ?? [])];
                const stepConsumables = new Map();
                for (const item of sheet.items ?? []) {
                    const step = matchStep(current.steps, item.step_name);
                    if (item.supply_mode === 'factory_consumable') {
                        consumableCount++;
                        if (step) {
                            const list = stepConsumables.get(step.id) ?? [...(step.consumables ?? [])];
                            list.push({
                                ...(item.material_code ? { code: item.material_code } : {}),
                                name: item.material_name || item.material_code,
                                ...(item.qty_note ? { qty_note: item.qty_note } : {}),
                            });
                            stepConsumables.set(step.id, list);
                        }
                        continue;
                    }
                    const material = materialByCode.get(String(item.material_code ?? '').trim().toUpperCase());
                    if (!material) {
                        unmatchedBom++;
                        continue;
                    }
                    const formatQty = (v) => {
                        const n = Number(v);
                        return Number.isFinite(n) ? String(Number(n.toFixed(3))) : '0';
                    };
                    matchedBom++;
                    nextBom.push({
                        id: material.id,
                        qty: formatQty(item.qty ?? 0),
                        step_id: step?.id ?? null,
                        supply_mode: item.supply_mode ?? 'factory_bind',
                        ...(item.supply_mode === 'supplier_provided' ? { supplier_qty: formatQty(item.supplier_qty ?? 0) } : {}),
                    });
                }
                const nextSteps = current.steps.map((step) => stepConsumables.has(step.id)
                    ? { ...step, consumables: stepConsumables.get(step.id) }
                    : step);
                return { ...current, source: 'trial', bom: nextBom, steps: nextSteps };
            });
            setNotice(`已导入「${sheet.name}」：匹配 BOM 物料 ${matchedBom} 项（未在物料库匹配 ${unmatchedBom} 项），写入辅料清单 ${consumableCount} 项。`);
            return;
        }

        if (tab === 'staffing') {
            let updatedPosts = 0;
            onApply((current) => {
                const nextSteps = current.steps.map((step) => {
                    const post = (sheet.posts ?? []).find((row) => cleanName(row.post_name) === cleanName(step.name)
                        || cleanName(step.name).includes(cleanName(row.post_name))
                        || cleanName(row.post_name).includes(cleanName(step.name)));
                    if (!post) return step;
                    updatedPosts++;
                    return {
                        ...step,
                        ...(post.min_operators > 1 ? { min_operators: post.min_operators } : {}),
                        ...(post.role_headcount ? { role_headcount: post.role_headcount } : {}),
                        ...(post.required_certifications?.length ? { required_certifications: post.required_certifications } : {}),
                        ...(post.ppe?.length ? { ppe: [...new Set([...(step.ppe ?? []), ...post.ppe])] } : {}),
                        ...(post.safety_notes ? { safety_notes: [step.safety_notes, post.safety_notes].filter(Boolean).join('\n') } : {}),
                    };
                });
                return { ...current, steps: nextSteps };
            });
            setNotice(`已匹配并更新 ${updatedPosts} 道工序的定员、持证与 PPE 安全配置（请保存草稿生效）。`);
        }
    }

    const sheets = preview?.sheets ?? [];
    const activeSheet = sheets[chosenSheet] ?? sheets[0];

    return (
        <AnimatedModal open={open} title="Excel 工艺与标准表导入" onClose={() => { if (!busy) onClose(); }}>
            {open && <div className="rd-fields">
                <AnimatedTabs id="excel-import" label="Excel 类型" tabs={importTabs} value={tab} onChange={(next) => {
                    setTab(next);
                    setPreview(null);
                    setError('');
                    setNotice('');
                }} />
                <form className="rd-fields" onSubmit={handleParse}>
                    <div className="rd-grid">
                        <label className="mes-field">选择 .xlsx 工作簿
                            <input type="file" accept=".xlsx" className="mes-input" required disabled={busy}
                                onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
                        </label>
                        <Input label="指定工作表名称（可选）" maxLength={100} value={sheetFilter}
                            onChange={(event) => setSheetFilter(event.target.value)} placeholder="留空解析全部工作表" />
                    </div>
                    <div className="mes-button-row">
                        <Button type="submit" disabled={!file || busy}><FileSpreadsheet size={16} />{busy ? '正在解析…' : '解析预览'}</Button>
                    </div>
                </form>
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
                {preview && <div className="rd-box rd-fields">
                    <div className="rd-row">
                        <strong>解析汇总</strong>
                        <Badge tone="teal">{preview.summary?.sheet_count ?? sheets.length} 个工作表</Badge>
                    </div>
                    {sheets.length > 1 && (
                        <Select label="选择预览工作表" value={chosenSheet} onChange={(event) => setChosenSheet(Number(event.target.value))}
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
                    <div className="mes-button-row">
                        <Button onClick={applyToDraft} disabled={busy || !activeSheet}>应用到当前草稿</Button>
                    </div>
                </div>}
            </div>}
        </AnimatedModal>
    );
}
