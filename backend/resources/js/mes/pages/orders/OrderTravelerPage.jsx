import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { motion } from 'motion/react';
import {
    ArrowLeft, Boxes, ClipboardCheck, Download, FileText, FlaskConical, Layers3, PackageCheck, Printer, RefreshCw, ScanLine,
    ShieldCheck, SlidersHorizontal, Workflow,
} from 'lucide-react';
import { api, MES_API, newOperationId } from '../../lib/api.js';
import { appPath } from '../../lib/appPath.js';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import { useAuth } from '../../lib/auth.jsx';
import { canAccessPage, pages } from '../../lib/navigation.js';
import { getServerNow } from '../../lib/serverClock.js';
import { useCountdown } from '../../lib/useCountdown.js';
import { formatDateTime } from '../../lib/format.js';
import { displayInspectionDecimal } from '../../lib/inspectionDisplay.js';
import { usePolledResource } from '../../lib/realtime.js';
import { photoAccept, prepareTabletPhoto } from '../../components/inspection/photoUpload.js';
import {
    AnimatedDrawer, AnimatedModal, AnimatedProgressBar, AnimatedTabs,
} from '../../components/MotionPrimitives.jsx';
import Workbench from '../../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import EmptyState from '../../components/ui/EmptyState.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import QrCodeSvg from '../../components/ui/QrCodeSvg.jsx';
import Select from '../../components/ui/Select.jsx';
import { useToast } from '../../components/ui/ToastProvider.jsx';
import { readRecheckFields, RecheckSignatureSummary, ReworkFields, ReworkScopeBadge, travelerReworkSteps } from '../quality/ReworkScopePicker.jsx';
import ErpOrderBadges from '../../components/ErpOrderBadges.jsx';
import { OrderEngineeringDocsCard } from '../../components/EngineeringDocumentsPanel.jsx';
import SemiFinishedLocationField, { NoSemiFinishedLocations } from '../../components/SemiFinishedLocationField.jsx';
import SemiFinishedReceipt from '../../components/SemiFinishedReceipt.jsx';
import { OrderReadiness, OrderStatusBadge } from './OrdersListPage.jsx';
import TestLogImportModal from './TestLogImportModal.jsx';
import TravelerDagStrip from './TravelerDagStrip.jsx';
import WorkOrderControlDrawer from './WorkOrderControlDrawer.jsx';

const orders = `${MES_API}/orders`;
const quality = `${MES_API}/quality`;
const tabs = [
    { value: 'steps', label: '工艺与执行', icon: Workflow },
    { value: 'materials', label: '物料与绑定', icon: Boxes },
    { value: 'testing', label: '测试与报告', icon: FlaskConical },
    { value: 'quality', label: '质量与返工', icon: ShieldCheck },
    { value: 'packing', label: '包装与入库', icon: PackageCheck },
];
const aliases = { inspection: 'steps', tests: 'testing', rework: 'quality' };
const unitStates = {
    in_production: ['生产中', 'teal'], completed: ['已完工', 'ok'], shipped: ['已发运', 'ok'],
    blocked: ['冻结', 'danger'], scrapped: ['已报废', 'warning'],
};
const same = (first, second) => String(first) === String(second);
const serial = (unit) => unit?.sn ?? unit?.serial_no ?? unit?.psn;
const canPrintUnit = (unit) => !['completed', 'shipped', 'scrapped'].includes(unit.status);
const labelPrintLimit = 200;
const post = async (path, body, method = 'POST', headers) => (await api(path, {
    method, body, headers,
    skipSessionExpiry: body instanceof FormData ? body.has('quality_credential') : Object.hasOwn(body, 'quality_credential'),
})).data;
const optional = (value) => value === '' ? undefined : value;
const activeStep = (data) => data.steps?.find((step) => step.state === 'active')?.number
    ?? data.current?.number ?? data.steps?.find((step) => step.state === 'ready')?.number ?? data.steps?.at(-1)?.number;

function fromJson(value) {
    if (typeof value !== 'string') return value ?? {};
    try { return JSON.parse(value) ?? {}; } catch { return {}; }
}

function reworkForStep(data, progress) {
    if (!progress || progress.state === 'completed' || progress.reinspection === false) return null;
    // 新版随工单已排除本次返工对应的冻结，其余冻结仍须处理。
    if (progress.reinspection && progress.state === 'held') return null;
    return data.reworks?.findLast((row) => !row.closed_at && (
        (row.status === 'claimed' && same(row.target_step, progress.number))
        || (row.status === 'awaiting_retest' && (progress.reinspection || same(row.target_step, progress.number) || same(row.test_step, progress.number)))
    ));
}

async function readTraveler(orderId, unit, step, signal) {
    const read = async (unitId, number) => {
        const query = new URLSearchParams();
        if (unitId) query.set('unit_id', unitId);
        if (unitId && number) query.set('step', number);
        const suffix = query.size ? `?${query}` : '';
        return (await api(`${orders}/${orderId}/traveler${suffix}`, { signal })).data;
    };
    let data;
    try {
        data = await read(unit, step);
    } catch (error) {
        if (error.status !== 404 || !unit || !step) throw error;
        data = await read(unit, null);
    }
    if (!data.unit && !unit && data.units?.length) return readTraveler(orderId, data.units[0].id, step, signal);
    const exact = Boolean(step && data.steps?.some((row) => same(row.number, step)));
    const number = exact ? step : activeStep(data);
    if (data.unit && number != null && !same(data.current?.number, number)) {
        data = await read(data.unit.id, number);
    }
    return { data, fallback: data.unit && step && !exact ? number : null };
}

const WorkstationMapContext = createContext(new Map());

function OrderTraveler({ orderId }) {
    const auth = useAuth();
    const canControl = canAccessPage(pages.orders, auth);
    const [params, setParams] = useSearchParams();
    const { toast } = useToast();
    const requestedUnit = params.get('unit') ?? params.get('unit_id');
    const requestedStep = params.get('step');
    const parsedTab = aliases[params.get('tab')] ?? params.get('tab');
    const tab = tabs.some((entry) => entry.value === parsedTab) ? parsedTab : 'steps';
    const key = `${requestedUnit ?? ''}:${requestedStep ?? ''}`;
    const currentParams = useRef(params);
    const cachedSwitch = useRef(null);
    const switchRequest = useRef(null);
    const warned = useRef(null);
    const [state, setState] = useState(null);
    const [switching, setSwitching] = useState(false);
    const [refresh, setRefresh] = useState(0);
    const [controlOpen, setControlOpen] = useState(false);
    const [docsOpen, setDocsOpen] = useState(false);
    const [batchResult, setBatchResult] = useState(null);
    const data = state?.data;
    const loading = state?.key !== key;

    useEffect(() => { currentParams.current = params; }, [params]);
    useEffect(() => () => switchRequest.current?.abort(), []);
    useEffect(() => {
        const cache = cachedSwitch.current;
        cachedSwitch.current = null;
        if (cache?.key === key) {
            setState(cache);
            return undefined;
        }
        const controller = new AbortController();
        setState((previous) => previous?.key === key ? { ...previous, error: null } : previous);
        readTraveler(orderId, requestedUnit, requestedStep, controller.signal).then((result) => {
            if (controller.signal.aborted) return;
            setState({ key, ...result });
            if (result.fallback != null && warned.current !== key) {
                warned.current = key;
                toast(`本台没有原工序，已定位到工序 ${result.fallback}。`);
            }
        }).catch((error) => {
            if (!controller.signal.aborted) setState({ key, error, data: null });
        });
        return () => controller.abort();
    }, [key, orderId, requestedUnit, requestedStep, refresh, toast]);

    async function selectUnit(id) {
        if (same(id, data?.unit?.id)) return;
        switchRequest.current?.abort();
        const controller = new AbortController();
        switchRequest.current = controller;
        const priorUnit = currentParams.current.get('unit') ?? currentParams.current.get('unit_id');
        const requested = currentParams.current.get('step');
        setSwitching(true);
        try {
            let result = await readTraveler(orderId, id, requested, controller.signal);
            if (controller.signal.aborted || (currentParams.current.get('unit') ?? currentParams.current.get('unit_id')) !== priorUnit) return;
            const next = new URLSearchParams(currentParams.current);
            next.delete('unit_id');
            next.set('unit', id);
            const chosen = requested ? result.data.steps?.find((row) => same(row.number, requested)) : null;
            const active = activeStep(result.data);
            if (result.fallback != null) {
                next.set('step', String(result.fallback));
                warned.current = `${id}:${result.fallback}`;
                toast(`本台没有原工序，已定位到工序 ${result.fallback}。`);
            } else if (chosen?.state === 'waiting' && active != null && !same(active, requested)) {
                result = await readTraveler(orderId, id, active, controller.signal);
                if (controller.signal.aborted || (currentParams.current.get('unit') ?? currentParams.current.get('unit_id')) !== priorUnit) return;
                next.set('step', String(active));
            }
            const nextStep = next.get('step') ?? '';
            cachedSwitch.current = { key: `${id}:${nextStep}`, ...result };
            setParams(next);
        } catch (error) {
            if (!controller.signal.aborted) toast(error.message, { tone: 'danger' });
        } finally {
            if (!controller.signal.aborted) setSwitching(false);
        }
    }

    function selectSecondary(name, value) {
        if (name === 'step' && (switching || !data?.unit)) return;
        const next = new URLSearchParams(currentParams.current);
        next.set(name, value);
        if (name === 'step' && !next.has('unit')) next.set('unit', data.unit.id);
        currentParams.current = next;
        setParams(next, { replace: true });
    }

    const reload = useCallback(() => setRefresh((value) => value + 1), []);
    const reloadPhoto = useCallback(async (signal) => {
        const result = await readTraveler(orderId, requestedUnit, requestedStep, signal);
        if (!signal.aborted) setState((current) => current?.key === key ? { key, ...result } : current);
    }, [key, orderId, requestedUnit, requestedStep]);
    const order = data?.order;
    const orderProduct = order?.productType ?? order?.product_type;

    useWorkbenchCommands([
        canControl && order && { id: 'traveler:control', group: '电子流转卡', title: '工单控制与变更', icon: SlidersHorizontal, shortcut: 'c',
            run: () => setControlOpen(true) },
        order && { id: 'traveler:docs', group: '电子流转卡', title: '查看工程图纸 / 3D', icon: Layers3, shortcut: 'd', run: () => setDocsOpen(true) },
        { id: 'traveler:refresh', group: '电子流转卡', title: '刷新流转卡', icon: RefreshCw, shortcut: 'r', run: reload },
    ]);

    return (
        <Workbench
            icon={FileText}
            tone="indigo"
            title="电子流转卡"
            subtitle={order ? (
                <>
                    <span className="mes-mono">{order.order_no}</span>
                    <OrderStatusBadge status={order.status} />
                    <span>{orderProduct?.name ?? orderProduct?.code ?? '—'} · {order.line?.name ?? order.line?.code ?? '未分配产线'}</span>
                </>
            ) : '工单单台工序、物料、测试、质量与包装记录'}
            back={{ to: '/orders', label: '生产工单', icon: ArrowLeft }}
            live={data && (loading || switching) ? { state: 'busy', label: '正在读取…' } : data ? { state: 'ok', label: '已同步' } : undefined}
            actions={order && <>
                {canControl && <Button variant="secondary" title="工单控制与变更（C）" onClick={() => setControlOpen(true)}>
                    <SlidersHorizontal size={14} aria-hidden="true" />工单控制与变更
                </Button>}
                <Button variant="secondary" title="工程图纸 / 3D（D）" onClick={() => setDocsOpen(true)}><Layers3 size={14} aria-hidden="true" />工程图纸 / 3D</Button>
            </>}
            bodyClassName="mes-numeric"
        >
            <AnimatedDrawer open={docsOpen} title="工单冻结工程图纸与 3D 模型" onClose={() => setDocsOpen(false)}>
                {docsOpen && <OrderEngineeringDocsCard workOrderId={Number(orderId)} mode="personal" />}
            </AnimatedDrawer>
            {canControl && data?.order && <WorkOrderControlDrawer open={controlOpen} workOrderId={Number(orderId)}
                onClose={() => setControlOpen(false)} onChanged={reload} />}
            {state?.error && !loading && (
                <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={reload}>重试</Button>}>
                    {state.error.status === 404 ? '找不到已下达的流转卡或所选单台。' : state.error.message}
                </InlineAlert>
            )}
            {!data && loading && <p role="status" className="mes-loading">正在读取流转卡…</p>}
            {data && (
                <TravelerContent data={data} orderId={orderId} tab={tab} loading={loading || switching} selectUnit={selectUnit}
                    onTab={(value) => selectSecondary('tab', value)} onStep={(value) => selectSecondary('step', value)}
                    reload={reload} reloadPhoto={reloadPhoto} onBatchResult={setBatchResult} />
            )}
            <AnimatedModal open={Boolean(batchResult)} title="批量生成结果" onClose={() => setBatchResult(null)}>
                {batchResult && <BatchLaunchResult orderId={orderId} result={batchResult} />}
            </AnimatedModal>
        </Workbench>
    );
}

export default function OrderTravelerPage() {
    const { orderId } = useParams();
    return <OrderTraveler key={orderId} orderId={orderId} />;
}

export function ActionDialog({ action, onClose, onDone }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [challenge, setChallenge] = useState(null);
    const [limitWarning, setLimitWarning] = useState('');
    const rework = action.path === `${quality}/rework` || action.path === `${quality}/rework/authorize-retest`;
    const time = useCountdown(challenge?.expires) ?? 0;
    const operation = useRef(null);
    const pending = useRef(false);

    async function submit(event) {
        event.preventDefault();
        if (pending.current || (challenge && getServerNow() >= challenge.expires)) return;
        const form = new FormData(event.currentTarget);
        const fields = Object.fromEntries(form);
        const buildBody = () => {
            const body = action.body?.(fields, form) ?? {};
            if (rework) Object.assign(body, readRecheckFields(form));
            if (limitWarning) body.max_rework_override_reason = fields.max_rework_override_reason.trim();
            return body;
        };
        pending.current = true;
        setBusy(true);
        setError('');
        try {
            if (fields.photo instanceof File) fields.photo = await prepareTabletPhoto(fields.photo);
            if (action.prepare && !challenge) {
                const body = buildBody();
                const result = await post(action.prepare, body);
                if (!result?.challenge) throw new Error('签字核验未能发起，请重试。');
                const expires = Math.min(Date.parse(result.expires_at) || Infinity, getServerNow() + 120_000);
                setChallenge({ ...result, expires, body });
                return;
            }
            const body = challenge ? {
                ...challenge.body, quality_challenge: challenge.challenge,
                quality_method: fields.quality_method, quality_credential: fields.quality_credential,
            } : buildBody();
            if (action.idempotent || action.receipt) {
                const payload = JSON.stringify(body);
                if (operation.current?.payload !== payload) operation.current = { payload, id: newOperationId() };
                if (action.idempotent) body.request_key = operation.current.id;
            }
            if (action.verify) await action.verify(body);
            const headers = action.receipt ? { 'Idempotency-Key': operation.current.id } : undefined;
            const result = await post(action.path, body, action.method, headers);
            onDone(action, result);
        } catch (failure) {
            if (rework && failure.details?.code === 'MAX_REWORK_LIMIT_REACHED') {
                setChallenge(null);
                setLimitWarning(failure.details?.errors?.max_rework_override_reason?.[0] ?? '请填写超限返工原因后重新提交。');
                return;
            }
            if (challenge && (failure.status === 409 || failure.status === 410)) setChallenge(null);
            const fieldErrors = Object.values(failure.details?.errors ?? {}).flat().join(' ');
            const message = fieldErrors || failure.message;
            if (/\p{Script=Han}/u.test(message)) setError(message);
            else {
                const catalog = await import('../../../../../lang/zh-CN.json').catch(() => null);
                setError(Object.hasOwn(catalog?.default ?? {}, message) ? catalog.default[message] : '操作未完成，请核对当前工序、工位和输入内容后重试。');
            }
        } finally {
            pending.current = false;
            setBusy(false);
        }
    }

    return (
        <AnimatedDrawer open title={action.title} onClose={() => { if (!pending.current) onClose(); }}>
            <form className="mes-form mes-numeric" onSubmit={submit}>
                {action.context && <p className="mes-muted">{action.context}</p>}
                {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                <fieldset disabled={busy} className="mes-form">
                    {rework && <fieldset hidden={Boolean(challenge)} disabled={Boolean(challenge)} className={challenge ? 'hidden' : 'mes-form'}>
                        {action.fields}
                        {limitWarning && <>
                            <InlineAlert tone="warning" title="已达到返工次数上限">{limitWarning}</InlineAlert>
                            <Input name="max_rework_override_reason" label="超限返工原因" maxLength={1500} required pattern=".*\S.*" />
                        </>}
                    </fieldset>}
                    {challenge ? (
                        <>
                            {rework && <p>复测工序 {challenge.body.step} · 报告 #{challenge.body.report_id} · {challenge.body.reason}
                                {challenge.body.max_rework_override_reason && ` · 超限原因 ${challenge.body.max_rework_override_reason}`}</p>}
                            {rework && <RecheckSignatureSummary body={challenge.body} target={action.reworkTarget} />}
                            <p>{time > 0 ? `本人签字核验剩余 ${time} 秒` : '签字核验已过期。'}</p>
                            <Select label="核验方式" name="quality_method" options={(challenge.methods ?? ['password']).map((method) => ({
                                value: method, label: method === 'pin' ? '个人 PIN' : '个人密码',
                            }))} />
                            <Input key={challenge.challenge} autoFocus type="password" autoComplete="off" label="个人密码 / PIN" name="quality_credential" required maxLength={512} />
                            <Button variant="secondary" onClick={() => { setError(''); setChallenge(null); }}>重新发起核验</Button>
                        </>
                    ) : !rework && action.fields}
                    <Button type="submit" disabled={busy || Boolean(challenge && time === 0)}
                        title={busy ? '正在提交，请稍候' : challenge && time === 0 ? '签字核验已过期，请重新发起核验' : undefined}>
                        {busy ? '正在提交…' : action.prepare && !challenge ? action.prepareLabel ?? '发起本人签字核验' : action.submitLabel ?? action.title}
                    </Button>
                </fieldset>
            </form>
        </AnimatedDrawer>
    );
}

function StationField({ choices = [], station, name = 'station_id', label = '工位', emptyOption }) {
    const wsMap = useContext(WorkstationMapContext);
    const options = choices.filter((choice) => Number(choice?.id ?? choice) > 0)
        .map((choice) => typeof choice === 'object' ? choice : { id: choice });
    const stationLabel = (choice) => {
        if (choice.name) return choice.code ? `${choice.code} · ${choice.name}` : choice.name;
        const found = wsMap.get(String(choice.id));
        return found ? `${found.code} · ${found.name}` : `工位 #${choice.id}`;
    };
    if (options.length === 0 && !emptyOption) return <Input label={`${label} ID`} name={name} type="number" min="1" defaultValue={station} required />;
    return (
        <Select label={label} name={name} defaultValue={station ?? (!emptyOption && options.length === 1 ? options[0].id : '')} required={!emptyOption}>
            {emptyOption ? <option value="">{emptyOption}</option> : options.length > 1 && <option value="" disabled>请选择工位</option>}
            {options.map((choice) => <option key={choice.id} value={choice.id}>{stationLabel(choice)}</option>)}
        </Select>
    );
}

function FrozenRoute({ route = {} }) {
    const version = route.route_version ?? route.version;
    return <>{route.revision != null && <Badge>锁定版本 {route.revision}</Badge>}{version != null && <Badge tone="info">冻结路线 V{version}</Badge>}</>;
}

function UnitState({ unit, selected, data }) {
    const [label, tone] = unitStates[unit.status] ?? ['已建台', 'neutral'];
    return (
        <>
            <Badge tone={tone}><span className="size-1.5 rounded-full bg-current" />{label}</Badge>
            {Number(unit.open_shortages_count) > 0 && <Badge tone="warning">欠料 {unit.open_shortages_count}</Badge>}
            {selected && unit.status !== 'blocked' && data.holds?.some((hold) => !hold.cleared_at) && <Badge tone="danger">冻结</Badge>}
            {(unit.fqc_at || (selected && data.fqc?.passed)) && <Badge tone="ok">FQC 已放行</Badge>}
        </>
    );
}

function SemiFinishedStock({ unit, locations, loading, setAction }) {
    if (unit.semi_finished_stock) return <SemiFinishedReceipt receipt={unit.semi_finished_stock} />;
    if (!unit.can_store_semi_finished) return null;
    if (!locations?.length) return <NoSemiFinishedLocations />;
    return <div className="mes-button-row">
        <Button disabled={loading} title={loading ? '正在读取流转卡，请稍候' : undefined} onClick={() => setAction({
            title: '办理半成品入库', context: serial(unit), path: `${MES_API}/execution/units/${unit.id}/semi-finished-store`, receipt: true,
            fields: <SemiFinishedLocationField locations={locations} />,
            body: (fields) => {
                const code = fields.location_code.trim();
                if (!code) throw new Error('请扫描或输入半成品库位码。');
                return { location_code: code };
            },
            submitLabel: '确认入库', success: '半成品已入库。',
        })}><ScanLine size={14} aria-hidden="true" />办理半成品入库</Button>
    </div>;
}

function SemiFinishedPutaway({ data, loading, setAction, onTab, onStep }) {
    const { order, route, unit, fqc } = data;
    if (order.is_preassembly_branch) return <Card title="预装件交接">
        <p>支线工单完工后，请在「半成品与预装工作台」的预装批次中办理交接。</p>
    </Card>;
    const packStep = route.steps?.find((step) => step.traveler?.pack_to_stock);
    const needsPacking = packStep && data.steps?.some((step) => same(step.number, packStep.number) && step.state !== 'completed');
    let content;
    if (unit.semi_finished_stock || unit.can_store_semi_finished) {
        content = <SemiFinishedStock locations={data.semi_finished_locations} {...{ unit, loading, setAction }} />;
    } else if (route.fqc?.length && !fqc?.passed) {
        content = <div className="mes-button-row">
            <Badge tone="warning">待 FQC 放行</Badge>
            <Button variant="secondary" onClick={() => onTab('quality')}>前往质量与返工</Button>
        </div>;
    } else if (needsPacking && data.packing?.state === 'sealed') {
        content = <div className="mes-button-row">
            <span>封装完成，请确认包装工序完工后扫描半成品库位码。</span>
            <Button variant="secondary" onClick={() => { onStep(packStep.number); onTab('steps'); }}>前往包装工序</Button>
        </div>;
    } else {
        content = <p className="mes-muted">{unit.semi_finished_stock_reason || '请确认工序已全部完成，并由有入库权限的人员扫描半成品库位码。'}</p>;
    }
    return <Card title="半成品入库">{content}</Card>;
}

function ReprintFields({ label, station }) {
    const [mode, setMode] = useState(label?.can_reprint ? 'readable' : 'unreadable');
    return (
        <>
            <Select label="旧标签状态" name="mode" value={mode} onChange={(event) => setMode(event.target.value)}>
                {label?.can_reprint && <option value="readable">可读 · 回扫旧标签</option>}
                {label?.can_verify && <option value="unreadable">损坏 · 主管核验</option>}
            </Select>
            <StationField key={mode} choices={label?.reprint_stations?.[mode]} station={station} />
            {mode === 'readable' ? <Input label="回扫旧标签" name="scan" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} />
                : <Input label="核验凭据 / 证据编号" name="evidence" required maxLength={500} />}
            <Input label="重打原因" name="reason" required maxLength={500} />
        </>
    );
}

