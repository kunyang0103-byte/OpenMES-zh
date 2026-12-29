import React, { useEffect, useState } from 'react';
import { Activity, ArrowLeft, ClipboardList, Maximize, Minimize, Moon, Pause, Play, RefreshCw, Sun, Upload, Users } from 'lucide-react';
import { motion } from 'motion/react';
import { Link } from 'react-router-dom';
import { AnimatedDrawer, AnimatedNumber, StaggerItem, StaggerList } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { appPath } from '../../lib/appPath.js';
import { useAuth } from '../../lib/auth.jsx';
import { useToast } from '../../components/ui/ToastProvider.jsx';
import { usePolledResource, useRealtimeNudge } from '../../lib/realtime.js';
import { mesRealtime } from '../../lib/realtimeChannels.js';
import JsonImportModal from './JsonImportModal.jsx';
import { ShiftHandoverTab } from './ShiftHandoverTab.jsx';
import StaffingDrawer from './StaffingDrawer.jsx';

const decimal = (number) => number.toFixed(2);
const percent = (number) => `${number.toFixed(1)}%`;
const clockFormat = new Intl.DateTimeFormat('zh-CN', { hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' });
const statusLabels = { running: '在产运行', idle: '空闲待料', stopped: '停线异常', attention: '运行异常' };
const boardStyle = `
    .mes-tv { --tv-bg:#edf3f7; --tv-panel:#fff; --tv-border:#cbd9e3; --tv-text:#122c42; --tv-muted:#465f71; --tv-accent:#087974; --tv-track:#dbe8ee; background:var(--tv-bg); color:var(--tv-text); font-variant-numeric:tabular-nums; min-height:100dvh; padding:clamp(1rem,2.4vw,2.6rem); }
    .mes-tv[data-theme=dark] { color-scheme:dark; --tv-bg:#070d18; --tv-panel:rgba(17,29,47,.72); --tv-border:rgba(148,197,230,.22); --tv-text:#eef8ff; --tv-muted:#a9c1d3; --tv-track:rgba(148,197,230,.12); --tv-accent:#5eead4;
        background:radial-gradient(60rem 30rem at 100% -10rem,rgba(20,184,166,.16),transparent 70%),radial-gradient(50rem 30rem at -10% 110%,rgba(99,102,241,.14),transparent 70%),var(--tv-bg); }
    .mes-tv .mes-overlay { color-scheme:light; color:var(--color-mes-ink); --tv-text:var(--rd-ink); --tv-muted:var(--rd-ink-2); }
    .mes-tv__header,.mes-tv__controls,.mes-tv__line-head,.mes-tv__details { display:flex; align-items:center; flex-wrap:wrap; gap:.65rem 1rem; }
    .mes-tv__header,.mes-tv__line-head { justify-content:space-between; }
    .mes-tv__title { display:flex; align-items:center; gap:.75rem; font-size:clamp(1.65rem,3vw,3.1rem); font-weight:760; letter-spacing:-.03em; }
    .mes-tv[data-theme=dark] .mes-tv__title { color:#f8fafc; }
    .mes-tv__brand { min-width: 0; width: 1.15em; height: 1.15em; object-fit: contain; flex: none; border-radius:.25em; }
    .mes-tv__live { color:var(--tv-accent); }
    .mes-tv__clock { font-size:clamp(1.5rem,2.4vw,3rem); line-height:1.2; font-weight:750; }
    .mes-tv__controls { align-items:flex-end; padding:.85rem; background:var(--tv-panel); border:1px solid var(--tv-border); border-radius:.65rem; }
    .mes-tv .mes-field label,.mes-tv .mes-select > svg { color:var(--tv-muted); }
    .mes-tv .mes-select select { color:var(--tv-text); }
    .mes-tv__controls option { background:var(--tv-bg); color:var(--tv-text); }
    .mes-tv .mes-tv__controls .mes-button,.mes-tv .mes-tv__controls .mes-input,.mes-tv__header .mes-button { color:var(--tv-text); background:var(--tv-panel); border:1px solid var(--tv-border); }
    .mes-tv .mes-tv__controls .mes-input::placeholder { color:var(--tv-muted); opacity:1; }
    .mes-tv :is(.mes-tv__controls,.mes-tv__header) .mes-button:hover { border-color:var(--tv-accent); }
    .mes-tv > .mes-empty { background:var(--tv-panel); color:var(--tv-text); border-radius:.65rem; }
    .mes-tv > .mes-empty p { color:var(--tv-muted); }
    .mes-tv > .mes-empty .mes-empty__icon { background:var(--tv-track); color:var(--tv-accent); }
    .mes-tv__controls > .mes-field { flex:1 1 10rem; max-width:18rem; }
    .mes-tv__controls > .mes-button { white-space:nowrap; }
    @media (min-width:1280px) {
        .mes-tv__controls { gap:.5rem; padding:.65rem; }
        .mes-tv__controls > .mes-field { flex-basis:8rem; }
        .mes-tv__controls > .mes-field:first-child { min-width:9.5rem; }
        .mes-tv__controls > .mes-button { padding-inline:.55rem; font-size:.875rem; gap:.3rem; }
    }
    .mes-tv__meta { color:var(--tv-muted); }
    .mes-tv__kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,9.2rem),1fr)); gap:.65rem; }
    .mes-tv__tile,.mes-tv__line { background:var(--tv-panel); border:1px solid var(--tv-border); border-radius:.65rem; padding:clamp(.8rem,1.5vw,1.35rem); height:100%; }
    .mes-tv__tile { position:relative; overflow:hidden; border-top:2px solid var(--tv-accent); }
    .mes-tv__tile[data-alert=true] { --tv-accent:#b91c1c; --tv-muted:#991b1b; border-color:#ef4444; background:#fef2f2; }
    .mes-tv[data-theme=dark] .mes-tv__tile[data-alert=true] { --tv-accent:#fecaca; --tv-muted:#fff1f2; border-color:#fb7185; background:#761a2a; }
    .mes-tv__tile p { color:var(--tv-muted); font-weight:620; }
    .mes-tv__tile strong { display:block; color:var(--tv-accent); font-size:clamp(1.5rem,2.5vw,3.2rem); font-weight:800; letter-spacing:-.03em; line-height:1.25; margin-top:.3rem; }
    .mes-tv__grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(100%,24rem),1fr)); gap:1rem; }
    .mes-tv__line, .mes-tv__rank, .mes-tv__step { display: grid; grid-template-columns: minmax(0, 1fr); min-width: 0; overflow-wrap: anywhere; }
    .mes-tv__line { align-content:start; gap:.85rem; position:relative; overflow:hidden; --tv-state:#8296a7; }
    .mes-tv__line h2 { font-size:clamp(1.25rem,2vw,2.3rem); font-weight:740; }
    .mes-tv__state { display:inline-flex; align-items:center; gap:.55rem; white-space:nowrap; font-weight:670; }
    .mes-tv__state i { display:block; width:.65rem; height:.65rem; border-radius:50%; background:#8296a7; }
    .mes-tv__state[data-state=running] i { background:#22c985; }
    .mes-tv__state[data-state=stopped] i { background:#f15964; }
    .mes-tv__state[data-state=attention] i { background:#e6a637; }
    @keyframes mes-tv-beacon { 0%,100% { box-shadow:0 0 0 0 #22c98500; } 35% { box-shadow:0 0 0 .35rem #22c98545; } }
    .mes-tv__work { display:flex; flex-wrap:wrap; align-items:center; gap:.4rem; }
    .mes-tv__chip { min-width: 0; padding:.15rem .5rem; border:1px solid var(--tv-border); border-radius:.3rem; background:var(--tv-track); }
    .mes-tv__progress { height:.6rem; background:var(--tv-track); border-radius:1rem; overflow:hidden; }
    .mes-tv__progress div { height:100%; background:linear-gradient(90deg,#14b8a6,var(--tv-accent)); border-radius:inherit; transform-origin:left; }
    .mes-tv__rank { gap:.65rem; border-top:1px solid var(--tv-border); padding-top:.75rem; }
    .mes-tv__controls, .mes-tv__tile, .mes-tv__line { border-radius:1rem; }
    .mes-tv[data-theme=dark] :is(.mes-tv__controls,.mes-tv__tile,.mes-tv__line) { backdrop-filter:blur(12px); }
    .mes-tv[data-theme=dark] .mes-tv__tile { border-top-width:1px; box-shadow:inset 0 1px 0 rgba(255,255,255,.04); }
    .mes-tv[data-theme=dark] .mes-tv__tile::before { content:""; position:absolute; inset:0 0 auto; height:2px; background:linear-gradient(90deg,transparent,var(--tv-accent),transparent); }
    .mes-tv[data-theme=dark] .mes-tv__tile::after { content:""; position:absolute; right:-2rem; top:-2rem; width:6rem; height:6rem; border-radius:50%; background:radial-gradient(circle,color-mix(in srgb,var(--tv-accent) 22%,transparent),transparent 70%); }
    .mes-tv[data-theme=dark] .mes-tv__tile strong { text-shadow:0 0 24px color-mix(in srgb,var(--tv-accent) 40%,transparent); }
    .mes-tv[data-theme=dark] .mes-tv__line { box-shadow:0 30px 60px -40px rgba(0,0,0,.6); }
    .mes-tv__line[data-state=running] { --tv-state:#22c985; }
    .mes-tv__line[data-state=stopped] { --tv-state:#f15964; }
    .mes-tv__line[data-state=attention] { --tv-state:#e6a637; }
    .mes-tv__line::before { content:""; position:absolute; inset:0 0 auto; height:3px; background:var(--tv-state); }
    .mes-tv[data-theme=dark] .mes-tv__line::before { box-shadow:0 0 18px var(--tv-state); }
    .mes-tv[data-theme=dark] .mes-tv__line::after { content:""; position:absolute; inset:0; background:radial-gradient(30rem 10rem at 100% 0,color-mix(in srgb,var(--tv-state) 14%,transparent),transparent 70%); pointer-events:none; }
    .mes-tv__state { padding:.3rem .75rem; border-radius:999px; background:color-mix(in srgb,var(--tv-state,#8296a7) 16%,transparent); }
    @media (prefers-reduced-motion:no-preference) {
        .mes-tv[data-theme=dark] .mes-tv__state[data-state=running] i { animation:mes-tv-beacon 2.5s infinite; }
        .mes-tv__line[data-state=stopped] .mes-tv__state { animation:mes-tv-alarm 1.8s ease-in-out infinite; }
    }
    @keyframes mes-tv-alarm { 50% { background:color-mix(in srgb,#f15964 34%,transparent); } }
    .mes-tv__chip { font-family:var(--rd-mono); font-size:.9em; border-radius:.5rem; }
    .mes-tv[data-theme=dark] .mes-tv__progress div { box-shadow:0 0 14px color-mix(in srgb,var(--tv-accent) 60%,transparent); }
    .mes-tv__rank h3 { font-weight:720; }
    .mes-tv__step { gap:.25rem; }
    .mes-tv__step .mes-tv__progress { height:.28rem; }
    :root:fullscreen .mes-tv,.mes-tv[data-fullscreen=true] { padding:clamp(.75rem,1.4vw,1.6rem); gap:.85rem; }
    .mes-tv[data-fullscreen=true] .mes-tv__header .mes-button { min-height:44px; padding-inline:.65rem; }
`;

function WallClock() {
    const [now, setNow] = useState(() => new Date());
    useEffect(() => {
        const timer = setInterval(() => setNow(new Date()), 1000);
        return () => clearInterval(timer);
    }, []);
    const time = clockFormat.format(now);
    return <time className="mes-tv__clock" dateTime={now.toISOString()} aria-label={`当前时间 ${time}`}>{time}</time>;
}

function Progress({ value, max, label }) {
    const limit = Math.max(1, max);
    const portion = max > 0 ? Math.min(value, max) : 0;
    return <div className="mes-tv__progress" role="progressbar" aria-label={label} aria-valuenow={portion} aria-valuemax={limit}>
        <motion.div initial={false} animate={{ scaleX: portion / limit }} transition={{ duration: 0.3 }} />
    </div>;
}

function BoardKpis({ lines }) {
    const sum = (key) => lines.reduce((total, line) => total + Number(line[key] ?? 0), 0);
    const evaluated = sum('evaluated_units');
    const holds = sum('open_holds');
    const exceptions = sum('ng_or_held_count');
    const running = lines.filter((line) => line.status === 'running' || (line.status === 'attention'
        && (line.active_stations_count > 0 || line.active_work_orders?.some((order) => order.status === 'IN_PROGRESS')))).length;
    const tiles = [
        ['在产产线', <AnimatedNumber value={running} />],
        ['实到 / 应到人数', <><AnimatedNumber value={sum('actual_headcount')} /> / <AnimatedNumber value={sum('planned_headcount')} /></>],
        ['当日合格产量', <AnimatedNumber value={sum('good_output_today')} />],
        ['在制 WIP', <AnimatedNumber value={sum('wip_units_count')} />],
        ['一次合格率 FPY', evaluated ? <AnimatedNumber value={100 * sum('first_pass_units') / evaluated} format={percent} /> : '—'],
        ['当前冻结/异常', <><AnimatedNumber value={holds} /> / <AnimatedNumber value={exceptions} /></>, holds + exceptions > 0],
        ['折算班组人时', <AnimatedNumber value={sum('crew_adjusted_man_hours')} format={decimal} />],
    ];
    return <StaggerList className="mes-tv__kpis" stagger={0.012}>
        {tiles.map(([label, value, alert]) => <StaggerItem key={label}>
            <section className="mes-tv__tile" data-alert={alert}><p>{label}</p><strong>{value}</strong></section>
        </StaggerItem>)}
    </StaggerList>;
}

function LineCard({ row }) {
    const { line, shift, bottlenecks = [], active_work_orders: orders = [] } = row;
    const status = row.status ?? row.state;
    const output = Number(row.good_output_today ?? 0);
    const target = Number(row.planned_output ?? 0);
    const stepUnits = (step) => Number(step.waiting_units ?? 0) + Number(step.open_units ?? 0);
    const minutes = (step) => Number.isFinite(Number(step.longest_elapsed_seconds)) ? Math.floor(Number(step.longest_elapsed_seconds) / 60) : 0;
    const max = Math.max(1, ...bottlenecks.map(stepUnits));
    return <article className="mes-tv__line" data-state={status}>
        <header className="mes-tv__line-head">
            <div><p className="mes-tv__meta">{line.code}{shift?.name && ` · ${shift.name}`}</p><h2>{line.name}</h2></div>
            <span className="mes-tv__state" data-state={status}><i aria-hidden="true" />{statusLabels[status] ?? '状态未知'}</span>
        </header>
        <div className="mes-tv__work"><span className="mes-tv__meta">在制工单</span>{orders.length ? orders.map((order) => (
            <span key={order.id} className="mes-tv__chip">{order.order_no}</span>
        )) : '—'}
            {Number(row.open_shortages_count ?? 0) > 0 && <Badge tone="warning">欠料在制 {row.open_shortages_units} 台（{row.open_shortages_count} 项）</Badge>}
        </div>
        <div>
            <div className="mes-tv__details"><strong>{output} / {target}</strong><span className="mes-tv__meta">合格 / 计划产量</span></div>
            <Progress value={output} max={target} label={`${line.name} 产量进度`} />
        </div>
        <div className="mes-tv__details">
            <strong>实到 {row.actual_headcount ?? 0} / 应到 {row.planned_headcount ?? 0} 人 · 工时系数 ×{Number(row.crew_multiplier ?? 1).toFixed(3)}</strong>
            <span>在用工位 {row.active_stations_count ?? 0} / {row.total_stations_count ?? 0}</span>
        </div>
        <p className="mes-tv__meta">记录工时 {decimal(Number(row.recorded_man_hours ?? 0))} h → 班组人时 {decimal(Number(row.crew_adjusted_man_hours ?? 0))} h</p>
        <section className="mes-tv__rank">
            <h3>主要卡点工序排行</h3>
            {bottlenecks.length ? bottlenecks.map((step) => <div className="mes-tv__step" key={`${step.work_order_id}:${step.step_no}`}>
                <div className="mes-tv__line-head"><strong>{step.name ?? `工序 ${step.step_no}`}</strong><span className="mes-tv__meta">等待 {step.waiting_units} · 在做 {step.open_units} · 冻结 {step.held_units} · 最长 {minutes(step)} 分</span></div>
                <Progress value={stepUnits(step)} max={max} label={`${step.name ?? step.step_no}卡点数量`} />
            </div>) : <p className="mes-tv__meta">暂无卡点</p>}
        </section>
    </article>;
}

function StaffingWithFeedback({ refresh, ...props }) {
    const { toast } = useToast();
    return <StaffingDrawer {...props} onSaved={() => {
        toast('班组出勤已保存。', { tone: 'ok' });
        refresh();
    }} />;
}

export default function WallboardPage() {
    const { user, role, can } = useAuth();
    return <Wallboard key={`${user?.tenant_id}:${user?.id}`} user={user} role={role} can={can} />;
}

function Wallboard({ user, role, can }) {
    const canHandover = role === 'admin' || role === 'supervisor' || can('execution.supervise');
    const [theme, setTheme] = useState('dark');
    const [fullscreen, setFullscreen] = useState(false);
    const [fullscreenError, setFullscreenError] = useState('');
    const [paused, setPaused] = useState(false);
    const [date, setDate] = useState('');
    const [shift, setShift] = useState('');
    const [lineId, setLineId] = useState('');
    const [modal, setModal] = useState(null);
    const filters = new URLSearchParams();
    if (date) filters.set('business_date', date);
    if (shift) filters.set('shift', shift);
    if (lineId) filters.set('line_id', lineId);
    const filtering = Boolean(shift || lineId);
    const polling = { intervalMs: paused ? 0 : 15000, refreshOnVisible: !paused };
    const catalogPath = `${MES_API}/wallboard${date ? `?business_date=${date}` : ''}`;
    const catalog = usePolledResource(async ({ signal }) => (await api(catalogPath, { signal, cache: 'no-store' })).data,
        { deps: [user?.id, user?.tenant_id, date], enabled: Boolean(user?.id), ...(filtering ? { intervalMs: 0, refreshOnVisible: false } : polling) });
    const filtered = usePolledResource(async ({ signal }) => (await api(`${MES_API}/wallboard?${filters}`, { signal, cache: 'no-store' })).data,
        { deps: [user?.id, user?.tenant_id, date, shift, lineId], enabled: Boolean(user?.id && (shift || lineId)), ...polling });
    const snapshot = filtering ? filtered : catalog;
    useRealtimeNudge(mesRealtime(user, 'wallboard'), snapshot.nudge, { enabled: Boolean(user?.id) && !paused });
    function refresh() {
        catalog.refresh();
        if (filtering) filtered.refresh();
    }
    const unscheduled = lineId && shift && (snapshot.data?.lines.length === 0 || snapshot.error?.status === 404);
    const listings = catalog.data?.lines ?? [];
    const shiftNames = [...new Set([
        ...(catalog.data?.available_shifts ?? ['白班', '夜班']),
        ...listings.map((row) => row.shift?.name).filter(Boolean),
    ])];
    const businessDate = date || snapshot.data?.business_date || catalog.data?.business_date || '';
    const lineOptions = listings.map(({ line, shift: lineShift }) => ({ ...line, shift: lineShift }));

    useEffect(() => {
        const sync = () => setFullscreen(document.fullscreenElement === document.documentElement);
        document.addEventListener('fullscreenchange', sync);
        sync();
        return () => document.removeEventListener('fullscreenchange', sync);
    }, []);

    async function toggleFullscreen() {
        setFullscreenError('');
        try {
            if (fullscreen) await document.exitFullscreen();
            else await document.documentElement.requestFullscreen();
        } catch {
            setFullscreenError('当前浏览器无法切换全屏，请检查浏览器设置。');
        }
    }

    const pollingButton = <Button variant="secondary" onClick={() => setPaused((current) => !current)}>
        {paused ? <Play size={16} /> : <Pause size={16} />}{paused ? '恢复' : '暂停'}{!fullscreen && '轮询'}
    </Button>;
    const fullscreenButton = <Button variant="secondary" aria-pressed={fullscreen} onClick={toggleFullscreen}>
        {fullscreen ? <Minimize size={16} /> : <Maximize size={16} />}{fullscreen ? '退出全屏' : '进入全屏'}
    </Button>;

    return <main className="mes-tv mes-stack" data-theme={theme} data-fullscreen={fullscreen}>
        <style>{boardStyle}</style>
        <header className="mes-tv__header">
            <h1 className="mes-tv__title"><img src={appPath('/logo_open_mes_mark.png')} alt="AxisOne Skip" className="mes-tv__brand" />生产电视大屏</h1>
            <div className="mes-tv__details">
                <span className="mes-tv__live"><Activity size={16} aria-hidden="true" className="inline" /> {paused ? '轮询已暂停' : '实时轮询 · 15s'}</span>
                <span className="mes-tv__meta">更新 <time dateTime={snapshot.data?.as_of}>{snapshot.data?.as_of ? new Date(snapshot.data.as_of).toLocaleTimeString('zh-CN', { hour12: false }) : '—'}</time></span>
                <WallClock />
                {fullscreen ? <>{pollingButton}{fullscreenButton}</>
                    : <Link to="/" className="mes-button mes-button--secondary"><ArrowLeft size={16} />返回工作台</Link>}
            </div>
        </header>
        {!fullscreen && <div className="mes-tv__controls">
            <Input label="生产日期" type="date" value={businessDate} onChange={(event) => setDate(event.target.value)} />
            <Select label="班次" value={shift} onChange={(event) => setShift(event.target.value)}>
                <option value="">当前 / 全部班次</option>
                {shiftNames.map((name) => <option key={name} value={name}>{name}</option>)}
            </Select>
            <Select label="产线" value={lineId} onChange={(event) => setLineId(event.target.value)}>
                <option value="">全部产线</option>{lineOptions.map(({ id, name }) => <option key={id} value={id}>{name}</option>)}
            </Select>
            {pollingButton}
            <Button variant="secondary" onClick={refresh}><RefreshCw size={16} />手动刷新</Button>
            <Button variant="secondary" aria-pressed={theme === 'dark'} onClick={() => setTheme(theme === 'dark' ? 'light' : 'dark')}>
                {theme === 'dark' ? <Moon size={16} /> : <Sun size={16} />}{theme === 'dark' ? '深色 TV 大屏' : '亮色办公'}
            </Button>
            {fullscreenButton}
            {canHandover && <Button variant="secondary" onClick={() => setModal('handovers')}><ClipboardList size={16} />交接班记录</Button>}
            {can('execution.supervise') && <>
                <Button variant="secondary" disabled={!lineOptions.length || !businessDate} onClick={() => setModal('staffing')}
                    title={!lineOptions.length ? '暂无可填报的产线，请核对产线配置。' : !businessDate ? '请先选择生产日期。' : undefined}>
                    <Users size={16} />班组出勤填报
                </Button>
                <Button variant="secondary" onClick={() => setModal('import')}><Upload size={16} />导入 JSON 模板</Button>
            </>}
        </div>}
        {fullscreenError && <InlineAlert tone="warning">{fullscreenError}</InlineAlert>}
        {unscheduled ? <InlineAlert tone="info" actions={<Button variant="secondary" onClick={() => setShift('')}>查看全部班次</Button>}>
            所选产线在该生产日期未安排“{shift}”，请切换班次或日期。
        </InlineAlert> : snapshot.error && <InlineAlert tone="danger">{snapshot.error.message}</InlineAlert>}
        {snapshot.loading && !snapshot.data && <p role="status">正在读取产线数据…</p>}
        {snapshot.data && !unscheduled && <>
            <BoardKpis lines={snapshot.data.lines} />
            {snapshot.data.lines.length ? <StaggerList className="mes-tv__grid" stagger={0}>
                {snapshot.data.lines.map((row, index) => <StaggerItem key={row.line.id} delay={Math.min(index * 0.03, 0.18)}>
                    <LineCard row={row} />
                </StaggerItem>)}
            </StaggerList> : <EmptyState title="当前筛选无产线" />}
        </>}
        {canHandover && <AnimatedDrawer open={modal === 'handovers'} title="班组交接班" size="lg" onClose={() => setModal(null)}>
            <ShiftHandoverTab />
        </AnimatedDrawer>}
        {modal === 'staffing' && <StaffingWithFeedback open lines={lineOptions} businessDate={businessDate} lineId={lineId} shift={shift} onClose={() => setModal(null)} refresh={refresh} />}
        {modal === 'import' && <JsonImportModal open filters={filters} businessDate={businessDate} onClose={() => setModal(null)} onImported={refresh} />}
    </main>;
}
