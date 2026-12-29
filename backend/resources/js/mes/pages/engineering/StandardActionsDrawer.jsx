import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import { useDebouncedSearch } from './useDebouncedSearch.js';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { ActionParameters } from './InspectionSheetBuilder.jsx';
import { actionLabels } from './StepInspectorDrawer.jsx';

const endpoint = MES_API + '/engineering/standard-actions';
const savingHint = '正在保存标准动作版本，请稍候';

function ActionForm({ initial, executors, crafts, presets, busy, setBusy, onSaved, onCancel }) {
    const [draft, setDraft] = useState(initial);
    const [error, setError] = useState('');
    const field = (key) => ({
        value: draft[key] ?? '',
        onChange: (event) => setDraft((current) => ({ ...current, [key]: event.target.value })),
    });

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setError('');
        try {
            const { code, name, kind, description, parameters } = draft;
            const path = draft.segment_id ? endpoint + '/' + draft.segment_id + '/versions' : endpoint;
            const { data } = await api(path, { method: 'POST', body: { code, name, kind, description, parameters } });
            onSaved(data);
        } catch (failure) {
            setError(Object.values(failure.details?.errors ?? {}).flat().join(' · ') || failure.message);
        } finally {
            setBusy(false);
        }
    }

    return <form className="rd-box rd-fields" onSubmit={save}>
        <h3>{draft.segment_id ? '追加版本' : '新建标准动作'}</h3>
        <fieldset disabled={busy} className="rd-fields" title={busy ? savingHint : undefined}>
            <Input label="动作编码" required maxLength={60} pattern="[A-Za-z0-9][A-Za-z0-9_.\-]*" readOnly={Boolean(draft.segment_id)} {...field('code')} />
            <Input label="动作名称" required maxLength={120} {...field('name')} />
            <Select label="动作类型" value={draft.kind} required options={[{ value: '', label: '请选择' },
                ...Object.entries(executors).map(([kind, executor]) => ({ value: kind, label: actionLabels[kind] ?? executor.label }))]}
                onChange={(event) => setDraft({ ...draft, kind: event.target.value, parameters: {} })} />
            <label className="mes-field">说明<textarea className="mes-input" rows="2" maxLength={1000} {...field('description')} /></label>
            <ActionParameters kind={draft.kind} value={draft.parameters} crafts={crafts} presets={presets}
                onChange={(parameters) => setDraft((current) => ({ ...current, parameters }))} />
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
            <div className="mes-button-row">
                <Button type="submit" title={busy ? savingHint : undefined} aria-label={busy ? savingHint : undefined}>{busy ? '正在提交…' : '保存标准动作版本'}</Button>
                <Button variant="secondary" title={busy ? savingHint : undefined} aria-label={busy ? `取消编辑，${savingHint}` : '取消编辑标准动作'} onClick={onCancel}>取消</Button>
            </div>
        </fieldset>
    </form>;
}

export default function StandardActionsDrawer({ open, onClose, canEdit, data, onSaved }) {
    const [page, setPage] = useState(1);
    const { input, setInput, query } = useDebouncedSearch(setPage);
    const [busy, setBusy] = useState(false);
    const [listing, setListing] = useState(null);
    const [form, setForm] = useState(null);
    const [error, setError] = useState('');
    const [refresh, setRefresh] = useState(0);
    const content = useRef(null);

    // AnimatedDrawer owns the icon button and does not expose close-button props.
    useLayoutEffect(() => {
        if (!open || !busy) return;
        const close = content.current?.closest('dialog')?.querySelector('.mes-overlay__header button');
        if (!close) return;
        const previousLabel = close.getAttribute('aria-label');
        const previousTitle = close.getAttribute('title');
        close.title = savingHint;
        close.setAttribute('aria-label', `暂时无法关闭，${savingHint}`);
        return () => {
            if (previousTitle == null) close.removeAttribute('title');
            else close.title = previousTitle;
            close.setAttribute('aria-label', previousLabel ?? '关闭');
        };
    }, [open, busy]);

    useEffect(() => {
        if (!open) return;
        const controller = new AbortController();
        const params = new URLSearchParams({ page, q: query });
        setListing(null);
        setError('');
        api(endpoint + '?' + params, { signal: controller.signal }).then((response) => {
            if (!controller.signal.aborted) setListing(response);
        }).catch((failure) => {
            if (!controller.signal.aborted) setError(failure.message);
        });
        return () => controller.abort();
    }, [open, page, query, refresh]);

    return <AnimatedDrawer open={open} size="lg" title="标准动作库" busy={busy} onClose={() => { setForm(null); onClose(); }}>
        <div className="rd-fields" ref={content}>
            <Input label="搜索动作名称或编码" value={input} maxLength={120}
                onChange={(event) => setInput(event.target.value)} />
            {canEdit && <Button variant="secondary" disabled={busy} title={busy ? savingHint : undefined}
                aria-label={busy ? `新建标准动作，${savingHint}` : undefined} onClick={() => setForm({ code: '', name: '', kind: '', parameters: {} })}>新建标准动作</Button>}
            {form && <ActionForm key={form.id ?? 'new'} initial={form} executors={listing?.meta?.executors ?? data.executors ?? {}}
                crafts={data.crafts} presets={data.inspection_presets} busy={busy} setBusy={setBusy} onCancel={() => setForm(null)} onSaved={(action) => {
                    onSaved(action);
                    setForm(null);
                    setRefresh((count) => count + 1);
                }} />}
            {error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={() => setRefresh((count) => count + 1)}>重试</Button>}>{error}</InlineAlert>}
            {!listing && !error && <p role="status">正在加载标准动作…</p>}
            {listing?.data.length === 0 && <p>没有匹配的标准动作。</p>}
            {listing?.data.map((version) => <details className="rd-box" key={version.id}>
                <summary><strong>{version.name}</strong> <span className="rd-pill">v{version.version}</span>
                    <small className="rd-code">{version.code} · {actionLabels[version.kind] ?? version.kind}</small>
                </summary>
                <div className="rd-fields">
                    {version.description && <p>{version.description}</p>}
                    <ActionParameters kind={version.kind} value={version.parameters} crafts={data.crafts} readOnly />
                    {canEdit && <Button variant="secondary" disabled={busy} title={busy ? savingHint : undefined}
                        aria-label={busy ? `基于 v${version.version} 追加版本，${savingHint}` : undefined} onClick={() => setForm(version)}>基于 v{version.version} 追加版本</Button>}
                </div>
            </details>)}
            {listing?.meta?.last_page > 1 && <div className="rd-row">
                <Button variant="secondary" disabled={page <= 1} title={page <= 1 ? '已是第一页' : '上一页'}
                    aria-label={page <= 1 ? '上一页，已是第一页' : '上一页'} onClick={() => setPage(page - 1)}>上一页</Button>
                <span>{page} / {listing.meta.last_page}</span>
                <Button variant="secondary" disabled={page >= listing.meta.last_page} title={page >= listing.meta.last_page ? '已是最后一页' : '下一页'}
                    aria-label={page >= listing.meta.last_page ? '下一页，已是最后一页' : '下一页'} onClick={() => setPage(page + 1)}>下一页</Button>
            </div>}
        </div>
    </AnimatedDrawer>;
}
