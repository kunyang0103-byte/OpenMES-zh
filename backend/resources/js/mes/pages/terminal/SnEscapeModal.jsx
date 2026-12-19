import React, { useState } from 'react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { ApprovalFields, StationModal, takeApproval, useBadPartOptions } from './TerminalUI.jsx';

const lotId = (lot) => lot.lot_id ?? lot.material_lot_id ?? lot.id;
const revision = (lot) => lot.material_revision ?? lot.revision ?? null;

export default function SnEscapeModal({ job, worker, source, materials, request, busy, close, openShortage, previewGenerated, allowShortage }) {
    const { material, serial_no, candidates, candidate } = source;
    const [mode, setMode] = useState('jit');
    const [serial, setSerial] = useState(serial_no ?? '');
    const [selected, setSelected] = useState(candidate ? String(lotId(candidate)) : '');
    const [generated, setGenerated] = useState(null);
    const supplied = candidates?.length ? candidates : candidate ? [candidate] : null;
    const options = useBadPartOptions(supplied || !material ? null : job.order_id, job);
    const allMaterialLots = supplied ?? (options.data?.signed_lots ?? []).filter((lot) =>
        Number(lot.material_id) === Number(material?.id) && revision(lot) === (material?.revision ?? null)
        && Number(lot.available_quantity) >= 1);
    const lots = allMaterialLots.filter((lot) => lot.serial_deficit == null || Number(lot.serial_deficit) > 0);
    const selectedId = selected || (lots.length === 1 ? String(lotId(lots[0])) : '');
    const lot = lots.find((item) => String(lotId(item)) === selectedId);
    const row = material ?? materials.find((item) => Number(item.id) === Number(lot?.material_id)
        && (item.revision ?? null) === revision(lot));
    const jit = mode === 'jit';

    function submit(event) {
        event.preventDefault();
        if (busy || options.loading || options.error || !lot || (jit && !serial.trim())) return;
        request(jit ? '/sn-escape/jit-register' : '/sn-escape/generate-label', {
            material_id: lot.material_id, lot_id: lotId(lot),
            ...(jit ? { serial_no: serial.trim() } : takeApproval(event.currentTarget)),
        }, 'POST', {
            message: jit ? '实体 SN 已补录并绑定。' : '补录标签已生成，请贴标后回扫绑定。',
            accept: (result) => {
                if (jit) close();
                else if (result.label_url) previewGenerated(result);
                else setGenerated(result);
            },
        });
    }

    return <StationModal open title="核心件无码应急" onClose={close}>
        <strong>{job.serial} · {material ? [material.code, material.name, material.revision].filter(Boolean).join(' · ') : '请核对实物和签收批次'}</strong>
        {generated ? <InlineAlert tone="warning" title={'已生成 SN ' + generated.serial_no}>
            未取得标签地址，请联系主管核对，勿重复生成。
        </InlineAlert> : <>
            <div className="mes-button-row">
                <Button variant={jit ? 'primary' : 'secondary'} aria-pressed={jit} disabled={busy}
                    onClick={() => setMode('jit')}>现场补录实体 SN</Button>
                <Button variant={jit ? 'secondary' : 'primary'} aria-pressed={!jit} disabled={busy}
                    onClick={() => setMode('generate')}>生成并打印补录 SN 标签</Button>
            </div>
            <form className="mes-form" onSubmit={submit}>
                {jit ? <label className="st-field">实体 SN
                    <input autoFocus={!serial_no} required autoComplete="off" name="serial_no" maxLength={100}
                        value={serial} onChange={(event) => setSerial(event.target.value)} />
                </label> : <InlineAlert tone="warning">仅在实物确实无码时生成。打印 80×60 毫米标签并贴到实物后，须回扫标签才能绑定。</InlineAlert>}
                {options.error ? <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={options.refresh}>重新读取</Button>}>
                    {options.error.message}
                </InlineAlert> : options.loading ? <p role="status">正在读取本工单已签收批次…</p>
                    : !lots.length ? <InlineAlert tone="warning">
                        {allMaterialLots.length
                            ? '本工单已签收批次的零件 SN 均已登记齐（缺码 0），无需无码应急补录，请直接扫描实物 SN 绑定。'
                            : '暂无匹配的已签收批次，请先核对物料签收情况。'}
                    </InlineAlert>
                        : <label className="st-field">已签收批次
                            <select name="lot_id" value={selectedId} required onChange={(event) => setSelected(event.target.value)}>
                                {lots.length > 1 && <option value="">请选择实物来源批次</option>}
                                {lots.map((item) => <option value={lotId(item)} key={lotId(item)}>
                                    {item.lot_number} · {item.material_code} {item.material_name}
                                    {revision(item) && ' · 版本 ' + revision(item)}
                                    {item.serial_deficit != null && ' · 缺码 ' + item.serial_deficit}
                                </option>)}
                            </select>
                        </label>}
                {!jit && <ApprovalFields worker={worker} permission="can_generate_sn" />}
                <Button type="submit" disabled={busy || !lot || options.loading || Boolean(options.error) || (jit && !serial.trim())}>
                    {jit ? '确认补录并绑定' : '确认生成并预览标签'}
                </Button>
            </form>
            {allowShortage && <Button variant="secondary" disabled={busy || !row}
                onClick={() => openShortage(row, 'deferred_sn')}>申请待补录 SN 放行</Button>}
        </>}
    </StationModal>;
}
