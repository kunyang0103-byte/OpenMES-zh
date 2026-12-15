import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { mesRealtime } from '../../lib/realtimeChannels.js';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';

const axes = { line: '产线负荷', workstation: '工位负荷' };
const grains = { day: '按日', week: '按周' };
const statuses = {
    PENDING: '待接单', ACCEPTED: '待投产', IN_PROGRESS: '在制', BLOCKED: '阻塞', PAUSED: '暂停', CHANGE_HOLD: '变更冻结',
};

function CellOrders({ selection: { line, bucket }, user, onClose }) {
    const query = new URLSearchParams({ line_id: line.id, start: bucket.start, end: bucket.end });
    const resource = usePolledResource(({ signal }) => api(`${MES_API}/planning/capacity/cell-orders?${query}`, { signal }),
        { deps: [line.id, bucket.start, bucket.end], realtime: mesRealtime(user, 'orders') });
    const orders = resource.data?.data?.orders;

    return <AnimatedModal open title={`${line.name} · ${bucket.label} · 负荷明细`} onClose={onClose}>
        <div className="mes-form">
            <p className="mes-muted">{bucket.start} 至 {bucket.end}</p>
            {resource.error && <InlineAlert tone="danger" title="工单读取失败">{resource.error.message}</InlineAlert>}
            {resource.loading && !orders && <p>正在读取工单…</p>}
            {orders?.length === 0 && <p>该时段没有排入工单。</p>}
            {orders?.map(order => <Card key={order.id} title={order.order_no}
                actions={<Link to={`/orders/${order.id}`} className="mes-button mes-button--secondary">查看流转卡</Link>}>
                <p>{order.product_name || '未指定产品'} · {Number(order.planned_qty)} 台 · {statuses[order.status] || '待确认'}</p>
                <p>{order.planned_start_at?.slice(0, 16).replace('T', ' ') || order.due_date || '未排定'}
                    {order.planned_end_at && ` 至 ${order.planned_end_at.slice(0, 16).replace('T', ' ')}`}</p>
                <strong>本时段已排 {order.hours} h</strong> {order.unestimated && <Badge tone="warning">含未估算工时</Badge>}
            </Card>)}
        </div>
    </AnimatedModal>;
}

function LoadCell({ cell, onOpen }) {
    const { planned_h: planned, available_h: available, load_pct: load, unestimated_count: unknown } = cell;
    const [tone, label, background] = load > 100 || (load == null && planned > 0)
        ? ['danger', '超载', '#fff1f2'] : load >= 80 ? ['warning', '满载', '#fffbeb']
            : load == null ? ['neutral', '无可用工时', '#f8fafc'] : ['ok', '正常', '#f0fdf4'];
    const content = <>
        <Badge tone={tone}>{load == null ? '' : `${load}% · `}{label}</Badge>
        <span>{planned} / {available} h</span>
        {unknown > 0 && <small className="mes-muted">{unknown} 张工单未估算工时</small>}
    </>;
    const style = { display: 'grid', justifyItems: 'center', width: '100%', gap: 6, padding: '.75rem .5rem' };

    return <td style={{ padding: 0, minWidth: '9rem', background, borderRight: '1px solid #e2e8f0' }}>
        {onOpen ? <button type="button" style={{ ...style, cursor: 'pointer' }} onClick={onOpen}>{content}</button>
            : <div style={style}>{content}</div>}
    </td>;
}

function CapacityGrid({ user }) {
    const [axis, setAxis] = useState('line');
    const [grain, setGrain] = useState('day');
    const [start, setStart] = useState('');
    const [selection, setSelection] = useState(null);
    const query = new URLSearchParams({ axis, granularity: grain, ...(start && { start_date: start }) });
    const resource = usePolledResource(({ signal }) => api(`${MES_API}/planning/capacity?${query}`, { signal }), {
        deps: [axis, grain, start], realtime: mesRealtime(user, 'orders'),
    });
    const data = resource.data?.data;
    const grid = data?.grid;

    return <Card title="产能负荷">
        <div className="mes-form">
            <div className="mes-button-row">
                {Object.entries(grains).map(([key, label]) => <Button key={key} aria-pressed={grain === key}
                    variant={grain === key ? 'primary' : 'secondary'} onClick={() => setGrain(key)}>{label}</Button>)}
                {Object.entries(axes).map(([key, label]) => <Button key={key} aria-pressed={axis === key}
                    variant={axis === key ? 'primary' : 'secondary'} onClick={() => setAxis(key)}>{label}</Button>)}
                <Button variant="secondary" disabled={!data} onClick={() => setStart(data.nav_prev)}>上一周期</Button>
                <Button variant="secondary" onClick={() => start ? setStart('') : resource.refresh()}>今天</Button>
                <Button variant="secondary" disabled={!data} onClick={() => setStart(data.nav_next)}>下一周期</Button>
            </div>
            {resource.error && <InlineAlert tone="danger" title="负荷读取失败">{resource.error.message}</InlineAlert>}
            {resource.loading && !grid && <p>正在计算产能负荷…</p>}
            {grid && <>
                <div className="mes-button-row">
                    <strong>{data.range_start} 至 {data.range_end}</strong>
                    <Badge tone="ok">正常 · 低于 80%</Badge>
                    <Badge tone="warning">满载 · 80% 至 100%</Badge>
                    <Badge tone="danger">超载 · 超过 100%</Badge>
                </div>
                <p className="mes-muted">已排 / 可用工时（小时） · {axis === 'line' ? '点击单元格查看工单明细' : '工位负荷按已提交的工序排程统计'}</p>
                {!grid.resources.length ? <p>暂无可用{axis === 'line' ? '产线' : '工位'}，请检查资源配置和产线权限。</p>
                    : <div className="mes-table mes-table__scroll">
                        <table aria-label={axes[axis]}>
                            <thead><tr><th scope="col" style={{ left: 0, zIndex: 2 }}>{axes[axis]}</th>
                                {grid.buckets.map(bucket => <th scope="col" key={bucket.key} style={{ textAlign: 'center' }}>{bucket.label}</th>)}
                            </tr></thead>
                            <tbody>{grid.resources.map(row => <tr key={row.id}>
                                <th scope="row" style={{ top: 'auto', left: 0, minWidth: '8rem' }}>{row.name}<br /><small>{row.code}</small></th>
                                {grid.buckets.map(bucket => <LoadCell key={bucket.key} cell={row.cells[bucket.key]}
                                    onOpen={axis === 'line' ? () => setSelection({ line: row, bucket }) : null} />)}
                            </tr>)}</tbody>
                        </table>
                    </div>}
            </>}
        </div>
        {selection && <CellOrders selection={selection} user={user} onClose={() => setSelection(null)} />}
    </Card>;
}

export default function CapacityLoadTab() {
    const { user } = useAuth();
    return <CapacityGrid key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}`} user={user} />;
}
