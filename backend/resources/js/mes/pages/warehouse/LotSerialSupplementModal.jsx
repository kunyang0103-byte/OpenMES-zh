import React, { useEffect, useState } from 'react';
import { AnimatedModal, AnimatedTabs } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { api, MES_API } from '../../lib/api.js';
import { formatDateTime } from '../../lib/format.js';

const modes = [
    { value: 'manual', label: '手工/扫码粘贴补录' },
    { value: 'auto', label: '按规则自动生成并打印' },
];
const columns = [
    { key: 'serial_no', label: '零件 SN' },
    { key: 'status', label: '状态', render: (row) => {
        if (row.available || row.status === 'available') return <Badge tone="ok">可用</Badge>;
        if (row.bound || row.status === 'bound') return <Badge tone="info">已绑定</Badge>;
        // 旧接口对已装、冻结和拆回待判定件都可能返回已完工且不可用。
        if (row.status === 'completed' && row.bound == null) return <Badge tone="warning">已绑定或停用</Badge>;
        return <Badge>停用</Badge>;
    } },
    { key: 'source', label: '登记来源', sortable: false, render: (row) => <>
        {row.registered_at_station && <Badge tone="warning">工位补录</Badge>}
        {row.auto_generated && <Badge tone="teal">系统生成</Badge>}
        {!row.registered_at_station && !row.auto_generated && (row.external_source
            ? ({ erp: 'ERP 导入', supplier: '供应商', receiving: '收货登记', manual: '手工补录', opening_stock: '期初库存' }[row.external_source]
                ?? (/\p{Script=Han}/u.test(row.external_source) ? row.external_source : '外部导入')) : '—')}
    </> },
    { key: 'delivery_note_no', label: '送货单号' },
    { key: 'created_at', label: '登记时间', render: (row) => formatDateTime(row.created_at) },
];

function errorText(error) {
    const message = Object.values(error.details?.errors ?? {}).flat().join('；') || error.message;
    if (error.status === 403) return '当前账号没有登记或打印零件 SN 的权限。';
    return /\p{Script=Han}/u.test(message) ? message : '操作失败，请核对批次和序列号后重试。';
}

// 标签接口按数组过滤。长批次拆成多个链接，避免浏览器或代理截断地址。
function NewLabels({ path, serials }) {
    const groups = [];
    let query = '';
    for (const sn of serials) {
        const pair = new URLSearchParams([['serials[]', sn]]).toString();
        if (query && query.length + pair.length > 6000) {
            groups.push(query);
            query = '';
        }
        query += (query ? '&' : '') + pair;
    }
    if (query) groups.push(query);
    return groups.map((params, index) => <a className="mes-button mes-button--secondary" key={index}
        href={`${path}?${params}`} target="_blank" rel="noopener noreferrer">
        打印新生成 SN 标签 (80×60 PDF){groups.length > 1 && `（第 ${index + 1} 份）`}
    </a>);
}

