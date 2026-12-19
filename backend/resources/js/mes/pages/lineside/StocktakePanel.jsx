import React, { useState } from 'react';
import { FileText, RefreshCw } from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { formatDateTime } from '../../lib/format.js';
import { categories, formatQty, Material, options, ReadStatus, scopes, useRead, useWrite } from './shared.jsx';

const statuses = { draft: '草稿', confirmed: '已确认', cancelled: '已取消' };
const dispositions = { carry_forward: '结转', suggest_return: '建议退料', scrap_writeoff: '报废核销' };

function Status({ value }) {
    return <Badge tone={({ draft: 'warning', confirmed: 'ok', cancelled: 'neutral' })[value]}>{statuses[value]}</Badge>;
}

export function StocktakePanel({ warehouseId, revision, open }) {
    const [status, setStatus] = useState('');
    const [page, setPage] = useState(1);
    const request = useRead('stocktakes', new URLSearchParams({ lineside_warehouse_id: warehouseId, ...(status && { status }), page }).toString(), revision);
    const columns = [
        { key: 'stocktake_no', label: '盘点单号', render: (row) => <Button variant="secondary" className="mes-mono" onClick={() => open(row.id)}>{row.stocktake_no}</Button> },
        { key: 'status', label: '状态', render: (row) => <Status value={row.status} /> },
        { key: 'scope', label: '范围', render: (row) => scopes[row.scope] },
        { key: 'project_ref', label: '项目号' },
        { key: 'created_at', label: '创建时间', render: (row) => formatDateTime(row.created_at) },
        { key: 'notes', label: '备注' },
        { key: 'cancel_reason', label: '取消原因' },
    ];
    return <Card title="盘点记录" className="mes-form" actions={<div className="mes-button-row">
        <Select aria-label="盘点状态" value={status} onChange={(event) => { setPage(1); setStatus(event.target.value); }}
            options={[{ value: '', label: '全部状态' }, ...options(statuses)]} />
        <Button variant="secondary" onClick={request.reload}><RefreshCw size={15} aria-hidden="true" />刷新列表</Button>
    </div>}>
        <ReadStatus request={request} />
        {request.data && <DataTable rows={request.data} columns={columns} searchable={false} label="盘点记录"
            rowMenu={(row) => [
                { label: row.stocktake_no },
                { t: row.status === 'draft' ? '打开盘点单录入实盘' : '查看盘点单', Icon: FileText, r: '双击', onClick: () => open(row.id) },
            ]}
            onRowOpen={(row) => open(row.id)}
            emptyTitle={status ? `暂无${statuses[status]}的盘点单` : '暂无线边盘点单'}
            emptyDescription={status ? '切换盘点状态后再试。' : '在「余料统计与账面库存」中发起线边盘点后，盘点单会显示在这里。'} />}
        <Pagination meta={request.meta} onChange={setPage} />
    </Card>;
}

function LoadDetail({ id, onLoaded }) {
    const request = useRead('detail', id);
    return request.data ? onLoaded(request.data) : <ReadStatus request={request} />;
}

