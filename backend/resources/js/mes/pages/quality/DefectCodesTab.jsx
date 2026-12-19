import React, { useState } from 'react';
import { Pencil, Plus, RefreshCw, Search, Trash2 } from 'lucide-react';
import { useWorkbenchCommands } from '../../components/workbench/WorkbenchContext.jsx';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import ConfirmDialog from '../../components/ui/ConfirmDialog.jsx';
import DataTable from '../../components/ui/DataTable.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import Input from '../../components/ui/Input.jsx';
import Select from '../../components/ui/Select.jsx';
import { api } from '../../lib/api.js';
import { QUALITY_API, qualityError, useQualityQuery } from './QualityPage.jsx';

const endpoint = `${QUALITY_API}/defect-codes`;
const categories = {
    assembly: '装配不良', electrical: '电气缺陷', piping: '管路缺陷',
    leak_test: '检漏不合格', appearance: '外观缺陷', incoming: '来料不良', other: '其他',
};
const severities = { critical: '致命', major: '严重', minor: '轻微' };
const options = (labels) => Object.entries(labels).map(([value, label]) => ({ value, label }));
const categoryOptions = options(categories);
const severityOptions = options(severities);
function message(failure) {
    const text = qualityError(failure);
    return /\p{Script=Han}/u.test(text) ? text : '操作失败，请核对权限和缺陷代码后重试。';
}

