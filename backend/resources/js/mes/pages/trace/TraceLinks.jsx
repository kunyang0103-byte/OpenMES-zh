import React from 'react';
import { Link } from 'react-router-dom';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { formatDateTime, formatQty } from '../../lib/format.js';

export function TraceLink({ type, value }) {
    if (!value) return '—';
    const query = new URLSearchParams({ view: 'internal', q: value, type });
    return <Link to={`/trace?${query}`} className="font-semibold text-teal-800 underline">{value}</Link>;
}

export const signedAtColumn = { key: 'signed_at', label: '签收时间', value: (row) => row.signed_at ? formatDateTime(row.signed_at) : '待签收' };

export function OrderConsumableBatches({ batches, internal = false }) {
    if (!batches?.length) return null;
    const title = '本工单已签收一般物料批次（工单级参考）';
    const columns = [
        { key: 'material_code', label: '物料编码' },
        { key: 'material_name', label: '物料名称' },
        { key: 'lot_number', label: '内部批次', render: (row) => internal
            ? <TraceLink type="lot" value={row.lot_number} /> : row.lot_number || '—' },
        { key: 'supplier_lot', label: '供应商批次' },
        { key: 'step_no', label: '工序', numeric: true },
        { key: 'qty_received', label: '实收 / 净领数量', numeric: true, value: (row) => (
            `${formatQty(row.qty_received)} / ${formatQty(row.net_qty)}${row.uom ? ` ${row.uom}` : ''}`
        ) },
        ...(internal ? [{ key: 'voucher_no', label: '发料单号' }, { key: 'signed_by_name', label: '签收人' }] : []),
        signedAtColumn,
    ];
    const content = <>
        <InlineAlert>一般物料按发料单全量签收至工单或产线，不在工位逐台绑码。以下批次仅供工单级追溯参考。</InlineAlert>
        <DataTable label={title} columns={columns} rows={batches} rowKey={(row) => row.transfer_id} />
    </>;
    return internal ? <div className="grid grid-cols-1 gap-3">{content}</div>
        : <Card title={title} className="grid grid-cols-1 gap-3">{content}</Card>;
}
