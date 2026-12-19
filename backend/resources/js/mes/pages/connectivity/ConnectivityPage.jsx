import React, { useId, useState } from 'react';
import {
    Activity, Ban, Cable, Eye, FileSearch, Gauge, KeyRound, Pencil, Plus, Power, RefreshCw, RotateCcw, Router, Settings2,
    Trash2, Zap,
} from 'lucide-react';
import {
    AnimatedDrawer, AnimatedModal, AnimatedProgressBar, StaggerItem, StaggerList,
} from '../../components/MotionPrimitives.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';

const protocols = { mqtt: 'MQTT', modbus: 'Modbus', opcua: 'OPC UA' };
const connectionStates = { connected: '已连接', disconnected: '离线', connecting: '连接中', error: '连接异常' };
const states = { RUNNING: '运行中', IDLE: '空闲', STOPPED: '停机', FAULT: '故障', SETUP: '调机', WAITING: '等待', CLEANING: '清洁', MAINTENANCE: '维护' };
const actions = {
    update_batch_step: '更新批次工序', update_work_order_qty: '更新工单数量', count_step: '工位工序计数', create_issue: '创建异常',
    update_line_status: '更新产线状态', set_work_order_status: '设置工单状态', log_event: '记录事件', webhook_forward: '转发至回调地址',
};
const signals = { state: '设备状态', good_count: '合格数', reject_count: '不合格数', cycle_complete: '周期完成', telemetry: '遥测', alarm: '报警' };
const modes = { cumulative: '累计值', increment: '增量', pulse: '脉冲' };
const kinds = { good: '合格数', reject: '不合格数', total: '总数' };
const readings = {
    configured: '配置完成', unconfigured: '未配置', baseline: '已建基线', rebaseline: '重置基线', reset_required: '需要重置',
    applied: '已计入', partial: '部分计入', blocked: '计入受阻', unassigned: '未分配', quality_unknown: '质量待确认',
    unchanged: '无变化', invalid_value: '读数无效', source_changed: '来源已变更', future_reading: '时间超前', out_of_order: '顺序异常',
    timestamp_required: '缺少时间', event_id_required: '缺少事件编号', invalid_pulse: '脉冲无效', reconciled: '已补记', dismissed: '已忽略', legacy_enabled: '旧版计数',
};
const choices = (map) => Object.entries(map).map(([value, label]) => ({ value, label }));
const options = (items, hint) => [{ value: '', label: hint }, ...items.map((row) => ({ value: row.id, label: row.name ?? row.label }))];
const time = (value) => value ? new Date(value).toLocaleString('zh-CN', { hour12: false }) : '—';
function heartbeatAge(seconds) {
    if (seconds == null) return '暂无心跳';
    const age = Math.max(0, Math.floor(seconds));
    if (age < 60) return `${age} 秒前`;
    if (age < 3600) return `${Math.floor(age / 60)} 分钟前`;
    if (age < 86400) return `${Math.floor(age / 3600)} 小时前`;
    return `${Math.floor(age / 86400)} 天前`;
}

const buttons = 'flex flex-wrap items-center gap-2';
const grid = 'grid gap-3 sm:grid-cols-2';
const actionsColumn = (render) => ({ key: 'actions', label: '操作', sortable: false, render: (row) => <div className={buttons}>{render(row)}</div> });

function failure(error) {
    const message = Object.values(error.details?.errors ?? {}).flat()[0] ?? error.message;
    return /\p{Script=Han}/u.test(message) ? message : '操作失败，请检查输入并重试。';
}

function LoadError({ resource }) {
    return resource.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={resource.refresh}>重试</Button>}>
        {failure(resource.error)}
    </InlineAlert>;
}

function Editor({ title, onClose, onSave, children, submit = '保存', danger = false, disabled = false }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    async function save(event) {
        event.preventDefault();
        if (busy || disabled) return;
        setBusy(true);
        setError('');
        try {
            const form = event.currentTarget;
            const data = Object.fromEntries(new FormData(form));
            form.querySelectorAll('input[type="checkbox"]').forEach((input) => { data[input.name] = input.checked; });
            await onSave(data);
            onClose();
        } catch (err) {
            setError(failure(err));
        } finally {
            setBusy(false);
        }
    }
    return <AnimatedModal title={title} open busy={busy} onClose={() => !busy && onClose()}>
        <form className="mes-stack" onSubmit={save}>
            {children}
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="flex justify-end gap-2">
                <Button variant="secondary" onClick={onClose} disabled={busy}>取消</Button>
                <Button type="submit" variant={danger ? 'danger' : 'primary'} disabled={busy || disabled}>{busy ? '提交中…' : submit}</Button>
            </div>
        </form>
    </AnimatedModal>;
}

function Check({ name, label, value }) {
    return <label className={buttons}><input name={name} type="checkbox" defaultChecked={value} />{label}</label>;
}

