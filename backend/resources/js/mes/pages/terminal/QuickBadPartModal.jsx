import React, { useContext, useEffect, useRef, useState } from 'react';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { materialKey } from './MaterialBindChecklist.jsx';
import { multipart } from './terminalApi.js';
import { DefectCodeField, StationFeedback, StationModal, useBadPartOptions, useDefectCodes, useObjectUrl } from './TerminalUI.jsx';

const lotId = (row) => row.material_lot_id ?? row.lot_id ?? row.id;

function BadPartForm({ job, materials, request, busy, registered }) {
    const [unboxing, setUnboxing] = useState(!job.unit);
    const [binding, setBinding] = useState(null);
    const [materialId, setMaterialId] = useState('');
    const [selectedLot, setSelectedLot] = useState('');
    const defects = useDefectCodes();
    const options = useBadPartOptions(job.order_id, unboxing ? null : job);
    const installed = job.installed_components ?? options.installedComponents;
    const selected = binding ?? '';
    // Auto-select a sole original component once. Polling must never silently
    // switch a defect report to a new binding while the worker is typing.
    useEffect(() => {
        if (unboxing || binding !== null || (!job.installed_components && options.loading)) return;
        setBinding(installed.length === 1 ? String(installed[0].id) : '');
    }, [unboxing, binding, job.installed_components, options.loading, installed]);
    const lots = options.data?.signed_lots ?? [];
    const signedMaterials = [...new Map(lots.map((row) => [String(row.material_id), row])).values()];
    const selectedMaterial = materialId || (signedMaterials.length === 1 ? String(signedMaterials[0].material_id) : '');
    const matching = lots.filter((row) => String(row.material_id) === selectedMaterial);
    const lot = selectedLot ? matching.find((row) => String(lotId(row)) === selectedLot) : matching.length === 1 ? matching[0] : null;
    const staleBinding = selected && !installed.some((row) => String(row.id) === selected);
    const disabled = busy || !defects.ready || (unboxing ? !lot || options.loading || Boolean(options.error)
        : (!job.installed_components && options.loading) || Boolean(staleBinding));

    function submit(event) {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const code = data.get('defect_code_id');
        if (disabled || (defects.codes.length && !code)) return;
        const material = materials.find((row) => materialKey(row) === data.get('material'));
        const detail = unboxing ? {
            work_order_id: job.order_id, material_id: lot.material_id, material_lot_id: lotId(lot),
            material_revision: lot.material_revision ?? null, quantity: data.get('quantity'),
        } : selected ? { component_binding_id: Number(selected) } : {
            defective_identifier: data.get('identifier').trim() || null,
            quantity: data.get('quantity'),
            ...(material && { material_id: material.id, material_revision: material.revision ?? null }),
        };
        request('/bad-part', {
            ...detail, ...(code && { defect_code_id: Number(code) }),
            defect_reason: data.get('reason').trim(), defect_category: data.get('category')?.trim() || null,
        }, 'POST', { unfocused: unboxing, message: '坏件已登记，可继续上传照片。', accept: registered });
    }

    return <form className="mes-form" onSubmit={submit}>
        <div className="mes-button-row">
            <Button variant={!unboxing ? 'primary' : 'secondary'} aria-pressed={!unboxing} disabled={busy || !job.unit}
                onClick={() => setUnboxing(false)}>在制整机坏件</Button>
            <Button variant={unboxing ? 'primary' : 'secondary'} aria-pressed={unboxing} disabled={busy || !job.order_id}
                onClick={() => setUnboxing(true)}>开箱坏件（无整机）</Button>
        </div>
        <p className="mes-muted">{unboxing ? '工单 ' + (job.order_no || job.order_id) : job.serial + ' · ' + job.step_name}</p>
        {options.error && <InlineAlert tone="warning" actions={<Button variant="secondary" onClick={options.refresh}>重新读取</Button>}>
            无法读取工单的装件和签收批次。{options.error.message}
        </InlineAlert>}
        {unboxing ? <>
            {options.loading ? <p role="status">正在读取已签收批次…</p> : !lots.length && !options.error &&
                <InlineAlert tone="warning">此工单暂无可用的已签收物料，请先核对签收情况。</InlineAlert>}
            <div className="st-fields">
                <label className="st-field">开箱物料
                    <select required name="material_id" value={selectedMaterial} onChange={(event) => {
                        setMaterialId(event.target.value);
                        setSelectedLot('');
                    }}>
                        <option value="">请选择物料</option>
                        {signedMaterials.map((row) => <option key={row.material_id} value={row.material_id}>
                            {row.material_code} · {row.material_name}
                        </option>)}
                    </select>
                </label>
                <label className="st-field">已签收批次
                    <select required name="material_lot_id" value={lot ? lotId(lot) : ''} onChange={(event) => setSelectedLot(event.target.value)}>
                        <option value="">请选择批次</option>
                        {matching.map((row) => <option key={lotId(row)} value={lotId(row)}>
                            {row.lot_number}{row.material_revision && ' · 版本 ' + row.material_revision}
                            {row.available_quantity != null && ' · 可用 ' + row.available_quantity}
                        </option>)}
                    </select>
                </label>
            </div>
        </> : <>
            <p className="mes-muted">误扫未坏请使用物料清单中的“撤销误绑”，仅实物损坏无法继续使用时登记坏件。</p>
            {staleBinding && !options.loading && <InlineAlert tone="warning">在装件已变化，请重新选择原装件或按物料登记。</InlineAlert>}
            {(installed.length > 0 || staleBinding) && <label className="st-field">原装件
                <select name="component_binding_id" value={selected} onChange={(event) => setBinding(event.target.value)}>
                    {staleBinding && <option disabled value={selected}>原装件已变化，请重新选择</option>}
                    <option value="">按条码或 BOM 物料登记</option>
                    {installed.map((row) => <option key={row.id} value={row.id}>{row.identifier} · 数量 {row.quantity}</option>)}
                </select>
            </label>}
            {!selected && materials.length > 0 && <label className="st-field">BOM 物料
                <select name="material" required>
                    {materials.map((row) => <option key={materialKey(row)} value={materialKey(row)}>
                        {row.code} {row.name} {row.revision}
                    </option>)}
                </select>
            </label>}
            {!selected && <label className="st-field">坏件批次 / 序列号<input name="identifier" maxLength={128} autoComplete="off" /></label>}
        </>}
        {(unboxing || !selected) && <label className="st-field">数量
            <input name="quantity" key={unboxing && lot ? lotId(lot) : 'unit'} inputMode="decimal" type="number"
                min="0.0001" step="0.0001" max={unboxing ? lot?.available_quantity : undefined} required
                defaultValue={unboxing ? Math.min(1, lot?.available_quantity ?? 1) : 1} />
        </label>}
        <DefectCodeField resource={defects} />
        {defects.codes?.length === 0 && <label className="st-field">缺陷类别（选填）<input name="category" maxLength={64} /></label>}
        <label className="st-field">缺陷描述<textarea name="reason" required maxLength={1500} /></label>
        <Button type="submit" variant="danger" disabled={disabled}>登记坏件</Button>
    </form>;
}

