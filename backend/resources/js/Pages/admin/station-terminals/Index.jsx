import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@openmes/ui';
import useConfirm from '../../../components/useConfirm';
import AppLayout from '../../../layouts/AppLayout';
import { __ } from '../../../lib/i18n';

const route = '/admin/station-terminals';
const selectClass = 'min-h-10 w-full rounded-om-sm border border-om-line bg-om-card px-3 text-sm text-om-ink';

function TerminalBinding({ stations, thisBrowserStation, orphanedBindings }) {
    const form = useForm({ station: '', replace: false, label: '' });
    const { confirm, dialog } = useConfirm();
    const [unbinding, setUnbinding] = useState(null);
    const selected = stations.find((station) => String(station.id) === form.data.station);
    const current = stations.find((station) => station.id === thisBrowserStation);
    const otherBinding = thisBrowserStation && thisBrowserStation !== selected?.id;
    const replacesCurrent = Boolean(thisBrowserStation && thisBrowserStation === selected?.id);
    const boundStations = stations.filter((station) => station.bound_at);

    function unlink(id, name) {
        confirm({
            title: `解绑 ${name} 的全部终端？`,
            body: '该工位所有终端的在岗会话将结束。',
            confirmLabel: __('Unbind'),
        }, () => {
            setUnbinding(id);
            router.delete(`${route}/${id}/binding`, { preserveScroll: true, onFinish: () => setUnbinding(null) });
        });
    }

    function bind(event) {
        event.preventDefault();
        if (!selected || otherBinding || form.processing || unbinding !== null || (replacesCurrent && !form.data.replace)) return;
        form.post(`${route}/${selected.id}/bind`, { preserveScroll: true });
    }

    return (
        <section className="space-y-4 rounded-om-md border border-om-line bg-om-card p-5">
            <h2 className="text-lg font-semibold">{__('Bind this browser to a workstation')}</h2>
            <p className="text-sm text-om-muted">{__('Open this page in the browser used at the physical workstation. Binding signs out the administrator and opens the scan screen.')}</p>
            {current && <p className="font-medium">{__('This browser is bound to :station.', { station: current.code })}</p>}
            <p className="text-sm text-om-muted">{__('Use a separate browser profile for each workstation on a shared computer. Tabs in one profile share a binding.')}</p>
            <form onSubmit={bind} className="max-w-xl space-y-3">
                <label htmlFor="station-binding" className="block text-sm font-medium">{__('Workstation')}</label>
                <select id="station-binding" className={selectClass} value={form.data.station} disabled={form.processing || unbinding !== null}
                    onChange={(event) => form.setData({ ...form.data, station: event.target.value, replace: false, label: '' })}>
                    <option value="">{__('Select workstation')}</option>
                    {stations.map((station) => (
                        <option key={station.id} value={station.id}>{station.code} · {station.name} · {station.line}</option>
                    ))}
                </select>
                {selected && !otherBinding && <label className="block text-sm font-medium">
                    终端名称/编号（可选）
                    <input type="text" className={`${selectClass} block w-full`} maxLength={80} value={form.data.label} disabled={form.processing || unbinding !== null}
                        onChange={(event) => form.setData('label', event.target.value)} />
                </label>}
                {replacesCurrent && (
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.replace} disabled={form.processing || unbinding !== null}
                            onChange={(event) => form.setData('replace', event.target.checked)} />
                        替换本机绑定并结束本机在岗会话
                    </label>
                )}
                {selected && otherBinding && <p className="text-sm text-om-muted">{__('Unbind the current workstation before moving this browser to another one.')}</p>}
                <Button type="submit" loading={form.processing} aria-busy={form.processing}
                    disabled={!selected || otherBinding || unbinding !== null || (replacesCurrent && !form.data.replace)}>
                    {__('Bind this browser')}
                </Button>
                {Object.values(form.errors).map((error) => <p key={error} role="alert" className="text-sm text-om-blocked">{error}</p>)}
            </form>
            {(boundStations.length > 0 || orphanedBindings.length > 0) && (
                <ul className="max-w-xl divide-y divide-om-line border-t border-om-line">
                    {boundStations.map((station) => (
                        <li key={station.id} className="flex items-center justify-between gap-3 py-2">
                            <span className="text-sm">{station.code} · {station.name} · 已绑定 {station.bound_count} 台</span>
                            <Button size="sm" variant="outline" loading={unbinding === station.id} aria-busy={unbinding === station.id}
                                disabled={form.processing || unbinding !== null} onClick={() => unlink(station.id, station.code)}>{__('Unbind')}</Button>
                        </li>
                    ))}
                    {orphanedBindings.map((id) => (
                        <li key={id} className="flex items-center justify-between gap-3 py-2">
                            <span className="text-sm">{__('Inactive workstation')} #{id}</span>
                            <Button size="sm" variant="outline" loading={unbinding === id} aria-busy={unbinding === id}
                                disabled={form.processing || unbinding !== null} onClick={() => unlink(id, `#${id}`)}>{__('Unbind')}</Button>
                        </li>
                    ))}
                </ul>
            )}
            {dialog}
        </section>
    );
}

