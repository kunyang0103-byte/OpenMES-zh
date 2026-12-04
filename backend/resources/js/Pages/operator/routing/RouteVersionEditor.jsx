import { Link, router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@openmes/ui';
import { linkStyle, panel } from './RoutingShell';
import RouteEditor from './RouteEditor';
import RouteCanvas, { layoutRoute } from './RouteCanvas';
import QualityDispositionProperty from './QualityDispositionProperty';
import { routeGraph } from './routeGraph';

function ReadOnlyCanvas({ route, props }) {
    const api = useRef(null);
    const graph = routeGraph(route);
    const [selection, select] = useState(null);
    const positions = { ...layoutRoute(route.steps.map(({ id }) => id), graph.edges), ...graph.positions };
    return (
        <div className="route-workspace">
            <RouteCanvas steps={route.steps} graph={graph} positions={positions} props={props} selection={selection}
                onSelect={select} editable={false} api={api} />
        </div>
    );
}

function RouteSummary({ route, stations, lines, executors, actions, title, summaryRef }) {
    const site = (id) => stations.find((station) => station.id === id)?.name ?? id;
    return (
        <section ref={summaryRef} className={panel} aria-label={title}>
            <h2 className="font-semibold">{title} · {route.title}</h2>
            <p>{lines.find((line) => line.id === route.line_id)?.name} · {route.source === 'trial' ? '独立试制 BOM ' : 'ERP BOM '}{route.source_ref}</p>
            {route.notes && <p className="whitespace-pre-wrap">{route.notes}</p>}
            <ol className="space-y-3">
                {route.steps.map((step) => (
                    <li className="rounded border border-om-line p-3" key={step.id}>
                        <h3 className="font-semibold">{step.number}. {step.name} · {site(step.station)}</h3>
                        <p className="text-sm">
                            {step.traveler.responsible}
                            {step.craft_name && ' · ' + step.craft_name}
                            {step.critical && ' · 关键岗位资质'}
                            {step.ipqc_every > 0 && ' · 每 ' + step.ipqc_every + ' 台巡检'}
                        </p>
                        <QualityDispositionProperty step={step} steps={route.steps} actionVersions={actions} readOnly />
                        <ol className="mt-2 list-decimal space-y-1 pl-5 text-sm">
                            {step.actions.map((action) => (
                                <li key={action.id}>
                                    {action.code} · V{action.version} · {action.name} · {executors[action.kind]?.label}
                                    {Object.values(action.parameters).map((value) => <span key={value}> · {value}</span>)}
                                    {(action.parallel_preassembly ?? []).map((task, index) => (
                                        <p key={index}>预装 · {task.label} · {task.responsible} · {site(task.station)} {task.item_code && (' · ' + task.item_code + ' / ' + (task.revision ?? '') + ' × ' + task.quantity)}</p>
                                    ))}
                                    {(action.dual_sign ?? []).map((task, index) => (
                                        <p key={index}>签认 · {task.label} · {task.responsible} · {site(task.station)}</p>
                                    ))}
                                </li>
                            ))}
                        </ol>
                        {step.test_report && (
                            <div className="mt-2 text-sm">
                                <p>测试报告 · {step.test_report.mode === 'manual' ? '手工' : '设备'} · 至少 {step.test_report.min_reports} 份</p>
                                {(step.test_report.measurements ?? []).map((entry) => <p key={entry.id}>
                                    {entry.id} {entry.unit} {entry.min != null && (' · 下限 ' + entry.min)} {entry.max != null && (' · 上限 ' + entry.max)}
                                </p>)}
                            </div>
                        )}
                        {step.bom_lines.length > 0 && (
                            <ul className="mt-2 border-t border-om-line pt-2 text-sm" aria-label={'工序 ' + step.number + ' BOM'}>
                                {step.bom_lines.map((item) => <li key={item.id}>{item.code} · {item.revision ?? '无版本'} · 每台 {item.qty}</li>)}
                            </ul>
                        )}
                    </li>
                ))}
            </ol>
            {route.fqc.length > 0 && <p>成品检验 · {route.fqc.join('、')}</p>}
        </section>
    );
}

export default function RouteVersionEditor({ props, url, showUrl, onDirty, section }) {
    const { engineer, product, draft, inspection, versions, published, selectedVersion } = props;
    const [dirty, setDirty] = useState(false);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState(null);
    const [lastDraft, setLastDraft] = useState(draft);
    const editingDraft = draft ?? (dirty && selectedVersion === 0 ? lastDraft : null);
    const stationView = section === 'workstations';
    const editingSection = stationView || section === 'steps' ? section : null;
    const focusSection = editingSection || (section === 'bom' ? section : null);
    const versionUrl = (version, preserveFocus = false) => showUrl + (showUrl.includes('?') ? '&' : '?')
        + 'version=' + version + (preserveFocus && focusSection ? '&section=' + focusSection : '');
    const draftSource = selectedVersion || versions[0]?.version;
    const editLabel = stationView ? '编辑工位' : '编辑工序';
    const updateDirty = useCallback((value) => {
        setDirty(value);
        onDirty?.(value);
    }, [onDirty]);
    const summary = useRef(null);

    useEffect(() => {
        if (section === 'bom' && published) summary.current?.scrollIntoView();
    }, [section, selectedVersion, published]);
    useEffect(() => {
        if (!dirty) return;
        const beforeUnload = (event) => {
            event.preventDefault();
            event.returnValue = true;
        };
        const stop = router.on('before', (event) => {
            const visit = event.detail.visit;
            if (visit.method === 'get' && !visit.prefetch && !visit.async
                && !window.confirm('当前草稿有未保存的修改。继续离开此页？')) event.preventDefault();
        });
        window.addEventListener('beforeunload', beforeUnload);
        return () => {
            stop();
            window.removeEventListener('beforeunload', beforeUnload);
        };
    }, [dirty]);
    useEffect(() => { if (draft) setLastDraft(draft); }, [draft]);
    useEffect(() => {
        if (published || !editingDraft) updateDirty(false);
    }, [editingDraft, published, updateDirty]);
    const qualityStatus = !inspection?.requires_quality ? '工艺可直接发布'
        : inspection.from_previous ? '沿用已确认的质量签名'
            : inspection.reviewed ? '质量已确认' : '等待独立质量确认';
    const submit = (path, fields) => {
        if (busy || dirty) return;
        setFeedback(null);
        let responded = false;
        router.post(url + path, fields, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onSuccess: (page) => {
                responded = true;
                const version = (page.props.routeDesign ?? page.props).selectedVersion;
                const message = path === '/publish' ? `已发布 V${version}，供新工单使用。`
                    : path === '/approve' ? '质量已确认。可由工艺人员发布。' : '草稿已建立。';
                setFeedback({ message });
            },
            onError: (errors) => {
                responded = true;
                setFeedback({ error: true, message: Object.values(errors).flat().join(' ') });
            },
            onFinish: () => {
                setBusy(false);
                if (!responded) setFeedback({ error: true, message: '未收到操作结果，请检查连接后核对当前版本。' });
            },
        });
    };
    const discard = () => {
        if (dirty || busy || !window.confirm('删除当前未发布的路线草稿？草稿内容将无法恢复。')) return;
        router.delete(url + '/draft', {
            data: { token: draft.token }, preserveScroll: true,
            onStart: () => { setBusy(true); setFeedback(null); }, onFinish: () => setBusy(false),
            onSuccess: () => { updateDirty(false); setFeedback({ message: '未发布草稿已删除。' }); },
            onError: (errors) => setFeedback({ error: true, message: Object.values(errors).flat().join(' ') }),
        });
    };

    return (
        <section className="space-y-4" aria-label="工艺路线">
            <div className="flex flex-wrap items-center gap-3" aria-label="路线版本">
                {editingDraft && (selectedVersion
                    ? <Link className={editingSection ? 'btn-touch btn-primary' : linkStyle} href={versionUrl(0, true)}>
                        {editingSection ? editLabel : '当前草稿'}
                    </Link>
                    : <span className="font-semibold" aria-current="page">草稿（未发布）</span>)}
                {versions.map((entry) => (
                    selectedVersion === entry.version
                        ? <span key={entry.version} className="font-semibold" aria-current="page">已发布 V{entry.version} · {entry.source === 'trial' ? '试制' : '正式'}</span>
                        : <Link key={entry.version} className={linkStyle} href={versionUrl(entry.version, true)}>V{entry.version} · {entry.source === 'trial' ? '试制' : '正式'}</Link>
                ))}
                {engineer && !editingDraft && (
                    <Button type="button" disabled={busy} onClick={() => submit('/draft', {
                        ...(draftSource ? { version: draftSource } : {}),
                        ...(focusSection ? { section: focusSection } : {}),
                    })}>
                        {editingSection ? `${editLabel}（创建草稿）` : selectedVersion ? '复制此版本为草稿' : '新建草稿'}
                    </Button>
                )}
            </div>
            {feedback && <p className={panel + (feedback.error ? ' text-om-blocked' : ' text-om-running')}
                role={feedback.error ? 'alert' : 'status'}>{feedback.message}</p>}
            {published && <><ReadOnlyCanvas key={selectedVersion} route={published} props={props} />
                <RouteSummary route={published} title={'已发布 V' + selectedVersion} summaryRef={summary} {...props} /></>}
            {!published && editingDraft && (
                <>
                    <section className={panel} aria-label="发布前检查">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2 className="font-semibold">发布前检查</h2>
                            {inspection?.frozen && (
                                <div className="flex flex-wrap items-center gap-3">
                                    {inspection.may_approve && (
                                        <Button type="button" disabled={dirty || busy}
                                            onClick={() => submit('/approve', { token: draft.token, fingerprint: inspection.fingerprint })}>
                                            质量确认
                                        </Button>
                                    )}
                                    {engineer && inspection.may_publish && (
                                        <Button type="button" disabled={dirty || busy} onClick={() => submit('/publish', { token: draft.token })}>
                                            发布路线
                                        </Button>
                                    )}
                                </div>
                            )}
                        </div>
                        {dirty ? <p>请先保存草稿，以更新发布检查。</p> : inspection?.frozen ? <p>{qualityStatus}</p>
                            : inspection?.errors?.length > 0 && <ul className="list-disc pl-5 text-om-blocked">
                                {inspection.errors.map((error) => <li key={error}>{error}</li>)}
                            </ul>}
                    </section>
                    {engineer
                        ? <RouteEditor key={product.id} props={props} url={url} draft={editingDraft} serverToken={draft?.token} onDirty={updateDirty}
                            initialTab={section === 'bom' ? 'bom' : 'step'} focusSection={editingSection} />
                        : <ReadOnlyCanvas route={editingDraft.design} props={props} />}
                    {inspection?.frozen && !dirty && <details className={panel} open={!engineer || inspection.may_approve}>
                        <summary className="cursor-pointer font-medium">查看待发布内容</summary>
                        <RouteSummary route={inspection.frozen} title="待发布预览" {...props} />
                    </details>}
                    {engineer && <details className="text-sm text-om-muted">
                        <summary className="cursor-pointer">草稿管理</summary>
                        {dirty ? <p className="mt-2">保存当前修改后可删除草稿。</p>
                            : <Button type="button" className="mt-2" variant="secondary" disabled={busy} onClick={discard}>删除草稿</Button>}
                    </details>}
                </>
            )}
            {!published && !editingDraft && versions.length > 0 && <p className={panel}>请选择已发布版本查看或复制。</p>}
        </section>
    );
}
