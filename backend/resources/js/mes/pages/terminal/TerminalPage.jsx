import React, { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Ellipsis, FileBox, ScanBarcode, Tags, TriangleAlert, UserRound, Repeat2, LogOut, PackageCheck, PauseCircle, Volume2, VolumeX } from 'lucide-react';
import { Link } from 'react-router-dom';
import { AnimatedModal, ScanFeedbackBanner as MotionScanFeedback } from '../../components/MotionPrimitives.jsx';
import { OrderEngineeringDocsCard } from '../../components/EngineeringDocumentsPanel.jsx';
import SemiFinishedReceipt from '../../components/SemiFinishedReceipt.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import { appPath } from '../../lib/appPath.js';
import { useAuth } from '../../lib/auth.jsx';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';
import LabelPrintQueueDrawer, { LabelReprintModal, useLabelQueue } from './LabelPrintQueueDrawer.jsx';
import { packagingScanMode, usePackaging } from './InlinePackagingPanel.jsx';
import { materialBindingStatus, materialKey } from './MaterialBindChecklist.jsx';
import MaterialSignDesk from './MaterialSignDesk.jsx';
import QuickBadPartModal from './QuickBadPartModal.jsx';
import SnEscapeModal from './SnEscapeModal.jsx';
import UnitShortageModal from './UnitShortageModal.jsx';
import StationExceptionModal, { ExceptionSummary } from './StationExceptionModal.jsx';
import OrderPreparationCard from './OrderPreparationCard.jsx';
import { clearSessionCache } from './sopMediaCache.js';
import { isScanMuted, playScanTone, prepareScanAudio, setScanMuted } from './scanAudio.js';
import TerminalJob from './TerminalJob.jsx';
import { countdownText, StationFeedback, useCountdown } from './TerminalUI.jsx';
import { focusOf, inlineFocus, multipart, payload, sessionKey, stationRoot, stationWrite } from './terminalApi.js';
import useStationDesk from './useStationDesk.js';
import './terminal.css';

const normalized = (value) => String(value ?? '').replace(/\s/g, '').toUpperCase();
const jobMaterials = (job) => job?.material_progress?.length ? job.material_progress
    : job?.materials?.length ? job.materials : job?.next?.materials ?? [];
const contextKey = (job) => [job?.order_id, job?.unit, job?.step, job?.cycle, job?.release, job?.rework_id].join(':');
const unitLabel = (job) => ({
    id: 'unit:' + job.unit, status: 'queued', type: 'unit', subject_id: job.unit,
    code: job.serial, document_url: stationRoot + '/label/' + job.unit,
});

const SUCCESS_VISIBLE_MS = 3000;

// Success confirms a scan and fades on its own; warnings and errors stay until the next scan or until closed.
function ScanFeedbackBanner(props) {
    const key = props.feedbackId ?? props.message;
    const success = props.status === 'success' || props.status === 'ok';
    const [hidden, setHidden] = useState(null);
    useEffect(() => {
        if (!success || !props.message) return undefined;
        const timer = setTimeout(() => setHidden(key), SUCCESS_VISIBLE_MS);
        return () => clearTimeout(timer);
    }, [success, props.message, key]);
    if (!props.message || hidden === key) return null;
    const close = !success && <button type="button" className="st-toast-close" aria-label="关闭提示" onClick={() => setHidden(key)}>×</button>;
    if (props.status === 'warning') return <InlineAlert key={key} tone="warning" actions={close}>
        <span className="whitespace-pre-line">{props.message}</span>
    </InlineAlert>;
    return <div key={key} className="st-toast" data-tone={success ? 'ok' : 'danger'}><MotionScanFeedback {...props} />{close}</div>;
}

function scannerPrompt(intent, worker, job, scanMode, materialLabel) {
    if (intent === 'enter') return '扫描接班员工牌';
    if (intent === 'leave') return '扫描当前员工牌离岗';
    if (!worker) return '扫描员工牌上岗';
    if (!job || job.semi_finished_stock) return '请扫描设备 SN 码';
    if (job.mine && job.next?.kind === 'store_semi_finished') return '扫描半成品入库库位码';
    if (job.mode === 'fqc' && job.end_mode === 'semi_finished') return '回扫半成品 SN';
    if (scanMode === 'bin') return '扫描成品库位码';
    if (scanMode === 'unit') return '回扫整机 SN 装箱 / 装托';
    if (job.next?.kind === 'wait' || job.mode === 'inspection_hold') return '工位扫码';
    if (job.mine && job.next?.pending_final_sn) return '回扫最终 SN';
    if (job.mine && job.next?.kind === 'material') return materialLabel;
    return '回扫整机 SN';
}

function ScanGuide({ worker, completed }) {
    const active = !worker ? 1 : completed ? 3 : 2;
    const steps = [['①', '刷工牌上岗'], ['②', '扫整机 / 物料条码作业'], ['③', '完工回扫 / 刷工牌下岗']];
    return <div className="st-guide">
        <ol aria-label="工位作业步骤">
            {steps.map(([mark, label], index) => <li key={label} aria-current={active === index + 1 ? 'step' : undefined}
                data-done={active > index + 1 ? 'true' : undefined}>
                <span className="st-guide__mark" data-step={index + 1}>{mark}</span>{' '}<span className="st-guide__label">{label}</span>
            </li>)}
        </ol>
        <p>再次刷同一工牌即离岗下线</p>
    </div>;
}