function WorkerBadges({ workers }) {
    const { csrf_token } = usePage().props;
    const { confirm, dialog } = useConfirm();
    const [workerId, setWorkerId] = useState('');
    const [code, setCode] = useState('');
    const [issued, setIssued] = useState('');
    const [problem, setProblem] = useState('');
    const [status, setStatus] = useState('');
    const [action, setAction] = useState(null);
    const available = workers.filter((worker) => worker.eligible || worker.assigned);
    const selected = available.find((worker) => String(worker.id) === workerId);
    const busy = action !== null;

    function save(generate) {
        if (!selected?.eligible || busy || (!generate && !code.trim())) return;
        if (selected.assigned) {
            confirm({
                title: __('Replace the badge for :name?', { name: selected.name }),
                body: __('The previous code stops working and the worker is signed out of their workstation.'),
                confirmLabel: __(generate ? 'Issue replacement code' : 'Replace with existing code'),
            }, () => persistBadge(generate));
            return;
        }
        persistBadge(generate);
    }

    function reloadWorkers() {
        router.reload({ only: ['workers'], onFinish: () => setAction(null) });
    }

    async function persistBadge(generate) {
        setAction(generate ? 'generate' : 'assign');
        setStatus('');
        setProblem('');

        try {
            const response = await fetch(`${route}/badges/${selected.id}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf_token },
                body: JSON.stringify(generate ? { generate: true } : { badge_code: code }),
            });
            const result = await response.json().catch(() => null);
            if (response.status >= 500) throw new Error('Badge receipt is unavailable');
            if (!response.ok) {
                setProblem(Object.values(result?.errors ?? {}).flat()[0] ?? result?.message ?? __('Could not save the badge.'));
                setAction(null);
                return;
            }
            if (!result || !Object.hasOwn(result, 'issued_code')) throw new Error('Badge receipt is unavailable');
            setCode('');
            setIssued(result.issued_code ?? '');
            setStatus(__('Badge saved.'));
            reloadWorkers();
        } catch {
            setIssued('');
            setProblem(__('No badge receipt was received. The badge may have changed. Check the operator’s badge before trying again.'));
            reloadWorkers();
        }
    }

    function revoke() {
        confirm({
            title: __('Disable the badge for :name?', { name: selected.name }),
            body: __('The previous code stops working and the worker is signed out of their workstation.'),
            confirmLabel: __('Disable badge'),
        }, () => {
            setAction('revoke');
            setProblem('');
            router.delete(`${route}/badges/${selected.id}`, {
                preserveScroll: true,
                onSuccess: () => {
                    setIssued('');
                    setCode('');
                    setStatus('');
                },
                onFinish: () => setAction(null),
            });
        });
    }

    return (
        <section className="space-y-4 rounded-om-md border border-om-line bg-om-card p-5">
            <h2 className="text-lg font-semibold">{__('Worker badges')}</h2>
            <div className="max-w-xl space-y-3">
                <label htmlFor="badge-worker" className="block text-sm font-medium">{__('Operator')}</label>
                <select id="badge-worker" className={selectClass} value={selected ? workerId : ''} disabled={busy || !available.length}
                    onChange={(event) => {
                        setWorkerId(event.target.value);
                        setCode('');
                        setIssued('');
                        setStatus('');
                        setProblem('');
                    }}>
                    <option value="">{__('Select operator')}</option>
                    {available.map((worker) => (
                        <option key={worker.id} value={worker.id}>
                            {worker.name} · {worker.personnel_code ?? worker.username} · {__(worker.assigned ? 'Badge assigned' : 'No badge')}
                        </option>
                    ))}
                </select>
                {(!available.length || (selected && !selected.eligible)) && (
                    <p className="text-sm text-om-muted">{__('To enable badge use, link an active personnel record to an operator account with individual production access.')}</p>
                )}
                {selected?.eligible && (
                    <form className="space-y-3" onSubmit={(event) => { event.preventDefault(); save(false); }} autoComplete="off">
                        <label htmlFor="existing-badge" className="block text-sm font-medium">{__('Existing company badge code')}</label>
                        <input id="existing-badge" type="password" className={selectClass} value={code} disabled={busy}
                            onChange={(event) => setCode(event.target.value)} maxLength={128} autoComplete="new-password" />
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" loading={action === 'assign'} aria-busy={action === 'assign'} disabled={busy || !code.trim()}>
                                {__(selected.assigned ? 'Replace with existing code' : 'Assign existing code')}
                            </Button>
                            <Button variant="outline" loading={action === 'generate'} aria-busy={action === 'generate'} disabled={busy} onClick={() => save(true)}>
                                {__(selected.assigned ? 'Issue replacement code' : 'Issue new code')}
                            </Button>
                        </div>
                    </form>
                )}
                {status && <p role="status" className="text-sm">{status}</p>}
                {issued && (
                    <div className="space-y-2 rounded-om-sm bg-om-chip p-3">
                        <p className="text-sm">{__('Copy this code to make a badge. This code is shown once.')}</p>
                        <output className="block select-all break-all font-mono">{issued}</output>
                        <Button size="sm" variant="outline" onClick={() => setIssued('')}>{__('Hide code')}</Button>
                    </div>
                )}
                {problem && <p role="alert" className="text-sm text-om-blocked">{problem}</p>}
                {selected?.assigned && (
                    <div className="border-t border-om-line pt-3">
                        <Button variant="danger" loading={action === 'revoke'} aria-busy={action === 'revoke'} disabled={busy} onClick={revoke}>
                            {__('Disable badge')}
                        </Button>
                    </div>
                )}
            </div>
            {dialog}
        </section>
    );
}

export default function StationTerminalAdmin({ stations, workers, thisBrowserStation, orphanedBindings }) {
    return (
        <div className="mx-auto max-w-5xl space-y-5 p-4 md:p-6">
            <Head title={__('Station terminals and badges')} />
            <header className="space-y-2">
                <Link href="/admin/workstation-devices" className="text-sm text-om-muted hover:underline">{__('Workstation Devices')}</Link>
                <h1 className="text-2xl font-semibold">{__('Station terminals and badges')}</h1>
            </header>
            <TerminalBinding stations={stations} thisBrowserStation={thisBrowserStation} orphanedBindings={orphanedBindings} />
            <WorkerBadges workers={workers} />
        </div>
    );
}

StationTerminalAdmin.layout = (page) => <AppLayout>{page}</AppLayout>;
