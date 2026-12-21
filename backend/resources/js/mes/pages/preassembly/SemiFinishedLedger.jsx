import React, { useId, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { Link2, PackageCheck, RefreshCw, ScanLine, Search } from 'lucide-react';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { formatDateTime } from '../../lib/format.js';
import { canAccessPage, pages } from '../../lib/navigation.js';
import { usePolledResource } from '../../lib/realtime.js';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import { WorkbenchStat } from '../../components/workbench/Workbench.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import { useToast } from '../../components/ui/ToastProvider.jsx';

function UnitLinks({ unit }) {
    const auth = useAuth();
    const serial = unit.serial_no || unit.psn || `#${unit.id}`;
    return <div className="mes-mono grid gap-1 break-all">
        {unit.serial_no && auth.can('view work orders')
            ? <Link className="font-semibold text-teal-800 underline" to={`/trace?type=serial&q=${encodeURIComponent(unit.serial_no)}`}>{serial}</Link>
            : <strong>{serial}</strong>}
        {unit.work_order_id && canAccessPage(pages.order, auth)
            ? <Link className="text-teal-800 underline" to={`/orders/${unit.work_order_id}`}>{unit.order_no}</Link>
            : <span className="mes-muted">{unit.order_no}</span>}
    </div>;
}

const commonColumns = [
    { key: 'serial_no', label: '半成品 SN / 工单', render: (unit) => <UnitLinks unit={unit} /> },
    { key: 'material', label: '物料', value: (unit) => unit.material?.code, render: (unit) => unit.material
        ? <><strong className="mes-mono break-all">{unit.material.code}</strong><br />{unit.material.name}</> : '—' },
];

const stockedColumns = [
    ...commonColumns,
    { key: 'lot', label: '批次 / 入库库位', value: (unit) => unit.lot.lot_number,
        render: (unit) => <><strong className="mes-mono break-all">{unit.lot.lot_number}</strong><br />{unit.location.code}</> },
    { key: 'received_at', label: '入库时间 / 单号', render: (unit) => <>
        {formatDateTime(unit.received_at)}<br /><span className="mes-muted mes-mono">{unit.document.document_no}</span>
    </> },
    { key: 'lifecycle_status', label: '状态', nowrap: true, render: (unit) => unit.lifecycle_status === 'installed'
        ? <Badge tone="ok">已安装</Badge> : <Badge tone="info">已入库</Badge> },
    { key: 'parent', label: '上级 SN / 工单', value: (unit) => unit.parent?.serial_no,
        render: (unit) => unit.parent ? <UnitLinks unit={unit.parent} /> : unit.lifecycle_status === 'installed' ? '上级工单不可见' : '—' },
];

function StoreModal({ unit, locations, onClose, onStored }) {
    const listId = useId();
    const submitting = useRef(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    async function submit(event) {
        event.preventDefault();
        if (submitting.current) return;
        const field = event.currentTarget.elements.namedItem('location_code');
        const code = field.value.trim();
        if (!code) {
            setError('请扫描或输入物料库位码。');
            field.select();
            return;
        }
        submitting.current = true;
        setBusy(true);
        setError('');
        try {
            const { data } = await api(`${MES_API}/execution/units/${unit.id}/semi-finished-store`, {
                method: 'POST', body: { location_code: code },
            });
            onStored(data);
        } catch (failure) {
            setError(failure.message);
            field.select();
        } finally {
            submitting.current = false;
            setBusy(false);
        }
    }

    return <AnimatedModal title="半成品扫码入库" open={Boolean(unit)} busy={busy} onClose={onClose}>
        {unit && <form className="mes-form" onSubmit={submit}>
            <div className="grid gap-1 break-all">
                <strong className="mes-mono">{unit.serial_no}</strong>
                <span>{unit.material?.code} · {unit.material?.name}</span>
                <span className="mes-muted">来源工单 {unit.order_no}</span>
            </div>
            <Input name="location_code" label="物料库位码" scanner autoFocus autoComplete="off" required maxLength={100}
                list={listId} readOnly={busy} placeholder="扫描或输入库位码" hint="请核对半成品 SN，扫描目标物料库位码后回车确认。" />
            <datalist id={listId}>
                {locations.map((location) => <option key={location.id} value={location.code}>{location.name}</option>)}
            </datalist>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="mes-button-row justify-end">
                <Button variant="secondary" disabled={busy} onClick={onClose}>取消</Button>
                <Button type="submit" disabled={busy}>{busy ? '正在入库…' : '确认入库'}</Button>
            </div>
        </form>}
    </AnimatedModal>;
}

export default function SemiFinishedLedger({ refresh, reload }) {
    const { toast } = useToast();
    const [input, setInput] = useState('');
    const [search, setSearch] = useState('');
    const [pendingPage, setPendingPage] = useState(1);
    const [stockedPage, setStockedPage] = useState(1);
    const [selected, setSelected] = useState(null);
    const query = new URLSearchParams({ pending_page: pendingPage, stocked_page: stockedPage, per_page: 12 });
    if (search) query.set('q', search);
    const { data, error, loading } = usePolledResource(async ({ signal }) => {
        const response = await api(`${MES_API}/execution/preassembly/semi-finished?${query}`, { signal });
        return response.data;
    }, { deps: [search, pendingPage, stockedPage, refresh], intervalMs: 0 });

    function find(term) {
        if (search === term && pendingPage === 1 && stockedPage === 1) reload();
        setSearch(term);
        setPendingPage(1);
        setStockedPage(1);
    }

    const pendingColumns = [
        ...commonColumns,
        { key: 'completed_at', label: '完工时间', render: (unit) => formatDateTime(unit.completed_at) },
        { key: 'reason', label: '入库条件', render: (unit) => unit.reason
            ? <span className="mes-muted">{unit.reason}</span> : <Badge tone="ok">可入库</Badge> },
        ...(data?.can_store ? [{ key: 'action', label: '操作', sortable: false, render: (unit) => (
            <Button disabled={!unit.can_store || !data.locations.length || loading || Boolean(error)} onClick={() => setSelected(unit)}>
                <ScanLine size={15} aria-hidden="true" />扫码入库
            </Button>
        ) }] : []),
    ];

    function stored(receipt) {
        toast(`${selected.serial_no} 已入库 · ${receipt.document.document_no}`, { tone: 'ok' });
        setSelected(null);
        setPendingPage(1);
        setStockedPage(1);
        reload();
    }

    return <>
        {data && <div className="ws-stat-grid mes-numeric">
            <WorkbenchStat label="待入库" value={data.summary.pending} tone="warning" icon={ScanLine} />
            <WorkbenchStat label="已入库未安装" value={data.summary.stocked} tone="info" icon={PackageCheck} hint="含已领用、未安装的单件" />
            <WorkbenchStat label="已安装" value={data.summary.installed} tone="ok" icon={Link2} />
        </div>}
        <section className="mes-card">
            <form className="ws-toolbar" role="search" aria-label="查询半成品" onSubmit={(event) => { event.preventDefault(); find(input.trim()); }}>
                <Input label="查找半成品" type="search" value={input} placeholder="SN、工单号、物料或批次" maxLength={UNIT_IDENTIFIER_MAX_LENGTH}
                    wrapperClassName="min-w-0 flex-1" onChange={(event) => setInput(event.target.value)} />
                <Button variant="secondary" type="submit"><Search size={15} aria-hidden="true" />查询</Button>
                {search && <Button variant="ghost" onClick={() => { setInput(''); find(''); }}>清除筛选</Button>}
                <Button variant="ghost" title="刷新半成品台账（R）" onClick={reload}><RefreshCw size={15} aria-hidden="true" />刷新</Button>
            </form>
        </section>
        {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={reload}>重试</Button>}>{error.message}</InlineAlert>}
        {loading && !data && <p role="status" className="mes-loading">正在读取半成品台账…</p>}
        {data && <>
            <Card title="待入库半成品" className="grid grid-cols-1 gap-3">
                {data.can_store && !data.locations.length && <InlineAlert tone="warning">暂无可用物料库位，请先启用接收物料的仓库和非隔离库位。</InlineAlert>}
                <DataTable label="待入库半成品" columns={pendingColumns} rows={data.pending_units} searchable={false}
                    emptyTitle={search ? '没有匹配的待入库半成品' : '暂无待入库半成品'}
                    emptyDescription={search ? '请核对查询条件或清除筛选。' : '按半成品路线完工的单件会显示在这里。'} />
                <Pagination meta={data.pagination?.pending} onChange={setPendingPage} />
            </Card>
            <Card title="半成品 SN 台账" className="grid grid-cols-1 gap-3">
                <DataTable label="半成品 SN 台账" columns={stockedColumns} rows={data.stocked_units} searchable={false}
                    emptyTitle={search ? '没有匹配的入库记录' : '暂无半成品入库记录'}
                    emptyDescription={search ? '请核对查询条件或清除筛选。' : '入库后可在此查看批次、入库库位与安装去向。'} />
                <Pagination meta={data.pagination?.stocked} onChange={setStockedPage} />
            </Card>
        </>}
        <StoreModal key={selected?.id} unit={selected} locations={data?.locations ?? []} onStored={stored} onClose={() => setSelected(null)} />
    </>;
}