function Secret({ name, label, stored }) {
    return <div className="mes-stack">
        {name === 'client_key' ? <label className="mes-field">{label}
            <textarea className="mes-input" autoComplete="off" spellCheck={false} rows={3} name={name} placeholder={stored ? '留空保持现有密文' : '粘贴私钥内容'} />
        </label> : <Input type="password" name={name} label={label} autoComplete="new-password" placeholder={stored ? '留空保持现有密文' : '尚未设置'} />}
        {stored && <Check name={`clear_${name}`} label={`清除已保存的${label}`} />}
    </div>;
}

function Certificate({ name, label, stored }) {
    const [clear, setClear] = useState(false);
    return <div className="mes-stack">
        <label className="mes-field">{label}
            <textarea className="mes-input" rows={3} spellCheck={false} name={name} maxLength={32768} disabled={clear}
                placeholder={stored ? '已保存，留空保留现有证书' : '可粘贴证书内容'} />
        </label>
        {stored && <label className={buttons}><input name={`clear_${name}`} type="checkbox" checked={clear}
            onChange={(event) => setClear(event.target.checked)} />清除已保存的{label}</label>}
    </div>;
}

function ConnectionEditor({ row, settings, onClose, refresh }) {
    const [protocol, setProtocol] = useState(row.protocol ?? 'mqtt');
    const config = row[protocol] ?? {};
    const number = (name, label, initial) => <Input type="number" name={name} label={label} required defaultValue={config[name] ?? initial}
        {...(['broker_port', 'port'].includes(name) ? { min: 1, max: 32767, hint: '端口范围为 1 至 32767' } : {})} />;
    const select = (name, label, map) => <Select name={name} label={label} options={choices(map)} defaultValue={config[name]} />;
    async function save({ name, description, line_id, is_active, ...values }) {
        if (!values.ca_cert) delete values.ca_cert;
        if (!values.client_cert) delete values.client_cert;
        const body = { name, description, line_id: line_id || null, protocol, is_active, [protocol]: values };
        if (row.id) await api(`${MES_API}/connectivity/connections/${row.id}`, { method: 'PATCH', body });
        else await api(`${MES_API}/connectivity/connections`, { method: 'POST', body });
        refresh();
    }
    return <Editor title={row.id ? '编辑设备连接' : '新增设备连接'} onSave={save} onClose={onClose}>
        <div className={grid}>
            <Input name="name" label="连接名称" required defaultValue={row.name} maxLength={100} />
            <Select label="通信协议" value={protocol} onChange={(e) => setProtocol(e.target.value)} disabled={!!row.id} options={choices(protocols)} />
            <Select name="line_id" label="所属产线" options={options(settings.lines, '不限产线')} defaultValue={row.line_id ?? ''} />
            <Input name="description" label="说明" defaultValue={row.description} />
        </div>
        <div key={protocol} className={grid}>
            {protocol === 'mqtt' && <>
                <Input label="消息服务器地址" name="broker_host" required defaultValue={config.broker_host} />
                {number('broker_port', '端口', 1883)}
                <Input label="客户端标识" name="client_id" defaultValue={config.client_id} />
                {number('qos_default', '服务质量等级', 0)}
                {number('keep_alive_seconds', '心跳间隔（秒）', 60)}
                {number('connect_timeout', '连接超时（秒）', 10)}
                {number('reconnect_delay_seconds', '重连延迟（秒）', 5)}
                <Certificate name="ca_cert" label="根证书" stored={row.has_ca_cert} />
                <Check label="使用 TLS" name="use_tls" value={config.use_tls} />
                <Check label="清理会话" name="clean_session" value={config.clean_session ?? true} />
            </>}
            {protocol === 'modbus' && <>
                <Input label="设备地址" name="host" required defaultValue={config.host} />
                {number('port', '端口', 502)}
                {number('unit_id', '从站编号', 1)}
                {number('poll_interval_ms', '轮询间隔（毫秒）', 1000)}
                {number('timeout_seconds', '超时（秒）', 3)}
                {number('max_registers_per_read', '每次读取寄存器上限', 120)}
                {select('byte_order', '字节序', { big: '大端', little: '小端' })}
                {select('word_order', '字序', { big: '大端', little: '小端' })}
            </>}
            {protocol === 'opcua' && <>
                <Input label="服务端点" name="endpoint_url" placeholder="opc.tcp://设备地址:4840" required defaultValue={config.endpoint_url} />
                {number('publishing_interval_ms', '发布间隔（毫秒）', 1000)}
                {select('security_policy', '安全策略', { None: '无', Basic256Sha256: 'Basic256Sha256' })}
                {select('security_mode', '安全模式', { None: '无', Sign: '签名', SignAndEncrypt: '签名并加密' })}
                {select('auth_mode', '认证方式', { anonymous: '匿名', username: '用户名', certificate: '证书' })}
                <Certificate name="client_cert" label="客户端证书" stored={row.has_client_cert} />
                <Secret name="client_key" label="客户端私钥" stored={row.has_client_key} />
            </>}
            {protocol !== 'modbus' && <>
                <Input name="username" label="用户名" autoComplete="off" defaultValue={config.username} />
                <Secret name="password" label="密码" stored={row.has_password} />
            </>}
        </div>
        <Check label="启用连接" name="is_active" value={row.is_active ?? false} />
    </Editor>;
}

