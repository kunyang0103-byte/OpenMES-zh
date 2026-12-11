import React, { useEffect, useState } from 'react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { api } from '../../lib/api.js';
import { usePolledResource } from '../../lib/realtime.js';
import { inlineFocus, inlineRoot, payload, stationHeaders } from './terminalApi.js';

export function isPackagingJob(job) {
    const readyPacking = job?.actions?.some((row) => row.kind === 'pack_to_stock' && row.state !== 'waiting');
    const legacyPacking = !job?.actions?.length && ['等待本台完成包装封装', '等待本台 FQC 放行'].includes(job?.next?.name);
    return Boolean(job?.unit && job.mode === 'work' && (readyPacking || legacyPacking || job.next?.kind === 'store'));
}

export function usePackaging(job, session, addLabels) {
    const enabled = isPackagingJob(job);
    const focus = inlineFocus(job);
    const stationId = session?.worker?.session_id;
    const resource = usePolledResource(async ({ signal }) => payload(await api(inlineRoot + '/packaging?' + new URLSearchParams(focus), {
        headers: stationHeaders(session), signal, cache: 'no-store',
    })), { enabled, deps: [stationId, focus.unit_id, focus.step, focus.cycle, focus.release], intervalMs: 5000 });
    const bins = usePolledResource(async ({ signal }) => payload(await api(inlineRoot + '/bins', {
        headers: stationHeaders(session), signal, cache: 'no-store',
    })), { enabled: enabled && job.next?.kind === 'store', deps: [stationId], intervalMs: 0 });
    const jobs = resource.data?.print_jobs;
    useEffect(() => { if (jobs?.length) addLabels(jobs); }, [jobs, addLabels]);
    return { enabled, resource, bins };
}

export function packagingScanMode(job, packing) {
    if (!packing?.resource.data || !job?.mine) return null;
    if (job.next?.kind === 'store') return job.finish_requested ? 'bin' : null;
    if (job.next?.name !== '等待本台 FQC 放行' && packing.resource.data.package.state === 'unassigned'
        && packing.resource.data.unit.serial_no) return 'unit';
    return null;
}

export default function InlinePackagingPanel({ job, packing, selection, select, busy, pack, action, focusScanner }) {
    const { resource, bins } = packing;
    const data = resource.data;
    if (!data) return <section aria-label="包装入库">
        <h3>包装入库</h3>
        {resource.error ? <InlineAlert tone="danger" actions={<Button onClick={resource.refresh}>重试</Button>}>{resource.error.message}</InlineAlert>
            : <p role="status">正在读取包装状态…</p>}
    </section>;

    const state = data.package;
    const selectedCarton = data.cartons.find((row) => String(row.id) === String(selection.carton));
    const selectedPallet = data.pallets.find((row) => String(row.id) === String(selection.pallet));
    const palletOpen = data.pallets.some((row) => row.id === state.pallet_id);
    const canPack = job.mine && Boolean(data.unit.serial_no) && job.next?.name !== '等待本台 FQC 放行';
    const scanMode = packagingScanMode(job, packing);
    const create = (kind) => async (event) => {
        event.preventDefault();
        const form = event.currentTarget;
        const code = new FormData(form).get('code').trim() || null;
        const body = { code, ...(kind === 'cartons' && selectedPallet ? { pallet_id: selectedPallet.id } : {}) };
        const result = await pack(kind, body);
        if (result) {
            select({ ...selection, [result.container.type]: result.container.id });
            form.reset();
        }
    };
    return <section className="st-stack" aria-label="包装入库">
        <div className="st-heading"><h3>包装入库</h3>
            <Badge tone={state.state === 'sealed' ? 'ok' : 'info'}>
                {{ unassigned: '待装箱 / 装托', open: '待封装', sealed: '已封装', shipped: '已发运' }[state.state]}
            </Badge>
        </div>
        {resource.error && <InlineAlert tone="warning">{resource.error.message}</InlineAlert>}
        {(state.carton || state.pallet) && <p className="mes-numeric">箱号 {state.carton ?? '—'} · 托号 {state.pallet ?? '—'}</p>}
        {!canPack && <p className="mes-muted">{job.next?.name === '等待本台 FQC 放行' ? '等待本台 FQC 放行。' : '回扫整机 SN 开工后办理包装。'}</p>}
        {canPack && state.state !== 'sealed' && <div className="st-fields">
            <div className="st-subpanel st-stack">
                <label className="st-field">选择在用箱
                    <select value={selectedCarton?.id ?? ''} onChange={(event) => select({ ...selection, carton: event.target.value })}>
                        <option value="">选择包装箱</option>
                        {data.cartons.map((row) => <option key={row.id} value={row.id}>{row.carton_no} · {row.qty} 台</option>)}
                    </select>
                </label>
                <form className="st-inline-form" onSubmit={create('cartons')}>
                    <label className="st-field">新箱号（选填）<input name="code" maxLength={30} /></label>
                    <Button variant="secondary" type="submit" disabled={busy}>开新箱</Button>
                </form>
            </div>
            <div className="st-subpanel st-stack">
                <label className="st-field">选择在用托盘
                    <select value={selectedPallet?.id ?? ''} onChange={(event) => select({ ...selection, pallet: event.target.value })}>
                        <option value="">选择托盘</option>
                        {data.pallets.map((row) => <option key={row.id} value={row.id}>{row.pallet_no} · {row.qty} 台</option>)}
                    </select>
                </label>
                <form className="st-inline-form" onSubmit={create('pallets')}>
                    <label className="st-field">新托号（选填）<input name="code" maxLength={30} /></label>
                    <Button variant="secondary" type="submit" disabled={busy}>开新托</Button>
                </form>
            </div>
        </div>}
        {canPack && <div className="mes-button-row">
            {state.carton_id && selectedPallet && !state.pallet_id && <Button variant="secondary" disabled={busy}
                onClick={() => pack('cartons/' + state.carton_id + '/pallet', { pallet_id: selectedPallet.id })}>本箱上托</Button>}
            {state.carton_open && <Button disabled={busy} onClick={() => pack('cartons/' + state.carton_id + '/close')}>封箱并排入标签</Button>}
            {palletOpen && !state.carton_open && <Button disabled={busy} onClick={() => pack('pallets/' + state.pallet_id + '/close')}>封托并排入标签</Button>}
            {scanMode && <Button disabled={busy} onClick={focusScanner}>{scanMode === 'bin' ? '扫描成品库位码' : '回扫整机 SN 装箱 / 装托'}</Button>}
            {scanMode === 'bin' && action && <Button variant="secondary" disabled={busy} onClick={() => action('cancel_finish')}>退出库位扫码</Button>}
            {job.next?.kind === 'store' && !job.finish_requested && <Button disabled={busy} onClick={focusScanner}>回扫整机 SN 确认封装</Button>}
        </div>}
        {scanMode === 'bin' && <p className="mes-muted">
            {bins.error ? bins.error.message : bins.data ? '成品库位 · ' + (bins.data.finished_goods.map((bin) => bin.code).join('、') || '尚未配置可用库位')
                : '正在读取成品库位…'}
        </p>}
        {data.putaway && <InlineAlert tone="ok" title={'已入库 · ' + data.putaway.bin_code}>{data.putaway.document_no}</InlineAlert>}
    </section>;
}
