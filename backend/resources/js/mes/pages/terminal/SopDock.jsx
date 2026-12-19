import React, { useState } from 'react';
import Badge from '../../components/ui/Badge.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import SopLightboxModal from './SopLightboxModal.jsx';
import { useSopPhoto } from './sopMediaCache.js';

function instructionParts(text) {
    const images = [];
    const wording = text.replace(/!\[([^\]]*)\]\(([^\s)]+)\)/g, (match, title, source) => {
        try {
            const url = new URL(source, window.location.origin);
            if (!['http:', 'https:'].includes(url.protocol)) return title;
            images.push({ markdown: true, caption: title || '作业参考图', url: url.href });
            return '';
        } catch { return title; }
    });
    return { images, wording };
}

function normalizeStandards(value) {
    if (Array.isArray(value)) {
        return value.map((line) => String(line ?? '').trim()).filter(Boolean);
    }
    if (typeof value === 'string') {
        return value.split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
    }
    return [];
}

function Thumbnail({ item, sessionId, release, selected, onSelect }) {
    const image = useSopPhoto(item, sessionId, release, true);
    const name = item.caption || '作业参考图';
    return <button type="button" className="st-thumbnail" aria-pressed={selected}
        aria-label={(image.error ? '重试缩略图 ' : '查看参考图 ') + name} onClick={image.error ? image.retry : onSelect}>
        {image.error ? '加载失败，重试' : image.src
            ? <img src={image.src} onError={image.onError} referrerPolicy="no-referrer" alt={name} /> : '正在加载…'}
    </button>;
}

export default function SopDock({ job, sessionId }) {
    const [selected, setSelected] = useState(0);
    const [open, setOpen] = useState(false);
    const [expanded, setExpanded] = useState(() => !window.matchMedia?.('(max-width: 1023px)').matches);
    const release = job.release;
    const instructions = job.actions?.filter((row) => ['instruction', 'check_item'].includes(row.kind)) ?? [];
    const photos = job.reference_photos ?? [];
    const sopMedia = job.sop_media ?? [];
    const ppe = job.ppe ?? [];
    const tools = job.tools ?? [];
    const consumables = job.consumables ?? [];
    const standards = normalizeStandards(job.general_standards);
    const parts = [job.sop, job.instruction, ...instructions.filter((row) => row.kind === 'instruction').map((row) => row.parameters?.text)]
        .filter((text) => typeof text === 'string' && text.trim()).filter((text, index, all) => all.indexOf(text) === index).map(instructionParts);
    const items = [...sopMedia, ...photos, ...parts.flatMap((part) => part.images)];
    const index = Math.min(selected, Math.max(0, items.length - 1));
    const current = items[index];
    const preview = useSopPhoto(current, sessionId, release, true);
    const hasDetails = tools.length || consumables.length || standards.length || instructions.length || parts.some((part) => part.wording.trim());
    const hasSop = Boolean(hasDetails || current || ppe.length || job.safety_notes || job.doc_code || job.doc_revision);
    if (!hasSop) return <p className="st-sop-empty">本工序未配置作业指导</p>;
    return <aside className="st-sop-dock st-stack" aria-label="作业指导" data-expanded={expanded}>
        <div className="st-heading">
            <h3>作业指导（SOP）</h3>
            <button type="button" className="st-sop-toggle" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>
                {expanded ? '收起作业指导' : '展开作业指导'}
            </button>
        </div>
        {(job.safety_notes || ppe.length > 0) && <div className="st-sop-safety">
            {job.safety_notes && <InlineAlert tone="warning" title="安全警示"><span className="st-safety">{job.safety_notes}</span></InlineAlert>}
            {ppe.length > 0 && <div className="mes-button-row" aria-label="劳保防护要求">
                <strong>劳保要求</strong>{ppe.map((item) => <Badge key={item} tone="warning">{item}</Badge>)}
            </div>}
        </div>}
        {(job.doc_code || job.doc_revision) && <p className="mes-muted text-sm">工艺文件 {[job.doc_code, job.doc_revision].filter(Boolean).join(' · ')}</p>}
        {current && <>
            <button type="button" className="st-sop-preview" onClick={() => setOpen(true)}>
                {!preview.error && <img src={preview.src || undefined} hidden={!preview.src} alt={current.caption || '作业参考图'}
                    referrerPolicy="no-referrer" onError={preview.onError} />}
                {preview.error ? '预览失败，点击查看原图' : !preview.src && '正在加载…'}
                <span>第 {index + 1} / {items.length} 张 · 点击放大</span>
            </button>
            <div className="st-sop-strip" aria-label="作业指导缩略图">
                {items.map((item, i) => <Thumbnail key={item.url + ':' + i} {...{ item, sessionId, release }}
                    selected={index === i} onSelect={() => {
                        setSelected(i);
                        if (window.matchMedia?.('(max-width: 1023px)').matches) setOpen(true);
                    }} />)}
            </div>
        </>}
        {Boolean(hasDetails) && <details className="st-sop-details" open>
            <summary>作业要点与工艺要求</summary>
            <div className="st-stack">
                {standards.length > 0 && <div className="st-subpanel st-stack">
                    <strong className="text-sm">通用工艺标准</strong>
                    <ul className="st-sop-list">{standards.map((line, idx) => <li key={idx}>{line}</li>)}</ul>
                </div>}
                {parts.map(({ wording }, index) => wording.trim() && <ul key={index} className="st-sop-list">
                    {wording.split('\n').map((line) => line.trim()).filter(Boolean)
                        .map((line, i) => <li key={i}>{line.replace(/^[-*]\s+/, '')}</li>)}
                </ul>)}
                {tools.length > 0 && <div className="st-subpanel st-stack">
                    <strong className="text-sm">工装设备 / 量具</strong>
                    <ul className="st-materials">{tools.map((tool, idx) => <li key={idx}>
                        <span>{tool.name}</span>
                        <small>{[tool.model || tool.spec, (tool.quantity ?? tool.qty) ? `×${tool.quantity ?? tool.qty}` : ''].filter(Boolean).join(' · ') || '—'}</small>
                    </li>)}</ul>
                </div>}
                {consumables.length > 0 && <div className="st-subpanel st-stack">
                    <strong className="text-sm">车间辅料（非扫码绑定）</strong>
                    <ul className="st-materials">{consumables.map((item, idx) => <li key={idx}>
                        <span>{item.name}</span>
                        <small>{[item.code, item.qty_note].filter(Boolean).join(' · ') || '—'}</small>
                    </li>)}</ul>
                </div>}
                {instructions.length > 0 && <ul className="st-materials">
                    {instructions.map((row) => <li key={row.id}><span>{row.parameters?.label || row.name}</span>
                        <Badge tone={row.recorded ? 'ok' : 'info'}>{row.recorded ? '✓ 已确认' : '待确认'}</Badge></li>)}
                </ul>}
            </div>
        </details>}
        <SopLightboxModal {...{ open, items, index, sessionId, release }} onSelect={setSelected} onClose={() => setOpen(false)} />
    </aside>;
}
