import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { CalendarCheck, ChevronLeft, ChevronRight, RefreshCw } from 'lucide-react';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';
import { mesRealtime } from '../../lib/realtimeChannels.js';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';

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
            {orders?.map(order => <Card key={order.id} title={<span className="mes-mono">{order.order_no}</span>}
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
        ? ['danger', '超载', 'var(--rd-red-50)'] : load >= 80 ? ['warning', '满载', 'var(--rd-amber-50)']
            : load == null ? ['neutral', '无可用工时', 'var(--rd-surface-2)'] : ['ok', '正常', 'var(--rd-green-50)'];
    const content = <>
        <Badge tone={tone}>{load == null ? '' : `${load}% · `}{label}</Badge>
        <span className="mes-mono" style={{ fontSize: 12 }}>{planned} / {available} h</span>
        {unknown > 0 && <small className="mes-muted">{unknown} 张工单未估算工时</small>}
    </>;
    const style = { display: 'grid', justifyItems: 'center', width: '100%', gap: 6, padding: '.75rem .5rem' };

    return <td style={{ padding: 0, minWidth: '9rem', background, borderRight: '1px solid var(--rd-line)' }}>
        {onOpen ? <button type="button" className="transition-shadow hover:shadow-[inset_0_0_0_2px_var(--rd-brand-ring)]" style={{ ...style, cursor: 'pointer' }}
            title="查看该时段排入的工单" onClick={onOpen}>{content}</button>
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
    const today = () => start ? setStart('') : resource.refresh();

    useWorkbenchCommands([
        data && { id: 'capacity:prev', group: '产能负荷', title: '上一周期', icon: ChevronLeft, shortcut: '[', run: () => setStart(data.nav_prev) },
        data && { id: 'capacity:next', group: '产能负荷', title: '下一周期', icon: ChevronRight, shortcut: ']', run: () => setStart(data.nav_next) },
        { id: 'capacity:today', group: '产能负荷', title: '回到今天', icon: CalendarCheck, shortcut: 't', run: today },
        { id: 'capacity:refresh', group: '产能负荷', title: '刷新产能负荷', icon: RefreshCw, shortcut: 'r', run: resource.refresh },
        ...Object.entries({ ...grains, ...axes }).map(([key, label]) => ({
            id: `capacity:${key}`, group: '产能负荷', title: `切换为「${label}」`, icon: CalendarCheck,
            hint: grain === key || axis === key ? '当前' : undefined, run: () => (key in grains ? setGrain(key) : setAxis(key)),
        })),
    ]);

    return <Card title="产能负荷">
        <div className="mes-form">
            <div className="ws-toolbar items-center">
                <div className="mes-button-row" role="group" aria-label="统计粒度">
                    {Object.entries(grains).map(([key, label]) => <button type="button" key={key} className="ws-chip" aria-pressed={grain === key}
                        onClick={() => setGrain(key)}>{label}</button>)}
                </div>
                <div className="mes-button-row" role="group" aria-label="负荷维度">
                    {Object.entries(axes).map(([key, label]) => <button type="button" key={key} className="ws-chip" aria-pressed={axis === key}
                        onClick={() => setAxis(key)}>{label}</button>)}
                </div>
                <div className="mes-button-row sm:ml-auto">
                    <Button variant="secondary" disabled={!data} title="上一周期（[）" onClick={() => setStart(data.nav_prev)}><ChevronLeft size={14} aria-hidden="true" />上一周期</Button>
                    <Button variant="secondary" title="今天（T）" onClick={today}>今天</Button>
                    <Button variant="secondary" disabled={!data} title="下一周期（]）" onClick={() => setStart(data.nav_next)}>下一周期<ChevronRight size={14} aria-hidden="true" /></Button>
                </div>
            </div>
            {resource.error && <InlineAlert tone="danger" title="负荷读取失败">{resource.error.message}</InlineAlert>}
            {resource.loading && !grid && <p>正在计算产能负荷…</p>}
            {grid && <>
                <div className="mes-button-row">
                    <strong className="mes-mono">{data.range_start} 至 {data.range_end}</strong>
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
                                <th scope="row" style={{ top: 'auto', left: 0, minWidth: '8rem' }}>{row.name}<br /><small className="mes-mono mes-muted">{row.code}</small></th>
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
