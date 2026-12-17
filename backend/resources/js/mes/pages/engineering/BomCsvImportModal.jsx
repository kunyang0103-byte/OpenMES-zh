import React, { useState } from 'react';
import { api, newOperationId } from '../../lib/api.js';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { ENGINEERING_API, EngineeringError, useEngineeringMutation } from './MaterialsDrawer.jsx';

const sampleHeader = 'material_code,component_product_code,quantity_per_unit,scrap_percentage,step_number,per,supply_mode,notes';
const sample = `${sampleHeader}\r\nMAT-001,,2,0,10,unit,,\r\n,SUB-001,1,0,,unit,,\r\n`;
const actions = {
    create: { label: '有效 · 新增', tone: 'ok' },
    update: { label: '有效 · 更新', tone: 'info' },
    error: { label: '错误', tone: 'danger' },
};

const errorFields = {
    material_code: '物料编码',
    component_product_code: '子产品编码',
    quantity_per_unit: '用量',
    scrap_percentage: '损耗率',
    step_number: '工序编号',
    template_step_id: '模板工序',
    supply_mode: '供料与绑定方式',
    product_type_code: '产品编码',
    process_template_version: '工艺模板版本',
    per: '用量基准',
    consumed_at: '消耗时点',
    sort_order: '排序',
    notes: '备注',
    material_id: '物料',
    product_type_id: '子产品',
    template_id: '工艺模板',
    file: '导入文件',
    token: '预览凭证',
    idempotency_key: '导入请求标识',
};

export function bindingLabel(trackingType) {
    return trackingType === 'serial' ? '核心件 · 逐件绑 SN' : '批次件 · 逐台绑批';
}

export const automaticSupplyHint = '序列号件默认在工位逐件扫码绑定 SN。批次件和无需追溯的物料默认按工单发料，工序完工时自动倒扣，工位无需扫码。';

export function defaultSupplyMode(trackingType) {
    if (!trackingType) return null;
    return trackingType === 'serial' ? 'factory_bind' : 'factory_consumable';
}

export function SupplyModeBadge({ mode, trackingType }) {
    if (mode === 'factory_bind') return <Badge tone={trackingType === 'serial' ? 'teal' : 'info'}>{bindingLabel(trackingType)}</Badge>;
    if (mode === 'factory_consumable' || mode === 'issue_exempt') return <Badge tone="neutral">一般件 · 发料免绑码</Badge>;
    if (mode === 'consume_only') return <Badge tone="neutral">一般件 · 领用耗材</Badge>;
    if (mode === 'supplier_provided') return <Badge tone="info">供应商随件 · 免发料</Badge>;
    return '自动';
}

