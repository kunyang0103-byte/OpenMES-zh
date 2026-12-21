import React, { useEffect, useRef, useState } from 'react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { useAuth } from '../../lib/auth.jsx';
import LotSerialSupplementModal from './LotSerialSupplementModal.jsx';

function CurrentUserSerialList(props) {
    const { role, can } = useAuth();
    const allowed = ['admin', 'warehouse_manager', 'warehouse-manager'].includes(role) || can('receiving.receive');
    return <SerialList {...props} canSupplement={allowed} />;
}

export function ErpMissingSerialList(props) {
    return props.canSupplement == null ? <CurrentUserSerialList {...props} /> : <SerialList {...props} />;
}

function SerialList({ run, loadRun, canSupplement, onSynced, onRunChange }) {
    const [lotId, setLotId] = useState(null);
    const [saved, setSaved] = useState({});
    const [refreshing, setRefreshing] = useState(false);
    const [failed, setFailed] = useState(false);
    const request = useRef(0);
    const missing = run.missing_serial_lots;
    const remaining = new Set(missing.map((row) => row.lot_id));
    const completed = Object.values(saved).filter((row) => !remaining.has(row.lot_id));
    const total = missing.reduce((sum, row) => sum + Number(row.missing_count), 0);

    useEffect(() => () => { request.current += 1; }, []);

    async function refresh() {
        const current = ++request.current;
        setRefreshing(true);
        setFailed(false);
        try {
            const { data } = await loadRun(run.id);
            if (current !== request.current) return;
            if (data.id !== run.id || !Array.isArray(data.missing_serial_lots)) {
                setFailed(true);
                return;
            }
            onRunChange(data);
        } catch {
            if (current === request.current) setFailed(true);
        } finally {
            if (current === request.current) setRefreshing(false);
        }
    }

    function afterSave(data) {
        const row = missing.find((item) => item.lot_id === lotId);
        setSaved((previous) => ({ ...previous, [lotId]: {
            ...(row ?? previous[lotId]), missing_count: 0,
            registered_count: data?.registered_count, available_registered: data?.available_registered,
        } }));
        refresh();
        onSynced?.();
    }

    const columns = [
        { key: 'material_code', label: '物料编码与名称', value: (row) => `${row.material_code} ${row.material_name}`,
            render: (row) => <><strong>{row.material_code}</strong><br />{row.material_name}</> },
        { key: 'lot_number', label: '批次号' },
        { key: 'work_order_nos', label: '关联工单号', value: (row) => row.work_order_nos?.join('、') || '—' },
        { key: 'registered_count', label: '已录 / 可用 SN', numeric: true,
            render: (row) => `${row.registered_count ?? '—'} / ${row.available_registered ?? '—'}` },
        { key: 'required_count', label: '需录 SN / 已发量', numeric: true,
            value: (row) => Number(row.registered_count) + Number(row.missing_count),
            render: (row) => <>{row.registered_count == null ? '—' : Number(row.registered_count) + Number(row.missing_count)}
                {' / '}{row.issued_quantity ?? row.outstanding_binding ?? '—'}
                {Number(row.quantity_received) > 0 && <div className="mes-muted">已收 {row.quantity_received}</div>}</> },
        { key: 'missing_count', label: '缺码数量', numeric: true, render: (row) => row.missing_count
            ? <Badge tone="warning">缺 {row.missing_count} 个</Badge> : <Badge tone="ok">已补齐</Badge> },
        { key: 'actions', label: '操作', sortable: false, render: (row) => {
            if (!row.missing_count) return '—';
            if (!canSupplement) return '无补录权限';
            if (row.can_supplement === false) return '暂不可补录';
            return <Button variant="secondary" disabled={refreshing || failed} onClick={() => setLotId(row.lot_id)}>补录零件 SN</Button>;
        } },
    ];

    return <section className="mes-form" aria-label="缺少零件 SN 的批次">
        {failed ? <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={refresh}>重新读取</Button>}>
            补录已保存，缺 SN 清单刷新失败。请重新读取后核对。
        </InlineAlert> : refreshing ? <p role="status">正在刷新缺 SN 清单…</p> : missing.length > 0
            ? <InlineAlert tone="warning">本次 ERP 同步共发现 <strong>{missing.length} 个批次</strong> 缺少零件 SN 码，合计缺 <strong>{total} 个</strong> SN 码。</InlineAlert>
            : <InlineAlert tone="ok">本次 ERP 同步的零件 SN 已全部补齐。</InlineAlert>}
        <DataTable label="缺 SN 批次清单" rows={[...missing, ...completed]} columns={columns}
            rowKey={(row) => row.lot_id} searchable={missing.length + completed.length > 5} />
        <LotSerialSupplementModal open={canSupplement && lotId != null} lotId={lotId}
            onClose={() => setLotId(null)} onSaved={afterSave} />
    </section>;
}

export default function ErpMissingSerialModal({ onClose, ...props }) {
    return <AnimatedModal open title="ERP 同步缺 SN 提醒" size="xl" onClose={onClose}>
        <ErpMissingSerialList {...props} />
    </AnimatedModal>;
}