function PhotoThumbnail({ photo, remove }) {
    const url = useObjectUrl(photo.file);
    const labels = { pending: '待上传', uploading: '上传中', uploaded: '已上传', failed: '上传失败' };
    return <figure className="st-bad-photo">
        {url && <img src={url} alt={photo.file.name} />}
        <figcaption>{photo.file.name} · {labels[photo.status]}</figcaption>
        {remove && <Button variant="ghost" onClick={remove}>移除未上传照片</Button>}
    </figure>;
}

function BadPartPhotos({ record, request, busy, close }) {
    const [photos, setPhotos] = useState([]);
    const [uploading, setUploading] = useState(false);
    const picker = useRef(null);
    const nextId = useRef(0);
    const remaining = photos.filter((photo) => photo.status !== 'uploaded');
    const update = (id, status) => setPhotos((items) => items.map((item) => item.id === id ? { ...item, status } : item));

    // The desk serializes writes. Stop on the first failure so replay can keep
    // its original idempotency key without repeating successful uploads.
    async function upload(items) {
        setUploading(true);
        try {
            for (const item of items) {
                if (!picker.current) break;
                update(item.id, 'uploading');
                const result = await request('/bad-parts/' + record.id + '/evidences', multipart({ photo: item.file }), 'POST', {
                    unfocused: true, message: '坏件照片已上传。', accept: () => update(item.id, 'uploaded'),
                });
                if (!result) {
                    update(item.id, 'failed');
                    break;
                }
            }
        } finally {
            setUploading(false);
        }
    }

    return <>
        <InlineAlert tone="ok" title={'坏件单 ' + (record.case_no || '#' + record.id) + ' 已登记'}>
            选择照片后自动上传，支持多选。每张不超过 10 MB，格式为 JPEG、PNG 或 WebP。
        </InlineAlert>
        <label className="st-field">上传坏件照片
            <input ref={picker} type="file" name="photo" multiple accept="image/jpeg,image/png,image/webp"
                disabled={busy || uploading} onChange={(event) => {
                    const added = Array.from(event.target.files, (file) => ({ file, id: nextId.current++, status: 'pending' }));
                    event.target.value = '';
                    if (!added.length) return;
                    setPhotos([...photos, ...added]);
                    upload(added);
                }} />
        </label>
        {photos.length > 0 && <div className="st-evidence" aria-live="polite">
            {photos.map((photo) => <PhotoThumbnail key={photo.id} photo={photo}
                remove={!busy && !uploading && photo.status !== 'uploaded'
                    ? () => setPhotos((items) => items.filter((item) => item.id !== photo.id)) : null} />)}
        </div>}
        {remaining.length > 0 && !uploading && <InlineAlert tone="warning"
            actions={<Button variant="secondary" disabled={busy} onClick={() => upload(remaining)}>继续上传</Button>}>
            还有 {remaining.length} 张照片未上传。关闭后将丢弃未上传的照片。
        </InlineAlert>}
        <Button disabled={busy || uploading} onClick={close}>完成关闭</Button>
    </>;
}

export default function QuickBadPartModal({ open, close, job, materials, request, busy }) {
    const [record, setRecord] = useState(null);
    const desk = useContext(StationFeedback);
    return <StationModal open={open} title={record ? '坏件照片' : '快速报坏件'} onClose={() => { if (!desk.busy) close(); }}>
        {!record ? <BadPartForm {...{ job, materials, request, busy }} registered={setRecord} />
            : record.id ? <BadPartPhotos {...{ record, request, busy, close }} />
                : <InlineAlert tone="warning">未收到坏件单编号，请联系主管核对，勿重复登记。</InlineAlert>}
    </StationModal>;
}