// Only the operator pill needs to update every second, even with a long inspection sheet open.
function StationOperator({ worker }) {
    const expiry = useCountdown(worker?.expires_at);
    const expiring = Number.isFinite(expiry) && expiry < 300;
    return <div className="st-operator" data-on={worker ? 'true' : undefined}>
        <span className="st-operator__avatar" aria-hidden="true">{worker?.name ? worker.name.slice(0, 1) : <UserRound size={18} />}</span>
        <span className="st-operator__who"><span title={worker?.name}>{worker?.name ?? '未上岗'}</span></span>
        {worker && <Badge tone={expiring ? 'warning' : 'teal'}>
            {Number.isFinite(expiry) ? `${expiring ? '空闲注销' : '在岗 ·'} ${countdownText(expiry)}` : '在岗'}
        </Badge>}
    </div>;
}

/** Low-frequency station tools live behind one button so the header only shows what a worker uses every hour. */
function MoreMenu({ children }) {
    const [open, setOpen] = useState(false);
    const root = useRef(null);
    const menu = useRef(null);
    useLayoutEffect(() => {
        if (!open) return undefined;
        // Keep the menu out of the scrolling toolbar's clip, even when the trigger is near the left edge.
        const position = () => {
            const rect = root.current.getBoundingClientRect();
            const above = rect.top - 16;
            const below = window.innerHeight - rect.bottom - 16;
            const upwards = below < menu.current.scrollHeight && above > below;
            const right = Math.min(window.innerWidth - rect.right, window.innerWidth - menu.current.offsetWidth - 8);
            Object.assign(menu.current.style, {
                right: Math.max(8, right) + 'px',
                top: upwards ? 'auto' : Math.max(8, rect.bottom + 8) + 'px',
                bottom: upwards ? Math.max(8, window.innerHeight - rect.top + 8) + 'px' : 'auto',
                maxHeight: Math.min(window.innerHeight - 16, upwards ? above : below) + 'px',
            });
        };
        position();
        menu.current.querySelector('button:enabled')?.focus({ preventScroll: true });
        const outside = (event) => { if (!root.current?.contains(event.target)) setOpen(false); };
        window.addEventListener('resize', position);
        window.addEventListener('scroll', position, true);
        document.addEventListener('pointerdown', outside);
        document.addEventListener('focusin', outside);
        return () => {
            window.removeEventListener('resize', position);
            window.removeEventListener('scroll', position, true);
            document.removeEventListener('pointerdown', outside);
            document.removeEventListener('focusin', outside);
        };
    }, [open]);
    function navigate(event) {
        if (!open || event.nativeEvent.isComposing) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            setOpen(false);
            root.current.querySelector('[aria-haspopup]')?.focus();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const items = [...menu.current.querySelectorAll('button:enabled')];
            const next = items.indexOf(document.activeElement) + (event.key === 'ArrowDown' ? 1 : -1);
            items[(next + items.length) % items.length]?.focus();
        }
    }
    return <div className="st-more" ref={root} onKeyDown={navigate}>
        <Button variant="ghost" aria-haspopup="menu" aria-expanded={open} onClick={() => setOpen(!open)}>
            <Ellipsis size={17} />更多
        </Button>
        {open && <div className="st-more__menu" ref={menu} role="menu" aria-label="更多工位操作"
            onClick={(event) => { if (event.target.closest('button')) setOpen(false); }}>
            {children}
        </div>}
    </div>;
}

/** Decorative scanner: a barcode with a sweeping laser line (aria-hidden; motion stops under reduced motion). */
function ScanArt({ badge = false }) {
    return <div className={`st-art${badge ? ' st-art--badge' : ''}`} aria-hidden="true">
        <div className="st-art__frame">
            {badge ? <><span className="st-art__avatar" /><span className="st-art__line" /><span className="st-art__line st-art__line--short" /></>
                : Array.from({ length: 15 }, (_, index) => <i key={index} style={{ '--w': [2, 1, 3, 1, 2, 4, 1, 2, 1, 3, 2, 1, 4, 1, 2][index] }} />)}
            <span className="st-art__laser" />
        </div>
    </div>;
}

function Gate({ session, error, feedback, busy, refresh, logout }) {
    return <main className="st-gate">
        <Card className="st-stack">
            <div className="mes-terminal__icon"><ScanBarcode size={36} /></div>
            <h1>固定工位终端</h1>
            {error ? <InlineAlert tone="danger" title="无法读取工位状态"
                actions={<Button onClick={() => refresh()}>重试</Button>}>{error.message}</InlineAlert>
                : !session ? <p role="status">正在读取工位状态…</p>
                    : session.personal_login ? <>
                        <InlineAlert tone="warning" title="此浏览器正在个人登录">退出个人登录后即可刷卡作业。</InlineAlert>
                        {!session.station && <Link className="mes-button mes-button--secondary" to="/settings">管理员绑定工位</Link>}
                        <Button disabled={busy} onClick={logout}>退出个人登录</Button>
                    </> : <>
                        <InlineAlert tone="warning" title="浏览器未绑定工位">请管理员在本浏览器打开设置，选择工位并绑定。</InlineAlert>
                        <Link className="mes-button mes-button--primary" to="/settings">前往设置绑定工位</Link>
                    </>}
            <ScanFeedbackBanner {...feedback} />
        </Card>
    </main>;
}