export default function DefectCodesTab() {
    const [search, setSearch] = useState('');
    const [keyword, setKeyword] = useState('');
    const [category, setCategory] = useState('');
    const [active, setActive] = useState('');
    const [revision, setRevision] = useState(0);
    const [editor, setEditor] = useState(null);
    const [removing, setRemoving] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const query = new URLSearchParams();
    if (keyword) query.set('q', keyword);
    if (category) query.set('category', category);
    if (active) query.set('is_active', active);
    const codes = useQualityQuery(query.size ? `${endpoint}?${query}` : endpoint, revision);
    const refresh = () => setRevision((value) => value + 1);

    function close() {
        setEditor(null);
        setRemoving(null);
        setError('');
    }

    async function save(event) {
        event?.preventDefault();
        if (busy) return;
        const id = removing?.id ?? editor?.id;
        const form = editor && new FormData(event.currentTarget);
        setBusy(true);
        setError('');
        try {
            const body = form && {
                code: form.get('code').trim(), name: form.get('name').trim(),
                category: form.get('category'), severity: form.get('severity'),
                sort_order: Number(form.get('sort_order')), is_active: form.has('is_active'),
            };
            if (removing) {
                await api(`${endpoint}/${id}`, { method: 'DELETE' });
            } else if (id) {
                await api(`${endpoint}/${id}`, { method: 'PUT', body });
            } else {
                await api(endpoint, { method: 'POST', body });
            }
            setNotice(removing ? '缺陷代码已删除。' : id ? '缺陷代码已更新。' : '缺陷代码已新增。');
            close();
            refresh();
        } catch (failure) {
            setError(message(failure));
        } finally {
            setBusy(false);
        }
    }

    useWorkbenchCommands([
        { id: 'defect-code:create', group: '缺陷代码库', title: '新增缺陷代码', icon: Plus, shortcut: 'n', run: () => setEditor({}) },
        { id: 'defect-code:refresh', group: '缺陷代码库', title: '刷新缺陷代码', icon: RefreshCw, disabled: codes.loading, run: refresh },
    ]);
    const filtered = Boolean(keyword || category || active);

    return <Card title="缺陷代码库" actions={<Button title="新增缺陷代码（N）" onClick={() => setEditor({})}>
        <Plus size={15} aria-hidden="true" />新增缺陷代码
    </Button>}>
        <div className="mes-form">
            <form className="flex flex-wrap items-end gap-2" onSubmit={(event) => {
                event.preventDefault();
                setKeyword(search.trim());
                refresh();
            }}>
                <Input name="q" type="search" label="搜索缺陷代码" placeholder="编码或名称" maxLength={120}
                    value={search} onChange={(event) => setSearch(event.target.value)} />
                <Select name="category" label="筛选分类" value={category} onChange={(event) => setCategory(event.target.value)}
                    options={[{ value: '', label: '全部分类' }, ...categoryOptions]} />
                <Select name="is_active" label="启用状态" value={active} onChange={(event) => setActive(event.target.value)}>
                    <option value="">全部状态</option><option value="1">启用</option><option value="0">停用</option>
                </Select>
                <Button type="submit" variant="secondary"><Search size={14} aria-hidden="true" />查询</Button>
            </form>
            {notice && <InlineAlert tone="ok">{notice}</InlineAlert>}
            {codes.error && <InlineAlert tone="danger" actions={<Button variant="secondary" onClick={refresh}>重试</Button>}>
                {message(codes.error)}
            </InlineAlert>}
            <DataTable label="缺陷代码" searchable={false} rows={codes.data ?? []} loading={codes.loading} columns={[
                { key: 'code', label: '编码', render: (row) => <span className="mes-mono">{row.code}</span>, value: (row) => row.code },
                { key: 'name', label: '名称' },
                { key: 'category', label: '分类', value: (row) => categories[row.category] ?? '其他' },
                { key: 'severity', label: '严重程度', render: (row) => <Badge tone={row.severity === 'critical' ? 'danger'
                    : row.severity === 'major' ? 'warning' : 'info'}>{severities[row.severity] ?? '—'}</Badge> },
                { key: 'sort_order', label: '排序', numeric: true },
                { key: 'is_active', label: '状态', render: (row) => <Badge tone={row.is_active ? 'ok' : 'neutral'}>{row.is_active ? '启用' : '停用'}</Badge> },
                { key: 'actions', label: '操作', sortable: false, render: (row) => <div className="mes-button-row">
                    <Button variant="secondary" onClick={() => setEditor(row)}>编辑</Button>
                    <Button variant="danger" onClick={() => setRemoving(row)}>删除</Button>
                </div> },
            ]}
            rowMenu={(row) => [
                { label: `${row.code} · ${row.name}` },
                { t: '编辑', Icon: Pencil, r: '双击', onClick: () => setEditor(row) },
                '-',
                { t: '删除', Icon: Trash2, danger: true, onClick: () => setRemoving(row) },
            ]}
            onRowOpen={(row) => setEditor(row)}
            emptyTitle={filtered ? '没有符合条件的缺陷代码' : '缺陷代码库为空'}
            emptyDescription={filtered ? '调整搜索或筛选条件后再查询。' : '新增缺陷代码后，巡检、终检与坏件登记即可选择。'}
            emptyActions={filtered ? undefined : <Button onClick={() => setEditor({})}><Plus size={15} aria-hidden="true" />新增缺陷代码</Button>} />
        </div>
        <AnimatedModal open={Boolean(editor)} title={editor?.id ? '编辑缺陷代码' : '新增缺陷代码'} onClose={() => { if (!busy) close(); }}>
            {editor && <form className="mes-form" onSubmit={save}>
                <fieldset className="mes-form" disabled={busy}>
                    <Input name="code" label="编码" required pattern="\S+" maxLength={40} defaultValue={editor.code} />
                    <Input name="name" label="名称" required pattern=".*\S.*" maxLength={120} defaultValue={editor.name} />
                    <Select name="category" label="分类" required options={categoryOptions} defaultValue={editor.category} />
                    <Select name="severity" label="严重程度" required options={severityOptions} defaultValue={editor.severity ?? 'major'} />
                    <Input name="sort_order" label="排序" type="number" required min="0" max="2147483647" step="1" defaultValue={editor.sort_order ?? 0} />
                    <label><input type="checkbox" name="is_active" defaultChecked={editor.is_active ?? true} /> 启用</label>
                    {error && <InlineAlert tone="danger">{error}</InlineAlert>}
                    <Button type="submit">{busy ? '保存中…' : '保存'}</Button>
                </fieldset>
            </form>}
        </AnimatedModal>
        <ConfirmDialog open={Boolean(removing)} title="删除缺陷代码" busy={busy} destructive
            onCancel={close} onConfirm={() => save()} confirmLabel="确认删除">
            <p>确认删除「{removing?.code} · {removing?.name}」？删除后将无法在新记录中选择该代码。</p>
            {error && <InlineAlert tone="danger">{error}</InlineAlert>}
        </ConfirmDialog>
    </Card>;
}