function objectField(text) {
    if (!text.trim()) return null;
    try {
        const data = JSON.parse(text);
        if (data && typeof data === 'object' && !Array.isArray(data)) return data;
    } catch { /* Show a localised message below. */ }
    throw new Error('请输入有效的 JSON 对象。');
}

function DetailEditor({ edit, device, settings, onClose, refresh }) {
    const { type, row, parent, remove } = edit;
    const id = device.id;
    const label = { topic: '主题', mapping: '动作映射', tag: '点位' }[type];
    async function save(body) {
        if (type === 'topic') {
            if (remove) await api(`${MES_API}/connectivity/connections/${id}/topics/${row.id}`, { method: 'DELETE' });
            else if (row.id) await api(`${MES_API}/connectivity/connections/${id}/topics/${row.id}`, { method: 'PATCH', body });
            else await api(`${MES_API}/connectivity/connections/${id}/topics`, { method: 'POST', body });
        } else if (type === 'mapping') {
            if (!remove) body.action_params = objectField(body.action_params);
            if (remove) await api(`${MES_API}/connectivity/connections/${id}/topics/${parent}/mappings/${row.id}`, { method: 'DELETE' });
            else if (row.id) await api(`${MES_API}/connectivity/connections/${id}/topics/${parent}/mappings/${row.id}`, { method: 'PATCH', body });
            else await api(`${MES_API}/connectivity/connections/${id}/topics/${parent}/mappings`, { method: 'POST', body });
        } else {
            if (!remove) body.transform = objectField(body.transform);
            if (remove) await api(`${MES_API}/connectivity/connections/${id}/tags/${row.id}`, { method: 'DELETE' });
            else if (row.id) await api(`${MES_API}/connectivity/connections/${id}/tags/${row.id}`, { method: 'PATCH', body });
            else await api(`${MES_API}/connectivity/connections/${id}/tags`, { method: 'POST', body });
        }
        refresh();
    }
    return <Editor title={`${remove ? '删除' : row.id ? '编辑' : '新增'}${label}`} onSave={save} onClose={onClose} danger={remove} submit={remove ? '确认删除' : '保存'}>
        {remove ? <p>确认删除{row.topic_pattern ?? row.name ?? actions[row.action_type]}？关联配置也将停用。</p> : <>
            {type === 'topic' && <>
                <Input name="topic_pattern" required label="主题模式" defaultValue={row.topic_pattern} />
                <Select name="payload_format" label="报文格式" defaultValue={row.payload_format} options={choices({ json: 'JSON', plain: '纯文本', csv: 'CSV', hex: '十六进制' })} />
            </>}
            {type === 'mapping' && <>
                <Select name="action_type" label="动作类型" defaultValue={row.action_type ?? 'log_event'} options={choices(actions)} />
                <Input name="field_path" label="字段路径" defaultValue={row.field_path} />
                <Input name="condition_expr" label="触发条件" title="填写比较表达式，例如 value > 0" placeholder="value > 0" defaultValue={row.condition_expr} />
                <Input name="priority" label="优先级" type="number" min={1} max={9999} required defaultValue={row.priority ?? 100} />
                <label className="mes-field">动作参数（JSON）
                    <textarea name="action_params" className="mes-input" rows={4} placeholder="回调地址请填写 url 字段"
                        defaultValue={Object.keys(row.action_params ?? {}).length ? JSON.stringify(row.action_params, null, 2) : ''} />
                </label>
            </>}
            {type === 'tag' ? <>
                <Input name="name" label="点位名称" required defaultValue={row.name} />
                <Input name="address" label={device.protocol === 'modbus' ? '寄存器地址' : '节点标识'} required defaultValue={row.address} />
                <Select name="workstation_id" label="关联工位" defaultValue={row.workstation_id ?? ''}
                    options={options(settings.workstations.filter((ws) => !device.line_id || ws.line_id === device.line_id), '暂不关联')} />
                <Select name="signal_type" label="信号类型" options={choices(signals)} defaultValue={row.signal_type} />
                <Select name="data_type" label="数据类型" defaultValue={row.data_type}
                    options={choices({ int16: '16 位整数', uint16: '16 位无符号整数', int32: '32 位整数', uint32: '32 位无符号整数', float32: '浮点数', bool: '布尔值', string: '文本' })} />
                {device.protocol === 'modbus' && <Select name="register_type" label="寄存器类型" defaultValue={row.register_type}
                    options={choices({ holding: '保持寄存器', input: '输入寄存器', coil: '线圈', discrete: '离散输入' })} />}
                <Input name="unit" label="计量单位" defaultValue={row.unit} />
                <Input name="transform" label="换算参数（JSON）" defaultValue={row.transform ? JSON.stringify(row.transform) : ''} />
            </> : <Input name="description" label="说明" defaultValue={row.description} />}
            <Check label="启用" name="is_active" value={row.is_active ?? true} />
        </>}
    </Editor>;
}