function StationCockpit({ model }) {
    const { session, desk, busy, feedback, report, refresh, run, retry, error } = model;
    const { station, worker } = session;
    const [pendingPreparation, setPendingPreparation] = useState(null);
    const job = pendingPreparation || desk?.job?.mode === 'preparation_required' ? null : desk?.job;
    const focusKey = contextKey(job);
    const queueOwner = [worker?.id, session.revision, session.shift?.id ?? worker?.shift_id].join(':');
    const queue = useLabelQueue(station.id, queueOwner, worker?.session_id);
    const addLabels = queue.add;
    const packing = usePackaging(job, session, queue.add);
    const [selected, setSelection] = useState(null);
    const [ledger, setLedger] = useState(null);
    const [lastCompleted, setLastCompleted] = useState(null);
    const [intent, setIntent] = useState('auto');
    const [pendingBadge, setPendingBadge] = useState(null);
    const badgeContext = JSON.stringify([sessionKey(session), focusKey, intent]);
    const masked = !worker || intent !== 'auto';
    const [muted, setMuted] = useState(isScanMuted);
    const [scannerReady, setScannerReady] = useState(false);
    const [choices, setChoices] = useState(null);
    const [drawer, setDrawer] = useState(false);
    const [preview, setPreview] = useState(null);
    const [operation, setOperation] = useState(null);
    const modal = operation?.key === focusKey ? operation : null;
    const [exceptionModal, setExceptionModal] = useState(null);
    const openExceptions = desk?.station_exceptions ?? [];
    const [docsOrderId, setDocsOrderId] = useState(null);
    const [materialSignOpen, setMaterialSignOpen] = useState(false);
    const [materialSignDelegateFirst, setMaterialSignDelegateFirst] = useState(false);
    const scanner = useRef(null);
    const materialScanRef = useRef(null);
    const finishPrep = useRef(null);
    const registerFinish = useCallback((prepare) => { finishPrep.current = prepare; }, []);
    const materialSignOnly = Boolean(worker && worker.can_operate === false && worker.can_material_sign);
    const showDocs = Boolean(worker && !materialSignOnly && job?.order_id && docsOrderId === job.order_id);
    const pendingMaterialSignCount = Number(session.pending_material_sign_count ?? 0);
    const pendingSign = [job?.shortage_diagnosis, feedback?.shortage_diagnosis].find((item) => item?.has_pending_sign);
    const allowShortage = job?.mode !== 'rework_claimed' && !(job?.needs_fqc || job?.pack_to_stock || job?.step_meta?.pack_to_stock || packing.enabled
        || job?.next?.kind === 'pack_to_stock' || job?.actions?.some((item) => item.kind === 'pack_to_stock'));
    const locked = busy || Boolean(retry);
    const selection = selected?.key === focusKey ? selected.values : {};
    const select = (values) => setSelection({ key: focusKey, values });
    const currentMaterials = jobMaterials(job);
    const remembered = ledger?.key === focusKey ? ledger : null;
    const materials = new Map((remembered?.materials ?? []).map((row) => [materialKey(row), row]));
    for (const row of currentMaterials) materials.set(materialKey(row), row);
    const rows = [...materials.values()];
    const modalMaterial = modal?.material && materials.get(materialKey(modal.material));
    const openRelease = modalMaterial?.open_shortages?.find((item) => item.id === modal.shortage?.id);
    const scans = remembered?.scans ?? {};
    const scanMode = packagingScanMode(job, packing);

    const focusScanner = useCallback(() => {
        if (!document.querySelector('dialog[open]')) scanner.current?.focus({ preventScroll: true });
    }, []);

    useEffect(() => {
        if (materialSignOnly) return;
        const rescue = (event) => {
            if (event.defaultPrevented || event.isComposing || event.keyCode === 229) return;
            if (event.ctrlKey || event.metaKey || event.altKey || (event.key?.length !== 1 && event.key !== 'Enter')) return;
            if (event.target?.closest?.('input, textarea, select, [contenteditable]')) return;
            // Preserve keyboard activation when tabbing through actions. A scanner starts with printable input.
            if (event.target?.closest?.('button, summary') && ['Enter', ' '].includes(event.key)) return;
            focusScanner();
        };
        const afterClick = (event) => {
            const button = event.target.closest?.('.st-terminal button');
            if (!button || button.closest('dialog, button[aria-haspopup], button[aria-expanded], summary')) return;
            queueMicrotask(() => {
                if (document.activeElement === button || document.activeElement === document.body) focusScanner();
            });
        };
        document.addEventListener('keydown', rescue);
        document.addEventListener('click', afterClick);
        return () => {
            document.removeEventListener('keydown', rescue);
            document.removeEventListener('click', afterClick);
        };
    }, [materialSignOnly, focusScanner]);
    useEffect(() => {
        const restore = (event) => {
            if (event.target.matches('dialog:not(.st-lightbox)')) focusScanner();
        };
        document.addEventListener('close', restore, true);
        return () => document.removeEventListener('close', restore, true);
    }, [focusScanner]);
    useEffect(() => {
        if (job?.mode === 'confirm_label' && job.can_print) addLabels([unitLabel(job)]);
    }, [job, addLabels]);
    useEffect(() => {
        setDocsOrderId(null);
    }, [job?.order_id]);
    useEffect(() => {
        setOperation((previous) => previous?.key === focusKey ? previous : null);
    }, [focusKey]);
    useEffect(() => {
        setPendingBadge(null);
    }, [badgeContext]);
    useEffect(() => {
        if (feedback?.outcome !== 'misscan_cancelled') return;
        setLedger(null);
        setSelection(null);
        focusScanner();
    }, [feedback, focusScanner]);
    useEffect(() => {
        setIntent('auto');
        setLastCompleted(null);
        setChoices(null);
        setPendingPreparation(null);
        setPreview(null);
        setOperation(null);
        setDrawer(false);
        setExceptionModal(null);
        setMaterialSignOpen(false);
        setDocsOrderId(null);
        setLedger(null);
        setSelection(null);
        if (scanner.current) scanner.current.value = '';
        focusScanner();
    }, [worker?.session_id, queueOwner, focusScanner]);

    function write(path, values, method, options) {
        return run(stationWrite(session, path, values, method), { expected: session, ...options });
    }

    const resolveException = (exception) => setExceptionModal({ mode: 'resolve', exception });
    function closeException() {
        setExceptionModal(null);
        setTimeout(focusScanner, 0);
    }

    async function finishException(request) {
        if (await request) closeException();
    }

    function submitException(values) {
        const path = exceptionModal.mode === 'resolve' ? `/exceptions/${exceptionModal.exception.id}/resolve` : '/exceptions';
        return finishException(write(path, values, 'POST', { recoverable: true }));
    }

    function crewCheckin(values) {
        return write('/crew-checkin', { ...focusOf(job), ...values }, 'POST', { recoverable: false });
    }

    function crewCheckout(userId) {
        return write('/crew-checkout', { ...focusOf(job), user_id: userId }, 'POST', { recoverable: false });
    }

    function rememberCompletion(serial, result) {
        const receipt = result?.semi_finished_stock;
        if (serial) setLastCompleted((previous) => {
            const repeated = receipt && (result.already_stored || (result.replayed && receipt.id === previous?.receipt?.id));
            return { serial: receipt?.unit?.serial_no ?? serial, receipt, repeated, count: (previous?.count ?? 0) + (repeated ? 0 : 1) };
        });
    }

    function acceptPreparation(result, serial) {
        if (result.status === 'preparation_required') {
            setPendingPreparation({ ...result, serial: result.serial || serial });
        } else if (result.job || ['completed', 'recorded'].includes(result.status)) {
            if (result.status === 'completed') rememberCompletion(result.serial || job?.serial || serial, result);
            setPendingPreparation(null);
            focusScanner();
        }
    }

    function action(kind, values = {}) {
        if (kind === 'preparation') {
            const send = stationWrite(session, '/action', { kind, ...values });
            return run(async () => {
                const result = await send();
                acceptPreparation(result, pendingPreparation.serial);
                return result;
            }, { expected: session });
        }
        return write('/action', { ...focusOf(job), kind, ...values }, 'POST', {
            recoverable: !['fqc_prepare', 'fqc'].includes(kind),
            message: kind === 'cancel_misscan' ? '已撤销误扫，请重新扫码。' : undefined,
        });
    }

    function request(path, values = {}, method = 'POST', options = {}) {
        const context = options.unfocused ? {} : inlineFocus(job);
        const body = values instanceof FormData ? multipart({ ...context, ...Object.fromEntries(values) }) : { ...context, ...values };
        const send = stationWrite(session, '/inline' + path, body, method);
        return run(async () => {
            const result = payload(await send());
            options.accept?.(result);
            // Inline put-away returns a stock document without the scan status.
            return path === '/packaging/put-away' ? { ...result, status: 'completed' } : result;
        }, {
            expected: session, apply: false,
            recoverable: !body.quality_credential && !path.includes('/sign') && !path.startsWith('/secondary-sign/'),
            message: options.message ?? '操作已保存。',
        });
    }

    function pack(kind, values = {}) {
        return request('/packaging/' + kind, values, 'POST', {
            message: kind === 'put-away' ? '包装完工，已登记成品入库。' : '包装记录已保存。',
            accept: (result) => {
                if (kind === 'put-away') rememberCompletion(job.serial);
                if (result.print_jobs?.length) queue.add(result.print_jobs);
                packing.resource.refresh();
            },
        });
    }

    function previewLabel(label) {
        setOperation(null);
        queue.add([label]);
        setPreview(label);
    }

    function previewReprint(result) {
        const path = result.pdf || result.document_url;
        if (!path) throw new Error('补打凭证未返回标签地址，请联系主管核对，勿重复补打。');
        previewLabel({ ...unitLabel(job), id: 'reprint:' + (result.receipt_id ?? path), document_url: path });
    }

    function previewGenerated(result) {
        previewLabel({
            id: 'component:' + (result.serial_unit_id ?? result.serial_no), type: 'component', status: 'queued',
            subject_id: result.serial_unit_id, code: result.serial_no, document_url: result.label_url,
        });
    }

    function markLabel(label) {
        if (label.type === 'unit' || label.type === 'component') {
            queue.add([{ ...label, status: 'printed' }]);
            return true;
        }
        return request('/packaging/labels/' + label.type + '/' + label.subject_id + '/result', { status: 'printed' }, 'POST', {
            unfocused: true, accept: (result) => queue.add([result]), message: '标签已标为打印完成。',
        });
    }

    function acceptMaterials(result, code) {
        if (!['material_saved', 'completed'].includes(result.status)) return;
        const sameFocus = result.job && contextKey(result.job) === focusKey;
        if (!sameFocus && result.status !== 'completed') return;
        const remaining = sameFocus ? jobMaterials(result.job) : [];
        const byKey = new Map(remaining.map((row) => [materialKey(row), row]));
        const reconciled = rows.map((row) => byKey.get(materialKey(row)) ?? { ...row, installed: row.required, invalid: 0 });
        const increases = reconciled.filter((row) => row.installed > rows.find((prior) => materialKey(row) === materialKey(prior)).installed);
        const updated = { ...scans };
        if (increases.length === 1) {
            const key = materialKey(increases[0]);
            updated[key] = [...new Set([...(scans[key] ?? []), code])];
        }
        setLedger({ key: focusKey, materials: reconciled, scans: updated });
    }

    function batchScan(code, quantity) {
        const send = stationWrite(session, '/action', { ...focusOf(job), kind: 'material', code, quantity });
        return run(async () => {
            const result = await send();
            if (result.status === 'completed') rememberCompletion(result.serial || job.serial);
            acceptMaterials(result, code);
            return result;
        }, { expected: session, message: '物料已绑定。' });
    }

    function workScan(code, selectedChoice) {
        if (!worker) return report('请先刷有效员工卡上岗。');
        const current = job && normalized(code) === normalized(job.serial);
        if (current && job.mine && finishPrep.current) {
            // The SN rescan first commits this worker's self-check (save + self sign), then finishes as usual.
            const prepare = finishPrep.current;
            return (async () => {
                const ready = await prepare();
                if (!ready.ok) {
                    if (ready.message) report(ready.message, ready.tone ?? 'warning');
                    focusScanner();
                    return null;
                }
                return sendWorkScan(code, selectedChoice, current);
            })();
        }
        return sendWorkScan(code, selectedChoice, current);
    }

    function sendWorkScan(code, selectedChoice, current) {
        if (scanMode === 'unit' && current && job.next?.name !== '等待本台 FQC 放行') {
            const validCarton = packing.resource.data.cartons.find((row) => String(row.id) === String(selection.carton));
            const validPallet = packing.resource.data.pallets.find((row) => String(row.id) === String(selection.pallet));
            return pack('scan-unit', { serial: code, carton_id: validCarton?.id, pallet_id: validPallet?.id });
        }
        if (scanMode === 'bin') {
            if (current) {
                report('当前处于库位扫码模式，请扫描成品库位码，或点击「退出库位扫码」返回。');
                focusScanner();
                return null;
            }
            const bins = packing.bins.data?.finished_goods;
            if (!bins || !bins.some((bin) => normalized(bin.code) === normalized(code))) {
                report(bins ? '此码不是有效的成品库位码。' : '正在读取库位，请稍后重扫。');
                return null;
            }
            const bin = bins.find((item) => normalized(item.code) === normalized(code)).code;
            return pack('put-away', { bin, checks: job.inputs?.checks ?? [], records: job.inputs?.records, feeders: job.inputs?.feeders });
        }
        const selectedContext = selectedChoice ? {
            selected_step: selectedChoice.step, selected_cycle: selectedChoice.cycle, selected_release: choices.release,
        } : {};
        const send = stationWrite(session, '/scan', { code, ...focusOf(job), ...selectedContext });
        return run(async () => {
            const result = await send();
            acceptPreparation(result, code);
            if (result.status === 'choose') setChoices({ type: 'step', code, options: result.choices, release: result.release });
            if (result.status === 'sn_jit_candidate') {
                setOperation({ key: contextKey(result.job ?? job), type: 'sn', serial_no: result.serial_no ?? code,
                    candidates: result.candidates, candidate: result.candidate });
            }
            if (job?.next?.kind === 'material' && !current) acceptMaterials(result, code);
            return result;
        }, { expected: session, message: '扫码成功。' });
    }

    async function badgeScan(code, badgeIntent, replay = false) {
        // A badge can change the operator. Keep it in memory only, and recheck
        // the session before a manual retry. A non-badge still needs workScan.
        const perform = stationWrite(session, '/badge', { code, intent: badgeIntent, revision: session.revision });
        const result = await run(async () => {
            setPendingBadge(null);
            try {
                return await perform();
            } catch (error) {
                if (error.code === 'network_error') setPendingBadge({ code, badgeIntent, context: badgeContext });
                throw error;
            }
        }, {
            expected: session,
            replay,
            recoverable: false,
            skipRefreshOn: (res) => res?.status === 'not_badge',
        });
        if (!result) return;
        if (result.status === 'not_badge') {
            return materialSignOnly ? materialScanRef.current?.(code) : workScan(code);
        }
        if (result.status === 'choose') {
            setChoices({ type: 'badge', code, intent: result.badge_intent });
            return;
        }
        if (result.status === 'left' || (result.worker && result.worker.session_id !== worker?.session_id)) {
            clearSessionCache(worker?.session_id);
            setPendingPreparation(null);
        }
        setIntent('auto');
        if (!result.message) report(result.status === 'left' ? '已离岗。' : result.status === 'debounced' ? '已识别同一次刷卡。'
            : (result.worker?.name ?? '操作员') + ' 已上岗。', 'success');
        return result;
    }

    function scan(event) {
        event.preventDefault();
        focusScanner();
        if (locked) return report('正在处理上一次扫码，请稍候', 'warning');
        const code = scanner.current.value.trim();
        if (!code) return;
        prepareScanAudio();
        scanner.current.value = '';
        badgeScan(code, intent === 'auto' && !worker ? 'enter' : intent);
    }

    const { allPendingSerial } = materialBindingStatus(rows, allowShortage);
    const materialLabel = allPendingSerial ? '扫描核心件 SN' : '扫描物料批次码 / 序列号';
    const scannerLabel = scannerPrompt(intent, worker, job, scanMode, materialLabel);
    const queueCount = queue.jobs.filter((label) => label.status !== 'printed').length;
    const openBadPart = () => setOperation({ key: focusKey, type: 'badPart' });
    const openReprint = () => setOperation({ key: focusKey, type: 'reprint' });
    const openSnEscape = (material) => setOperation({ key: focusKey, type: 'sn', material });
    const openShortage = (material, initialKind, shortage) => setOperation({ key: focusKey, type: 'shortage', material, initialKind, shortage });
    const closeOperation = () => {
        setOperation(null);
        setTimeout(focusScanner, 0);
    };
    const openMaterialSign = (delegateFirst = false) => {
        setMaterialSignDelegateFirst(delegateFirst);
        setMaterialSignOpen(true);
    };
    const closeMaterialSign = () => {
        setMaterialSignOpen(false);
        if (feedback?.shortage_diagnosis?.has_pending_sign) report(null);
        refresh(true);
        setTimeout(() => focusScanner(), 0);
    };
    const switchIntent = (next) => {
        setIntent(next);
        if (scanner.current) scanner.current.value = '';
        focusScanner();
    };

    return <main className="st-terminal">
        <header className="st-top">
            <div className="st-station">
                <div className="st-brand"><img src={appPath('/logo_open_mes_mark.png')} alt="AxisOne Skip" /></div>
                <div className="st-station__identity">
                    <h1 title={[station.name, station.code, session.terminal?.label].filter(Boolean).join(' ')}>
                        {station.name} <span>{station.code}</span>
                        {session.terminal?.label && <Badge className="st-terminal-label">{session.terminal.label}</Badge>}
                    </h1>
                    {station.line_name && <span className="st-kicker" title={station.line_name}>{station.line_name}</span>}
                </div>
            </div>
            <StationOperator worker={worker} />
            <div className="st-top-actions">
                {materialSignOnly ? (
                    <Badge tone="teal">线边物料签收专台</Badge>
                ) : (
                    <>
                        <Button
                            variant="secondary"
                            title="仓库→产线整单收料（区别于本站单台装机绑码）"
                            disabled={!worker || locked}
                            onClick={() => openMaterialSign()}
                        >
                            <PackageCheck size={17} />物料签收{pendingMaterialSignCount > 0 &&
                                <> <Badge tone="warning">({pendingMaterialSignCount})</Badge></>}
                        </Button>
                        {Boolean(job?.unit || job?.order_id) && !job.semi_finished_stock && <Button variant="secondary" disabled={!worker || locked}
                            onClick={openBadPart}><TriangleAlert size={17} />快速报坏件</Button>}
                        <Button variant={openExceptions.length > 0 ? 'danger' : 'secondary'} disabled={!worker || locked}
                            onClick={() => setExceptionModal({ mode: 'open', job })}>
                            <PauseCircle size={17} />{openExceptions.length > 0 ? `异常停工中 (${openExceptions.length})` : '异常 / 停工'}
                        </Button>
                        {worker && queueCount > 0 && <Button variant="secondary" onClick={() => setDrawer(true)}>
                            <Tags size={17} />待打标签 ({queueCount})
                        </Button>}
                    </>
                )}
                <MoreMenu key={worker?.session_id}>
                    <Button variant="ghost" role="menuitem" aria-pressed={muted} onClick={() => {
                        setScanMuted(!muted);
                        setMuted(!muted);
                        if (muted) prepareScanAudio();
                        focusScanner();
                    }}>{muted ? <VolumeX size={17} /> : <Volume2 size={17} />}{muted ? '静音' : '声音开'}</Button>
                    <Button variant="ghost" role="menuitem" disabled={!worker || locked} onClick={() => switchIntent('enter')}><Repeat2 size={17} />换人交接</Button>
                    <Button variant="ghost" role="menuitem" disabled={!worker || locked} onClick={() => switchIntent('leave')}><LogOut size={17} />离岗</Button>
                    {!materialSignOnly && worker && (Boolean(job?.unit) || queueCount > 0) &&
                        <Button variant="ghost" role="menuitem" onClick={() => setDrawer(true)}><Tags size={17} />待打标签 ({queueCount})</Button>}
                    {!materialSignOnly && Boolean(job?.order_id) && <Button variant="ghost" role="menuitem" disabled={!worker || locked}
                        onClick={() => setDocsOrderId(job.order_id)}><FileBox size={17} />工程图纸 / 3D</Button>}
                </MoreMenu>
            </div>
        </header>
        <div className="st-workstation">
            {pendingBadge?.context === badgeContext && <InlineAlert tone="warning" title="扫码结果待确认"
                actions={<div className="mes-button-row">
                    <Button disabled={locked} onClick={() => badgeScan(pendingBadge.code, pendingBadge.badgeIntent, true)}>重试本次扫码</Button>
                    <Button variant="secondary" disabled={locked} onClick={() => {
                        setPendingBadge(null);
                        focusScanner();
                    }}>放弃本次扫码</Button>
                </div>}>网络异常，请恢复连接并核对在岗人员后重试。</InlineAlert>}
            {materialSignOnly ? (
                <MaterialSignDesk
                    variant="fullscreen"
                    session={session}
                    intent={intent}
                    onResetIntent={() => switchIntent('auto')}
                    onBadgeScan={badgeScan}
                    onRegisterMaterialScan={(fn) => { materialScanRef.current = fn; }}
                    onRefreshSession={refresh}
                    externalFeedback={feedback}
                    retry={retry}
                    onRetryWrite={model.retryWrite}
                    onDismissRetry={model.dismissRetry}
                />
            ) : <>
                {!job && <ScanGuide worker={worker} completed={feedback?.outcome === 'completed'} />}
                <div className="st-scanbox">
                    <section className="st-scan" aria-label="工位扫码" data-ready={scannerReady ? 'true' : undefined}>
                        <div className="st-scan-label">
                            <button type="button" className="st-beacon" data-ready={scannerReady}
                                onClick={focusScanner}><span />{scannerReady ? '扫码枪就绪' : '点击恢复扫码'}</button>
                            <label htmlFor="st-scan">{scannerLabel}</label>
                        </div>
                        <form className="st-scan-form" onSubmit={scan}>
                            <Input id="st-scan" scanner ref={scanner} autoComplete="off" autoCapitalize="none" spellCheck={false}
                                maxLength={UNIT_IDENTIFIER_MAX_LENGTH} type={masked ? 'password' : 'text'} readOnly={locked}
                                placeholder={allPendingSerial && scannerLabel === materialLabel ? scannerLabel : '扫码后按回车'}
                                onFocus={() => setScannerReady(true)} onBlur={() => setScannerReady(false)} />
                            <Button type="submit">确认</Button>
                            {intent !== 'auto' && <Button variant="ghost" onClick={() => switchIntent('auto')}>取消</Button>}
                        </form>
                    </section>
                    <ScanFeedbackBanner {...feedback} />
                </div>
                {retry && <InlineAlert tone="warning" title="操作结果待确认" actions={<div className="mes-button-row">
                    <Button disabled={busy} onClick={model.retryWrite}>重试原请求</Button>
                    <Button variant="secondary" disabled={busy} onClick={model.dismissRetry}>放弃重试并刷新</Button>
                </div>}>重试会沿用原操作编号。</InlineAlert>}
                {error && <InlineAlert tone="warning" title="工位状态暂未刷新" actions={<Button onClick={() => refresh()}>重试</Button>}>{error.message}</InlineAlert>}
                {worker && pendingSign && <div className="st-sign-callout" role="alert">
                    <strong>仓库已发料待产线签收（{pendingSign.pending_sign_count ?? pendingMaterialSignCount} 笔）</strong>
                    <Button disabled={locked} onClick={() => openMaterialSign()}>
                        <PackageCheck size={18} />立即前往签收物料
                    </Button>
                </div>}
                {worker && openExceptions.length > 0 && <section className="st-exception-banner" aria-label="未解除的工位异常">
                    <ul className="st-exception-list">
                        {openExceptions.map((exception) => <li key={exception.id} className="st-exception-item">
                            <ExceptionSummary exception={exception} />
                            <Button variant="secondary" disabled={locked} onClick={() => resolveException(exception)}>恢复作业 / 解除异常</Button>
                        </li>)}
                    </ul>
                </section>}
                {feedback?.code === 'STATION_OCCUPIED_USE_MATERIAL_SIGN' && worker && (
                    <div className="mes-button-row">
                        <Button variant="primary" disabled={locked} onClick={() => openMaterialSign(true)}>
                            <PackageCheck size={17} />打开「物料签收」临时刷卡弹窗
                        </Button>
                    </div>
                )}
                {worker ? <div className="st-stage">
                    {pendingPreparation ? <OrderPreparationCard pending={pendingPreparation} detail={desk?.job}
                        busy={locked} action={action} onBack={() => {
                            setPendingPreparation(null);
                            report(null);
                            focusScanner();
                        }} /> : job ? <TerminalJob key={worker.session_id + ':' + focusKey} onResolveException={resolveException}
                        {...{ job, worker, busy: locked, action, request, refresh, materials: rows, scans, batchScan,
                            focusScanner, previewUnit: (unit) => previewLabel(unitLabel(unit)), packing, selection, select, pack,
                            openBadPart, openReprint, openSnEscape, openShortage, allowShortage, registerFinish,
                            crewCheckin, crewCheckout }} />
                        : <Card className="st-empty st-empty--scan">
                            <ScanArt />
                            <h2>请扫描设备 SN 码</h2>
                            {lastCompleted && <Badge className="st-last-completed" tone="ok">
                                {lastCompleted.repeated ? '已入库 SN ' : '上一台已完工：'}{lastCompleted.serial} · 本班次已完工 {lastCompleted.count} 台
                            </Badge>}
                            {lastCompleted?.receipt && <SemiFinishedReceipt receipt={lastCompleted.receipt} />}
                            <p className={desk?.waiting ? 'text-amber-700 font-semibold' : 'mes-muted'}>
                                {desk?.waiting || `当前工位：${station.name}（${station.code}）· 扫码后自动校验设备是否已到达本工序并进入作业流程`}
                            </p>
                        </Card>}
                </div> : <Card className="st-empty st-empty--badge"><ScanArt badge /><h2>刷卡上岗</h2><p>使用扫码枪扫描员工牌。</p></Card>}
            </>}
        </div>
        <AnimatedModal title={choices?.type === 'badge' ? '确认扫码用途' : '选择本次工序'} open={Boolean(choices)} onClose={() => setChoices(null)}>
            {choices?.type === 'badge' ? <div className="mes-button-row">
                <Button disabled={locked} onClick={() => { setChoices(null); badgeScan(choices.code, choices.intent); }}>
                    {choices.intent === 'leave' ? '刷卡离岗' : '刷卡上岗 / 交接'}
                </Button>
                {worker && <Button variant="secondary" disabled={locked} onClick={() => {
                    setChoices(null);
                    if (materialSignOnly) materialScanRef.current?.(choices.code);
                    else workScan(choices.code);
                }}>{materialSignOnly ? '作为物料签收码扫描' : '办理工位作业'}</Button>}
            </div> : <div className="st-stack">{choices?.options.map((choice) => <Button key={choice.step} disabled={locked}
                onClick={() => { setChoices(null); workScan(choices.code, choice); }}>{choice.name} · 第 {choice.cycle} 轮</Button>)}</div>}
        </AnimatedModal>
        <AnimatedModal title="工单工程图纸与 3D 模型" size="lg" open={showDocs} onClose={() => setDocsOrderId(null)}>
            {showDocs && <OrderEngineeringDocsCard workOrderId={job.order_id} mode="terminal" session={session} />}
        </AnimatedModal>
        <AnimatedModal title="产线物料签收" open={materialSignOpen && Boolean(worker) && !materialSignOnly} onClose={closeMaterialSign}>
            {materialSignOpen && worker && !materialSignOnly && (
                <MaterialSignDesk variant="modal" session={session} preferDelegation={materialSignDelegateFirst} onClose={closeMaterialSign} />
            )}
        </AnimatedModal>
        {worker && <LabelPrintQueueDrawer open={drawer} close={() => setDrawer(false)} queue={queue} preview={preview} show={setPreview}
            sessionId={worker.session_id} mark={markLabel} busy={locked} />}
        {job && modal?.type === 'badPart' && <QuickBadPartModal open close={closeOperation}
            {...{ job, materials: rows, request, busy: locked }} />}
        {job?.unit && modal?.type === 'reprint' && <LabelReprintModal close={closeOperation}
            {...{ job, request, busy: locked, previewReprint }} />}
        {job?.unit && modal?.type === 'sn' && <SnEscapeModal source={modal} close={closeOperation}
            {...{ job, worker, materials: rows, request, busy: locked, openShortage, allowShortage, previewGenerated }} />}
        {job?.unit && modal?.type === 'shortage' && modalMaterial && (modal.shortage ? openRelease : allowShortage) &&
            <UnitShortageModal material={modalMaterial} close={closeOperation} initialKind={modal.initialKind} shortage={openRelease}
                {...{ job, worker, request, busy: locked }} />}
        {worker && !materialSignOnly && exceptionModal && (
            <StationFeedback.Provider value={{ ...model, retryWrite: () => finishException(model.retryWrite()) }}>
                <StationExceptionModal open {...exceptionModal} busy={locked} onClose={closeException} onSubmit={submitException} />
            </StationFeedback.Provider>
        )}
    </main>;
}

export function TerminalPage({ restricted }) {
    const { logout } = useAuth();
    const model = useStationDesk({ gateOnly: Boolean(restricted) });
    const { feedback } = model;
    const readFailed = Boolean(model.error);
    useEffect(() => {
        if (feedback?.message) playScanTone(feedback.status === 'error' ? 'error' : feedback.status === 'warning' ? 'warn' : 'ok');
    }, [feedback]);
    useEffect(() => { if (readFailed) playScanTone('error'); }, [readFailed]);
    const boundPersonal = Boolean(model.session?.station && model.session.personal_login);
    const showExit = Boolean(restricted && boundPersonal);
    useEffect(() => {
        if (!showExit) return;
        const previous = document.title;
        document.title = '退出个人登录 · 固定工位终端';
        return () => { document.title = previous; };
    }, [showExit]);
    if (restricted && model.session && !boundPersonal) return restricted;
    if (!model.session?.station || model.session.personal_login) return <Gate {...model}
        logout={() => model.run(logout, { recoverable: false, message: '已退出个人登录。' })} />;
    return <StationFeedback.Provider value={model}>
        <StationCockpit key={model.session.terminal?.id ?? model.session.station.id} model={model} />
    </StationFeedback.Provider>;
}

export default TerminalPage;