function LabelDownloads({ orderId, unitIds, result }) {
    const groups = [];
    for (let offset = 0; offset < unitIds.length; offset += labelPrintLimit) {
        groups.push(unitIds.slice(offset, offset + labelPrintLimit));
    }
    return groups.map((ids, index) => {
        const suffix = groups.length > 1 ? ` · 第 ${index + 1} 批（${ids.length} 张）` : '';
        const pdf = (groups.length === 1 && result?.label_pdf_url) || `${orders}/${orderId}/labels/pdf?unit_ids=${ids.join(',')}`;
        const zpl = (groups.length === 1 && result?.label_zpl_url) || `${orders}/${orderId}/labels/zpl?unit_ids=${ids.join(',')}`;
        return <div className="mes-button-row" key={ids[0]}>
            <a className="mes-button mes-button--primary" href={appPath(pdf)} target="_blank" rel="noreferrer">
                <Printer size={16} aria-hidden="true" />{result ? '批量打印本次 SN 标签 (PDF)' : '批量打印标签 (PDF)'}{suffix}
            </a>
            <a className="mes-button mes-button--secondary" href={appPath(zpl)} target="_blank" rel="noreferrer">
                <Download size={16} aria-hidden="true" />下载 ZPL 批量标签{suffix}
            </a>
        </div>;
    });
}

const UNIT_PAGE_SIZE = 50;

function UnitWindow({ units, label, children }) {
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const large = units.length > UNIT_PAGE_SIZE;
    const matches = useMemo(() => {
        const needle = query.trim().toLowerCase();
        if (!large || !needle) return units;
        return units.filter((row) => [row.sn, row.serial_no, row.psn, row.id]
            .some((code) => code != null && String(code).toLowerCase().includes(needle)));
    }, [units, large, query]);
    const pages = Math.max(1, Math.ceil(matches.length / UNIT_PAGE_SIZE));
    const current = Math.min(page, pages);
    return <>
        {large && <div className="mes-button-row">
            <Input type="search" aria-label={label} placeholder="搜索 SN / PSN" value={query}
                onChange={(event) => { setQuery(event.target.value); setPage(1); }} />
            <Button variant="secondary" disabled={current <= 1} onClick={() => setPage(current - 1)}>上一页</Button>
            <span aria-live="polite">第 {current} / {pages} 页 · 共 {matches.length} 台</span>
            <Button variant="secondary" disabled={current >= pages} onClick={() => setPage(current + 1)}>下一页</Button>
        </div>}
        {children(matches.slice((current - 1) * UNIT_PAGE_SIZE, current * UNIT_PAGE_SIZE))}
    </>;
}

function BatchLabelPicker({ orderId, units, hasTemplate }) {
    const [selected, setSelected] = useState(() => new Set());
    const printable = units.filter(canPrintUnit);
    const selectedIds = printable.filter((unit) => selected.has(unit.id)).map((unit) => unit.id);
    const unconfirmedIds = printable.filter((unit) => unit.label_confirmed === false).map((unit) => unit.id);

    return <div className="mes-stack">
        {hasTemplate === false && <InlineAlert tone="warning">请管理员配置包含条码或二维码的整机标签模板。</InlineAlert>}
        <div className="mes-button-row">
            <Button variant="secondary" disabled={!unconfirmedIds.length} title={!unconfirmedIds.length ? '没有可打印的未贴码设备' : undefined}
                onClick={() => setSelected(new Set(unconfirmedIds))}>全选未贴码</Button>
            <Button variant="secondary" disabled={!printable.length} title={!printable.length ? '没有可打印的在制设备' : undefined}
                onClick={() => setSelected(new Set(printable.map((unit) => unit.id)))}>全选在制</Button>
            <Button variant="ghost" disabled={!selectedIds.length} title={!selectedIds.length ? '尚未选择设备' : undefined} onClick={() => setSelected(new Set())}>清空选择</Button>
        </div>
        {units.length > UNIT_PAGE_SIZE && <p className="mes-muted">全选应用于整张工单，翻页和搜索会保留已选设备。</p>}
        <UnitWindow units={units} label="搜索标签设备">{(visible) => <ul className="max-h-64 overflow-y-auto divide-y divide-slate-200 border-y border-slate-200" aria-label="设备标签">
            {visible.map((unit) => <li key={unit.id}>
                <label className="flex min-h-11 flex-wrap items-center gap-3 px-2 py-2">
                    <input type="checkbox" className="shrink-0" checked={canPrintUnit(unit) && selected.has(unit.id)} disabled={!canPrintUnit(unit)}
                        onChange={(event) => {
                            const { checked } = event.currentTarget;
                            setSelected((previous) => {
                                const next = new Set(previous);
                                if (checked) next.add(unit.id);
                                else next.delete(unit.id);
                                return next;
                            });
                        }} />
                    <strong className="mes-numeric min-w-0 flex-1 break-all">{serial(unit) ?? `设备 #${unit.id}`}</strong>
                    <Badge className="shrink-0" tone={unitStates[unit.status]?.[1]}>{unitStates[unit.status]?.[0] ?? '状态未知'}</Badge>
                    {typeof unit.label_confirmed === 'boolean' &&
                        <Badge className="shrink-0" tone={unit.label_confirmed ? 'ok' : 'warning'}>{unit.label_confirmed ? '已回扫' : '未贴码'}</Badge>}
                </label>
            </li>)}
        </ul>}</UnitWindow>
        <p className="mes-muted" aria-live="polite">已选 {selectedIds.length} 台</p>
        {hasTemplate !== false && <LabelDownloads orderId={orderId} unitIds={selectedIds} />}
    </div>;
}

function BatchLaunchResult({ orderId, result }) {
    const { toast } = useToast();
    const codes = result.units.map(serial).join('\n');
    const codeList = useRef(null);
    async function copyCodes() {
        try {
            await navigator.clipboard.writeText(codes);
            toast('已复制生成的编号。', { tone: 'ok' });
        } catch {
            codeList.current?.focus();
            codeList.current?.select();
            toast('已选中全部编号，请手动复制。');
        }
    }

    return <div className="mes-stack">
        <div className="mes-button-row">
            <p>已生成 {result.count} 台 · 还可生成 {result.launch_capacity} 台</p>
            <Button variant="secondary" onClick={copyCodes}>复制全部编号</Button>
        </div>
        <textarea className="mes-input mes-numeric" aria-label="本次生成的编号" rows={Math.min(result.count, 8)}
            readOnly ref={codeList} value={codes} />
        <LabelDownloads orderId={orderId} unitIds={result.unit_ids} result={result} />
    </div>;
}