function DeviceDrawer({ device, settings, refresh, onClose }) {
    const { id, protocol } = device;
    const [edit, setEdit] = useState(null);
    const mqtt = protocol === 'mqtt';
    const details = usePolledResource(({ signal }) => mqtt
        ? api(`${MES_API}/connectivity/connections/${id}/topics`, { signal })
        : api(`${MES_API}/connectivity/connections/${id}/tags`, { signal }), { deps: [id] });
    const [page, setPage] = useState(1);
    const log = usePolledResource(({ signal }) => api(`${MES_API}/connectivity/connections/${id}/messages?page=${page}`, { signal }), { deps: [id, page] });
    const change = (type, row, parent) => <div className={buttons}>
        <Button variant="secondary" onClick={() => setEdit({ type, row, parent })}>编辑</Button>
        <Button variant="ghost" onClick={() => setEdit({ type, row, parent, remove: true })}>删除</Button>
    </div>;
    const items = details.data?.data ?? [];
    return <AnimatedDrawer open title={device.name} size="lg" onClose={onClose}>
        <div className="mes-stack">
            <div className={buttons}>
                <Badge>{protocols[protocol]}</Badge>
                <Button onClick={() => setEdit({ type: mqtt ? 'topic' : 'tag', row: {} })}><Plus size={15} aria-hidden="true" />{mqtt ? '新增主题' : '新增点位'}</Button>
            </div>
            <LoadError resource={details} />
            {!items.length && !details.loading && <p className="mes-muted">{mqtt ? '请新增订阅主题，再添加动作映射。' : '请新增采集点位并关联工位。'}</p>}
            {items.map((row) => mqtt ? <Card key={row.id} title={<span className="mes-mono">{row.topic_pattern}</span>} actions={change('topic', row)}>
                <div className="mes-stack">
                    <div className={buttons}><Badge>{row.is_active ? '已启用' : '已停用'}</Badge>{row.description}
                        <Button variant="secondary" onClick={() => setEdit({ type: 'mapping', row: {}, parent: row.id })}>新增动作映射</Button>
                    </div>
                    {row.mappings.map((m) => <div key={m.id} className="flex flex-wrap justify-between gap-2">
                        <div><strong>{actions[m.action_type]}</strong> · {m.is_active ? '已启用' : '已停用'}<p className="mes-muted">{m.field_path} {m.condition_expr}</p></div>
                        {change('mapping', m, row.id)}
                    </div>)}
                </div>
            </Card> : <Card key={row.id} title={row.name} actions={change('tag', row)}>
                <p><span className="mes-mono">{row.address}</span> · {signals[row.signal_type]} · {row.is_active ? '已启用' : '已停用'}</p>
            </Card>)}
            <Card title="最近报文">
                <LoadError resource={log} />
                <DataTable label="最近报文" loading={log.loading} searchable={false} rows={log.data?.data ?? []} columns={[
                    { key: 'received_at', label: '接收时间', value: (r) => time(r.received_at) },
                    { key: 'topic', label: '主题', render: (r) => <span className="mes-mono">{r.topic}</span> },
                    { key: 'processing_status', label: '处理状态', value: (r) => ({ ok: '成功', error: '异常', skipped: '跳过' })[r.processing_status] },
                ]} emptyTitle="暂无报文" emptyDescription="设备连接上线并上报数据后，最近报文会显示在这里。" />
                <Pagination meta={log.data?.meta} onChange={setPage} />
            </Card>
        </div>
        {edit && <DetailEditor edit={edit} device={device} settings={settings} onClose={() => setEdit(null)} refresh={() => { details.refresh(); refresh(); }} />}
    </AnimatedDrawer>;
}