export default function BomCsvImportModal({ open, onClose, templateId, materials, products, steps, onImported }) {
    const mutation = useEngineeringMutation();
    const [file, setFile] = useState(null);
    const [preview, setPreview] = useState(null);
    const [receipt, setReceipt] = useState(null);
    const path = `${ENGINEERING_API}/templates/${templateId}/bom`;

    function close() {
        if (mutation.busy) return;
        setFile(null);
        setPreview(null);
        setReceipt(null);
        mutation.clearError();
        onClose();
    }

    function previewFile(event) {
        event.preventDefault();
        if (!file || receipt) return;
        mutation.run(async () => {
            setPreview(null);
            const body = new FormData();
            body.append('file', file);
            const { data } = await api(`${path}/import-preview`, { method: 'POST', body });
            setPreview({ ...data, idempotencyKey: data.can_import && data.token ? newOperationId() : null });
        });
    }

    function commit() {
        if (!preview?.idempotencyKey || receipt) return;
        mutation.run(async () => {
            try {
                const { data } = await api(`${path}/import`, {
                    method: 'POST',
                    headers: { 'Idempotency-Key': preview.idempotencyKey },
                    body: { token: preview.token },
                });
                setReceipt(data);
                onImported();
            } catch (error) {
                if (error.code === 'STALE_PREVIEW') {
                    setPreview(null);
                    throw new Error('BOM 已变化或预览已过期。请重新预览文件后再提交。', { cause: error });
                }
                throw error;
            }
        });
    }

    const columns = [
        { key: 'row', label: '行号', numeric: true },
        { key: 'action', label: '校验结果', render: (row) => {
            const status = actions[row.action];
            return <Badge tone={status?.tone}>{status?.label ?? row.action}</Badge>;
        } },
        { key: 'component', label: '组件', sortable: false, render: ({ item }) => {
            if (!item) return '—';
            const component = item.material_id
                ? materials.find(({ id }) => id === item.material_id)
                : products.find(({ id }) => id === item.product_type_id);
            return component ? `${component.code} · ${component.name}`
                : item.material_id ? `物料 #${item.material_id}` : `子产品 #${item.product_type_id}`;
        } },
        { key: 'quantity', label: '用量', numeric: true, value: ({ item }) => item?.quantity_per_unit },
        { key: 'step', label: '工序', sortable: false, render: ({ item }) => {
            const step = steps.find(({ id }) => id === item?.template_step_id);
            return step?.step_number ?? step?.number ?? item?.template_step_id ?? '—';
        } },
        { key: 'supply_mode', label: '供料与绑定', sortable: false, render: ({ item }) => {
            if (!item) return '—';
            const tracking = materials.find(({ id }) => id === item.material_id)?.tracking_type;
            const mode = item.supply_mode || defaultSupplyMode(tracking);
            return <>
                <SupplyModeBadge mode={mode} trackingType={tracking} />
                {!item.supply_mode && mode && <small className="mes-muted"> 自动</small>}
            </>;
        } },
        { key: 'errors', label: '错误详情', sortable: false, render: ({ errors }) => (
            Object.entries(errors ?? {}).map(([field, messages]) => (
                <p key={field} className="text-sm text-red-800">{errorFields[field] ?? '导入数据'} · {messages.join('；')}</p>
            ))
        ) },
    ];

    return (
        <div className="[&_.mes-overlay\_\_panel]:w-[min(100%,48rem)]!">
            <AnimatedModal open={open} title="CSV BOM 导入向导" busy={mutation.busy} onClose={close}>
                <div className="mes-form mes-numeric">
                    <EngineeringError error={mutation.error} title="导入失败" />
                    {receipt ? (
                        <InlineAlert tone="ok" title="导入已完成">新增 {receipt.created} 行，更新 {receipt.updated} 行。</InlineAlert>
                    ) : <>
                        <p className="mes-muted text-sm">每行填写物料编码或子产品编码之一。工序编号可留空，填写时须对应当前模板的工序。</p>
                        <p className="mes-muted text-sm">供料与绑定方式留空时，新增行按物料属性自动归类，更新行沿用原设置。{automaticSupplyHint}</p>
                        <a className="mes-button mes-button--secondary w-fit"
                            href={`data:text/csv;charset=utf-8,${encodeURIComponent(sample)}`} download="模板BOM示例.csv">
                            下载示例 CSV
                        </a>
                        <code className="break-all rounded-lg bg-slate-100 p-2 text-xs">{sampleHeader}</code>
                        <form className="mes-form" onSubmit={previewFile}>
                            <Input label="CSV 或 Excel 文件" name="file" type="file" accept=".csv,.xlsx,.xls" disabled={mutation.busy}
                                hint={file ? '已选择：' + file.name : '支持 CSV、XLSX、XLS 格式'}
                                onChange={(event) => {
                                    setFile(event.target.files[0] ?? null);
                                    event.target.value = '';
                                    setPreview(null);
                                    mutation.clearError();
                                }} />
                            <Button type="submit" variant="secondary" className="w-fit" disabled={!file || mutation.busy}
                                title={mutation.busy ? '正在处理，请稍候' : !file ? '请先选择文件' : undefined}>预览文件</Button>
                        </form>
                        {preview && <>
                            <InlineAlert tone={preview.can_import ? 'ok' : 'warning'}>
                                {preview.can_import ? `已校验 ${preview.rows.length} 行。确认后将一次性写入模板 BOM。`
                                    : '文件含有错误行。修正文件并重新预览后即可提交。'}
                            </InlineAlert>
                            <DataTable label="CSV 导入预览" columns={columns} rows={preview.rows} rowKey={(row) => row.row} searchable={false} />
                        </>}
                    </>}
                    <div className="mes-button-row justify-end">
                        <Button variant="secondary" disabled={mutation.busy} onClick={close}>{receipt ? '完成' : '关闭向导'}</Button>
                        {!receipt && <Button disabled={!preview?.idempotencyKey || mutation.busy}
                            title={mutation.busy ? '正在处理，请稍候' : !preview?.idempotencyKey ? '请先预览文件并修正错误行' : undefined} onClick={commit}>确认导入</Button>}
                    </div>
                </div>
            </AnimatedModal>
        </div>
    );
}