function TravelerContent({ data, orderId, tab, loading, selectUnit, onStep, onTab, reload, reloadPhoto, onBatchResult }) {
    const { toast } = useToast();
    const auth = useAuth();
    const canManageLotSequences = auth.role === 'admin' || auth.can('execution.engineer') || auth.can('tab:production');
    const [action, setActionState] = useState(null);
    const [preview, setPreview] = useState(null);
    const [printLabels, setPrintLabels] = useState(false);
    const [materialRevision, setMaterialRevision] = useState(0);
    const { order, unit, unit_label: label, route = {}, current } = data;
    const semiFinished = route.end_mode === 'semi_finished' || order.is_preassembly_branch;
    const showPacking = !semiFinished || (!order.is_preassembly_branch && route.steps?.some((step) => step.traveler?.pack_to_stock));
    const tabList = showPacking ? tabs : tabs.map((entry) => entry.value === 'packing'
        ? { ...entry, label: order.is_preassembly_branch ? '预装件交接' : '半成品入库' } : entry);
    const product = order.productType ?? order.product_type;
    const progress = data.steps?.find((row) => same(row.number, current?.number));
    const labelStep = route.steps?.find((step) => step.actions?.some((row) => row.kind === 'unit_label_confirm'));
    const entry = labelStep ?? route.steps?.find((step) => !step.actions?.some((row) => row.kind === 'order_preparation'));
    const entryProgress = data.steps?.find((row) => same(row.number, entry?.number));
    const launchLimit = Math.min(500, Number(data.launch_capacity));
    const bind = progress?.actions?.find((row) => row.kind === 'bind_final_sn');
    const pass = bind && data.passes?.findLast((row) => !row.invalidated_at && same(row.step_no, progress.number) && same(row.cycle, progress.cycle));
    const pendingSn = label?.pending_final_sn ?? progress?.pending_final_sn ?? fromJson(pass?.production_record).pending_final_sn;
    const identity = { unit_id: unit?.id, step: current?.number, cycle: progress?.cycle, release: progress?.release ?? order.execution_release_id };
    const unitPath = `${orders}/units/${unit?.id}`;
    const station = progress?.station_id ?? (progress?.station_choices?.length === 1 ? progress.station_choices[0] : undefined);
    const stationField = <StationField choices={progress?.station_choices} station={station} />;
    const operate = auth.can('execution.operate');
    const scope = `${unit?.id}:${current?.number}:${progress?.cycle}`;
    useEffect(() => { setPreview(null); }, [scope]);
    const receipt = usePhotoReceipt(preview, data.inspections?.find((row) => same(row.step, current?.number)), reloadPhoto);
    const setAction = (config) => setActionState(config ? { ...config, scope } : null);
    const wsMap = new Map((data.workstations ?? []).map((ws) => [String(ws.id), ws]));

    function finishAction(config, result) {
        setAction(null);
        config.onSuccess?.(result);
        if (config.path.includes('/shortages') || config.path === `${orders}/execution/bind` || config.path === `${orders}/execution/remove`) {
            setMaterialRevision((value) => value + 1);
        }
        if (config.refresh !== false) reload();
        if (config.notify !== false) toast(config.success ?? '作业记录已保存。', { tone: 'ok' });
    }

    function labelAction(kind, title, fields, body, extra = {}) {
        setAction({ title, path: `${unitPath}/${kind}`, context: serial(unit), fields, body, ...extra });
    }

    function openBatchLaunch() {
        setAction({
            title: '批量生成 SN', path: `${orders}/${orderId}/units/batch-launch`, idempotent: true, receipt: true, notify: false,
            fields: <>
                <p>计划 {order.planned_qty} 台 · 已生成 {data.units?.length ?? 0} 台 · 还可生成 {data.launch_capacity} 台</p>
                <Input label="本次生成台数" name="quantity" type="number" min="1" max={launchLimit} defaultValue={launchLimit} required />
                <label className="mes-field">指定 SN / 过程码清单（选填，每行一个）
                    <textarea className="mes-input" name="serials" rows={5} />
                </label>
                <StationField label={data.requires_label ? '贴标工位' : '首道工位'} choices={entry?.stations ?? (entry?.station ? [entry.station] : [])}
                    emptyOption={data.requires_label ? '不限贴标工位（任一合法工位扫码确认）' : '按工艺路线分配工位'} />
                {canManageLotSequences && <Link className="text-teal-800 underline" to={`/settings?tab=lot-sequences${product?.id ? `&product_id=${product.id}` : ''}&purpose=${data.requires_label ? 'unit_serial' : 'process_serial'}&create=1`}>前往配置发号规则</Link>}
            </>,
            body: (fields) => {
                const quantity = Number(fields.quantity);
                const serials = fields.serials.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
                if (!Number.isInteger(quantity) || quantity < 1 || quantity > launchLimit) {
                    throw new Error(`本次生成台数须为 1 到 ${launchLimit} 之间的整数。`);
                }
                if (serials.length && serials.length !== quantity) {
                    throw new Error(`清单有 ${serials.length} 个编号，请将生成台数调整为一致的数量。`);
                }
                return {
                    quantity: serials.length || quantity,
                    ...(serials.length > 0 && { serials }),
                    ...(fields.station_id && { station_id: Number(fields.station_id) }),
                };
            },
            onSuccess: onBatchResult,
        });
    }

    function openPreparation(prep) {
        setAction({
            title: '确认工单准备', path: `${orders}/${orderId}/preparations`, receipt: true, context: prep.name, success: '工单准备已确认。',
            fields: <>
                <p>{prep.text}</p>
                <StationField choices={prep.step?.stations ?? (prep.step?.station ? [prep.step.station] : [])} label="准备工位" />
            </>,
            body: (fields) => ({ release_id: order.execution_release_id, action_id: prep.id, station_id: Number(fields.station_id) }),
        });
    }

    const orderClosed = ['done', 'completed', 'cancelled', 'rejected'].includes(order.status?.toLowerCase());
    const loadingHint = loading ? '正在读取流转卡，请稍候' : undefined;
    const launchHint = loadingHint ?? (orderClosed ? '工单已结束，不能继续发号建台'
        : launchLimit === 0 ? '工单已无可建台数量，请核对计划数量和已发号台数' : undefined);
    useWorkbenchCommands([
        ...tabList.map((entry, index) => ({
            id: `traveler:tab:${entry.value}`, group: '电子流转卡 · 页签', title: `切换到「${entry.label}」`, icon: entry.icon,
            hint: entry.value === tab ? '当前页签' : undefined, keywords: `${entry.label} ${index + 1}`, run: () => onTab(entry.value),
        })),
        data.can_batch_launch && launchLimit > 0 && { id: 'traveler:batch-launch', group: '电子流转卡', title: '批量生成 SN', icon: ScanLine,
            disabled: loading, run: openBatchLaunch },
        data.can_print_labels && data.units?.length > 0 && { id: 'traveler:print', group: '电子流转卡', title: '批量打印标签', icon: Printer,
            shortcut: 'p', disabled: loading, run: () => setPrintLabels(true) },
    ]);

    return (
        <WorkstationMapContext.Provider value={wsMap}>
            <Card>
                <div className="grid gap-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="grid gap-1">
                            <h2 className="mes-mono text-lg font-bold">{order.order_no}</h2>
                            <ErpOrderBadges order={order} />
                            <p>{product?.name ?? product?.code ?? '—'} · {order.line?.name ?? order.line?.code ?? '未分配产线'}</p>
                        </div>
                        <div className="mes-button-row">
                            <FrozenRoute route={route} />
                            {Number(unit?.open_shortages_count) > 0 && <Badge tone="warning">欠料 {unit.open_shortages_count}</Badge>}
                            {order.customer_order_no && (
                                <Link className="mes-button mes-button--ghost" to={`/planning?${new URLSearchParams({ q: order.customer_order_no })}`}>
                                    销售单 {order.customer_order_no}
                                </Link>
                            )}
                        </div>
                    </div>
                    {data.units?.length > 0 && (
                        <div className="grid gap-2 border-t border-slate-200 pt-3">
                            <UnitWindow units={data.units} label="搜索工单设备">{(visible) => (
                                <Select label="单台 SN / PSN" value={unit?.id ?? ''} onChange={(event) => selectUnit(event.target.value)} disabled={loading}>
                                    {unit && !visible.some((row) => same(row.id, unit.id)) &&
                                        <option value={unit.id} disabled>当前 · {serial(unit) ?? unit.id}</option>}
                                    {visible.map((row) => <option key={row.id} value={row.id}>
                                        {serial(row) ?? `单台 #${row.id}`}{row.psn && row.psn !== serial(row) ? ` · ${row.psn}` : ''}
                                        {row.status === 'blocked' ? ' · 冻结' : ''}{Number(row.open_shortages_count) > 0 ? ` · 欠料 ${row.open_shortages_count}` : ''}
                                    </option>)}
                                </Select>
                            )}</UnitWindow>
                            {data.units.length <= 8 && (
                                <div className="mes-button-row" role="group" aria-label="单台快捷切换">
                                    {data.units.map((row) => {
                                        const selected = same(row.id, unit?.id);
                                        return <Button key={row.id} variant={selected ? 'primary' : 'secondary'} aria-pressed={selected} disabled={loading} title={loadingHint} onClick={() => selectUnit(row.id)}>
                                            <span className="mes-mono">{serial(row) ?? `#${row.id}`}</span><UnitState unit={row} selected={selected} data={data} />
                                        </Button>;
                                    })}
                                </div>
                            )}
                            {unit && data.units.length > 8 && <div className="mes-button-row"><UnitState unit={unit} selected data={data} /></div>}
                        </div>
                    )}
                    {unit && tab !== 'packing' && !order.is_preassembly_branch
                        && <SemiFinishedStock locations={data.semi_finished_locations} {...{ unit, loading, setAction }} />}
                    <div className="mes-button-row">
                        {data.can_batch_launch && launchLimit > 0 && <Button disabled={loading} title={loadingHint} onClick={openBatchLaunch}><ScanLine size={14} aria-hidden="true" />批量生成 SN</Button>}
                        {data.can_print_labels && data.units?.length > 0 && <Button variant="secondary" disabled={loading} title={loadingHint ?? '批量打印标签（P）'} onClick={() => setPrintLabels(true)}><Printer size={14} aria-hidden="true" />批量打印标签</Button>}
                        {!loading && auth.can('view work orders') && (unit?.sn || unit?.serial_no) && (
                            <a className="mes-button mes-button--secondary" target="_blank" rel="noopener"
                                href={`${MES_API}/trace/factory-test-report?${new URLSearchParams({ q: serial(unit) })}`}>
                                <Download size={14} aria-hidden="true" />出厂测试报告 PDF
                            </a>
                        )}
                        {operate && <Button variant="secondary" disabled={Boolean(launchHint)} title={launchHint} onClick={() => setAction({
                            title: '首站发号/建台', path: `${orders}/${orderId}/units/launch`, idempotent: true, refresh: false,
                            fields: <>
                                <StationField choices={entryProgress?.station_choices} station={entryProgress?.station_id} />
                                <Input name={labelStep ? 'sn' : 'psn'} label={labelStep ? '最终 SN' : '过程码 PSN'} scanner maxLength={UNIT_IDENTIFIER_MAX_LENGTH} placeholder="留空按发号规则生成" />
                                {canManageLotSequences && <p className="mes-muted">
                                    留空时系统按产品或全局默认规则发号。
                                    <Link className="text-teal-800 underline" to={`/settings?tab=lot-sequences${product?.id ? `&product_id=${product.id}` : ''}&purpose=${labelStep ? 'unit_serial' : 'process_serial'}&create=1`}>前往配置发号规则</Link>
                                </p>}
                            </>,
                            body: (fields) => ({ station_id: fields.station_id, psn: optional(fields.psn), sn: optional(fields.sn) }),
                            onSuccess: (result) => selectUnit(result.id),
                        })}><ScanLine size={14} aria-hidden="true" />首站发号/建台</Button>}
                        {operate && launchLimit === 0 && <span className="mes-muted">工单已无可建台数量，请核对计划数量和已发号台数。</span>}
                        {label?.can_print && <a className="mes-button mes-button--secondary" href={appPath(`/packaging/labels/serial-unit/${unit.id}/pdf?station_id=${label.station_id ?? station ?? ''}`)} target="_blank" rel="noreferrer">打印首张 SN 标签</a>}
                        {label?.can_confirm && <Button variant="secondary" disabled={loading} title={loadingHint} onClick={() => labelAction(
                            'label-confirm', '贴码回扫确认', <><StationField choices={label.reprint_stations?.readable} station={label.station_id ?? station} /><Input label="实物标签条码" name="scan" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} /></>,
                            (fields) => fields,
                        )}>贴码回扫确认</Button>}
                        {(label?.can_reprint || label?.can_verify) && <Button variant="secondary" disabled={loading} title={loadingHint} onClick={() => labelAction(
                            'label-reprint', '授权重打标签', <ReprintFields label={label} station={label.station_id ?? station} />,
                            (fields) => fields, { idempotent: true, onSuccess: (result) => setPreview({ title: '已授权重打标签', links: [['下载 PDF 标签', result.pdf], ['下载 ZPL 标签', result.zpl]] }) },
                        )}>授权重打标签</Button>}
                        {operate && unit && !unit.sn && !unit.serial_no && bind && !pendingSn && <Button variant="secondary" disabled={loading} title={loadingHint} onClick={() => labelAction(
                            'bind-final-sn', '中途绑最终 SN', <>{stationField}<Input label="实物 PSN" name="psn" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} />
                                <Input label="最终 SN" name="code" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} /></>,
                            (fields) => ({ ...identity, ...fields, action_id: bind.id }),
                        )}>中途绑最终 SN</Button>}
                        {operate && unit && !unit.sn && !unit.serial_no && bind && pendingSn && <>
                            <span>待回扫最终 SN · {pendingSn}</span>
                            <Button disabled={loading} title={loadingHint} onClick={() => labelAction(
                                'bind-final-sn', '回扫确认最终 SN', <>{stationField}
                                    <Input label="最终 SN 回扫" name="rescan" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} /></>,
                                (fields) => ({ ...identity, ...fields, code: pendingSn, action_id: bind.id }),
                            )}>回扫确认最终 SN</Button>
                            <Button variant="secondary" disabled={loading} title={loadingHint} onClick={() => setAction({
                                title: '取消待确认 SN', path: `${unitPath}/label-cancel`, receipt: true,
                                fields: <>{stationField}<p>确认取消本台预留的最终 SN {pendingSn}？</p></>,
                                body: (fields) => ({ ...identity, ...fields, kind: 'cancel_bind_final_sn' }),
                            })}>取消待确认 SN</Button>
                        </>}
                    </div>
                </div>
            </Card>
            <Card><div className="flex items-start gap-2"><ClipboardCheck className="mt-2 shrink-0 text-[var(--rd-ink-3)]" size={16} aria-hidden="true" />
                <div className="min-w-0 flex-1"><OrderReadiness orderId={orderId} revision={materialRevision} collapsible /></div></div></Card>
            {data.preparations?.length > 0 && <Card title="贴码前工单准备">
                <ul className="divide-y divide-slate-200">
                    {data.preparations.map((prep) => <li className="grid gap-2 py-3" key={prep.id}>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <strong>{prep.name}</strong>
                            <Badge tone={prep.performed_at ? 'ok' : prep.current ? 'warning' : 'neutral'}>
                                {prep.performed_at ? '已完成' : prep.current ? '待确认' : '待准备'}
                            </Badge>
                        </div>
                        <p>{prep.text}</p>
                        {prep.performed_at && <p className="mes-muted">{[prep.person, prep.workstation, formatDateTime(prep.performed_at)].filter(Boolean).join(' · ')}</p>}
                        {operate && prep.current && !prep.performed_at && <div>
                            <Button variant="secondary" disabled={loading} title={loadingHint} onClick={() => openPreparation(prep)}>确认准备完成</Button>
                        </div>}
                    </li>)}
                </ul>
            </Card>}
            <Card title="冻结工艺路线">
                <TravelerDagStrip graph={data.graph} steps={data.steps} selected={current?.number} disabled={loading || !unit} onSelect={onStep} />
            </Card>
            {unit && <UnitShortages key={unit.id} revision={materialRevision} {...{ data, identity, auth, loading, setAction }} />}
            <AnimatedTabs id="traveler" label="流转卡页签" tabs={tabList} value={tab} onChange={onTab} />
            {loading && <p className="sr-only" role="status">正在读取选中的流转记录…</p>}
            {!loading && !unit && <EmptyState title="本工单尚无单台" description="在首站发号建台后查看单台工序和作业记录。" />}
            {unit && (
                <motion.div key={tab} className={`mes-stack ${loading ? 'opacity-60' : ''}`} role="tabpanel"
                    id={`traveler-panel-${tab}`} aria-labelledby={`traveler-tab-${tab}`} aria-busy={loading} inert={loading}
                    initial={{ opacity: 0, y: 6 }} animate={{ opacity: 1, y: 0 }} transition={{ duration: 0.16, ease: [0.2, 0.8, 0.2, 1] }}>
                    {current && <div className="flex flex-wrap items-center gap-2"><h2 className="text-[14px] font-bold">工序 {current.number} · {current.name}</h2><Badge tone="indigo">第 {progress?.cycle ?? 1} 轮</Badge></div>}
                    {tab === 'steps' && <ExecutionPanel key={scope} {...{ data, identity, progress, stationField, operate, setAction, setPreview }} />}
                    {tab === 'materials' && <MaterialsPanel key={scope} {...{ data, identity, progress, stationField, operate, setAction }} />}
                    {tab === 'testing' && <TestingPanel key={scope} {...{ data, identity, progress, stationField, setAction, auth, orderId, reload }} />}
                    {tab === 'quality' && <QualityPanel key={scope} {...{ data, identity, operate, auth, setAction, reload, onTab }} />}
                    {tab === 'packing' && showPacking && <PackingPanel key={scope} {...{ data, identity, operate, setAction, reload }} />}
                    {tab === 'packing' && semiFinished && <SemiFinishedPutaway {...{ data, loading, setAction, onTab, onStep }} />}
                </motion.div>
            )}
            {!loading && action?.scope === scope && <ActionDialog key={`${scope}:${action.title}`} action={action} onClose={() => setAction(null)} onDone={finishAction} />}
            <AnimatedModal open={printLabels} title="批量打印标签" onClose={() => setPrintLabels(false)}>
                {printLabels && <BatchLabelPicker orderId={orderId} units={data.units ?? []} hasTemplate={data.has_label_template} />}
            </AnimatedModal>
            <AnimatedModal open={Boolean(preview)} title={preview?.title} onClose={() => {
                if (preview?.token && !receipt.received) receipt.refresh();
                setPreview(null);
            }}>
                {preview?.url && <img className="max-h-[65vh] w-full object-contain" src={appPath(preview.url)} alt={preview.title} />}
                {preview?.token && <MobilePhotoPreview preview={preview} received={receipt.received} expired={receipt.expired} />}
                {preview?.links?.map(([name, url]) => url && <a className="mes-button mes-button--secondary mr-2" key={name} href={appPath(url)} target="_blank" rel="noreferrer"><Printer size={16} />{name}</a>)}
            </AnimatedModal>
        </WorkstationMapContext.Provider>
    );
}

const shortageStates = { pending: ['待主管审批', 'info'], rejected: ['已驳回', 'danger'], open: ['待补齐', 'warning'], resolved: ['已补齐', 'ok'], cancelled: ['已撤销', 'neutral'] };
const remainingQty = (row) => Number(row.remaining_qty ?? (Number(row.qty_short) - Number(row.qty_resolved ?? 0)).toFixed(4));

function shortageOptions(data, rows, step) {
    const bom = data.remaining_bom ?? [];
    return bom.map((item, index) => {
        const reserved = rows.filter((row) => row.status === 'open' && same(row.step_no, step) && same(row.material_id, item.id)
            && (row.material_revision ?? null) === (item.revision ?? null)).reduce((sum, row) => sum + remainingQty(row), 0);
        const quantity = Number((Number(item.required) - Number(item.installed ?? 0) - reserved).toFixed(4));
        const value = bom.some((other, i) => i !== index && same(other.id, item.id)) ? `${item.id}-${index}` : String(item.id);
        const label = [item.code, item.name, item.revision && `版本 ${item.revision}`, `可放行 ${quantity}`].filter(Boolean).join(' · ');
        return { value, label, item, quantity };
    }).filter(({ quantity }) => quantity > 0);
}

function AuthorizeShortageFields({ options }) {
    const [selected, setSelected] = useState(options[0].value);
    const [kind, setKind] = useState('missing_material');
    const { item, quantity } = options.find((option) => option.value === selected);
    const deferred = kind === 'deferred_sn';
    return <>
        <Select label="工序物料" name="material_id" value={selected} options={options} required
            onChange={(event) => { setSelected(event.target.value); setKind('missing_material'); }} />
        <Select label="放行类型" name="kind" required value={kind} onChange={(event) => setKind(event.target.value)}>
            <option value="missing_material">欠料放行</option>
            <option value="deferred_sn" disabled={item.tracking_type !== 'serial' || quantity < 1}>待补录 SN</option>
        </Select>
        <Input key={`${selected}:${kind}`} label="放行数量" name="qty_short" type="number" required
            min={deferred ? 1 : 0.0001} step={deferred ? 1 : 0.0001} max={deferred ? Math.floor(quantity) : quantity}
            defaultValue={Math.min(1, quantity)} />
        <Input name="reason" label="放行原因" maxLength={1500} required pattern=".*\S.*" />
    </>;
}

function UnitShortages({ data, identity, auth, loading, revision, setAction }) {
    const { unit } = data;
    const path = `${orders}/units/${unit.id}/shortages`;
    const resource = usePolledResource(({ signal }) => api(`${path}?status=all`, { signal }), {
        deps: [unit.id, revision], intervalMs: 0,
    });
    const rows = Array.isArray(resource.data?.data) ? resource.data.data : [];
    const canAuthorize = ['admin', 'supervisor'].includes(auth.role) || auth.can('execution.supervise') || auth.can('execution.quality');
    const canResolve = canAuthorize || auth.can('execution.operate');
    const loadingHint = loading || resource.loading ? '正在读取欠料记录，请稍候' : undefined;
    const unavailableHint = loadingHint ?? (resource.error ? '欠料记录读取失败，请先刷新欠料' : undefined);
    const unavailable = Boolean(unavailableHint);
    const editable = !['completed', 'scrapped', 'shipped'].includes(unit.status) && !data.packing?.packed_at;
    const options = shortageOptions(data, rows, identity.step);
    const authorizeHint = unavailableHint ?? (!identity.step ? '请先选择工序' : !options.length ? '当前工序没有可放行的缺件' : undefined);
    const previousCycle = (row) => {
        const step = data.steps?.find((step) => same(step.number, row.step_no));
        return step?.cycle != null && row.cycle != null && !same(step.cycle, row.cycle);
    };

    function authorize() {
        setAction({
            title: '新增欠料放行', path, receipt: true, context: `${serial(unit)} · 工序 ${identity.step}`,
            fields: <AuthorizeShortageFields options={options} />,
            body: (values) => {
                const { item } = options.find((option) => option.value === values.material_id);
                return {
                    step_no: identity.step, cycle: identity.cycle, release: identity.release, material_id: item.id,
                    material_revision: item.revision ?? null, kind: values.kind, qty_short: Number(values.qty_short), reason: values.reason.trim(),
                };
            },
            success: '欠料放行已登记。',
        });
    }

    function decide(row, approve) {
        setAction({
            title: approve ? '批准放行' : '驳回欠料申请', receipt: true,
            path: `${orders}/units/shortages/${row.id}/${approve ? 'approve' : 'reject'}`,
            context: `${serial(unit)} · 工序 ${row.step_no} · ${row.material_code} · 申请数量 ${row.qty_short}`,
            fields: approve ? <p>确认批准本次欠料放行？批准后须在终检前补齐。申请原因 · {row.reason}</p>
                : <Input name="reason" label="驳回原因" required maxLength={1500} pattern=".*\S.*" />,
            body: (values) => approve ? {} : { reason: values.reason.trim() },
            success: approve ? '已批准欠料放行。' : '已驳回欠料申请。',
        });
    }

    function change(row, resolve) {
        const progress = data.steps?.find((step) => same(step.number, row.step_no));
        const deferred = row.kind === 'deferred_sn';
        const remaining = remainingQty(row);
        setAction({
            title: resolve ? '扫码补齐' : '撤销放行', receipt: true,
            path: `${orders}/shortages/${row.id}/${resolve ? 'resolve' : 'cancel'}`,
            context: `${serial(unit)} · 工序 ${row.step_no} · ${row.material_code} · 剩余 ${remaining}`,
            fields: resolve ? <>
                <StationField choices={progress?.station_choices} station={progress?.station_id} label="补料工位" emptyOption="使用本台已认领工位" />
                <Input name="quantity" label="本次补齐数量" type="number" min="0.0001" max={remaining} step="0.0001"
                    readOnly={deferred} defaultValue={deferred ? 1 : remaining} required />
                <Input name="scanned_identifier" label={deferred ? '扫描零件 SN' : '扫描批次或零件 SN'}
                    scanner maxLength={UNIT_IDENTIFIER_MAX_LENGTH} required pattern=".*\S.*" />
            </> : <Input name="reason" label="撤销原因" required maxLength={1500} pattern=".*\S.*" />,
            body: (values) => ({
                unit_id: unit.id, step_no: row.step_no, release: progress?.release,
                ...(resolve ? {
                    cycle: row.cycle, scanned_identifier: values.scanned_identifier.trim(), quantity: Number(values.quantity),
                    ...(values.station_id && { station_id: Number(values.station_id) }),
                } : { reason: values.reason.trim() }),
            }),
            success: resolve ? '补料已登记。' : '欠料放行已撤销。',
        });
    }

    return <Card title="单台欠料与待补录 SN 管控" actions={<div className="mes-button-row">
        <Button variant="secondary" disabled={Boolean(loadingHint)} title={loadingHint} onClick={resource.refresh}>刷新欠料</Button>
        {editable && canAuthorize && <Button disabled={Boolean(authorizeHint)} title={authorizeHint} onClick={authorize}>新增欠料放行</Button>}
    </div>}>
        {resource.error && <InlineAlert tone="danger">读取本台欠料记录失败，请刷新欠料后重试。</InlineAlert>}
        {!unavailable && editable && canAuthorize && <p className="mes-muted">
            {options.length ? `工序 ${identity.step} 有 ${options.length} 项可登记。` : '当前工序没有可放行的缺件。'}可在上方路线中切换工序。
        </p>}
        {!unavailable && !rows.length && <p className="mes-muted">本台暂无欠料或待补录 SN 记录。</p>}
        {resource.loading && <p role="status">正在读取本台欠料记录…</p>}
        {rows.length > 0 && <DataTable label="单台欠料与待补录 SN" rows={rows} searchable={false} columns={[
            { key: 'step_no', label: '工序' },
            { key: 'material_code', label: '物料', render: (row) => [row.material_code, row.material_revision].filter(Boolean).join(' · ') },
            { key: 'kind', label: '类型', value: (row) => row.kind === 'deferred_sn' ? '待补录 SN' : '欠料' },
            { key: 'qty_short', label: '放行数量', numeric: true },
            { key: 'qty_resolved', label: '已补齐', numeric: true },
            { key: 'remaining_qty', label: '待补齐', numeric: true, value: (row) => row.status === 'open' ? remainingQty(row) : 0 },
            { key: 'status', label: '状态', render: (row) => {
                const [label, tone] = shortageStates[row.status] ?? ['待核对', 'neutral'];
                return <Badge tone={tone}>{label}</Badge>;
            } },
            { key: 'reason', label: '原因', render: (row) => <>{row.reason}{row.reject_reason && <p>驳回原因 · {row.reject_reason}</p>}{row.cancel_reason && <p>撤销原因 · {row.cancel_reason}</p>}</> },
            { key: 'actions', label: '操作', sortable: false, render: (row) => row.status === 'pending' && canAuthorize
                ? <div className="mes-button-row">
                    <Button disabled={unavailable || !editable || previousCycle(row)}
                        title={unavailableHint ?? (!editable ? '整机当前状态不允许放行' : previousCycle(row) ? '该申请属于上一轮工序，不能继续放行' : undefined)}
                        onClick={() => decide(row, true)}>批准放行</Button>
                    <Button variant="danger" disabled={unavailable} title={unavailableHint} onClick={() => decide(row, false)}>驳回</Button>
                </div>
                : row.status === 'open' && canResolve
                ? <div className="mes-button-row">
                    {previousCycle(row) ? <span>第 {row.cycle} 轮放行已失效，请联系主管撤销。</span>
                        : editable && <Button disabled={unavailable} title={unavailableHint} onClick={() => change(row, true)}>扫码补齐</Button>}
                    {canAuthorize && <Button variant="danger" disabled={unavailable} title={unavailableHint} onClick={() => change(row, false)}>撤销放行</Button>}
                </div> : '—' },
        ]} />}
    </Card>;
}