function Connections({ settings, refresh }) {
    const [edit, setEdit] = useState(null);
    const [detail, setDetail] = useState(null);
    const [pending, setPending] = useState(null);
    const list = usePolledResource(({ signal }) => api(`${MES_API}/connectivity/connections`, { signal }));
    async function confirm() {
        if (pending.remove) await api(`${MES_API}/connectivity/connections/${pending.id}`, { method: 'DELETE' });
        else await api(`${MES_API}/connectivity/connections/${pending.id}/toggle`, { method: 'POST' });
        list.refresh();
        refresh();
    }
    useWorkbenchCommands([
        { id: 'connectivity:connection:create', group: '设备连接配置', title: '新增连接', icon: Plus, shortcut: 'n', run: () => setEdit({}) },
        { id: 'connectivity:connection:refresh', group: '设备连接配置', title: '刷新设备连接', icon: RefreshCw, shortcut: 'r',
            run: () => { list.refresh(); refresh(); } },
    ]);
    const rowMenu = (row) => [
        { label: `${row.name} · ${protocols[row.protocol] ?? row.protocol}` },
        { t: '详情', Icon: Eye, r: '双击', onClick: () => setDetail(row) },
        { t: '编辑', Icon: Pencil, onClick: () => setEdit(row) },
        { t: row.is_active ? '停用' : '启用', Icon: Power, onClick: () => setPending(row) },
        '-',
        { t: '删除', Icon: Trash2, danger: true, onClick: () => setPending({ ...row, remove: true }) },
    ];
    return <Card title="设备连接" actions={<Button title="新增连接（N）" onClick={() => setEdit({})}><Plus size={15} aria-hidden="true" />新增连接</Button>}>
        <LoadError resource={list} />
        <DataTable label="设备连接" rows={list.data?.data ?? []} loading={!list.data && list.loading} rowMenu={rowMenu} onRowOpen={setDetail}
            emptyTitle="暂无设备连接" emptyDescription="新增 MQTT、Modbus 或 OPC UA 连接，开始采集设备数据。" columns={[
            { key: 'name', label: '连接名称' }, { key: 'protocol', label: '协议', value: (row) => protocols[row.protocol] },
            { key: 'line_id', label: '产线', value: (row) => settings.lines.find((line) => line.id === row.line_id)?.name },
            { key: 'status', label: '运行状态', render: (row) => <Badge tone={row.status === 'connected' ? 'ok' : row.status === 'error' ? 'danger' : 'neutral'}>
                {row.is_active ? (connectionStates[row.status] ?? '未知') : '已停用'}</Badge> },
            { key: 'heartbeat_seconds', label: '最近心跳', numeric: true, render: (row) => heartbeatAge(row.heartbeat_seconds) },
            { key: 'messages_received', label: '接收报文', numeric: true },
            actionsColumn((row) => <>
                <Button variant="secondary" onClick={() => setDetail(row)}>详情</Button>
                <Button variant="secondary" onClick={() => setEdit(row)}>编辑</Button>
                <Button variant="ghost" onClick={() => setPending(row)}>{row.is_active ? '停用' : '启用'}</Button>
                <Button variant="ghost" onClick={() => setPending({ ...row, remove: true })}>删除</Button>
            </>),
        ]} />
        {edit && <ConnectionEditor row={edit} settings={settings} onClose={() => setEdit(null)} refresh={() => { list.refresh(); refresh(); }} />}
        {detail && <DeviceDrawer device={detail} settings={settings} refresh={refresh} onClose={() => setDetail(null)} />}
        {pending && <Editor title="确认连接操作" submit="确认" danger={pending.remove} onClose={() => setPending(null)} onSave={confirm}>
            <p>确认{pending.remove ? '删除' : pending.is_active ? '停用' : '启用'}连接「{pending.name}」？{pending.remove && '关联主题和点位也将删除。'}</p>
        </Editor>}
    </Card>;
}

function StepSelect({ settings, station, required = false }) {
    const steps = settings.steps.filter((step) => String(step.workstation_id) === String(station.workstation_id));
    return <Select key={station.workstation_id} name="batch_step_id" label="批次工序" defaultValue={station.batch_step_id ?? ''}
        required={required} options={options(steps, required ? '请选择批次工序' : '暂不关联')} />;
}

function ReadingDrawer({ row, settings, onClose, refresh }) {
    const [page, setPage] = useState(1);
    const [entry, setEntry] = useState(null);
    const [apply, setApply] = useState(false);
    const list = usePolledResource(({ signal }) => api(`${MES_API}/connectivity/counters/${row.id}/readings?page=${page}`, { signal }), { deps: [row.id, page] });
    async function review(body) {
        await api(`${MES_API}/connectivity/counters/${row.id}/readings/${entry.id}/review`, { method: 'POST', body });
        list.refresh();
        refresh();
    }
    return <AnimatedDrawer title={`${row.label} · 读数记录`} open size="lg" onClose={onClose}>
        <LoadError resource={list} />
        <DataTable label="计数器读数" loading={list.loading} searchable={false} rows={list.data?.data ?? []}
            emptyTitle="暂无读数" emptyDescription="计数器采集到设备读数后会显示在这里。" columns={[
            { key: 'observed_at', label: '采集时间', value: (r) => time(r.observed_at) }, { key: 'raw_value', numeric: true, label: '读数' },
            { key: 'delta', numeric: true, label: '增量' }, { key: 'applied_qty', numeric: true, label: '已计入' },
            { key: 'status', label: '状态', value: (r) => readings[r.status] ?? '待确认' },
            actionsColumn((r) => r.reviewed_at ? r.review_note || '已复核' : ['blocked', 'partial', 'unassigned', 'quality_unknown'].includes(r.status) &&
                <Button onClick={() => { setApply(false); setEntry(r); }}>复核</Button>),
        ]} />
        <Pagination meta={list.data?.meta} onChange={setPage} />
        {entry && <Editor title="复核读数" onSave={review} onClose={() => setEntry(null)}>
            <p>本次增量 {entry.delta}，已计入 {entry.applied_qty}。</p>
            <Select label="复核决定" name="decision" options={choices(entry.kind === 'good' && row.kind === 'good'
                ? { dismiss: '忽略', apply: '补记合格数' } : { dismiss: '忽略' })} onChange={(e) => setApply(e.target.value === 'apply')} />
            {apply && <StepSelect settings={settings} station={row} required />}
            <Input label="复核说明" required name="note" />
        </Editor>}
    </AnimatedDrawer>;
}

