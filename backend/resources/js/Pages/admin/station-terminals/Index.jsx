import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Button, InlineAlert } from '@openmes/ui';
import AppLayout from '../../../layouts/AppLayout';
import { __ } from '../../../lib/i18n';

const route = '/admin/station-terminals';
const selectClass = 'min-h-10 w-full rounded-om-sm border border-om-line bg-om-card px-3 text-sm text-om-ink';

function TerminalBinding({ stations, thisBrowserStation, orphanedBindings }) {
    const form = useForm({ station: '', replace: false });
    const selected = stations.find((station) => String(station.id) === form.data.station);
    const current = stations.find((station) => station.id === thisBrowserStation);
    const otherBinding = thisBrowserStation && thisBrowserStation !== selected?.id;
    const boundStations = stations.filter((station) => station.bound_at);
    const unlink = (id, name) => {
        if (window.confirm(__('Unbind the terminal at :station?', { station: name }))) {
            router.delete(`${route}/${id}/binding`, { preserveScroll: true });
        }
    };

    function bind(event) {
        event.preventDefault();
        form.post(`${route}/${form.data.station}/bind`);
    }

    return (
        <section className="space-y-4 rounded-om-md border border-om-line bg-om-card p-5">
            <h2 className="text-lg font-semibold">{__('Bind this browser to a workstation')}</h2>
            <p className="text-sm text-om-muted">{__('Open this page in the browser used at the physical workstation. Binding signs out the administrator and opens the scan screen.')}</p>
            {current && <p className="font-medium">{__('This browser is bound to :station.', { station: current.code })}</p>}
            <p className="text-sm text-om-muted">{__('Use a separate browser profile for each workstation on a shared computer. Tabs in one profile share a binding.')}</p>
            <form onSubmit={bind} className="max-w-xl space-y-3">
                <label htmlFor="station-binding" className="block text-sm font-medium">{__('Workstation')}</label>
                <select id="station-binding" className={selectClass} value={form.data.station}
                    onChange={(event) => form.setData({ station: event.target.value, replace: false })}>
                    <option value="">{__('Select workstation')}</option>
                    {stations.map((station) => (
                        <option key={station.id} value={station.id}>{station.code} · {station.name} · {station.line}</option>
                    ))}
                </select>
                {selected?.bound_at && !otherBinding && (
                    <label className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.replace} onChange={(event) => form.setData('replace', event.target.checked)} />
                        {__('Replace the previous terminal and sign out its worker')}
                    </label>
                )}
                {selected && otherBinding && <p className="text-sm text-om-muted">{__('Unbind the current workstation before moving this browser to another one.')}</p>}
                <Button type="submit" loading={form.processing} disabled={!selected || otherBinding || (selected.bound_at && !form.data.replace)}>
                    {__('Bind this browser')}
                </Button>
                {Object.values(form.errors).map((error) => <p key={error} role="alert" className="text-sm text-om-blocked">{error}</p>)}
            </form>
            {(boundStations.length > 0 || orphanedBindings.length > 0) && (
                <ul className="max-w-xl divide-y divide-om-line border-t border-om-line">
                    {boundStations.map((station) => (
                        <li key={station.id} className="flex items-center justify-between gap-3 py-2">
                            <span className="text-sm">{station.code} · {station.name}</span>
                            <Button size="sm" variant="outline" onClick={() => unlink(station.id, station.code)}>{__('Unbind')}</Button>
                        </li>
                    ))}
                    {orphanedBindings.map((id) => (
                        <li key={id} className="flex items-center justify-between gap-3 py-2">
                            <span className="text-sm">{__('Inactive workstation')} #{id}</span>
                            <Button size="sm" variant="outline" onClick={() => unlink(id, `#${id}`)}>{__('Unbind')}</Button>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

function WorkerBadges({ workers }) {
    const { csrf_token } = usePage().props;
    const [workerId, setWorkerId] = useState('');
    const [code, setCode] = useState('');
    const [issued, setIssued] = useState('');
    const [problem, setProblem] = useState('');
    const [status, setStatus] = useState('');
    const [saving, setSaving] = useState(false);
    const selected = workers.find((worker) => String(worker.id) === workerId);

    async function save(generate) {
        if (!selected?.eligible || saving || (selected.assigned && !window.confirm(__('Replace this worker’s badge and sign them out of their workstation?')))) return;
        setSaving(true);
        setStatus('');
        setIssued('');
        setProblem('');

        try {
            const response = await fetch(`${route}/badges/${selected.id}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf_token },
                body: JSON.stringify(generate ? { generate: true } : { badge_code: code }),
            });
            const result = await response.json();
            if (!response.ok) {
                setProblem(Object.values(result.errors ?? {}).flat()[0] ?? result.message ?? __('Could not save the badge.'));
                return;
            }
            setCode('');
            setIssued(result.issued_code ?? '');
            setStatus(__('Badge saved.'));
            router.reload({ only: ['workers'] });
        } catch {
            setProblem(__('Could not save the badge.'));
        } finally {
            setSaving(false);
        }
    }

    function revoke() {
        if (!selected?.assigned || !window.confirm(__('Disable this badge and sign the worker out of their workstation?'))) return;
        setIssued('');
        setCode('');
        setProblem('');
        setStatus('');
        router.delete(`${route}/badges/${selected.id}`, { preserveScroll: true });
    }

    return (
        <section className="space-y-4 rounded-om-md border border-om-line bg-om-card p-5">
            <h2 className="text-lg font-semibold">{__('Worker badges')}</h2>
            <p className="text-sm text-om-muted">{__('To enable badge use, link an active personnel record to an operator account with individual production access.')}</p>
            <div className="max-w-xl space-y-3">
                <label htmlFor="badge-worker" className="block text-sm font-medium">{__('Operator')}</label>
                <select id="badge-worker" className={selectClass} value={workerId} disabled={saving}
                    onChange={(event) => {
                        setWorkerId(event.target.value);
                        setCode('');
                        setIssued('');
                        setStatus('');
                        setProblem('');
                    }}>
                    <option value="">{__('Select operator')}</option>
                    {workers.map((worker) => (
                        <option key={worker.id} value={worker.id}>
                            {worker.name} · {worker.personnel_code ?? worker.username} · {__(worker.assigned ? 'Badge assigned' : 'No badge')}
                        </option>
                    ))}
                </select>
                {selected && (
                    <form className="space-y-3" onSubmit={(event) => { event.preventDefault(); save(false); }} autoComplete="off">
                        <label htmlFor="existing-badge" className="block text-sm font-medium">{__('Existing company badge code')}</label>
                        <input id="existing-badge" type="password" className={selectClass} value={code} disabled={saving || !selected.eligible}
                            onChange={(event) => setCode(event.target.value)} maxLength={128} autoComplete="new-password" />
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" loading={saving} disabled={!selected.eligible || !code}>
                                {__(selected.assigned ? 'Replace with existing code' : 'Assign existing code')}
                            </Button>
                            <Button variant="outline" disabled={saving || !selected.eligible} onClick={() => save(true)}>
                                {__(selected.assigned ? 'Issue replacement code' : 'Issue new code')}
                            </Button>
                            {selected.assigned && <Button variant="danger" disabled={saving} onClick={revoke}>{__('Disable badge')}</Button>}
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
            </div>
        </section>
    );
}

export default function StationTerminalAdmin({ stations, workers, thisBrowserStation, orphanedBindings }) {
    const { flash } = usePage().props;
    return (
        <div className="mx-auto max-w-5xl space-y-5 p-4 md:p-6">
            <Head title={__('Station terminals and badges')} />
            <header className="space-y-2">
                <Link href="/admin/workstation-devices" className="text-sm text-om-muted hover:underline">{__('Workstation Devices')}</Link>
                <h1 className="text-2xl font-semibold">{__('Station terminals and badges')}</h1>
            </header>
            {flash?.success && <InlineAlert severity="success" title={flash.success} />}
            <TerminalBinding stations={stations} thisBrowserStation={thisBrowserStation} orphanedBindings={orphanedBindings} />
            <WorkerBadges workers={workers} />
        </div>
    );
}

StationTerminalAdmin.layout = (page) => <AppLayout>{page}</AppLayout>;