function usePhotoReceipt(preview, inspection, reload) {
    const inFlight = useRef(null);
    const expires = preview?.expires ? Date.parse(preview.expires) : Infinity;
    const [expiredAt, setExpiredAt] = useState(null);
    const expired = expiredAt === expires || getServerNow() >= expires;
    const received = preview?.token && inspection?.evidences?.some((photo) => !photo.invalidated_at
        && photo.action_id === preview.actionId && photo.item_id === preview.itemId
        && !preview.existingIds.includes(photo.id));

    useEffect(() => () => {
        inFlight.current?.abort();
        inFlight.current = null;
    }, [preview, reload]);
    const refresh = useCallback(async () => {
        if (inFlight.current) return;
        const controller = new AbortController();
        inFlight.current = controller;
        try {
            await reload(controller.signal);
        } catch {
            // Preserve the QR and retry on the next tick after a transient read failure.
        } finally {
            if (inFlight.current === controller) inFlight.current = null;
        }
    }, [reload]);
    useEffect(() => {
        if (!preview?.token || received || expired) return;
        const delay = expires - getServerNow();
        const timeout = delay <= 2_147_483_647 ? setTimeout(() => setExpiredAt(expires), delay) : null;
        const timer = setInterval(() => {
            if (getServerNow() >= expires) setExpiredAt(expires);
            else refresh();
        }, 2500);
        return () => {
            clearInterval(timer);
            clearTimeout(timeout);
        };
    }, [preview, received, expired, expires, refresh]);
    return { received, expired, refresh };
}

function MobilePhotoPreview({ preview, received, expired }) {
    if (received) return <InlineAlert tone="ok" title="照片已收到">可关闭窗口，返回检验表。</InlineAlert>;
    if (expired) return <InlineAlert tone="warning">二维码已过期，请关闭后重新生成。</InlineAlert>;
    return <div className="grid justify-items-center gap-3">
        {['localhost', '127.0.0.1', '::1', '[::1]'].includes(window.location.hostname) &&
            <InlineAlert tone="warning" title="当前通过本机地址访问">手机扫码无法连通本机地址，请改用局域网 IP 或域名打开后再生成二维码。</InlineAlert>}
        <QrCodeSvg value={preview.token} />
        <p>用手机扫码上传本检验项照片，上传后将自动刷新。</p>
        {preview.expires && <p className="mes-muted">有效至 {new Date(preview.expires).toLocaleString('zh-CN')}</p>}
    </div>;
}

function CheckList({ checks, name = 'checks' }) {
    return checks.map(({ key, label }) => (
        <label key={key} className="flex min-h-9 items-center gap-2">
            <input type="checkbox" name={name} value={key} required className="size-4 accent-teal-700" />{label}
        </label>
    ));
}

function operationFields(step, actions, prior) {
    const meta = step.traveler ?? {};
    if (actions.length) {
        const manual = actions.filter((row) => ['instruction', 'check_item', 'record_field'].includes(row.kind) && !prior[row.id]);
        return {
            checks: manual.filter((row) => row.kind !== 'record_field').map((row) => ({ key: row.id, label: row.name })),
            fields: manual.filter((row) => row.kind === 'record_field').map((row) => ({ key: row.id, label: row.name })),
            manual,
        };
    }
    return {
        checks: [...(step.checks ?? []), ...(step.sop ? ['已阅读作业指导'] : [])].map((label) => ({ key: label, label })),
        fields: meta.fields ?? [], manual: [],
    };
}

function RecordFields({ fields, records = {} }) {
    return fields.map((row) => (
        <Input key={row.key} label={row.label} name={`record-${row.key}`} required maxLength={250} defaultValue={records[row.key]} />
    ));
}

function enteredRecords(values, fields) {
    return Object.fromEntries(fields.map((row) => [row.key, values[`record-${row.key}`]]));
}

function scanFields(rows, prefix) {
    return rows.map((row) => <Input key={row.key} label={row.label ?? row.key} name={`${prefix}-${row.key}`} scanner maxLength={prefix === 'stock' ? 700 : 100} required
        hint={prefix === 'stock' ? `请扫描全部 ${row.quantity} 件，含原件，多个件码用空格分隔` : undefined} />);
}

function CrewCheckinFields({ stationField, people }) {
    const [method, setMethod] = useState('badge');
    const [role, setRole] = useState('assistant');
    return <>
        {stationField}
        <Select name="role" label="协同角色" value={role} onChange={(event) => setRole(event.target.value)}
            options={[{ value: 'assistant', label: '协作者' }, { value: 'guardian', label: '安全监护人' }]} />
        <Select name="method" label="核验方式" value={method} onChange={(event) => setMethod(event.target.value)}
            options={[{ value: 'badge', label: '扫描员工牌' }, { value: 'pin', label: '个人 PIN' }, { value: 'password', label: '个人密码' }]} />
        {method === 'badge' ? <Input name="badge_code" label="协同人员工牌" scanner required maxLength={100} /> : <>
            {people?.length ? <Select name="user_id" label="协同人员" required defaultValue="">
                <option value="" disabled>请选择协作者或监护人</option>
                {people.map((person) => <option key={person.id} value={person.id}>{person.name} · {person.username}</option>)}
            </Select> : <Input name="user_id" label="协同人员账号编号" inputMode="numeric" pattern="[1-9][0-9]*" required
                hint="请向班组长确认账号编号，也可切换为扫描员工牌。" />}
            <Input name="credential" label={method === 'pin' ? '个人 PIN' : '个人密码'} type="password" autoComplete="off" required maxLength={512} />
        </>}
    </>;
}

function formatSpecLine(item) {
    const min = displayInspectionDecimal(item.min, item.precision);
    const max = displayInspectionDecimal(item.max, item.precision);
    const minOp = item.min_inclusive === false ? '>' : '≥';
    const maxOp = item.max_inclusive === false ? '<' : '≤';
    const range = min != null && max != null
        ? (item.min_inclusive === false || item.max_inclusive === false ? `${minOp} ${min} 且 ${maxOp} ${max}` : `${min} 至 ${max}`)
        : min != null ? `${minOp} ${min}` : max != null ? `${maxOp} ${max}` : '';
    return `${item.unit ? `${item.unit} · ` : ''}${range ? `限值 ${range} · ` : ''}最多 ${item.precision ?? 6} 位小数`;
}

function PersonalSignFields({ supervisor, reauth = false }) {
    const [method, setMethod] = useState(reauth ? 'password' : 'session');
    const signer = supervisor ? '主管' : '互检人员';
    return <>
        <Select name="quality_method" label={`${signer}签署核验方式`} value={method} onChange={(event) => setMethod(event.target.value)}>
            {!reauth && <option value="session">当前工作台本人会话</option>}
            <option value="password">个人密码</option>
            <option value="pin">个人 PIN</option>
        </Select>
        {['password', 'pin'].includes(method) && <Input name="quality_credential"
            label={`${signer}${method === 'pin' ? '个人 PIN' : '个人密码'}`} type="password" autoComplete="off" required maxLength={512} />}
    </>;
}

function MutualSignFields({ reauth }) {
    const [method, setMethod] = useState(reauth ? 'password' : 'session');
    const badge = { value: 'badge', label: '互检人员工牌' };
    const credentials = [{ value: 'password', label: '个人密码' }, { value: 'pin', label: '个人 PIN' }];
    const options = reauth ? [...credentials, badge] : [{ value: 'session', label: '当前登录会话' }, badge, ...credentials];
    return <>
        <Select name="quality_method" label="互检人员签署核验方式" options={options} value={method} onChange={(event) => setMethod(event.target.value)} />
        {method === 'badge' && <Input name="badge_code" label="互检人员工牌" scanner required maxLength={100} />}
        {['password', 'pin'].includes(method) && <>
            <Input name="badge_code" label="互检人员工牌（选填，留空则核验当前登录人）" scanner maxLength={100} />
            <Input key={method} name="quality_credential" label={method === 'pin' ? '个人 PIN' : '个人密码'} type="password" autoComplete="off" required maxLength={512} />
        </>}
    </>;
}

function HoldClearFields({ allowConcession }) {
    const [disposition, setDisposition] = useState('');
    return <>
        {allowConcession && <Select name="disposition" label="处置方式" value={disposition} onChange={(event) => setDisposition(event.target.value)}
            options={[{ value: '', label: '标准解冻' }, { value: 'concession', label: '受控让步放行' }]} />}
        {allowConcession && disposition === 'concession' && <Input name="concession_ref" label="让步审批单号" maxLength={200} required />}
        <Input label="解冻依据" name="reason" maxLength={1500} required />
    </>;
}

function ExecutionPanel({ data, identity, progress, stationField, operate, setAction, setPreview }) {
    const step = data.current;
    if (!step) return <EmptyState title="请选择工序" />;
    const meta = step.traveler ?? {};
    const actions = progress?.actions ?? [];
    const passes = (data.passes ?? []).filter((row) => same(row.step_no, step.number));
    const pass = passes.findLast((row) => same(row.cycle, progress?.cycle) && !row.invalidated_at);
    const record = fromJson(pass?.production_record);
    const fields = operationFields(step, actions, record.action_records ?? {});
    const sheet = data.inspections?.find((row) => same(row.step, step.number));
    const rework = reworkForStep(data, progress);
    const working = operate && (['active', 'ready'].includes(progress?.state) || Boolean(rework));
    const canFinish = !meta.pack_to_stock || (data.route?.end_mode === 'semi_finished' && data.packing?.state === 'sealed' && data.fqc?.passed);
    const startTitle = progress?.needs_resume ? '恢复 / 接续作业'
        : !progress?.timed && (progress?.station_choices?.length ?? 0) > 1 ? '认领工位' : '开工';
    const stockFeeders = meta.stock_feeders ?? [];
    const feeders = meta.feeders ?? [];
    const stockPending = stockFeeders.some((row) => (record.stock_feeders?.[row.key]?.length ?? 0) < Number(row.quantity));
    const crewCheckins = progress?.crew_checkins ?? [];
    const minOperators = progress?.min_operators ?? step.min_operators ?? 1;
    const safetyNotes = progress?.safety_notes ?? step.safety_notes;
    const ppe = progress?.ppe ?? step.ppe ?? [];
    const tools = progress?.tools ?? step.tools ?? [];
    const consumables = progress?.consumables ?? step.consumables ?? [];
    const sopMedia = progress?.sop_media ?? [];
    const actionTitle = (title, command, config) => setAction({
        title, path: `${orders}/execution/${command}`, context: `${serial(data.unit)} · 工序 ${step.number}`, ...config,
    });
    const manualGroup = [];
    if (fields.manual.length) {
        const offset = actions.findIndex((row) => row.id === fields.manual[0].id);
        for (const row of actions.slice(offset)) {
            if (!fields.manual.includes(row)) break;
            manualGroup.push(row);
            if ((meta.signers ?? []).some((signer) => [`${row.id}_1`, `${row.id}_2`].includes(signer.key))) break;
        }
    }

    function saveOperationGroup() {
        const checks = fields.checks.filter((field) => manualGroup.some((row) => row.id === field.key));
        const records = fields.fields.filter((field) => manualGroup.some((row) => row.id === field.key));
        setAction({
            title: '保存本组作业记录', path: `${orders}/execution/station-actions`, receipt: true,
            context: `${serial(data.unit)} · 工序 ${step.number}`,
            fields: <>{stationField}<CheckList checks={checks} /><RecordFields fields={records} /></>,
            body: (values, form) => ({
                ...identity, station_id: values.station_id,
                checks: form.getAll('checks'), records: enteredRecords(values, records),
            }),
        });
    }

    return (
        <>
            <Card title="作业指导与过站">
                <div className="grid gap-3">
                    {safetyNotes && <InlineAlert tone="warning" title="安全警示">{safetyNotes}</InlineAlert>}
                    {ppe.length > 0 && <div className="flex flex-wrap items-center gap-2">
                        <span className="text-sm font-semibold">劳保防护：</span>
                        {ppe.map((item) => <Badge key={item} tone="warning">{item}</Badge>)}
                    </div>}
                    {step.instruction && <p className="whitespace-pre-wrap">{step.instruction}</p>}
                    {sopMedia.length > 0 && <PhotoThumbnails
                        photos={sopMedia.map((media) => ({ ...media, filename: media.caption || '工艺指导图' }))}
                        setPreview={setPreview} />}
                    {data.reference_url && <a className="text-teal-800 underline" href={appPath(data.reference_url)} target="_blank" rel="noreferrer">查看工序参考图</a>}
                    {tools.length > 0 && <div className="flex flex-wrap items-center gap-2 text-sm">
                        <span className="font-semibold">工装：</span>
                        {tools.map((tool, idx) => <Badge key={idx}>{tool.name}{tool.model || tool.spec ? ` (${tool.model || tool.spec})` : ''}{(tool.quantity ?? tool.qty) > 1 ? ` ×${tool.quantity ?? tool.qty}` : ''}</Badge>)}
                    </div>}
                    {consumables.length > 0 && <div className="flex flex-wrap items-center gap-2 text-sm">
                        <span className="font-semibold">辅料：</span>
                        {consumables.map((item, idx) => <Badge key={idx} tone="neutral">{item.name}{item.qty_note ? ` · ${item.qty_note}` : ''}</Badge>)}
                    </div>}
                    {(fields.checks.length > 0 || fields.fields.length > 0) && (
                        <div className="flex flex-wrap gap-2">
                            {fields.checks.map((item) => <Badge key={item.key}>{item.label}</Badge>)}
                            {fields.fields.map((item) => <Badge key={item.key}>记录 · {item.label}</Badge>)}
                        </div>
                    )}
                    {Object.entries(record.action_records ?? {}).map(([key, value]) => (
                        <p key={key}>{actions.find((row) => row.id === key)?.name ?? key} · {value.value === true ? '已确认' : value.value}</p>
                    ))}
                    {Object.entries(record.fields ?? {}).map(([key, value]) => (
                        <p key={key}>{meta.fields?.find((row) => row.key === key)?.label ?? key} · {value}</p>
                    ))}
                    {passes.length > 0 && <ul className="grid gap-1 text-sm text-slate-600">
                        {passes.map((row) => <li key={row.id}>第 {row.cycle} 轮 · 开工 {formatDateTime(row.started_at)} · 完工 {formatDateTime(row.finished_at)}{row.invalidated_at && ' · 历史轮次'}</li>)}
                    </ul>}
                    {(minOperators > 1 || crewCheckins.length > 0) && <div className="grid gap-2 rounded-md border border-slate-200 bg-slate-50 p-3 text-sm">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <strong>协同 / 监护人员</strong>
                            <Badge tone={crewCheckins.length + 1 >= minOperators ? 'ok' : 'warning'}>要求 ≥ {minOperators} 人 · 协作者 {crewCheckins.length} 人</Badge>
                        </div>
                        {crewCheckins.map((member) => <div key={member.id ?? member.user_id} className="flex items-center justify-between gap-2">
                            <span>{member.user_name ? `${member.user_name} (${member.username ?? ''})` : `员工 #${member.user_id}`} · {member.role === 'guardian' ? '安全监护人' : '协作者'}</span>
                            {working && <Button variant="ghost" onClick={() => actionTitle('协作者签退', 'crew-checkout', {
                                fields: <>{stationField}<p>确认 {member.user_name ?? `员工 #${member.user_id}`} 签退当前工序。</p></>,
                                body: (values) => ({ ...identity, station_id: values.station_id, user_id: member.user_id }),
                            })}>签退</Button>}
                        </div>)}
                        {working && <div><Button variant="secondary" onClick={() => actionTitle('协同 / 监护人员签到', 'crew-checkin', {
                            idempotent: true,
                            fields: <CrewCheckinFields stationField={stationField} people={data.crew_operators ?? data.rework_operators} />,
                            body: (values) => ({
                                ...identity, station_id: values.station_id, role: values.role, method: values.method,
                                ...(values.method === 'badge' ? { badge_code: values.badge_code }
                                    : { user_id: Number(values.user_id), credential: values.credential }),
                            }),
                        })}>协作者签到</Button></div>}
                    </div>}
                    {working && rework?.status === 'claimed' && stockPending && <InlineAlert tone="warning">
                        预装件尚未补齐。拆下的原件经质量判定后，可在工位终端扫码换件，也可登记返工处理后在“完工确认”中复扫在装原件与替换件。
                    </InlineAlert>}
                    <div className="mes-button-row">
                        {operate && (progress?.state === 'ready' || progress?.needs_resume) && <Button onClick={() => {
                            actionTitle(startTitle, 'start', {
                                fields: <>{stationField}<Input label="扫描本台 SN / PSN" name="serial" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} /></>,
                                body: (values) => ({ ...identity, ...values, time_mode: 'scan' }),
                            });
                        }}>{startTitle}</Button>}
                        {working && rework?.status !== 'claimed' && manualGroup.length > 0 && <Button variant="secondary" onClick={saveOperationGroup}>保存本组作业记录</Button>}
                        {working && rework?.status !== 'claimed' && canFinish && <Button variant="secondary" onClick={() => actionTitle('完工确认', 'finish', {
                            fields: <>
                                {stationField}
                                <CheckList checks={fields.checks} />
                                <RecordFields fields={fields.fields} />
                                {scanFields(feeders, 'feeder')}
                                {stockPending && scanFields(stockFeeders, 'stock')}
                            </>,
                            body: (values, form) => ({
                                ...identity, station_id: values.station_id, checks: form.getAll('checks'),
                                records: enteredRecords(values, fields.fields),
                                feeders: Object.fromEntries(feeders.map((row) => [row.key, values[`feeder-${row.key}`]])),
                                stock_feeders: stockPending ? Object.fromEntries(stockFeeders.map((row) => [row.key, values[`stock-${row.key}`].trim().split(/\s+/)])) : undefined,
                            }),
                        })}>完工确认</Button>}
                    </div>
                    {working && (feeders.length > 0 || meta.signers?.length > 0) && (
                        <div className="mes-button-row">
                            {[...feeders.map((row) => [row, 'feeder']), ...(meta.signers ?? []).map((row) => [row, 'signer'])].map(([row, kind]) => (
                                <Button key={`${kind}-${row.key}`} variant="ghost" onClick={() => actionTitle(kind === 'feeder' ? '登记前置供件' : '共同作业签认', 'route-task', {
                                    fields: <>
                                        <StationField choices={row.station ? [row.station] : progress?.station_choices} station={row.station || undefined} />
                                        {kind === 'feeder' && <Input name="reference" label="供件识别码" scanner required maxLength={100} />}
                                        <Input name="notes" label="备注" maxLength={500} />
                                    </>,
                                    body: (values) => ({ ...identity, ...values, kind, key: row.key }),
                                })}>{kind === 'feeder' ? row.label : row.responsible ?? row.key}</Button>
                            ))}
                        </div>
                    )}
                </div>
            </Card>
            {sheet && <InspectionPanel state={sheet} {...{ data, identity, progress, stationField, operate, setAction, setPreview }} />}
        </>
    );
}