export function StocktakeDialog({ id, initial, canRecord, canManage, close, refresh }) {
    const [current, setCurrent] = useState(initial);
    const [edits, setEdits] = useState({});
    const [action, setAction] = useState('');
    const { busy, write, error, conflict, clearError } = useWrite();
    const [reloadKey, setReloadKey] = useState(0);
    const dirty = Object.keys(edits).length > 0;

    function changeAction(next) {
        clearError();
        setAction(next);
    }

    function save(operation, body, message) {
        write(operation, body, message, (data) => {
            setEdits({});
            setAction('');
            setCurrent(data);
            refresh();
        }, id);
    }

    function content(detail) {
        const draft = detail.status === 'draft';
        const editable = draft && canRecord;
        const remaining = detail.lines.filter((row) => row.counted_qty == null).length;
        const confirmHint = dirty ? '请先保存实盘量，再确认盘点。' : !detail.lines.length ? '盘点单没有明细。'
            : remaining ? '请完成所有物料的实盘量录入并保存。' : '';
        const adjustments = detail.lines.filter((row) => row.disposition === 'scrap_writeoff');
        const changed = Object.values(edits);
        function update(row, field, value) {
            const original = {
                id: row.id, counted_qty: row.counted_qty == null ? '' : formatQty(row.counted_qty),
                disposition: row.disposition ?? 'carry_forward', notes: row.notes ?? '',
            };
            setEdits((previous) => {
                const line = { ...(previous[row.id] ?? original), [field]: value };
                const next = { ...previous, [row.id]: line };
                if (Object.keys(original).every((key) => line[key] === original[key])) delete next[row.id];
                return next;
            });
        }

        return <div className="mes-form">
            <div className="mes-button-row"><strong>{detail.stocktake_no}</strong><Status value={detail.status} />
                <span>{scopes[detail.scope]} · {formatDateTime(detail.created_at)}</span>
                {detail.project_ref && <span>项目号 {detail.project_ref}</span>}
            </div>
            {detail.notes && <p>备注　{detail.notes}</p>}
            {detail.cancel_reason && <p>取消原因　{detail.cancel_reason}</p>}
            {draft && <InlineAlert>已保存 {detail.lines.length - remaining} / {detail.lines.length} 项。实盘量可分批保存，全部保存后由主管确认。建议退料仅记录建议，报废核销会在调平后全额扣至零。</InlineAlert>}
            <form onSubmit={(event) => {
                event.preventDefault();
                if (editable && dirty && !action) save('counts', { lines: changed, count_version: detail.count_version }, '实盘量已保存。');
            }}>
                <fieldset disabled={busy || Boolean(action)} className="mes-form min-w-0">
                    <div className="mes-table"><div className="mes-table__scroll">
                        <table aria-label="盘点明细">
                            <thead><tr>
                                <th>物料 / 版本</th><th>类别 / 单位</th><th className="mes-table__number">单价</th><th className="mes-table__number">账面量</th>
                                {detail.status === 'confirmed' && <th className="mes-table__number">确认时账面量</th>}
                                <th className="mes-table__number">实盘量</th><th className="mes-table__number">差异</th><th>处置</th><th>备注</th>
                            </tr></thead>
                            <tbody>{detail.lines.map((row) => {
                                const line = edits[row.id] ?? row;
                                const code = row.material_code;
                                return <tr key={row.id}>
                                    <td><Material row={row} />{row.is_high_value && <Badge tone="warning">高值</Badge>}</td>
                                    <td>{categories[row.category]} / {row.uom}</td>
                                    <td className="mes-table__number">{formatQty(row.unit_price)}</td>
                                    <td className="mes-table__number">{formatQty(row.book_qty)}</td>
                                    {detail.status === 'confirmed' && <td className="mes-table__number">{formatQty(row.book_qty_at_confirm)}</td>}
                                    <td className="min-w-32 mes-table__number">{editable
                                        ? <Input className="text-right" aria-label={`${code} 实盘量`} type="number" min="0" step="0.0001"
                                            required={Boolean(edits[row.id])} value={edits[row.id] || line.counted_qty == null ? line.counted_qty ?? '' : formatQty(line.counted_qty)}
                                            onChange={(event) => update(row, 'counted_qty', event.target.value)} />
                                        : formatQty(row.counted_qty)}</td>
                                    <td className="mes-table__number">{edits[row.id] ? '待保存' : formatQty(row.variance_qty)}</td>
                                    <td className="min-w-36">{editable
                                        ? <Select aria-label={`${code} 处置`} options={options(dispositions)} value={line.disposition ?? 'carry_forward'}
                                            onChange={(event) => update(row, 'disposition', event.target.value)} />
                                        : dispositions[row.disposition] ?? '—'}</td>
                                    <td className="min-w-40">{editable
                                        ? <Input aria-label={`${code} 备注`} maxLength={2000} value={line.notes ?? ''} onChange={(event) => update(row, 'notes', event.target.value)} />
                                        : row.notes || '—'}</td>
                                </tr>;
                            })}</tbody>
                        </table>
                    </div></div>
                    {dirty && <p role="status" className="mes-muted">已修改 {changed.length} 项，请先保存实盘量。</p>}
                    <div className="mes-button-row">
                        {editable && <Button type="submit" disabled={!dirty} title={dirty ? undefined : '请先录入或修改实盘量'}>保存实盘量</Button>}
                        {draft && canManage && <Button variant="secondary" disabled={Boolean(confirmHint)} title={confirmHint || undefined} onClick={() => changeAction('confirm')}>确认盘点</Button>}
                        {editable && <Button variant="danger" onClick={() => changeAction('cancel')}>取消盘点</Button>}
                    </div>
                </fieldset>
            </form>
            {action === 'confirm' && <InlineAlert tone="warning" title="确认后将按实盘量调整库存，无法撤销。">
                {adjustments.length > 0 && <p>以下物料将全额核销至零　{adjustments.map((row) => row.material_code).join('、')}</p>}
                <div className="mes-button-row">
                    <Button disabled={busy} variant="secondary" onClick={() => changeAction('')}>返回检查</Button>
                    <Button disabled={busy} variant="danger" onClick={() => save('confirm', { count_version: detail.count_version }, '盘点已确认。')}>确认调账</Button>
                </div>
            </InlineAlert>}
            {action === 'cancel' && <form className="mes-form" onSubmit={(event) => {
                event.preventDefault();
                save('cancel', { reason: new FormData(event.currentTarget).get('reason').trim() }, '盘点单已取消。');
            }}>
                <Input name="reason" label="取消原因" required pattern=".*\S.*" disabled={busy} maxLength={2000} />
                <div className="mes-button-row">
                    <Button variant="secondary" disabled={busy} onClick={() => changeAction('')}>返回检查</Button>
                    <Button type="submit" disabled={busy} variant="danger">确认取消盘点</Button>
                </div>
            </form>}
            {action === 'discard' && <InlineAlert tone="warning" title="有尚未保存的实盘量。">
                <div className="mes-button-row">
                    <Button variant="secondary" onClick={() => changeAction('')}>继续录入</Button>
                    <Button variant="danger" onClick={close}>放弃更改并关闭</Button>
                </div>
            </InlineAlert>}
            {error && <InlineAlert tone="danger" actions={conflict && <Button variant="secondary" onClick={() => {
                changeAction('');
                setEdits({});
                setCurrent(null);
                setReloadKey((key) => key + 1);
                refresh();
            }}>刷新盘点单</Button>}>
                {error}{conflict && <p>请刷新盘点单并核对最新记录。{dirty && '刷新将清除未保存的修改，请先记录实盘量。'}</p>}
            </InlineAlert>}
        </div>;
    }
    return <AnimatedModal open title="线边盘点单详情" size="xl" onClose={() => {
        if (busy) return;
        if (dirty) changeAction('discard');
        else close();
    }}>
        {current ? content(current) : <LoadDetail key={reloadKey} id={id} onLoaded={content} />}
    </AnimatedModal>;
}