function CounterEditor({ edit, settings, refresh, onClose }) {
    const { type, row } = edit;
    const sources = settings.sources ?? [];
    const stations = settings.workstations.filter((item) => (!row?.line_id || item.line_id === row.line_id)
        && (!row?.machine_tag_id || item.id === row.tag_workstation_id));
    const [station, setStation] = useState(row?.tag_workstation_id ?? row?.workstation_id ?? '');
    const blocked = (type === 'register' && !sources.length) || (type === 'configure' && !stations.length);
    async function save(body) {
        if (type === 'register') {
            if (!body.source) throw new Error('请先选择计数来源。');
            const [source_type, source_id] = body.source.split(':');
            await api(`${MES_API}/connectivity/counters/register`, { method: 'POST', body: { source_type, source_id } });
        } else if (type === 'configure') {
            await api(`${MES_API}/connectivity/counters/${row.id}`, { method: 'PATCH', body });
        } else if (type === 'reset') {
            await api(`${MES_API}/connectivity/counters/${row.id}/reset`, { method: 'POST', body });
        } else {
            const { data } = await api(`${MES_API}/connectivity/counters/${row.id}/simulate`, { method: 'POST', body });
            refresh(`模拟结果：${readings[data.status] ?? '请查看读数'}`);
            return;
        }
        refresh('计数器已更新。');
    }
    return <Editor title={({ register: '注册计数器', configure: '配置计数器', reset: '重置计数器', simulate: '模拟脉冲' })[type]} disabled={blocked} onSave={save} onClose={onClose}>
        {type === 'register' && <>
            <Select label="计数来源" name="source" required disabled={!sources.length} options={sources.map((s) => ({
                value: `${s.type}:${s.id}`, label: `${s.type === 'tag' ? '点位' : '映射'} · ${s.label}`,
            }))} />
            {!sources.length && <InlineAlert tone="warning">请先配置计数点位或 MQTT 计数映射。</InlineAlert>}
        </>}
        {type === 'configure' && <>
            <Select label="计数模式" name="mode" defaultValue={row.mode} options={choices(modes)} />
            <Select label="统计类型" name="kind" defaultValue={row.kind} options={choices(kinds)} />
            <Select label="关联工位" name="workstation_id" required value={station} onChange={(e) => setStation(e.target.value)} options={options(stations, '请选择工位')} />
            {!stations.length && <InlineAlert tone="warning">没有匹配的工位，请先检查来源点位与设备所属产线。</InlineAlert>}
            <StepSelect settings={settings} station={{ ...row, workstation_id: station }} />
        </>}
        {type === 'simulate' && <>
            <Input label="模拟读数" name="value" required type="number" step="0.01" min="0" defaultValue={1} />
            <Input label="事件编号" name="event_id" required defaultValue={newOperationId()} />
        </>}
        {type === 'reset' && <InlineAlert tone="warning">下一次有效读数将作为新基线，不计入产量。</InlineAlert>}
        {['configure', 'reset'].includes(type) && <Input label="变更说明" name="note" required />}
    </Editor>;
}

function Counters({ settings }) {
    const [edit, setEdit] = useState(null);
    const [row, setRow] = useState(null);
    const [notice, setNotice] = useState('');
    const list = usePolledResource(({ signal }) => api(`${MES_API}/connectivity/counters`, { signal }));
    useWorkbenchCommands([
        { id: 'connectivity:counter:register', group: '设备计数器', title: '注册计数器', icon: Plus, shortcut: 'n', run: () => setEdit({ type: 'register' }) },
        { id: 'connectivity:counter:refresh', group: '设备计数器', title: '刷新设备计数器', icon: RefreshCw, shortcut: 'r', run: list.refresh },
    ]);
    const rowMenu = (r) => [
        { label: r.label },
        { t: '查看读数', Icon: FileSearch, r: '双击', onClick: () => setRow(r) },
        { t: '配置', Icon: Settings2, onClick: () => setEdit({ type: 'configure', row: r }) },
        ...(r.mode === 'cumulative' && r.configured_at ? [{ t: '重置', Icon: RotateCcw, onClick: () => setEdit({ type: 'reset', row: r }) }] : []),
        ...(r.is_simulated ? [{ t: '模拟脉冲', Icon: Zap, onClick: () => setEdit({ type: 'simulate', row: r }) }] : []),
    ];
    return <Card title="计数通道" actions={<Button title="注册计数器（N）" onClick={() => setEdit({ type: 'register' })}>
        <Plus size={15} aria-hidden="true" />注册计数器</Button>}>
        <LoadError resource={list} />
        {notice && <InlineAlert>{notice}</InlineAlert>}
        <DataTable label="设备计数器" loading={list.loading} rows={list.data?.data ?? []} rowMenu={rowMenu} onRowOpen={setRow}
            emptyTitle="暂无计数器" emptyDescription="注册计数点位或 MQTT 计数映射，把设备产量计入工序。" columns={[
            { key: 'label', label: '来源' }, { key: 'mode', label: '计数模式', value: (r) => modes[r.mode] },
            { key: 'kind', label: '统计类型', value: (r) => kinds[r.kind] },
            { key: 'workstation_id', label: '工位', value: (r) => settings.workstations.find((s) => s.id === r.workstation_id)?.name },
            { key: 'last_raw', numeric: true, label: '最近读数' },
            { key: 'configured_at', label: '状态', value: (r) => r.reset_required ? '需要重置' : r.configured_at ? '已配置' : '待配置' },
            actionsColumn((r) => <>
                <Button variant="secondary" onClick={() => setEdit({ type: 'configure', row: r })}>配置</Button>
                <Button variant="secondary" onClick={() => setRow(r)}>查看读数</Button>
                {r.mode === 'cumulative' && r.configured_at && <Button variant="ghost" onClick={() => setEdit({ type: 'reset', row: r })}>重置</Button>}
                {r.is_simulated && <Button variant="ghost" onClick={() => setEdit({ type: 'simulate', row: r })}>模拟脉冲</Button>}
            </>),
        ]} />
        {row && <ReadingDrawer row={row} settings={settings} refresh={list.refresh} onClose={() => setRow(null)} />}
        {edit && <CounterEditor edit={edit} settings={settings} refresh={(message) => { setNotice(message); list.refresh(); }} onClose={() => setEdit(null)} />}
    </Card>;
}