function scaledDecimal(value, precision = 6) {
    const parts = /^(-?)([0-9]{1,12})(?:\.([0-9]{1,6}))?$/.exec(String(value));
    if (!parts || (parts[3]?.length ?? 0) > precision) return null;
    return BigInt(`${parts[1]}${parts[2]}${(parts[3] ?? '').padEnd(6, '0')}`);
}

function inspectVerdict(item, value) {
    if (value == null || String(value).trim() === '') return 'pending';
    if (item.type === 'numeric') {
        const exact = scaledDecimal(value, item.precision ?? 6);
        if (exact == null) return 'invalid';
        const min = item.min == null ? null : scaledDecimal(item.min);
        const max = item.max == null ? null : scaledDecimal(item.max);
        const minFail = min != null && (item.min_inclusive === false ? exact <= min : exact < min);
        const maxFail = max != null && (item.max_inclusive === false ? exact >= max : exact > max);
        return minFail || maxFail ? 'ng' : 'ok';
    }
    if (item.type === 'boolean') return value === true || value === 'true' ? 'ok' : 'ng';
    if (item.type === 'enum') return item.ok_values?.includes(value) ? 'ok' : 'ng';
    return 'ok';
}

function Verdict({ value }) {
    const labels = { ok: ['OK', 'ok'], ng: ['NG', 'danger'], pending: ['待记录', 'neutral'], invalid: ['格式有误', 'warning'] };
    const [label, tone] = labels[value] ?? labels.pending;
    return <Badge tone={tone}>{label}</Badge>;
}

const recordedValue = (row, item) => displayInspectionDecimal(row?.numeric_value, item?.precision) ?? row?.text_value ?? '';
const displayValue = (item, value) => item.type === 'boolean' && ['true', 'false'].includes(String(value))
    ? String(value) === 'true' ? '是 / 合格' : '否 / 不合格' : value || '—';
const roleLabel = (role) => role === 'self' ? '自检签名' : role === 'supervisor' ? '主管签认' : '互检签名';

function PhotoThumbnails({ photos, setPreview, onInvalidate }) {
    if (!photos.length) return null;
    return (
        <ul className="flex flex-wrap gap-3">
            {photos.map((photo) => (
                <li key={photo.id} className="grid gap-1">
                    <button type="button" className="rounded border border-slate-300 bg-slate-50 p-1" onClick={() => setPreview({ title: photo.filename, url: photo.url })}>
                        <img className="h-20 w-24 rounded object-cover" src={appPath(photo.url)} alt={photo.filename ?? '检验照片'} loading="lazy" />
                    </button>
                    {photo.invalidated_at ? <Badge tone="warning">已作废</Badge> : onInvalidate && (
                        <Button variant="ghost" onClick={() => onInvalidate(photo)}>作废照片</Button>
                    )}
                </li>
            ))}
        </ul>
    );
}

function InspectionHistory({ state, setPreview }) {
    const id = `history-${state.step}-${state.cycle}`;
    const [cycle, setCycle] = useState('');
    const previous = state.previous_cycles?.find((row) => same(row.cycle, cycle));
    if (!state.previous_cycles?.length) return null;
    return (
        <Card title="历史轮次对比">
            <div className="grid gap-3">
                <Select id={id} label="历史轮次" value={cycle} onChange={(event) => setCycle(event.target.value)}>
                    <option value="">选择历史轮次</option>
                    {state.previous_cycles.map((row) => <option key={row.cycle} value={row.cycle}>第 {row.cycle} 轮</option>)}
                </Select>
                {previous && (
                    <div className="mes-table">
                        <div className="mes-table__scroll">
                            <table aria-label="历史轮次对比">
                                <thead><tr><th scope="col">检验项</th><th scope="col">第 {previous.cycle} 轮 · 只读</th><th scope="col">第 {state.cycle} 轮 · 当前记录</th></tr></thead>
                                <tbody>
                                    {state.sheets.flatMap((sheet) => sheet.parameters.items.map((item) => (
                                        <tr key={`${sheet.id}-${item.id}`}>
                                            <th scope="row">{item.label}</th>
                                            {[previous, state].map((snapshot) => {
                                                const matches = (row) => row.action_id === sheet.id && row.item_id === item.id;
                                                const rows = (snapshot.items ?? []).filter(matches);
                                                return <td key={snapshot.cycle}>
                                                    {rows.length ? rows.map((row, index) => <div key={row.id ?? index} className="mb-1 flex flex-wrap items-center gap-2">
                                                        <span>{displayValue(item, recordedValue(row, item))} {item.unit}</span><Verdict value={row.verdict} />
                                                        {row.note && <span>{row.note}</span>}
                                                    </div>) : '—'}
                                                    <PhotoThumbnails photos={(snapshot.evidences ?? []).filter(matches)} setPreview={setPreview} />
                                                </td>;
                                            })}
                                        </tr>
                                    )))}
                                </tbody>
                            </table>
                        </div>
                        <div className="border-t border-slate-200 p-3 text-sm">
                            {(previous.signatures ?? []).length === 0 && <p className="mes-muted">该历史轮次无签字记录。</p>}
                            {(previous.signatures ?? []).map((row) => (
                                <p key={row.id}>{roleLabel(row.role_type)} · {row.signer_name ?? `人员 #${row.signer_id}`} · {formatDateTime(row.signed_at)}{row.invalidated_at && ' · 已失效'}</p>
                            ))}
                        </div>
                    </div>
                )}
            </div>
        </Card>
    );
}

function InspectionSheet({ sheet, state, working, failedItems, mutual, canIpqc, canSupervise, stationField, actionConfig, setAction, setPreview }) {
    const [draft, setDraft] = useState({});
    const [ipqcDraft, setIpqcDraft] = useState({});
    const params = sheet.parameters;
    const roles = [params.sign_policy, ...params.items.map((item) => item.sign_policy)];
    const signatureRoles = ['self', 'mutual'].filter((role) => roles.includes(role) || roles.includes('both'));
    if (params.supervisor_sign) signatureRoles.push('supervisor');
    const signatures = (state.signatures ?? []).filter((row) => row.action_id === sheet.id);
    const changed = params.items.filter((row) => Object.hasOwn(draft, row.id));
    const ipqcChanged = params.items.filter((row) => row.ipqc_verify && Object.hasOwn(ipqcDraft, row.id));
    const saveHint = !changed.length ? '请先录入或修改过程检验结果'
        : changed.some((item) => inspectVerdict(item, draft[item.id].value) === 'invalid') ? '请修正格式有误的检验值' : undefined;
    const ipqcHint = ipqcChanged.some((item) => inspectVerdict(item, ipqcDraft[item.id].value) === 'invalid') ? '请修正格式有误的复核值' : undefined;

    const dirty = changed.length > 0 || ipqcChanged.length > 0;
    const encode = (item, source) => {
        const { value, note } = source[item.id];
        return { item_id: item.id, value: value === '' ? null : value, note: note?.trim() || undefined };
    };

    function save() {
        const items = changed.map((item) => encode(item, draft));
        setAction(actionConfig('record', '保存过程检验',
            <>{stationField}<p>记录 {items.length} 项检验结果。</p></>,
            (values) => ({ ...values, action_id: sheet.id, items }),
            { onSuccess: () => setDraft({}) },
        ));
    }

    function saveIpqc() {
        const items = ipqcChanged.map((item) => encode(item, ipqcDraft));
        setAction(actionConfig('record', '保存 IPQC 复核',
            <>{stationField}<p>专检复核 {items.length} 项。</p></>,
            (values) => ({ ...values, action_id: sheet.id, inspector_role: 'ipqc', items }),
            { onSuccess: () => setIpqcDraft({}) },
        ));
    }

    function mobile(item, photos) {
        setAction(actionConfig('mobile-token', '生成手机拍照二维码', <>{stationField}<p>{item.label}</p></>,
            (values) => ({ ...values, action_id: sheet.id, item_id: item.id }), {
                notify: false, refresh: false,
                onSuccess: (result) => {
                    const grant = new URL(result.upload_url ?? result.url, globalThis.location.origin);
                    const capture = new URL(appPath('/mes/mobile-upload'), globalThis.location.origin);
                    capture.hash = grant.hash;
                    setPreview({ title: `${item.label} · 手机拍照`, token: capture.href, expires: result.expires_at,
                        actionId: sheet.id, itemId: item.id, existingIds: photos.map((photo) => photo.id) });
                },
            }));
    }

    return (
        <Card title={params.title ?? sheet.name}>
            <div className="grid gap-4">
                {params.items.map((item) => {
                    const row = state.items?.find((record) => record.action_id === sheet.id && record.item_id === item.id);
                    const ipqcRow = state.ipqc_items?.find((record) => record.action_id === sheet.id && record.item_id === item.id);
                    const edited = Object.hasOwn(draft, item.id);
                    const value = edited ? draft[item.id].value : String(recordedValue(row, item));
                    const note = draft[item.id]?.note ?? row?.note ?? '';
                    const update = (patch) => setDraft((old) => ({ ...old, [item.id]: { value, note, ...patch } }));
                    const verdict = edited ? inspectVerdict(item, value) : row?.verdict;
                    const ipqcEdited = Object.hasOwn(ipqcDraft, item.id);
                    const ipqcValue = ipqcEdited ? ipqcDraft[item.id].value : String(recordedValue(ipqcRow, item));
                    const ipqcNote = ipqcDraft[item.id]?.note ?? ipqcRow?.note ?? '';
                    const updateIpqc = (patch) => setIpqcDraft((old) => ({ ...old, [item.id]: { value: ipqcValue, note: ipqcNote, ...patch } }));
                    const ipqcVerdict = ipqcEdited ? inspectVerdict(item, ipqcValue) : ipqcRow?.verdict;
                    const choices = item.type === 'enum' ? item.options : item.type === 'boolean' ? ['true', 'false'] : null;
                    const photos = (state.evidences ?? []).filter((photo) => photo.action_id === sheet.id && photo.item_id === item.id);
                    const canCapture = working || canIpqc || failedItems.some((row) => row.action_id === sheet.id && row.item_id === item.id);
                    return (
                        <div key={item.id} className="grid gap-2 rounded-lg border border-slate-200 p-3">
                            <div className="mes-button-row">
                                <strong>{item.label}</strong>
                                <Verdict value={verdict} />
                                {item.required && <Badge>必检</Badge>}
                                {item.ipqc_verify && <Badge tone="info">IPQC 复核</Badge>}
                                {item.category && <Badge tone="neutral">{item.category}</Badge>}
                            </div>
                            {(item.standard || item.method) && (
                                <p className="mes-muted text-sm">{[item.standard && `标准：${item.standard}`, item.method && `工具：${item.method}`].filter(Boolean).join(' · ')}</p>
                            )}
                            {item.type === 'numeric' && (
                                <p className="mes-muted text-sm">{formatSpecLine(item)}</p>
                            )}
                            {working && choices && <div className="mes-button-row" role="group" aria-label={item.label}>
                                {choices.map((choice) => <Button key={choice} variant={choice === value ? 'primary' : 'secondary'} aria-pressed={choice === value}
                                    onClick={() => update({ value: choice })}>
                                    {displayValue(item, choice)}
                                </Button>)}
                            </div>}
                            {working && !choices && <Input aria-label={item.label} value={value} inputMode={item.type === 'numeric' ? 'decimal' : undefined}
                                maxLength={item.type === 'numeric' ? 20 : 2000} aria-invalid={verdict === 'invalid'}
                                onChange={(event) => update({ value: event.target.value })} />}
                            {!working && <p>{displayValue(item, value)}</p>}
                            {working ? <Input label={`${item.label}备注`} maxLength={2000} value={note}
                                onChange={(event) => update({ note: event.target.value })} />
                                : row?.note && <p className="mes-muted">{row.note}</p>}
                            {row?.recorded_at && <p className="mes-muted">{row.recorded_by_name} · {formatDateTime(row.recorded_at)}</p>}
                            {item.ipqc_verify && (
                                <div className="grid gap-2 rounded-md border border-slate-200 bg-slate-50 p-2 text-sm">
                                    <div className="mes-button-row">
                                        <span>IPQC 复核</span>
                                        <Verdict value={ipqcVerdict} />
                                        {!canIpqc && ipqcValue && <span>{displayValue(item, ipqcValue)}{item.unit ? ` ${item.unit}` : ''}</span>}
                                    </div>
                                    {canIpqc && row && row.verdict !== 'pending' && (choices ? (
                                        <div className="mes-button-row" role="group" aria-label={`${item.label} IPQC 复核`}>
                                            {choices.map((choice) => <Button key={choice} variant={choice === ipqcValue ? 'primary' : 'secondary'} aria-pressed={choice === ipqcValue}
                                                onClick={() => updateIpqc({ value: choice })}>
                                                {displayValue(item, choice)}
                                            </Button>)}
                                        </div>
                                    ) : (
                                        <Input aria-label={`${item.label} IPQC 复核`} value={ipqcValue} inputMode={item.type === 'numeric' ? 'decimal' : undefined}
                                            maxLength={item.type === 'numeric' ? 20 : 2000} aria-invalid={ipqcVerdict === 'invalid'}
                                            onChange={(event) => updateIpqc({ value: event.target.value })} />
                                    ))}
                                    {canIpqc && row && row.verdict !== 'pending'
                                        ? <Input label={`${item.label}复核备注`} maxLength={2000} value={ipqcNote}
                                            onChange={(event) => updateIpqc({ note: event.target.value })} />
                                        : ipqcRow?.note && <p className="mes-muted">{ipqcRow.note}</p>}
                                    {ipqcRow?.recorded_at && <p className="mes-muted">{ipqcRow.recorded_by_name} · {formatDateTime(ipqcRow.recorded_at)}</p>}
                                </div>
                            )}
                            <PhotoThumbnails photos={photos} setPreview={setPreview} onInvalidate={canCapture ? (photo) => setAction(actionConfig(
                                `evidence/${photo.id}`, '作废检验照片', <>{stationField}<Input name="reason" label="作废原因" required maxLength={1500} /></>,
                                (values) => ({ ...values, action_id: sheet.id, item_id: item.id }), { method: 'DELETE' },
                            )) : undefined} />
                            {['optional', 'required', 'required_on_ng'].includes(item.photo_policy) && canCapture && (
                                <div className="mes-button-row">
                                    {item.photo_policy !== 'optional' && <Badge tone="info">{item.photo_policy === 'required' ? '必拍照' : 'NG 必拍照'}</Badge>}
                                    <Button variant="secondary" onClick={() => setAction(actionConfig('evidence', '上传检验照片',
                                        <>{stationField}<Input name="photo" type="file" label={`${item.label} 照片`} accept={photoAccept} capture="environment" required /></>,
                                        (values) => {
                                            const form = new FormData();
                                            Object.entries({ ...values, action_id: sheet.id, item_id: item.id }).forEach(([name, entry]) => form.append(name, entry));
                                            return form;
                                        },
                                    ))}>上传照片</Button>
                                    <Button variant="ghost" onClick={() => mobile(item, photos)}>手机拍照二维码</Button>
                                </div>
                            )}
                        </div>
                    );
                })}
                <div className="mes-button-row">
                    {working && <Button disabled={Boolean(saveHint)} title={saveHint} onClick={save}>保存过程检验</Button>}
                    {canIpqc && ipqcChanged.length > 0 && <Button variant="secondary" disabled={Boolean(ipqcHint)} title={ipqcHint} onClick={saveIpqc}>保存 IPQC 复核</Button>}
                    {dirty && signatureRoles.length > 0 && <span className="mes-muted">请先保存检验修改后再签认</span>}
                    {signatureRoles.map((role) => {
                        const stale = state.gate?.stale_signatures?.some((ref) => ref.action_id === sheet.id && ref.role_type === role);
                        const signed = !dirty && !stale && signatures.find((row) => row.role_type === role && !row.invalidated_at);
                        if (signed) return <Badge key={role} tone="ok">{roleLabel(role)} · {signed.signer_name ?? `#${signed.signer_id}`} · {formatDateTime(signed.signed_at)}</Badge>;
                        const enabled = role === 'self' ? working : role === 'supervisor' ? canSupervise : mutual;
                        if (!enabled) return null;
                        return (
                            <Button key={role} variant="secondary" disabled={dirty} title={dirty ? '请先保存检验修改后再签认' : undefined} onClick={() => setAction(actionConfig(
                                'sign', roleLabel(role), <>
                                    {stationField}
                                    {role === 'mutual' && <MutualSignFields reauth={Boolean(params.mutual_reauth)} />}
                                    {role === 'supervisor' && <PersonalSignFields supervisor />}
                                </>, ({ badge_code, quality_credential, ...values }) => ({
                                    quality_method: 'session', ...values, action_id: sheet.id, role,
                                    ...(badge_code?.trim() ? { badge_code } : {}),
                                    ...(quality_credential ? { quality_credential } : {}),
                                }),
                            ))}>{roleLabel(role)}{stale && '（需重签）'}</Button>
                        );
                    })}
                </div>
            </div>
        </Card>
    );
}

