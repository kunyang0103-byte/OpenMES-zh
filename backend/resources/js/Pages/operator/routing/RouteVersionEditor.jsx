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
    const stationView = section === 'workstations';
    const editingSection = stationView || section === 'steps' ? section : null;
    const versionUrl = (version, preserveFocus = false) => showUrl + (showUrl.includes('?') ? '&' : '?')
        + 'version=' + version + (preserveFocus && editingSection ? '&section=' + editingSection : '');
    const draftSource = selectedVersion || (editingSection ? versions[0]?.version : null);
    const editLabel = stationView ? '编辑工位' : '编辑工序';
    const updateDirty = useCallback((value) => {
        setDirty(value);
        onDirty?.(value);
    }, [onDirty]);
    const summary = useRef(null);

    useEffect(() => {
        if (section === 'bom') summary.current?.scrollIntoView();
    }, [section, selectedVersion]);
    const checkEdits = (event) => {
        if (dirty && !window.confirm('当前草稿有未保存的修改。继续切换？')) event.preventDefault();
    };
    const qualityStatus = !inspection?.requires_quality ? '工艺可直接发布'
        : inspection.from_previous ? '沿用已确认的质量签名'
            : inspection.reviewed ? '质量已确认' : '等待独立质量确认';
    const submit = (path, fields) => router.post(url + path, fields, {
        preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false),
    });
    const discard = () => {
        if (!window.confirm('删除当前未发布的路线草稿？')) return;
        router.delete(url + '/draft', {
            data: { token: draft.token }, onStart: () => setBusy(true), onFinish: () => setBusy(false),
            onSuccess: () => updateDirty(false),
        });
    };

    return (
        <section className="space-y-4" aria-label="工艺路线">
            <div className="flex flex-wrap items-center gap-3" aria-label="路线版本">
                {draft && (selectedVersion
                    ? <Link className={editingSection ? 'btn-touch btn-primary' : linkStyle} href={versionUrl(0, true)}>
                        {editingSection ? editLabel : '当前草稿'}
                    </Link>
                    : <span className="font-semibold" aria-current="page">当前草稿</span>)}
                {versions.map((entry) => (
                    <Link key={entry.version} className={linkStyle} href={versionUrl(entry.version, true)} onClick={checkEdits} onSuccess={() => updateDirty(false)}
                        aria-current={selectedVersion === entry.version ? 'page' : undefined}>
                        V{entry.version} · {entry.source === 'trial' ? '试制' : '正式'}
                    </Link>
                ))}
                {engineer && !draft && (
                    <Button type="button" disabled={busy} onClick={() => submit('/draft', {
                        ...(draftSource ? { version: draftSource } : {}),
                        ...(editingSection ? { section: editingSection } : {}),
                    })}>
                        {editingSection ? `${editLabel}（创建草稿）` : selectedVersion ? '复制此版本为草稿' : '新建草稿'}
                    </Button>
                )}
            </div>
            {published && <><ReadOnlyCanvas key={selectedVersion} route={published} props={props} />
                <RouteSummary route={published} title={'已发布 V' + selectedVersion} summaryRef={summary} {...props} /></>}
            {!published && draft && (
                <>
                    {engineer
                        ? <RouteEditor key={product.id} props={props} url={url} draft={draft} onDirty={updateDirty}
                            initialTab={section === 'bom' ? 'bom' : 'step'} focusWorkstations={stationView} />
                        : <ReadOnlyCanvas route={draft.design} props={props} />}
                    {inspection?.errors?.length > 0 && (
                        <section className={panel} aria-label="发布前检查">
                            <h2 className="font-semibold">发布前检查</h2>
                            <ul className="list-disc pl-5">{inspection.errors.map((error) => <li key={error}>{error}</li>)}</ul>
                        </section>
                    )}
                    {inspection?.frozen && (
                        <>
                            <RouteSummary route={inspection.frozen} title="待发布预览" {...props} />
                            <section className={panel}>
                                <p>{qualityStatus}</p>
                                {dirty && <p>请先保存草稿，以更新待发布内容。</p>}
                                <div className="flex flex-wrap gap-3">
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
                            </section>
                        </>
                    )}
                    {engineer && <Button type="button" variant="secondary" disabled={busy} onClick={discard}>删除草稿</Button>}
                </>
            )}
            {!published && !draft && versions.length > 0 && <p className={panel}>请选择已发布版本查看或复制。</p>}
        </section>
    );
}
