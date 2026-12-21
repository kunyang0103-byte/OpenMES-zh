import React, { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { Pencil, Plus, RefreshCw, Search, Trash2 } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import { AnimatedDrawer } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Pagination from '../../components/ui/Pagination.jsx';
import Select from '../../components/ui/Select.jsx';
import { api, MES_API } from '../../lib/api.js';
import { useAuth } from '../../lib/auth.jsx';
import { usePolledResource } from '../../lib/realtime.js';

const endpoint = `${MES_API}/settings/lot-sequences`;
const purposeNames = {
    unit_serial: '成品序列号（SN）',
    process_serial: '过程序列号（PSN）',
    material_serial: '原料核心件序列号（MSN）',
    lot: '生产批次号（LOT）',
    work_order: '生产工单号（WO）',
};
const shortPurposes = { unit_serial: '成品 SN', process_serial: '过程码 PSN', material_serial: '核心件 MSN', lot: '批次号 LOT', work_order: '工单号 WO' };
const resetNames = { none: '不重置', yearly: '按年重置', monthly: '按月重置', daily: '按日重置', hourly: '按小时重置' };
const shortResets = { ...resetNames, yearly: '按年', monthly: '按月', daily: '按日', hourly: '按小时' };
const choices = (labels) => Object.entries(labels).map(([value, label]) => ({ value, label }));
const scopeKey = (purpose) => purpose === 'material_serial' ? 'material_id' : 'product_type_id';
const scopeLabel = (item) => `${item.code} · ${item.name}`;
const scopeChoices = (options, isMaterial) => ((isMaterial ? options?.materials : options?.products) ?? [])
    .map((item) => ({ value: String(item.id), label: scopeLabel(item) }));
const validPurpose = (value) => Object.hasOwn(purposeNames, value) ? value : '';
const chineseMessage = (message, fallback) => /\p{Script=Han}/u.test(message ?? '') ? message : fallback;
const fieldMessage = (errors, field) => errors[field]?.length
    ? chineseMessage(errors[field].join(' '), '请检查此字段。') : undefined;

function initialDraft({ editing, scopeId = '', purpose }) {
    return {
        name: editing?.name ?? '',
        scopeId: String(editing ? editing[scopeKey(editing.purpose)] ?? '' : scopeId),
        purpose: editing?.purpose ?? purpose,
        mode: editing?.mode ?? 'pattern',
        pattern: editing?.pattern ?? '',
        projectCode: 'PRJ-01',
        prefix: editing?.prefix ?? '',
        suffix: editing?.suffix ?? '',
        year_prefix: editing?.year_prefix ?? false,
        pad_size: String(editing?.pad_size ?? 4),
        next_number: String(editing?.next_number ?? 1),
        reset_period: editing?.reset_period ?? 'none',
    };
}

function useSequencePreview(draft) {
    const { mode, pattern, prefix, suffix, year_prefix, pad_size, next_number, scopeId, purpose, projectCode } = draft;
    const [result, setResult] = useState(null);

    useEffect(() => {
        setResult(null);
        const isMaterial = purpose === 'material_serial';
        const format = (mode === 'pattern' ? pattern : prefix).trim();
        if (!format || !pad_size || !next_number) return;

        const controller = new AbortController();
        const timer = setTimeout(async () => {
            const body = {
                pattern: mode === 'pattern' ? format : null,
                prefix: mode === 'simple' ? format : null,
                suffix: mode === 'simple' ? suffix.trim() || null : null,
                year_prefix: mode === 'simple' && year_prefix,
                pad_size: Number(pad_size),
                next_number: Number(next_number),
                ...(isMaterial || purpose === 'work_order' ? { purpose } : {}),
                ...(!isMaterial && mode === 'pattern' && pattern.includes('[project]') ? { project_code: projectCode.trim() || null } : {}),
                [scopeKey(purpose)]: scopeId ? Number(scopeId) : null,
            };
            try {
                const response = await api(`${endpoint}/preview`, { method: 'POST', body, signal: controller.signal });
                if (!controller.signal.aborted) setResult({ preview: response.data.preview });
            } catch (error) {
                if (controller.signal.aborted) return;
                const [message] = Object.values(error.details?.errors ?? {}).flat();
                const fallback = error.status === 404 ? `所选${isMaterial ? '物料' : '产品'}不存在或已删除。` : '无法预览，请检查编码格式和流水设置。';
                setResult({ error: chineseMessage(message ?? error.message, fallback) });
            }
        }, 250);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
    }, [mode, pattern, prefix, suffix, year_prefix, pad_size, next_number, scopeId, purpose, projectCode]);

    return result;
}

function SequenceEditor({ selection, options, onClose, onSaved }) {
    const { editing } = selection;
    const [draft, setDraft] = useState(() => initialDraft(selection));
    const [failure, setFailure] = useState(null);
    const [busy, setBusy] = useState(false);
    const patternInput = useRef(null);
    const tokenCaret = useRef(null);
    const templateId = useId();
    const scopeFieldId = useId();
    const isMaterial = draft.purpose === 'material_serial';
    const scopeField = scopeKey(draft.purpose);
    const scopeName = isMaterial ? '物料' : '产品';
    const scopes = scopeChoices(options, isMaterial);
    const tokens = (options?.pattern_tokens ?? []).filter(({ token }) => !isMaterial || !['product', 'project'].includes(token));
    const selected = isMaterial ? editing?.material : editing?.product_type;

    if (draft.scopeId && !scopes.some(({ value }) => value === draft.scopeId)) {
        const label = String(selected?.id) === draft.scopeId
            ? `${scopeLabel(selected)}（已停用或已删除）` : `${scopeName} #${draft.scopeId}`;
        scopes.push({ value: draft.scopeId, label });
    }

    const result = useSequencePreview(draft);
    const errors = failure?.details?.errors ?? {};
    const errorFor = (field) => fieldMessage(errors, field);
    const scopeError = errorFor(scopeField);
    const patternMode = draft.mode === 'pattern';
    const patternError = errorFor('pattern') ?? (patternMode ? errorFor('prefix') : undefined);

    useLayoutEffect(() => {
        if (tokenCaret.current === null) return;
        patternInput.current?.setSelectionRange(tokenCaret.current, tokenCaret.current);
        tokenCaret.current = null;
    });

    function update(field, value) {
        if (field === 'purpose') setFailure(null);
        setDraft((current) => ({
            ...current,
            [field]: value,
            ...(field === 'purpose' && scopeKey(value) !== scopeKey(current.purpose) ? { scopeId: '' } : {}),
        }));
    }

    function insertToken(token) {
        const input = patternInput.current;
        if (!input) return;
        const text = `[${token}]`;
        const start = input.selectionStart ?? draft.pattern.length;
        const end = input.selectionEnd ?? start;
        const pattern = draft.pattern.slice(0, start) + text + draft.pattern.slice(end);
        if (pattern.length > input.maxLength) return;
        input.focus();
        tokenCaret.current = start + text.length;
        update('pattern', pattern);
    }

    async function save(event) {
        event.preventDefault();
        if (busy) return;
        setFailure(null);
        const fields = {
            name: draft.name.trim(),
            [scopeField]: draft.scopeId ? Number(draft.scopeId) : null,
            purpose: draft.purpose,
            pattern: patternMode ? draft.pattern.trim() || null : null,
            prefix: patternMode ? '' : draft.prefix.trim(),
            suffix: patternMode ? null : draft.suffix.trim() || null,
            year_prefix: !patternMode && draft.year_prefix,
            pad_size: Number(draft.pad_size),
            next_number: Number(draft.next_number),
            reset_period: draft.reset_period,
        };
        if (editing && scopeKey(editing.purpose) !== scopeField) {
            fields[scopeKey(editing.purpose)] = null;
        }
        // Keep concurrent number generation intact when only editing other fields.
        const body = editing ? Object.fromEntries(Object.entries(fields).filter(([key, value]) => value !== editing[key])) : fields;
        if (editing && !Object.keys(body).length) {
            onClose();
            return;
        }
        setBusy(true);
        try {
            await api(editing ? `${endpoint}/${editing.id}` : endpoint, { method: editing ? 'PATCH' : 'POST', body });
            onSaved(editing ? '发号规则已更新。' : '发号规则已创建。');
        } catch (error) {
            setFailure(error);
        } finally {
            setBusy(false);
        }
    }

    return <AnimatedDrawer open size="lg" title={editing ? '编辑发号规则' : '新建发号规则'} onClose={() => { if (!busy) onClose(); }}>
        <form className="mes-stack" onSubmit={save} noValidate>
            {failure && <InlineAlert tone="danger">{errorFor('_') ?? chineseMessage(failure.message, '保存失败，请检查规则后重试。')}</InlineAlert>}
            <fieldset className="mes-stack" disabled={busy}>
                <Input label="规则名称" value={draft.name} onChange={(event) => update('name', event.target.value)}
                    required maxLength={50} placeholder={isMaterial ? '如 电机核心件 SN' : '如 CDU-125-SOP 成品 SN'} error={errorFor('name')} />
                <Select label="发号类型" options={choices(options?.purposes ?? purposeNames)} value={draft.purpose}
                    onChange={(event) => update('purpose', event.target.value)} aria-invalid={Boolean(errorFor('purpose'))} />
                {errorFor('purpose') && <span className="mes-field__error">{errorFor('purpose')}</span>}
                <Select label={isMaterial ? '适用物料（可选）' : '适用产品'} id={scopeFieldId}
                    options={[{ value: '', label: `全局默认（未单独配置的${scopeName}回退使用）` }, ...scopes]}
                    value={draft.scopeId} onChange={(event) => update('scopeId', event.target.value)}
                    aria-invalid={Boolean(scopeError)} aria-describedby={scopeError ? `${scopeFieldId}-error` : undefined} />
                {scopeError && <span className="mes-field__error" id={`${scopeFieldId}-error`}>{scopeError}</span>}
                <div className="mes-button-row" role="group" aria-label="编码模式">
                    <Button variant={patternMode ? 'primary' : 'secondary'} aria-pressed={patternMode} onClick={() => update('mode', 'pattern')}>模板模式（推荐）</Button>
                    <Button variant={patternMode ? 'secondary' : 'primary'} aria-pressed={!patternMode} onClick={() => update('mode', 'simple')}>简单前缀模式</Button>
                </div>
                {patternMode ? <>
                    <div className="mes-field">
                        <label htmlFor={templateId}>编码模板</label>
                        <input className="mes-input font-mono" id={templateId} ref={patternInput} value={draft.pattern}
                            onChange={(event) => update('pattern', event.target.value)} placeholder="CDU125-[year2][month]-[seq]"
                            maxLength={100} required aria-invalid={Boolean(patternError)} aria-describedby={`${templateId}-description`} />
                        <span id={`${templateId}-description`} className={patternError ? 'mes-field__error' : 'mes-muted'}>
                            {patternError ?? '点击下方变量插入到光标处。模板须包含且只包含一个 [seq]。'}
                        </span>
                    </div>
                    {tokens.length > 0 && <dl className="grid grid-cols-1 gap-x-4 gap-y-2 text-sm sm:grid-cols-2">
                        {tokens.map(({ token, label, example }) => <div className="flex flex-wrap items-center gap-2" key={token}>
                            <dt><Button className="font-mono" variant="secondary" onMouseDown={(event) => event.preventDefault()}
                                onClick={() => insertToken(token)}>{`[${token}]`}</Button></dt>
                            <dd className="mes-muted">{label} · <code>{example}</code></dd>
                        </div>)}
                    </dl>}
                    {!isMaterial && draft.pattern.includes('[project]') && <Input label="预览项目号" value={draft.projectCode}
                        maxLength={100} placeholder="PRJ-01" onChange={(event) => update('projectCode', event.target.value)} />}
                </> : <>
                    <Input label="前缀" required maxLength={20} value={draft.prefix}
                        onChange={(event) => update('prefix', event.target.value)} error={errorFor('prefix')} />
                    <Input label="后缀（可选）" maxLength={20} value={draft.suffix}
                        onChange={(event) => update('suffix', event.target.value)} error={errorFor('suffix')} />
                    <label className="mes-button-row">
                        <input type="checkbox" checked={draft.year_prefix} onChange={(event) => update('year_prefix', event.target.checked)} />
                        包含四位年份
                    </label>
                    {errorFor('year_prefix') && <span className="mes-field__error">{errorFor('year_prefix')}</span>}
                </>}
                <div className="grid gap-3 sm:grid-cols-3">
                    <Input label="流水位数" type="number" min={1} max={10} required value={draft.pad_size}
                        onChange={(event) => update('pad_size', event.target.value)} error={errorFor('pad_size')} />
                    <Input label="下一序号" type="number" min={1} max={999999999999} required value={draft.next_number}
                        onChange={(event) => update('next_number', event.target.value)} error={errorFor('next_number')} />
                    <Select label="计数重置周期" options={choices(options?.reset_periods ?? resetNames)} value={draft.reset_period}
                        onChange={(event) => update('reset_period', event.target.value)} aria-invalid={Boolean(errorFor('reset_period'))} />
                </div>
                {errorFor('reset_period') && <span className="mes-field__error">{errorFor('reset_period')}</span>}
            </fieldset>
            {result?.error && <InlineAlert tone="danger">{result.error}</InlineAlert>}
            {result?.preview != null && <InlineAlert tone="ok">下一发号预览：<code className="font-mono font-semibold">{result.preview}</code></InlineAlert>}
            <div className="mes-dialog-actions">
                <Button variant="secondary" disabled={busy} onClick={onClose}>取消</Button>
                <Button type="submit" disabled={busy}>{busy ? '保存中…' : '保存规则'}</Button>
            </div>
        </form>
    </AnimatedDrawer>;
}

export default function LotSequencesTab({ initialProductId: productId = '', initialPurpose = '', autoCreate = false }) {
    const { user } = useAuth();
    const initialProductId = String(productId ?? '');
    const [search, setSearch] = useState('');
    const [query, setQuery] = useState('');
    const [purposeFilter, setPurposeFilter] = useState(validPurpose(initialPurpose));
    const [selectedScope, setSelectedScope] = useState(null);
    const [page, setPage] = useState(1);
    const [editor, setEditor] = useState(null);
    const [pendingDelete, setPendingDelete] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [deleteError, setDeleteError] = useState('');
    const [notice, setNotice] = useState('');
    const autoOpened = useRef(false);

    const optionsResource = usePolledResource(({ signal }) => api(`${endpoint}/options`, { signal }), {
        deps: [user?.id, user?.tenant_id], intervalMs: 0,
    });
    const options = optionsResource.data?.data;
    const filterMaterials = purposeFilter === 'material_serial';
    const scopes = scopeChoices(options, filterMaterials);
    const scopeFilter = selectedScope ?? (!filterMaterials && scopes.some(({ value }) => value === initialProductId) ? initialProductId : '');
    const params = new URLSearchParams({ page: String(page), per_page: '25' });
    if (query) params.set('q', query);
    if (purposeFilter) params.set('purpose', purposeFilter);
    if (scopeFilter === 'global') params.set('scope', 'global');
    else if (scopeFilter) {
        params.set('scope', filterMaterials ? 'material' : 'product');
        params.set(scopeKey(purposeFilter), scopeFilter);
    }
    const list = usePolledResource(({ signal }) => api(`${endpoint}?${params}`, { signal }), {
        deps: [user?.id, user?.tenant_id, params.toString()], intervalMs: 0,
        enabled: !initialProductId || Boolean(options || optionsResource.error),
    });
    const rows = list.data?.data ?? [];

    useEffect(() => {
        if (autoCreate && !autoOpened.current) {
            autoOpened.current = true;
            setEditor({
                scopeId: initialPurpose !== 'material_serial' && /^[1-9][0-9]*$/.test(initialProductId) ? initialProductId : '',
                purpose: validPurpose(initialPurpose) || 'unit_serial',
            });
        }
    }, [autoCreate, initialProductId, initialPurpose]);

    function resetFilters() {
        setSearch('');
        setQuery('');
        setPurposeFilter('');
        setSelectedScope('');
        setPage(1);
    }

    async function remove() {
        if (!pendingDelete || deleting) return;
        setDeleteError('');
        setDeleting(true);
        try {
            await api(`${endpoint}/${pendingDelete.id}`, { method: 'DELETE' });
            setPendingDelete(null);
            setNotice('发号规则已删除。');
            if (page > 1 && rows.length === 1) setPage(page - 1);
            else list.refresh();
        } catch (error) {
            setDeleteError(chineseMessage(error.message, '删除失败，请刷新后重试。'));
        } finally {
            setDeleting(false);
        }
    }

    const create = () => {
        setNotice('');
        setEditor({ scopeId: scopeFilter === 'global' ? '' : scopeFilter, purpose: purposeFilter || 'unit_serial' });
    };
    const askDelete = (row) => { setDeleteError(''); setNotice(''); setPendingDelete(row); };
    useWorkbenchCommands([
        { id: 'settings:lot-sequences:create', group: '发号规则', title: '新建发号规则', icon: Plus, shortcut: 'n', run: create },
        { id: 'settings:lot-sequences:refresh', group: '发号规则', title: '刷新发号规则', icon: RefreshCw, shortcut: 'r', run: list.refresh },
    ]);
    const rowMenu = (row) => [
        { label: row.name },
        { t: '编辑', Icon: Pencil, r: '双击', onClick: () => setEditor({ editing: row }) },
        '-',
        { t: '删除', Icon: Trash2, danger: true, onClick: () => askDelete(row) },
    ];

    const columns = [
        { key: 'name', label: '规则名称' },
        { key: 'scope', label: '适用范围', value: (row) => row.material?.code ?? row.product_type?.code, render: (row) => {
            const target = row.purpose === 'material_serial' ? row.material : row.product_type;
            if (target) {
                return <div className="flex flex-wrap items-center gap-1">
                    {scopeLabel(target)}{target.is_active === false && <Badge tone="warning">已停用</Badge>}
                </div>;
            }
            if (row.material_id) return <Badge tone="warning">物料不可用</Badge>;
            return row.product_type_id ? <Badge tone="warning">产品不可用</Badge> : <Badge tone="info">全局默认</Badge>;
        } },
        { key: 'purpose', label: '发号类型', value: (row) => shortPurposes[row.purpose] ?? '—' },
        { key: 'format', label: '编码格式', sortable: false, render: (row) => <code className="mes-mono">
            {row.mode === 'pattern' ? row.pattern : `${row.prefix}${row.year_prefix ? '-[year]' : ''}-[seq]${row.suffix ? `-${row.suffix}` : ''}`}
        </code> },
        { key: 'next_preview', label: '下一发号预览', render: (row) => <code className="mes-mono">{row.next_preview}</code> },
        { key: 'next_number', label: '下一序号', numeric: true },
        { key: 'pad_size', label: '位数', numeric: true },
        { key: 'reset_period', label: '重置周期', value: (row) => shortResets[row.reset_period] ?? '—' },
        { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="flex gap-1">
            <Button variant="secondary" onClick={() => setEditor({ editing: row })}>编辑</Button>
            <Button variant="ghost" onClick={() => askDelete(row)}>删除</Button>
        </div> },
    ];

    return <div className="mes-stack">
        <InlineAlert>
            配置生产工单号（WO）后，下达工单时会自动带出预览号，计划员也可手工修改。
            配置成品序列号（SN）或过程序列号（PSN）后，操作员可在首站发号/建台和固定工位终端留空 SN 或 PSN，由系统发号。
            原料核心件序列号（MSN）可按物料配置。每个发号类型下，同一产品或物料只能配置一条规则，留空则作为全局默认。
        </InlineAlert>
        {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
        <Card title="发号规则" actions={<Button title="新建发号规则（N）" onClick={create}>
            <Plus size={15} aria-hidden="true" />新建发号规则</Button>}>
            <div className="mes-stack">
                <div className="flex flex-wrap items-end gap-2">
                    <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => { event.preventDefault(); setQuery(search.trim()); setPage(1); }}>
                        <Input type="search" aria-label="搜索发号规则" placeholder="搜索规则、产品、物料或编码格式" maxLength={120}
                            value={search} onChange={(event) => setSearch(event.target.value)} />
                        <Button type="submit" variant="secondary"><Search size={14} aria-hidden="true" />搜索</Button>
                    </form>
                    <Select label="发号类型筛选" value={purposeFilter} onChange={(event) => {
                        if (scopeKey(event.target.value) !== scopeKey(purposeFilter)) setSelectedScope('');
                        setPurposeFilter(event.target.value);
                        setPage(1);
                    }}
                        options={[{ value: '', label: '全部类型' }, ...choices(options?.purposes ?? purposeNames)]} />
                    <Select label={filterMaterials ? '适用物料筛选' : '适用产品筛选'} value={scopeFilter}
                        onChange={(event) => { setSelectedScope(event.target.value); setPage(1); }}
                        options={[{ value: '', label: filterMaterials ? '全部物料' : '全部产品' }, { value: 'global', label: '仅全局默认' }, ...scopes]} />
                    {(query || purposeFilter || scopeFilter) && <Button variant="ghost" onClick={resetFilters}>查看全部</Button>}
                </div>
                {optionsResource.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={optionsResource.refresh}>重试</Button>}>
                    {chineseMessage(optionsResource.error.message, '无法加载发号规则选项。')}
                </InlineAlert>}
                {list.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={list.refresh}>重试</Button>}>
                    {chineseMessage(list.error.message, '无法加载发号规则。')}
                </InlineAlert>}
                <DataTable label="发号规则" columns={columns} rows={rows} loading={list.loading || (!list.data && optionsResource.loading)} searchable={false}
                    rowMenu={rowMenu} onRowOpen={(row) => setEditor({ editing: row })}
                    emptyDescription={query || purposeFilter || scopeFilter ? '调整筛选条件，或点击「查看全部」。' : '新建发号规则，自动生成生产工单号（WO）、批次号（LOT）或序列号（SN、PSN、MSN）。'} />
                <Pagination meta={list.data?.meta} onChange={setPage} />
            </div>
        </Card>
        {editor && <SequenceEditor selection={editor} options={options} onClose={() => setEditor(null)} onSaved={(message) => {
            setEditor(null);
            setNotice(message);
            list.refresh();
        }} />}
        <ConfirmDialog open={Boolean(pendingDelete)} title="删除发号规则" confirmLabel="删除" busy={deleting} destructive
            onCancel={() => setPendingDelete(null)} onConfirm={remove}>
            <p>确定删除规则「{pendingDelete?.name}」吗？{pendingDelete?.product_type_id || pendingDelete?.material_id
                ? '删除后将使用同类型的全局默认规则（如已配置）。' : '删除后，此发号类型将没有全局默认规则。'}</p>
            {deleteError && <InlineAlert tone="danger">{deleteError}</InlineAlert>}
        </ConfirmDialog>
    </div>;
}