function Monitor({ settings }) {
    const list = usePolledResource(({ signal }) => api(`${MES_API}/connectivity/monitor`, { signal }), { intervalMs: 10000 });
    const [station, setStation] = useState(null);
    const percentage = (value) => value == null ? '—' : `${value}%`;
    async function change(body) {
        await api(`${MES_API}/connectivity/monitor/workstations/${station.id}/state`, { method: 'POST', body });
        list.refresh();
    }
    useWorkbenchCommands([
        { id: 'connectivity:monitor:refresh', group: '产线设备监控', title: '刷新工位状态', icon: RefreshCw, shortcut: 'r', run: list.refresh },
    ]);
    return <div className="mes-stack">
        <LoadError resource={list} />
        {list.loading && !list.data && <p role="status">正在读取工位状态…</p>}
        {list.data?.data?.length === 0 && <InlineAlert>暂无可监控的工位，请先启用产线和工位。</InlineAlert>}
        <StaggerList className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            {list.data?.data?.map((row) => <StaggerItem key={row.id}><Card className="h-full" title={row.name} actions={<Badge tone={row.state === 'RUNNING' ? 'ok' : ['STOPPED', 'FAULT'].includes(row.state) ? 'danger' : 'neutral'}>
                {states[row.state] ?? '暂无信号'}</Badge>}>
                <div className="mes-stack">
                    <p className="mes-muted">{settings.lines.find((l) => l.id === row.line_id)?.name} · <span className="mes-mono">{row.code}</span> · {time(row.since)}</p>
                    <div className="grid grid-cols-2 gap-3 tabular-nums">
                        <div className="grid gap-1">今日可用率<p className="text-2xl font-semibold">{percentage(row.availability)}</p>
                            {row.availability != null && <AnimatedProgressBar value={Number(row.availability)} max={100} label={`${row.name} 今日可用率`} />}</div>
                        <div className="grid gap-1">今日合格率<p className="text-2xl font-semibold">{percentage(row.quality)}</p>
                            {row.quality != null && <AnimatedProgressBar value={Number(row.quality)} max={100} label={`${row.name} 今日合格率`} />}</div>
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="tabular-nums">合格 {row.good} · 不合格 {row.reject}</span>
                        <Button variant="secondary" onClick={() => setStation(row)}>手动切换状态</Button>
                    </div>
                </div>
            </Card></StaggerItem>)}
        </StaggerList>
        {station && <Editor title={`切换工位状态 · ${station.name}`} onSave={change} onClose={() => setStation(null)}>
            <InlineAlert tone="warning">切换状态会同步更新工位停机记录。</InlineAlert>
            <Select name="state" label="目标状态" required options={[{ value: '', label: '请选择状态' }, ...choices(states)]}
                defaultValue={states[station.state] ? station.state : ''} />
            <Input name="note" label="切换原因" />
        </Editor>}
    </div>;
}