function LotSerialDialog({ lotId, onClose, onSaved }) {
    const path = `${MES_API}/warehouse/lots/${lotId}`;
    const [lot, setLot] = useState(null);
    const [revision, setRevision] = useState(0);
    const [mode, setMode] = useState('manual');
    const [text, setText] = useState('');
    const [count, setCount] = useState('1');
    const [note, setNote] = useState('');
    const [created, setCreated] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const manual = mode === 'manual';
    const serials = text.split(/[\r\n,，]+/).map((sn) => sn.trim()).filter(Boolean);
    const capacity = Number(lot?.supplementable_count ?? 0);
    const limit = Math.min(500, capacity);
    const amount = manual ? serials.length : Number(count);
    const invalid = !Number.isInteger(amount) || amount < 1 || amount > limit;
    const duplicate = manual && new Set(serials).size !== serials.length;

    useEffect(() => {
        const controller = new AbortController();
        const { signal } = controller;
        api(`${path}/serials`, { signal }).then(({ data }) => {
            if (!signal.aborted) setLot(data);
        }).catch((failure) => {
            if (!signal.aborted) setError(errorText(failure));
        });
        return () => controller.abort();
    }, [path, revision]);

    async function submit(event) {
        event.preventDefault();
        if (busy || invalid || duplicate) return;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${path}/serials`, {
                method: 'POST',
                body: { ...(manual ? { serials } : { auto_generate_count: amount }), delivery_note_no: note.trim() || null },
            });
            setLot(data);
            setCreated({ manual, serials: data.created_serials ?? [] });
            setText('');
            setCount('1');
            onSaved?.(data);
        } catch (failure) {
            setError(errorText(failure));
        } finally {
            setBusy(false);
        }
    }

    return <AnimatedModal open size="lg" title="补录 / 打印 SN" onClose={() => { if (!busy) onClose(); }}>
        <div className="mes-form">
            {!lot && !error && <p role="status">正在读取批次序列号…</p>}
            {error && <InlineAlert tone="danger" actions={!lot && <Button variant="secondary"
                onClick={() => { setError(''); setRevision((value) => value + 1); }}>重试</Button>}>{error}</InlineAlert>}
            {lot && <>
                <strong>批号 <span className="mes-mono">{lot.lot_number}</span> · 物料 <span className="mes-mono">{lot.material_code}</span> · {lot.material_name}</strong>
                <div className="mes-button-row mes-numeric">
                    <Badge>已登记 {lot.registered_count}</Badge>
                    <Badge tone="ok">可用 {lot.available_registered}</Badge>
                    <Badge>待绑定 {lot.outstanding_binding}</Badge>
                    {Number(lot.serial_deficit) > 0 && <Badge tone="warning">还缺 {lot.serial_deficit} 个 SN</Badge>}
                    <Badge tone="teal">可补录 {capacity}</Badge>
                </div>
                {created && <InlineAlert tone="ok" title={`已${created.manual ? '补录' : '生成'} ${created.serials.length} 个 SN`}>
                    <p className="break-all max-h-24 overflow-auto">{created.serials.join('、')}</p>
                    {!created.manual && <NewLabels path={`${path}/serial-labels`} serials={created.serials} />}
                </InlineAlert>}
                {limit > 0 ? <form className="mes-form" onSubmit={submit}>
                    <fieldset disabled={busy} className="mes-form">
                        <AnimatedTabs id="lot-serial" label="补录方式" tabs={modes} value={mode}
                            onChange={(value) => { setMode(value); setError(''); }} />
                        <div role="tabpanel" id={`lot-serial-panel-${mode}`} aria-labelledby={`lot-serial-tab-${mode}`}>
                            {manual ? <>
                                <label className="mes-field">
                                    <span>零件 SN（每行一个或用逗号分隔）</span>
                                    <textarea name="serials" className="mes-input" rows={4} required value={text} onChange={(event) => setText(event.target.value)} />
                                </label>
                                <Badge tone={amount > limit ? 'warning' : 'info'}>已录 {amount} / 可补录 {capacity} 个</Badge>
                                {duplicate && <InlineAlert tone="warning">请删除重复的零件 SN。</InlineAlert>}
                            </> : <Input name="auto_generate_count" label="自动生成数量" type="number" required min={1} max={limit} step={1}
                                value={count} onChange={(event) => setCount(event.target.value)} />}
                        </div>
                        {capacity > limit && <p className="mes-muted">每次最多补录 {limit} 个，请分次提交。</p>}
                        <Input name="delivery_note_no" label="送货单号（选填）" maxLength={100} value={note} onChange={(event) => setNote(event.target.value)} />
                        <Button type="submit" disabled={busy || invalid || duplicate} title={busy ? '正在保存' : duplicate ? '请移除重复的序列号' : invalid ? '请核对补录内容或生成数量' : undefined}>{busy ? '正在保存…' : manual ? '确认补录' : '确认生成 SN'}</Button>
                    </fieldset>
                </form> : <p className="mes-muted">本批当前没有可补录的名额。</p>}
                <div className="mes-button-row">
                    <strong>已登记零件 SN</strong>
                    {lot.serials?.length > 0 && <a className="mes-button mes-button--secondary" href={`${path}/serial-labels`}
                        target="_blank" rel="noopener noreferrer">打印全部本批 80×60 标签 (PDF)</a>}
                </div>
                <DataTable columns={columns} rows={lot.serials ?? []} label="已登记零件 SN" rowKey={(row) => row.serial_no}
                    emptyTitle="本批尚未登记零件 SN" emptyDescription={limit > 0 ? '在上方手工补录或自动生成 SN 后，可打印 80×60 标签。' : undefined} />
            </>}
        </div>
    </AnimatedModal>;
}

export default function LotSerialSupplementModal({ open, lotId, onClose, onSaved }) {
    return open && lotId ? <LotSerialDialog key={lotId} lotId={lotId} onClose={onClose} onSaved={onSaved} /> : null;
}