function DefectCodeField() {
    const codes = usePolledResource(({ signal }) => api(`${quality}/defect-codes?is_active=1`, { signal }), { intervalMs: 0 });
    const options = Array.isArray(codes.data?.data) ? codes.data.data : [];
    return <>
        <Select name="defect_code_id" label="缺陷代码" disabled={!options.length}>
            <option value="">{codes.loading ? '正在读取缺陷代码…' : options.length ? '请选择缺陷代码（可选）' : '暂无启用的缺陷代码'}</option>
            {options.map((row) => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
        </Select>
        {codes.error && <InlineAlert tone="warning" actions={<Button variant="secondary" onClick={codes.refresh}>重试</Button>}>
            读取缺陷代码失败，可先填写冻结原因。
        </InlineAlert>}
    </>;
}

function InspectionPanel({ state, data, identity, progress, stationField, operate, setAction, setPreview }) {
    const auth = useAuth();
    const rework = reworkForStep(data, progress);
    const openState = rework?.status !== 'claimed' && (['active', 'ready'].includes(progress?.state) || rework?.status === 'awaiting_retest');
    const working = operate && openState;
    const hold = (operate || auth.can('execution.quality')) && progress?.state === 'held' && data.holds?.find((hold) => (
        !hold.cleared_at && hold.kind === 'process_inspection' && same(hold.step_no, identity.step) && same(hold.inspection_cycle, identity.cycle)
    ));
    const failures = fromJson(hold?.inspection_failures);
    const failedItems = Array.isArray(failures) ? failures : [];
    const mutual = (operate || auth.can('execution.quality')) && openState;
    const canIpqc = auth.can('execution.quality') && openState;
    const canNgHold = (auth.can('execution.quality') || auth.role === 'admin') && openState;
    const canSupervise = auth.can('execution.supervise') && openState;
    const actionConfig = (command, title, fields, body, extra) => ({
        title, path: `${orders}/units/${identity.unit_id}/inspection/${command}`, fields,
        context: `${serial(data.unit)} · 工序 ${identity.step} · 第 ${identity.cycle} 轮`,
        body: (values) => {
            const submitted = body(values);
            const focus = { step: identity.step, cycle: identity.cycle, release: identity.release };
            if (!(submitted instanceof FormData)) return { ...focus, ...submitted };
            Object.entries(focus).forEach(([key, value]) => submitted.set(key, value));
            return submitted;
        },
        ...extra,
    });
    return (
        <>
            {rework?.status === 'claimed' && <InlineAlert tone="warning" title="已签收返工">
                完成维修后，请在“质量与返工”页签登记返工处理，再进行复检。
            </InlineAlert>}
            {rework?.status === 'awaiting_retest' && (
                <InlineAlert tone="warning" title={`返工待复测 · 第 ${identity.cycle} 轮`}>
                    请按工序要求完成本轮过程检验和复测，再通知质量人员确认放行。
                </InlineAlert>
            )}
            {state.sheets.map((sheet) => <InspectionSheet key={sheet.id} {...{ sheet, state, working, failedItems, mutual, canIpqc, canSupervise, stationField, actionConfig, setAction, setPreview }} />)}
            {(state.gate?.ng_items?.length > 0 || state.gate?.ng_ipqc_items?.length > 0) && (working || canNgHold) && (
                canNgHold ? (
                    <InlineAlert tone="danger" title="有 NG 检验结果" actions={(
                        <Button variant="danger" onClick={() => setAction(actionConfig('ng-hold', 'NG 冻结',
                            <>{stationField}<p>冻结本台并通知质量处理。</p><DefectCodeField /><Input name="reason" label="冻结原因" maxLength={1500} /></>,
                            ({ reason, defect_code_id, ...values }) => ({
                                ...values, reason: reason.trim() || undefined, ...(defect_code_id && { defect_code_id: Number(defect_code_id) }),
                            })))}>NG 冻结</Button>
                    )}>请处理异常并按要求保留照片。</InlineAlert>
                ) : (
                    <InlineAlert tone="danger" title="已记录 NG 检验结果">
                        已记录 NG 检验结果，请通知质量员复判处理。如有拍照要求请先按要求留存现场照片，完工过站已阻止。
                    </InlineAlert>
                )
            )}
            <InspectionHistory state={state} setPreview={setPreview} />
        </>
    );
}

function useUnitTrace(unit) {
    const [trace, setTrace] = useState({ data: null, error: null });
    const code = serial(unit);
    useEffect(() => {
        if (!code) return undefined;
        const controller = new AbortController();
        api(`${MES_API}/trace/search?${new URLSearchParams({ type: 'serial', q: code })}`, { signal: controller.signal }).then(({ data }) => {
            if (!controller.signal.aborted) setTrace({ data, error: null });
        }).catch((error) => {
            if (!controller.signal.aborted) setTrace({ data: null, error });
        });
        return () => controller.abort();
    }, [code, unit]);
    return trace;
}

function ReturnVoucherFields({ orderId }) {
    const [voucher, setVoucher] = useState('');
    const [query, setQuery] = useState('');
    const vouchers = usePolledResource(({ signal }) => api(`${MES_API}/warehouse/vouchers?${new URLSearchParams({
        work_order_id: orderId, per_page: 100, ...(query.trim() && { q: query.trim() }),
    })}`, { signal }), { deps: [orderId, query], intervalMs: 0 });
    const detail = usePolledResource(({ signal }) => api(`${MES_API}/warehouse/vouchers/${voucher}`, { signal }),
        { enabled: Boolean(voucher), deps: [voucher], intervalMs: 0 });
    const transfers = (detail.data?.data?.execution_transfers ?? []).filter((item) => Number(item.returnable_qty) > 0);
    return <>
        <Input label="搜索领料单" value={query} maxLength={100} onChange={(event) => {
            setQuery(event.target.value);
            setVoucher('');
        }} />
        <Select label="领料单" name="voucher_id" value={voucher} required onChange={(event) => setVoucher(event.target.value)}>
            <option value="">{vouchers.loading ? '正在读取领料单…' : '请按单号选择领料单'}</option>
            {(vouchers.data?.data?.vouchers ?? []).map((item) => <option key={item.id} value={item.id}>{item.voucher_no}</option>)}
        </Select>
        <Select key={voucher} label="交接记录" name="transfer_id" required defaultValue="">
            <option value="">{detail.loading ? '正在读取交接记录…' : voucher && !transfers.length ? '该单没有可退批次' : '请选择实收批次'}</option>
            {transfers.map((item) => <option key={item.id} value={item.id}>
                {item.lot} · 可退 {item.returnable_qty} · {formatDateTime(item.signed_at)}
            </option>)}
        </Select>
        {(vouchers.error || detail.error) && <InlineAlert tone="warning" actions={<Button variant="secondary"
            onClick={vouchers.error ? vouchers.refresh : detail.refresh}>重试</Button>}>领料单或交接记录读取失败。</InlineAlert>}
    </>;
}

function MaterialsPanel({ data, identity, progress, stationField, operate, setAction }) {
    const auth = useAuth();
    const trace = useUnitTrace(data.unit);
    const bom = data.remaining_bom ?? [];
    const complete = bom.filter((row) => Number(row.required) === Number(row.installed) && !row.invalid).length;
    const installed = (data.materials ?? []).filter((row) => !row.unbound_at);
    const inWork = operate && (['ready', 'active'].includes(progress?.state) || Boolean(reworkForStep(data, progress)));
    const order = data.order;
    const context = `${serial(data.unit)} · 工序 ${identity.step ?? '—'}`;

    function materialAction(command, title, fields, { idempotent = false } = {}) {
        setAction({
            title, context, path: `${orders}/execution/${command}`, fields, receipt: idempotent,
            body: (values) => ({ ...identity, ...values, substitute_approval_id: optional(values.substitute_approval_id) }),
        });
    }

    return (
        <>
            <Card title="本工序锁定 BOM">
                {bom.length ? (
                    <div className="grid gap-3">
                        <p>配齐 {complete} / {bom.length} 项</p>
                        <AnimatedProgressBar value={complete} max={bom.length} label="BOM 配齐进度" />
                        <ul className="grid gap-2">
                            {bom.map((row) => (
                                <li key={`${row.id}-${row.revision}`} className="flex flex-wrap items-center justify-between gap-2 rounded border border-slate-200 p-2">
                                    <strong>{row.code}{row.revision && ` · 版本 ${row.revision}`}</strong>
                                    {row.tracking_type && <Badge tone="teal">{{ serial: '核心件 · 扫SN', batch: '批次追溯', none: '免追溯' }[row.tracking_type] ?? '追溯方式待核对'}</Badge>}
                                    {row.issue_step_no != null && <Badge tone="info">工序 {row.issue_step_no} 提前领料</Badge>}
                                    {Number(row.authorized_short_qty) > 0 && <Badge tone="warning">已授权欠料 {row.authorized_short_qty}</Badge>}
                                    <span>{row.installed} / {row.required}{row.invalid > 0 && <Badge tone="danger" className="ml-2">{row.invalid} 条无效绑定</Badge>}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                ) : <p className="mes-muted">本工序无直接物料需求。</p>}
            </Card>
            <Card title="实装批次与序列号">
                <div className="grid gap-3">
                    {!installed.length && !(data.preassembly_bindings ?? []).length && <p className="mes-muted">本台尚无实装记录。</p>}
                    {installed.map((row) => {
                        const entry = trace.data?.materials?.find((item) => same(row.id, item.id) && item.parent === serial(data.unit));
                        const normalize = (value) => {
                            const text = String(value ?? '').trim();
                            return text || null;
                        };
                        const componentSn = normalize(entry?.component_sn)
                            ?? ((entry?.captured_tracking_type === 'serial'
                                || row.captured_tracking_type === 'serial'
                                || row.component_serial_unit_id)
                                ? normalize(entry?.identifier ?? row.identifier)
                                : null);
                        const lotNumber = normalize(entry?.lot_number ?? row.lot_number);
                        const fallbackIdentifier = normalize(row.identifier) ?? `绑定 #${row.id}`;
                        const hasDistinctLot = Boolean(lotNumber && lotNumber !== componentSn);
                        return (
                            <div key={row.id} className="flex flex-wrap items-start justify-between gap-2 border-b border-slate-200 pb-2">
                                <div className="min-w-0 flex-1 grid gap-1">
                                    <div className="flex flex-wrap items-center gap-2 min-w-0">
                                        <strong className="whitespace-nowrap">{row.material?.code ?? row.material?.name ?? '组件'}</strong>
                                        {row.material?.code && row.material?.name && (
                                            <span className="text-sm mes-muted">{row.material.name}</span>
                                        )}
                                        {componentSn && <Badge tone="teal" className="whitespace-nowrap">核心件 SN</Badge>}
                                        {row.substitute_approval_id && <Badge tone="info" className="whitespace-nowrap">代料批准 #{row.substitute_approval_id}</Badge>}
                                    </div>
                                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm mes-numeric min-w-0">
                                        {componentSn ? (
                                            <>
                                                <span className="inline-flex items-baseline gap-1 min-w-0 max-w-full" title={`SN ${componentSn}`}>
                                                    <span className="mes-muted whitespace-nowrap shrink-0">SN</span>{' '}
                                                    <span className="font-mono font-medium truncate">{componentSn}</span>
                                                </span>
                                                {hasDistinctLot && (
                                                    <span className="inline-flex items-baseline gap-1 min-w-0 max-w-full" title={`批号 ${lotNumber}`}>
                                                        <span className="mes-muted whitespace-nowrap shrink-0">批号</span>{' '}
                                                        <span className="font-mono truncate">{lotNumber}</span>
                                                    </span>
                                                )}
                                            </>
                                        ) : (
                                            <span className="inline-flex items-baseline gap-1 min-w-0 max-w-full" title={lotNumber ?? fallbackIdentifier}>
                                                <span className="font-mono truncate">{lotNumber ?? fallbackIdentifier}</span>
                                            </span>
                                        )}
                                        <span className="whitespace-nowrap shrink-0">数量 {row.quantity}</span>
                                        {row.actual_revision && <span className="whitespace-nowrap shrink-0">版本 {row.actual_revision}</span>}
                                    </div>
                                </div>
                                {operate && <Button variant="secondary" className="whitespace-nowrap shrink-0" disabled={!row.removal_station_id}
                                    title={!row.removal_station_id ? '整机或工序当前状态不允许拆除该组件' : undefined} onClick={() => setAction({
                                    title: '拆除实装组件', context, path: `${orders}/execution/remove`,
                                    fields: <>
                                        <Input label="拆除原因" name="reason" maxLength={1500} required />
                                        {row.material_lot_id && !row.component_serial_unit_id && progress?.state !== 'completed' &&
                                            <label className="flex items-center gap-2"><input type="checkbox" name="restore_quota" />
                                                误扫撤销并恢复工位余量</label>}
                                    </>,
                                    body: ({ reason, restore_quota }) => ({ unit_id: identity.unit_id, release: identity.release, component_id: row.id,
                                        station_id: row.removal_station_id, reason, ...(restore_quota && { restore_quota: true }) }),
                                })}>拆除组件</Button>}
                            </div>
                        );
                    })}
                    {(data.preassembly_bindings ?? []).map((row) => (
                        <p key={row.id}>{row.code} · 工序 {row.step_no} · {row.detached_at ? '已拆除' : '已安装'}</p>
                    ))}
                    <div className="mes-button-row">
                        {inWork && <Button onClick={() => materialAction('bind', '绑定组件', <>
                            {stationField}<Input name="lot" label="实际批次码 / 组件 SN" scanner required maxLength={UNIT_IDENTIFIER_MAX_LENGTH} />
                            <Input name="quantity" label="实装数量" type="number" min="0.0001" max="999999999" step="0.0001" defaultValue="1" required />
                            <Select name="substitute_approval_id" label="已批准代料单（选填）">
                                <option value="">默认主料 / 自动匹配代料</option>
                                {data.substitute_approvals?.map((item) => <option key={item.id} value={item.id}>{item.label}</option>)}
                            </Select>
                        </>, { idempotent: true })}>绑定组件</Button>}
                        {inWork && progress.station_id && data.current?.stations && <Button variant="secondary" onClick={() => materialAction('return-station', '退回工位认领', <>
                            {stationField}<Input name="reason" label="退回原因" maxLength={1500} required />
                        </>)}>退回工位认领</Button>}
                        {auth.can('receiving.receive') && <Button variant="secondary" onClick={() => setAction({
                            title: '退回未用工位物料', context: order.order_no, path: `${MES_API}/warehouse/returns`,
                            fields: <>
                                <ReturnVoucherFields orderId={order.id} />
                                <Input name="lot" label="退回批次码" scanner required maxLength={100} />
                                <Input name="quantity" label="退回数量" type="number" min="0.0001" max="999999999" step="0.0001" required />
                                <Input name="reference" label="退料单号" required maxLength={100} />
                                <Input name="reason" label="退料原因" required maxLength={1500} />
                            </>,
                            body: (values) => values,
                            verify: async ({ voucher_id: voucherId }) => {
                                const { data: voucher } = await api(`${MES_API}/warehouse/vouchers/${voucherId}`);
                                if (!same(voucher.work_order_id, order.id)) throw new Error('领料单不属于当前工单。');
                            },
                        })}>退回未用工位物料</Button>}
                    </div>
                </div>
            </Card>
        </>
    );
}

const testState = { pending: '待匹配', review: '待质量复核', recorded: '已归档', attached: '已关联', interruption: '中断附件' };
const verdictLabel = { pass: '合格', fail: '不合格', rework: '返工' };

function TestingPanel({ data, identity, progress, stationField, setAction, auth, orderId, reload }) {
    const [importOpen, setImportOpen] = useState(false);
    const canImport = auth.can('execution.device');
    const wsMap = useContext(WorkstationMapContext);
    const reportSet = data.test_reports?.find((row) => same(row.step, identity.step) && same(row.cycle, identity.cycle));
    const tasks = (data.test_tasks ?? []).filter((row) => same(row.step_no, identity.step));
    const legacy = (data.tests ?? []).filter((row) => same(row.step_no, identity.step));
    const policy = data.current?.test_report;
    const testBase = `${orders}/testing`;
    const task = reportSet?.task;
    const context = `${serial(data.unit)} · 工序 ${identity.step ?? '—'}`;
    const sn = data.unit.sn ?? data.unit.serial_no;
    const reportStation = reportSet?.station
        ? <StationField choices={[reportSet.station]} station={reportSet.station.id ?? reportSet.station} />
        : stationField;
    const resolveStation = (choice) => typeof choice === 'object' ? choice : wsMap.get(String(choice)) ?? { id: choice };
    const assigned = reportSet?.station ?? progress?.station_id;
    const station = assigned ? resolveStation(assigned) : null;
    const stationChoices = (progress?.station_choices ?? []).filter((choice) => Number(choice?.id ?? choice) > 0).map(resolveStation);
    if (station && !stationChoices.some((choice) => same(choice.id, station.id))) stationChoices.unshift(station);

    function command(suffix, title, fields, body) {
        setAction({ title, path: `${testBase}/${suffix}`, context, fields, body });
    }
    function taskCommand(suffix, title, fields, body) {
        command(`tasks/${encodeURIComponent(task)}/${suffix}`, title, fields, body);
    }
    function matchRun(runKey) {
        taskCommand('match', '核对并匹配运行号', <>
            <Input name="run_key" label="运行号 run_key" required maxLength={120} defaultValue={runKey} />
            <label className="flex gap-2"><input name="confirmed" type="checkbox" value="1" required />已核对运行号与本台任务一致</label>
        </>, (values) => values);
    }
    function manual() {
        const measurements = policy?.measurements ?? [];
        taskCommand('manual', '提交批准的人工实测记录', <>
            <Input name="run_key" label="运行号 run_key" required maxLength={120} />
            <Input name="ended_at" label="测试结束时间" type="datetime-local" required />
            <Select name="verdict" label="实测判定" options={Object.entries(verdictLabel).map(([value, label]) => ({ value, label }))} />
            {measurements.map((row) => <Input key={row.id} name={`measurement-${row.id}`} label={`${row.name ?? row.id}${row.unit ? `（${row.unit}）` : ''}`} inputMode="decimal" required maxLength={200} />)}
            <Input name="reason" label="人工记录原因" required maxLength={1500} />
            <Input name="original" label="原始证据文件" type="file" required />
        </>, (values, form) => {
            measurements.forEach((row) => form.delete(`measurement-${row.id}`));
            form.set('measurements', JSON.stringify(measurements.map((row) => ({ id: row.id, value: values[`measurement-${row.id}`], unit: row.unit }))));
            form.set('ended_at', new Date(values.ended_at).toISOString());
            return form;
        });
    }

    return (
        <>
            {canImport && importOpen && <TestLogImportModal open={importOpen} onClose={() => setImportOpen(false)}
                workOrderId={Number(orderId)} stations={stationChoices} defaultStationId={station?.id ?? stationChoices[0]?.id}
                unitId={data.unit?.id} stepNumber={identity.step} onImported={reload} />}
            <Card title="测试任务" actions={canImport && <Button variant="secondary" onClick={() => setImportOpen(true)}>导入 JSONL 日志</Button>}>
                <div className="grid gap-3">
                    {!tasks.length && <p className="mes-muted">本工序暂无测试任务。</p>}
                    {tasks.map((row) => (
                        <div key={row.id} className="flex flex-wrap items-center gap-2 border-b border-slate-200 pb-2">
                            <strong className="break-all">{row.id}</strong><Badge>第 {row.cycle} 轮</Badge>
                            <Badge tone={row.voided_at ? 'warning' : row.started_at ? 'teal' : 'neutral'}>{row.voided_at ? '已中断' : row.started_at ? '已开测' : '待开测'}</Badge>
                            {row.void_reason && <span>{row.void_reason}</span>}
                        </div>
                    ))}
                    {reportSet?.can_test && <div className="mes-button-row">
                        {!task && sn && <Button onClick={() => command('tasks', '开测试任务', <>{reportStation}<p>本台成品 SN {sn}</p></>,
                            (values) => ({ ...values, ...identity, sn }))}>开测试任务</Button>}
                        {task && reportSet.mine && !reportSet.started && <Button onClick={() => taskCommand('start', '开始测试', <p>任务 {task}</p>)}>开始测试</Button>}
                        {task && reportSet.mine && reportSet.can_interrupt && <Button variant="secondary" onClick={() => taskCommand('interrupt', '中断测试', <>
                            <Input label="中断原因" name="reason" required maxLength={1500} /><Input label="中断现场原始证据（选填）" name="original" type="file" />
                        </>, (values, form) => {
                            if (!values.original?.size) form.delete('original');
                            return form;
                        })}>中断测试</Button>}
                        {task && reportSet.mine && reportSet.started && <Button variant="secondary" onClick={() => matchRun()}>匹配运行号</Button>}
                        {task && reportSet.mine && reportSet.started && policy?.mode === 'manual' && <Button variant="secondary" onClick={manual}>录入批准的人工实测</Button>}
                        <Button variant="secondary" onClick={() => command('upload', '上传测试报告', <>
                            {reportStation}<Input label="JSON / JSONL 原始报告" name="original" type="file" accept=".json,.jsonl,application/json,application/x-ndjson" required />
                        </>, (_values, form) => form)}>上传 JSON / JSONL</Button>
                    </div>}
                </div>
            </Card>
            <Card title="报告与质量差异">
                <div className="grid gap-3">
                    {!(reportSet?.reports?.length || legacy.length) && <p className="mes-muted">本工序暂无报告。</p>}
                    {(reportSet?.reports ?? []).map((row) => (
                        <section key={row.id} className="grid gap-2 rounded border border-slate-200 p-3">
                            <div className="mes-button-row"><strong>报告 #{row.id} · {row.filename}</strong><Badge tone={row.status === 'review' ? 'warning' : 'neutral'}>{testState[row.status] ?? '待核对'}</Badge></div>
                            <p className="break-all">运行号 {row.run_key ?? '—'}</p>
                            {row.reason && <p>{row.reason}</p>}
                            {row.comparison?.issues?.length > 0 && <ul className="list-disc pl-5">{row.comparison.issues.map((issue, index) => <li key={index}>{issue}</li>)}</ul>}
                            <div className="mes-button-row">
                                {row.can_download_original
                                    ? <a className="mes-button mes-button--secondary" href={appPath(row.original_url ?? `${testBase}/reports/${row.id}/original`)} download><Download size={16} />下载原始文件</a>
                                    : <span className="mes-muted">仅授权测试/质量可下载原件</span>}
                                {row.status === 'pending' && row.run_key && reportSet.mine && reportSet.started && <Button variant="secondary" onClick={() => matchRun(row.run_key)}>匹配本报告</Button>}
                                {row.status === 'review' && reportSet.can_review && <Button variant="secondary" onClick={() => command(`reports/${row.id}/review`, '质量差异复核',
                                    <Input name="reason" label="复核依据" required maxLength={1500} />, (values) => values)}>质量差异复核</Button>}
                            </div>
                        </section>
                    ))}
                    {legacy.map((row) => (
                        <p key={row.id}>第 {row.cycle} 轮 · {row.run_key} · {verdictLabel[row.verdict] ?? row.verdict} · {formatDateTime(row.tested_at)}{row.reason && ` · ${row.reason}`}</p>
                    ))}
                </div>
            </Card>
        </>
    );
}

const holdLabels = { ipqc: 'IPQC 冻结', process_inspection: '过程检验冻结', test: '测试冻结', fqc: '终检冻结', lot: '物料批次冻结' };
const reworkStates = { open: '待签收', claimed: '返工中', awaiting_retest: '待复测', closed: '已关闭' };

export function ReworkHistory({ work, routeSteps }) {
    if (!work) return null;
    const name = (field) => work[`${field}_name`] ?? (work[field] ? `#${work[field]}` : '');
    return <div className="grid gap-1 text-sm whitespace-normal">
        <ReworkScopeBadge work={work} routeSteps={routeSteps} />
        {name('claimed_by') && <p><span className="mes-muted">签收人 </span><strong className="font-semibold">{name('claimed_by')}</strong></p>}
        {work.handover_count != null && <p><span className="mes-muted">交接 </span><strong className="font-semibold mes-numeric">{work.handover_count} 次</strong></p>}
        {(name('last_handover_from') || work.last_handover_at) &&
            <p><span className="mes-muted">上次交接人 </span><strong className="font-semibold">{name('last_handover_from')}</strong> · {formatDateTime(work.last_handover_at)}</p>}
        {(name('reassigned_by') || work.reassigned_at) &&
            <p><span className="mes-muted">改派人 </span><strong className="font-semibold">{name('reassigned_by')}</strong> · {formatDateTime(work.reassigned_at)}</p>}
        {work.max_rework_override_reason && <Badge tone="warning" className="whitespace-normal break-all">
            超限返工 · {work.max_rework_override_reason}
        </Badge>}
    </div>;
}

function ReworkTargetField({ operators, unitId, claimedBy }) {
    const holds = usePolledResource(({ signal }) => api(`${quality}/holds?active=1&unit_id=${unitId}`, { signal }), {
        deps: [unitId], enabled: operators == null, intervalMs: 0,
    });
    const people = (operators ?? holds.data?.meta?.rework_operators ?? []).filter((person) => !same(person.id, claimedBy));
    return <>
        <Select name="target_user_id" label="接收返工人员" required>
            <option value="">{holds.loading ? '正在读取可改派人员…' : people.length ? '请选择接收人员' : '暂无其他可改派人员'}</option>
            {people.map((person) => <option key={person.id} value={person.id}>
                {person.name}{person.username && ` · ${person.username}`}
            </option>)}
        </Select>
        {holds.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={holds.refresh}>重试</Button>}>
            无法读取可改派人员，请核对权限。
        </InlineAlert>}
    </>;
}

export function ReworkTransfers({ work, context, operators, can, userId, onDone, compact = false }) {
    const [action, setAction] = useState(null);
    if (work?.status !== 'claimed') return null;
    const manager = can('execution.quality') || can('execution.supervise');
    const operate = can('execution.operate');
    const mine = userId != null && same(userId, work.claimed_by);
    const station = work.claimed_station_id ?? context.claimed_station_id;
    const choices = context.station_choices ?? [];

    function start(command, title) {
        setAction({
            title, path: `${quality}/rework/${command}`, context: `${context.serial ?? ''} · 返工 #${work.id}`,
            fields: <>
                {command === 'reassign' && <ReworkTargetField operators={operators} unitId={context.unit_id} claimedBy={work.claimed_by} />}
                {command === 'handover' && <StationField label="原签收工位" choices={choices} station={station} />}
                <Input name="reason" label="原因 / 说明" maxLength={1500} required pattern=".*\S.*" />
            </>,
            body: (values) => ({
                ...(context.unit_id ? { unit_id: context.unit_id } : { serial: context.serial }),
                rework_id: work.id, reason: values.reason.trim(),
                ...(values.target_user_id && { target_user_id: Number(values.target_user_id) }),
                ...(values.station_id && { station_id: Number(values.station_id) }),
            }),
        });
    }

    return <>
        {manager && <Button variant="secondary" onClick={() => start('reassign', '改派他人')}>{compact ? '改派' : '改派他人'}</Button>}
        {(manager || (operate && mine)) && <Button variant="secondary" onClick={() => start('release-claim', '释放签收')}>
            {compact ? '释放签收' : '释放签收（退回待认领）'}
        </Button>}
        {operate && !mine && <Button variant="secondary" onClick={() => start('handover', '接手返工')}>{compact ? '接手' : '接手返工'}</Button>}
        {action && <ActionDialog action={action} onClose={() => setAction(null)} onDone={() => { setAction(null); onDone(action.title); }} />}
    </>;
}

function QualityPanel({ data, identity, operate, auth, setAction, reload, onTab }) {
    const { toast } = useToast();
    const trace = useUnitTrace(data.unit);
    const logs = (trace.data?.history ?? []).filter((row) => row.parameters?.event === 'ipqc');
    const holds = data.holds ?? [];
    const active = holds.filter((hold) => !hold.cleared_at);
    const reworks = data.reworks ?? [];
    const rework = reworks.findLast((row) => !row.closed_at);
    const inspectionStep = (data.steps ?? []).findLast((row) => !data.route?.steps?.find((step) => same(step.number, row.number))?.traveler?.pack_to_stock);
    const canQuality = auth.can('execution.quality');
    const canFqc = auth.can('execution.fqc');
    const semiFinished = data.route?.end_mode === 'semi_finished';
    const skipFqc = data.order.is_preassembly_branch || (semiFinished && !data.route.fqc?.length);
    const unitId = identity.unit_id;
    const context = serial(data.unit);
    const missingCodes = [...holds, ...reworks, ...(data.bad_part_cases ?? [])].some((row) => row.defect_code_id && !row.defect_code);
    const directory = usePolledResource(({ signal }) => api(`${quality}/defect-codes`, { signal }), {
        deps: [unitId], intervalMs: 0,
        enabled: missingCodes && (canQuality || operate || auth.can('execution.supervise') || auth.can('execution.engineer')
            || ['admin', 'supervisor'].includes(auth.role)),
    });
    const codes = new Map((Array.isArray(directory.data?.data) ? directory.data.data : []).map((item) => [item.id, item]));

    function defectBadge(row) {
        const code = row.defect_code ?? codes.get(row.defect_code_id);
        if (code) return <Badge tone="danger">{code.code} · {code.name}</Badge>;
        return row.defect_code_id ? <Badge tone="danger">缺陷代码 #{row.defect_code_id}</Badge> : null;
    }

    function command(suffix, title, fields, body, challenge = false) {
        const path = `${quality}/${suffix}`;
        setAction({ title, path, context, fields, body, prepare: challenge ? `${path}/signature` : undefined });
    }
    function fqc() {
        const wsMap = new Map((data.workstations ?? []).map((ws) => [String(ws.id), ws]));
        const stationOptions = [
            { value: '', label: '无需指定工位（独立 FQC 放行）' },
            ...(inspectionStep?.station_choices ?? []).map((id) => {
                const ws = wsMap.get(String(id));
                return { value: String(id), label: ws ? `${ws.code} · ${ws.name}` : `工位 #${id}` };
            }),
        ];
        command('fqc', 'FQC 终检放行', <>
            {(inspectionStep?.station_choices?.length ?? 0) > 0 && (
                <Select name="station_id" label="终检工位（可选）" defaultValue="" options={stationOptions} />
            )}
            <CheckList checks={(data.route?.fqc ?? []).map((label) => ({ key: label, label }))} />
            <p className="mes-muted">签字核验有效期 120 秒。</p>
        </>, (values, form) => ({
            unit_id: unitId,
            ...(values.station_id ? { station_id: Number(values.station_id) } : {}),
            checks: form.getAll('checks'),
        }), true);
    }

    const failed = active.length === 1 && active[0].step_no != null ? active[0] : null;
    const routeSteps = travelerReworkSteps(data);
    const row = { route_steps: routeSteps, route_edges: data.graph?.edges,
        ...(failed && { id: failed.id, step_no: failed.step_no, failure_routing: failed.failure_routing }) };
    const offers = data.quality_disposition_offers ?? [];
    const canOpenRework = !offers.length || active.some((hold) => ['ipqc', 'process_inspection'].includes(hold.kind));

    function authorizeRetest(offer) {
        const path = `${quality}/rework/authorize-retest`;
        setAction({
            title: '授权复测', path, context, prepare: `${path}/signature`, reworkTarget: offer.target_step,
            fields: <>
                <p>复测工序 {offer.test_step} · 失败报告 #{offer.report_id}</p>
                <ReworkFields row={row} mode="authorize_retest" offer={offer} />
                <Input name="reason" label="授权原因" pattern=".*\S.*" maxLength={1500} required />
            </>,
            body: ({ reason }) => ({ unit_id: unitId, step: offer.test_step, report_id: offer.report_id, reason: reason.trim() }),
        });
    }
    const reworkProgress = data.steps?.find((row) => same(row.number, rework?.target_step));
    return (
        <>
            <Card title="质量冻结">
                <div className="grid gap-3">
                    {!holds.length && <p className="mes-muted">本台暂无冻结记录。</p>}
                    {[...active, ...holds.filter((hold) => hold.cleared_at)].map((hold) => (
                        <div key={hold.id} className="grid gap-2 border-b border-slate-200 pb-3">
                            <div className="mes-button-row">
                                <Badge tone={hold.cleared_at ? 'neutral' : 'danger'}>{hold.cleared_at ? '已解除' : '冻结中'}</Badge>
                                <strong>{holdLabels[hold.kind] ?? '质量冻结'} #{hold.id}</strong>
                                {defectBadge(hold)}
                                <span>{hold.step_no ? `工序 ${hold.step_no}` : '整台 / 批次'}</span>
                                {hold.disposition_type === 'concession' && hold.concession_ref && <Badge tone="warning">让步 {hold.concession_ref}</Badge>}
                            </div>
                            <p>{hold.reason} · {formatDateTime(hold.created_at)}</p>
                            {hold.cleared_at && <p>解除 · {hold.clear_reason} · {formatDateTime(hold.cleared_at)}</p>}
                            {!hold.cleared_at && canQuality && ['ipqc', 'process_inspection'].includes(hold.kind) && <div><Button variant="secondary" onClick={() => command(
                                'holds/clear', '解除冻结', <HoldClearFields allowConcession />,
                                (values) => ({
                                    unit_id: unitId,
                                    hold_id: hold.id,
                                    reason: values.reason,
                                    ...(values.disposition === 'concession'
                                        ? { disposition: 'concession', concession_ref: values.concession_ref }
                                        : {}),
                                }), true,
                            )}>解除冻结</Button></div>}
                        </div>
                    ))}
                </div>
            </Card>
            <Card title="IPQC 巡检日志">
                {trace.error && <InlineAlert tone="warning">无法读取本台巡检日志。{trace.error.message}</InlineAlert>}
                {!trace.data && !trace.error && <p className="mes-muted" role="status">正在读取巡检日志…</p>}
                {trace.data && !logs.length && <p className="mes-muted">本台暂无 IPQC 巡检记录。</p>}
                {logs.length > 0 && <ul className="grid gap-2">
                    {logs.map((row) => <li key={row.id} className="mes-button-row">
                        <Badge tone={row.parameters.pass ? 'ok' : 'danger'}>{row.parameters.pass ? '合格' : '不合格'}</Badge>
                        <span>工序 {row.parameters.step} · {row.operator?.name ?? '—'} · {formatDateTime(row.processed_at)}</span>
                        {row.parameters.notes && <span>{row.parameters.notes}</span>}
                    </li>)}
                </ul>}
            </Card>
            <Card title="返工与不良品">
                <div className="grid gap-3">
                    {reworks.map((row) => (
                        <section key={row.id} className="grid gap-1 border-b border-slate-200 pb-2">
                            <div className="mes-button-row"><strong>返工 #{row.id}</strong><Badge>{reworkStates[row.status] ?? row.status}</Badge></div>
                            <p>返工工序 {row.target_step} · 复检工序 {row.test_step} · {row.reason}</p>
                            {defectBadge(row)}
                            <ReworkHistory work={row} routeSteps={routeSteps} />
                            {row.repair_notes && <p>{row.repair_notes}</p>}
                        </section>
                    ))}
                    {(data.bad_part_cases ?? []).map((row) => (
                        <p key={row.id}><Link className="text-teal-800 underline" to="/quality?tab=bad-parts">不良品单 #{row.id}</Link>
                            {defectBadge(row)} · {row.defect_reason ?? row.reason}</p>
                    ))}
                    <div className="mes-button-row">
                        <Link className="mes-button mes-button--secondary" to="/quality?tab=bad-parts">不良品台账</Link>
                        {canQuality && !rework && offers.map((offer) => <div key={offer.report_id} className="mes-button-row">
                            <span>工序 {offer.test_step} · 失败报告 #{offer.report_id}</span>
                            <Button disabled={!offer.can_sign} title={!offer.can_sign ? (offer.pending_review ? '请先复核测试报告' : '请核对复测工序状态和签署资格') : undefined}
                                onClick={() => authorizeRetest(offer)}>授权复测</Button>
                            {!offer.can_sign && <span className="mes-muted">{offer.pending_review
                                ? '请先复核测试报告。' : '请核对复测工序状态和签署资格。'}</span>}
                        </div>)}
                        {canQuality && !rework && canOpenRework && routeSteps.length > 0 && <Button variant="secondary" onClick={() => command('rework', '开返工单', <>
                            <ReworkFields row={row} testLabel="复检工序" />
                            <Input name="reason" label="返工原因" maxLength={1500} required />
                        </>, (values) => ({ unit_id: unitId, step: Number(values.step), test_step: Number(values.test_step), reason: values.reason.trim() }))}>开返工单</Button>}
                        {operate && rework?.status === 'open' && <Button variant="secondary" onClick={() => command('rework/claim', '签收返工', <>
                            <StationField choices={reworkProgress?.station_choices} station={reworkProgress?.station_id} label="返工工位" />
                            <Input name="scanned_unit" label="扫描需返工的 SN / PSN" scanner maxLength={UNIT_IDENTIFIER_MAX_LENGTH} required />
                        </>, (values) => ({ ...values, unit_id: unitId }))}>签收返工</Button>}
                        {operate && rework?.status === 'claimed' && auth.user?.id != null && same(rework.claimed_by, auth.user.id) && <Button variant="secondary" onClick={() => command('rework/repair', '登记返工处理', <>
                            <StationField choices={reworkProgress?.station_choices} station={reworkProgress?.station_id} label="返工工位" />
                            <Input name="reason" label="实际返工和换件记录" maxLength={1500} required />
                        </>, (values) => ({ ...values, unit_id: unitId }))}>登记返工处理</Button>}
                        <ReworkTransfers compact work={rework} operators={data.rework_operators} userId={auth.user?.id} can={auth.can}
                            onDone={(title) => { toast(`${title}完成。`, { tone: 'ok' }); reload(); }}
                            context={{ unit_id: unitId, serial: context, station_choices: reworkProgress?.station_choices, claimed_station_id: reworkProgress?.station_id }} />
                    </div>
                </div>
            </Card>
            <Card title="FQC 终检放行">
                {skipFqc ? <p className="mes-muted">本路线无需 FQC 终检放行。</p> : data.fqc?.passed ? (() => {
                    const shipped = data.packing?.state === 'shipped' || data.unit?.status === 'shipped';
                    const putAway = Boolean(data.putaway);
                    return <div className="grid gap-3">
                        <div className="mes-button-row">
                            <Badge tone="ok">已签字放行</Badge><span>{formatDateTime(data.fqc.at)} · {data.fqc.by_name ?? `签字人 #${data.fqc.by}`}</span>
                            {(data.fqc.checks ?? []).map((check) => <Badge key={check}>{check}</Badge>)}
                        </div>
                        {semiFinished ? (
                            !data.unit.semi_finished_stock && <div><Button onClick={() => onTab('packing')}>前往半成品入库</Button></div>
                        ) : !putAway && !shipped ? (
                            <div className="mes-button-row">
                                <p className="mes-muted">FQC 已放行，下一步请前往「包装与入库」完成装箱入库，再至「发运管理」扫码装车。</p>
                                {onTab && <Button variant="primary" onClick={() => onTab('packing')}>前往包装与入库</Button>}
                            </div>
                        ) : !shipped ? (
                            <div className="mes-button-row">
                                <p className="mes-muted">本台已完成成品入库，可前往「发运管理」扫码装车。</p>
                                <Link className="mes-button mes-button--secondary" to="/shipping">前往发运管理</Link>
                            </div>
                        ) : null}
                    </div>;
                })() : <div className="mes-button-row">
                    <Badge tone="warning">待终检</Badge>
                    {canFqc && <Button onClick={fqc} disabled={!data.unit.sn && !data.unit.serial_no}
                        title={!data.unit.sn && !data.unit.serial_no ? '请先绑定最终 SN 再进行终检放行' : undefined}>FQC 终检放行</Button>}
                </div>}
            </Card>
        </>
    );
}

const packingStates = [['unassigned', '未装'], ['open', '已开箱/托'], ['sealed', '已封'], ['shipped', '已发运']];

function PackingPanel({ data, identity, operate, setAction, reload }) {
    const auth = useAuth();
    const { toast } = useToast();
    const wsMap = useContext(WorkstationMapContext);
    const [packRev, setPackRev] = useState(0);
    const [busy, setBusy] = useState(false);
    const [packError, setPackError] = useState('');
    const [cartonCode, setCartonCode] = useState('');
    const [palletCode, setPalletCode] = useState('');
    const [selectedCarton, setSelectedCarton] = useState('');
    const [selectedPallet, setSelectedPallet] = useState('');
    const packaging = data.packing ?? {};
    const stage = packingStates.findIndex(([key]) => key === packaging.state);
    const packStep = data.route?.steps?.find((step) => step.traveler?.pack_to_stock);
    const progress = data.steps?.find((row) => same(row.number, packStep?.number));
    const defaultStation = progress?.station_id ?? (progress?.station_choices?.length === 1 ? progress.station_choices[0] : packStep?.station);
    const [stationId, setStationId] = useState(() => defaultStation ? String(defaultStation) : '');
    const record = fromJson(data.passes?.findLast((row) => same(row.step_no, packStep?.number) && !row.invalidated_at)?.production_record);
    const fields = packStep ? operationFields(packStep, progress?.actions ?? [], record.action_records ?? {}) : { checks: [], fields: [] };
    const feeders = packStep?.traveler?.feeders ?? [];
    const canStore = auth.can('receiving.receive') || (packStep && operate);
    const canPrint = operate || auth.can('view work orders') || auth.can('execution.ship') || auth.can('execution.quality');
    const canUnpack = (operate || auth.can('execution.quality')) && ['open', 'sealed'].includes(packaging.state);
    const canEditPackaging = Boolean(packStep && !data.unit.semi_finished_stock && (operate || canUnpack) && packaging.state !== 'shipped');
    const canScan = canStore && data.fqc?.passed && !data.putaway && (!packStep || packaging.state === 'sealed');
    const label = data.unit_label;
    const sn = data.unit.sn ?? data.unit.serial_no;
    const inlinePack = usePolledResource(
        ({ signal }) => api(`${orders}/units/${identity.unit_id}/packaging`, { signal }),
        { enabled: canEditPackaging, deps: [identity.unit_id, packRev], intervalMs: 0 },
    );
    const inlineState = inlinePack.data?.data;
    const stationChoices = progress?.station_choices?.length ? progress.station_choices : inlineState?.station_choices ?? [];
    const effectiveStation = progress?.station_id ?? inlineState?.station_id ?? (stationChoices.length === 1
        ? Number(stationChoices[0]) : stationChoices.length ? stationChoices.find((id) => same(id, stationId)) : defaultStation);
    const serialLabel = `/packaging/labels/serial-unit/${data.unit.id}`;
    const labelQuery = new URLSearchParams();
    if (label?.station_id ?? effectiveStation) labelQuery.set('station_id', label?.station_id ?? effectiveStation);
    if (label?.reprint_receipt) labelQuery.set('receipt', label.reprint_receipt);
    const printUnit = sn && (!label || label.can_print || label.reprint_receipt);
    const labelLinks = [
        printUnit && ['整机 PDF 标签', `${serialLabel}/pdf?${labelQuery}`],
        printUnit && ['整机 ZPL 标签', `${serialLabel}/zpl?${labelQuery}`],
        packaging.carton_id && ['箱号 PDF 标签', `/packaging/labels/carton/${packaging.carton_id}/pdf`],
        packaging.pallet_id && ['托盘 PDF 标签', `/packaging/labels/pallet/${packaging.pallet_id}/pdf`],
        packaging.pallet_id && ['托盘 ZPL 标签', `/packaging/labels/pallet/${packaging.pallet_id}/zpl`],
    ].filter(Boolean);

    const openCartons = inlineState?.cartons ?? [];
    const openPallets = inlineState?.pallets ?? [];
    const stationHint = busy ? '正在更新包装状态，请稍候' : !effectiveStation ? '请先选择包装工位' : undefined;
    const packHint = stationHint ?? (!selectedCarton && !selectedPallet ? '请先选择在用包装箱或托盘' : undefined);
    const palletHint = stationHint ?? (!openPallets.some((row) => same(row.id, selectedPallet)) ? '请先选择在用托盘' : undefined);
    const canPalletize = Boolean(packaging.carton_id && !packaging.pallet_id);
    const stationOptions = stationChoices.map((id) => {
        const ws = wsMap.get(String(id));
        return { value: String(id), label: ws ? `${ws.code} · ${ws.name}` : `工位 #${id}` };
    });

    async function callPack(suffix, body = {}, successMsg = '包装状态已更新。') {
        if (busy) return null;
        setBusy(true);
        setPackError('');
        try {
            const response = await api(`${orders}/units/${identity.unit_id}/packaging${suffix}`, {
                method: 'POST',
                body: { ...(effectiveStation ? { station_id: Number(effectiveStation) } : {}), ...body },
            });
            setPackRev((value) => value + 1);
            reload?.();
            toast(successMsg, { tone: 'ok' });
            return response.data;
        } catch (error) {
            setPackError(/\p{Script=Han}/u.test(error.message) ? error.message : '包装操作未完成，请核对工位和容器状态后重试。');
            return null;
        } finally {
            setBusy(false);
        }
    }

    return (
        <>
            <Card title="包装状态">
                <ol className="flex flex-wrap items-center gap-3" aria-label="包装状态进度">
                    {packingStates.map(([key, text], index) => (
                        <li key={key} className="flex items-center gap-3" aria-current={index === Math.max(stage, 0) ? 'step' : undefined}>
                            {index > 0 && <span aria-hidden="true" className="mes-muted">→</span>}
                            <Badge tone={index === Math.max(stage, 0) ? 'teal' : index < stage ? 'ok' : 'neutral'}>{text}</Badge>
                        </li>
                    ))}
                </ol>
                <dl className="my-4 grid grid-cols-2 gap-3"><div><dt>箱号</dt><dd>{packaging.carton ?? '—'}</dd></div><div><dt>托盘号</dt><dd>{packaging.pallet ?? '—'}</dd></div></dl>
                {canEditPackaging && (
                    <div className="mt-3 grid gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3">
                        {packError && <InlineAlert tone="danger">{packError}</InlineAlert>}
                        {operate && !data.fqc?.passed && <InlineAlert tone="warning">请先完成 FQC 终检放行，再在本页办理装箱或装托。</InlineAlert>}
                        {!effectiveStation && <p className="mes-muted">请先选择包装工位</p>}
                        {inlinePack.error && <InlineAlert tone="danger" actions={<Button onClick={inlinePack.refresh}>重新读取</Button>}>包装工位读取失败。</InlineAlert>}
                        {!progress?.station_id && !inlineState?.station_id && stationOptions.length > 0 && (
                            <Select label="包装工位" value={effectiveStation ?? ''} onChange={(event) => setStationId(event.target.value)}
                                options={stationOptions.length > 1 ? [{ value: '', label: '请选择工位' }, ...stationOptions] : stationOptions} />
                        )}
                        {operate && data.fqc?.passed && <>
                            {(packaging.state !== 'sealed' || canPalletize) && (
                                <div className="grid gap-3 sm:grid-cols-2">
                                    {packaging.state !== 'sealed' && <div className="grid gap-2 rounded border border-slate-200 bg-white p-3">
                                        <Select label="选择在用包装箱" value={selectedCarton} onChange={(event) => setSelectedCarton(event.target.value)}
                                            options={[{ value: '', label: '不使用包装箱 / 待选' }, ...openCartons.map((c) => ({ value: String(c.id), label: `${c.carton_no} · ${c.qty} 台` }))]} />
                                        <div className="flex flex-wrap items-end gap-2 [&>.mes-field]:flex-1">
                                            <Input label="新箱号（选填）" className="min-w-0 flex-1" value={cartonCode} maxLength={30} onChange={(event) => setCartonCode(event.target.value)} />
                                            <Button variant="secondary" className="shrink-0" disabled={Boolean(stationHint)} title={stationHint} onClick={async () => {
                                                const created = await callPack('/cartons', {
                                                    ...(cartonCode.trim() ? { code: cartonCode.trim() } : {}),
                                                    ...(selectedPallet ? { pallet_id: Number(selectedPallet) } : {}),
                                                }, '已创建包装箱。');
                                                if (created?.container?.id) {
                                                    setSelectedCarton(String(created.container.id));
                                                    setCartonCode('');
                                                }
                                            }}>开新箱</Button>
                                        </div>
                                    </div>}
                                    <div className="grid gap-2 rounded border border-slate-200 bg-white p-3">
                                        <Select label="选择在用托盘" value={selectedPallet} onChange={(event) => setSelectedPallet(event.target.value)}
                                            options={[{ value: '', label: '不装托盘 / 待选' }, ...openPallets.map((p) => ({ value: String(p.id), label: `${p.pallet_no} · ${p.qty} 台` }))]} />
                                        <div className="flex flex-wrap items-end gap-2 [&>.mes-field]:flex-1">
                                            <Input label="新托号（选填）" className="min-w-0 flex-1" value={palletCode} maxLength={30} onChange={(event) => setPalletCode(event.target.value)} />
                                            <Button variant="secondary" className="shrink-0" disabled={Boolean(stationHint)} title={stationHint} onClick={async () => {
                                                const created = await callPack('/pallets', {
                                                    ...(palletCode.trim() ? { code: palletCode.trim() } : {}),
                                                }, '已创建托盘。');
                                                if (created?.container?.id) {
                                                    setSelectedPallet(String(created.container.id));
                                                    setPalletCode('');
                                                }
                                            }}>开新托</Button>
                                        </div>
                                    </div>
                                </div>
                            )}
                            <div className="mes-button-row">
                                {packaging.state === 'unassigned' && (
                                    <Button disabled={Boolean(packHint)} title={packHint} onClick={() => callPack('/pack', {
                                        ...(selectedCarton ? { carton_id: Number(selectedCarton) } : {}),
                                        ...(selectedPallet ? { pallet_id: Number(selectedPallet) } : {}),
                                    }, '整机已装入容器。')}>确认装入容器</Button>
                                )}
                                {canPalletize && openPallets.length > 0 && (
                                    <Button variant="secondary" disabled={Boolean(palletHint)} title={palletHint}
                                        onClick={() => callPack(`/cartons/${packaging.carton_id}/pallet`, { pallet_id: Number(selectedPallet) }, '包装箱已关联到托盘。')}>本箱上托</Button>
                                )}
                                {packaging.carton_open && packaging.carton_id && (
                                    <Button disabled={Boolean(stationHint)} title={stationHint}
                                        onClick={() => callPack(`/cartons/${packaging.carton_id}/close`, {}, '包装箱已封箱。')}>封箱</Button>
                                )}
                                {packaging.pallet_id && !packaging.carton_open && packaging.state === 'open' && (
                                    <Button disabled={Boolean(stationHint)} title={stationHint}
                                        onClick={() => callPack(`/pallets/${packaging.pallet_id}/close`, {}, '托盘已封托。')}>封托</Button>
                                )}
                            </div>
                        </>}
                        {operate && openCartons.filter((row) => Number(row.qty) === 0).map((row) =>
                            <div className="mes-button-row" key={row.id}>
                                <span>空箱 {row.carton_no}</span>
                                <Button variant="ghost" disabled={Boolean(stationHint)} title={stationHint} onClick={async () => {
                                    const result = await callPack(`/cartons/${row.id}/discard`, {}, '已作废空箱。');
                                    if (result && same(selectedCarton, row.id)) setSelectedCarton('');
                                }}>作废空箱</Button>
                            </div>)}
                        {canUnpack && <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                            event.preventDefault();
                            const reason = new FormData(event.currentTarget).get('reason').trim();
                            if (reason) callPack('/unpack', { reason }, '整机已移出容器。');
                        }}>
                            <Input label="移出原因" name="reason" required pattern=".*\S.*" maxLength={1500} />
                            <Button type="submit" variant="secondary" disabled={Boolean(stationHint)} title={stationHint}>移出容器</Button>
                        </form>}
                    </div>
                )}
                {canPrint && labelLinks.length > 0 && <details className="mt-3">
                    <summary className="w-fit cursor-pointer font-semibold text-teal-800"><Printer size={16} className="mr-2 inline" />打印标签</summary>
                    <div className="mes-button-row mt-2">{labelLinks.map(([name, url]) => <a className="mes-button mes-button--secondary" key={name}
                        href={appPath(url)} target="_blank" rel="noreferrer">{name}</a>)}</div>
                </details>}
            </Card>
            {data.route?.end_mode !== 'semi_finished' && <Card title="成品入库">
                {data.putaway ? <div className="mes-button-row">
                    <Badge tone="ok">已上架</Badge><span>成品库位 {data.putaway.bin_code}</span><strong>入库单 {data.putaway.document_no}</strong>
                    <span>{formatDateTime(data.putaway.posted_at)}</span>
                </div> : <div className="mes-button-row">
                    <Badge tone="warning">{data.fqc?.passed ? '待扫库位' : '待 FQC 放行'}</Badge>
                    {canScan && <Button onClick={() => setAction({
                        title: '扫码上架', context: serial(data.unit), path: `${orders}/execution/store-product`,
                        fields: <>
                            <Input name="bin" label="成品库位码" scanner maxLength={100} required />
                            {packStep && <StationField choices={stationChoices} station={effectiveStation} label="包装工位" />}
                            <CheckList checks={fields.checks} /><RecordFields fields={fields.fields} />
                            {scanFields(feeders, 'feeder')}
                        </>,
                        body: (values, form) => ({
                            unit_id: identity.unit_id, station_id: values.station_id, bin: values.bin, checks: form.getAll('checks'),
                            records: enteredRecords(values, fields.fields), feeders: Object.fromEntries(feeders.map((row) => [row.key, values[`feeder-${row.key}`]])),
                        }),
                    })}>扫码上架</Button>}
                </div>}
            </Card>}
        </>
    );
}