function GatewayTokens() {
    const [issue, setIssue] = useState(false);
    const [remove, setRemove] = useState(null);
    const [secret, setSecret] = useState('');
    const [confirmClose, setConfirmClose] = useState(false);
    const [feedback, setFeedback] = useState('');
    const list = usePolledResource(({ signal }) => api(`${MES_API}/connectivity/gateway-tokens`, { signal }), { intervalMs: 0 });
    async function create(body) {
        const { data } = await api(`${MES_API}/connectivity/gateway-tokens`, { method: 'POST', body });
        setFeedback('');
        setConfirmClose(false);
        setSecret(data.plain_text_token);
        list.refresh();
    }
    async function revoke() {
        await api(`${MES_API}/connectivity/gateway-tokens/${remove.id}`, { method: 'DELETE' });
        list.refresh();
    }
    async function copy() {
        try {
            await navigator.clipboard.writeText(secret);
            setFeedback('已复制到剪贴板。');
        } catch {
            setFeedback('无法访问剪贴板，请手动复制。');
        }
    }
    useWorkbenchCommands([
        { id: 'connectivity:token:issue', group: '网关令牌', title: '签发令牌', icon: KeyRound, shortcut: 'n', run: () => setIssue(true) },
        { id: 'connectivity:token:refresh', group: '网关令牌', title: '刷新网关令牌', icon: RefreshCw, shortcut: 'r', run: list.refresh },
    ]);
    return <Card title="我的网关令牌" actions={<Button title="签发令牌（N）" onClick={() => setIssue(true)}><KeyRound size={15} aria-hidden="true" />签发令牌</Button>}>
        <LoadError resource={list} />
        <DataTable label="网关令牌" loading={list.loading} rows={list.data?.data ?? []}
            rowMenu={(row) => [{ label: row.name }, { t: '吊销', Icon: Ban, danger: true, onClick: () => setRemove(row) }]}
            emptyTitle="暂无网关令牌" emptyDescription="签发令牌后，OPC UA / Modbus 网关可使用它向 OpenMES 上报数据。" columns={[
            { key: 'name', label: '令牌名称' }, { key: 'created_at', label: '签发时间', value: (r) => time(r.created_at) },
            { key: 'last_used_at', label: '最近使用', value: (r) => time(r.last_used_at) },
            actionsColumn((row) => <Button variant="ghost" onClick={() => setRemove(row)}>吊销</Button>),
        ]} />
        {issue && <Editor title="签发网关令牌" submit="签发" onClose={() => setIssue(false)} onSave={create}>
            <p>令牌仅授予设备网关权限（machine-gateway）。</p>
            <Input name="name" label="令牌名称" required maxLength={100} />
        </Editor>}
        {/* Remove the one-time token from the DOM as soon as the user confirms. */}
        {secret && <AnimatedModal open title="请保存网关令牌" onClose={() => setConfirmClose(true)}>
            <div className="mes-stack">
                <InlineAlert tone="warning">令牌仅显示一次，关闭后无法再次查看。</InlineAlert>
                {confirmClose && <InlineAlert tone="warning">请确认已保存令牌，再点击“已保存，关闭”。</InlineAlert>}
                <Input label="网关令牌明文" readOnly value={secret} onFocus={(event) => event.target.select()} />
                <div className={buttons}>
                    <Button onClick={copy}>复制令牌</Button>
                    <Button variant="secondary" onClick={() => setSecret('')}>已保存，关闭</Button>
                    <span role="status">{feedback}</span>
                </div>
            </div>
        </AnimatedModal>}
        {remove && <Editor title="吊销网关令牌" danger submit="确认吊销" onSave={revoke} onClose={() => setRemove(null)}>
            <p>吊销「{remove.name}」后，使用该令牌的网关将立即失去访问权限。</p>
        </Editor>}
    </Card>;
}

function Connectivity() {
    const id = useId();
    const [selected, setSelected] = useState(null);
    const resource = usePolledResource(({ signal }) => api(`${MES_API}/connectivity/options`, { signal }), { intervalMs: 60000 });
    const settings = resource.data?.data;
    const tabs = [
        ...(settings?.can_manage ? [{ value: 'connections', label: '设备连接配置', icon: Cable }] : []),
        { value: 'counters', label: '设备计数器', icon: Gauge }, { value: 'monitor', label: '产线设备监控', icon: Activity },
        ...(settings?.is_admin ? [{ value: 'gateway-tokens', label: '网关令牌', icon: KeyRound }] : []),
    ];
    const tab = tabs.find((item) => item.value === selected)?.value ?? tabs[0].value;
    const live = resource.error ? { state: 'error', label: '配置读取失败' }
        : resource.loading ? { state: 'busy', label: '正在同步…' } : { state: 'ok', label: '已同步' };
    return <Workbench
        icon={Router}
        tone="sky"
        title="工业设备联网"
        subtitle={settings ? (settings.can_manage ? 'MQTT / Modbus / OPC UA 连接、计数通道与工位状态' : '只读连接 · 计数通道与工位状态') : '设备连接、计数通道与工位状态'}
        views={settings ? tabs : undefined}
        viewsId={id}
        viewsLabel="工业设备联网"
        view={tab}
        onViewChange={setSelected}
        live={settings || resource.error ? live : undefined}
        banners={resource.error ? <LoadError resource={resource} /> : undefined}
        bodyClassName="mes-numeric"
    >
        {!settings && resource.loading && <p role="status">正在读取设备配置…</p>}
        {settings && <>
            {tab === 'connections' && <Connections settings={settings} refresh={resource.refresh} />}
            {tab === 'counters' && <Counters settings={settings} />}
            {tab === 'monitor' && <Monitor settings={settings} />}
            {tab === 'gateway-tokens' && <GatewayTokens />}
        </>}
    </Workbench>;
}

export default function ConnectivityPage() {
    const { user } = useAuth();
    return <Connectivity key={`${user?.tenant_id ?? 'g'}:${user?.id ?? 'anon'}`} />;
}
