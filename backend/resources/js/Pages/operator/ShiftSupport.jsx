import { Head, Link, router, useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import OperatorLayout from '../../layouts/OperatorLayout';

const field = 'block w-full rounded-om-sm border border-om-line bg-om-bg px-3 py-2 text-om-ink';
const status = { active: '生效中', expired: '本班已结束', revoked: '已撤销' };

export default function ShiftSupport({ lines, members, grants, timezone }) {
    const form = useForm({ line_id: '', user_id: '', reason: '' });
    const date = new Intl.DateTimeFormat('zh-CN', {
        timeZone: timezone, year: 'numeric', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    });

    function submit(event) {
        event.preventDefault();
        form.post('/operator/shift-support', { preserveScroll: true, onSuccess: () => form.reset('reason') });
    }

    return (
        <section className="mx-auto max-w-5xl space-y-5">
            <Head title="跨线支援" />
            <header className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold text-om-ink">跨线支援</h1>
                <Link href="/operator/select-line" className="text-sm text-om-accent">我的产线</Link>
            </header>
            <form onSubmit={submit} className="grid gap-3 rounded-om-sm border border-om-line bg-om-card p-4 md:grid-cols-2">
                <label className="text-sm text-om-ink">
                    支援产线
                    <select className={field} value={form.data.line_id} onChange={(e) => form.setData('line_id', e.target.value)} required>
                        <option value="">选择产线</option>
                        {lines.map((line) => <option key={line.id} value={line.id}>{line.name}</option>)}
                    </select>
                </label>
                <label className="text-sm text-om-ink">
                    支援人员
                    <select className={field} value={form.data.user_id} onChange={(e) => form.setData('user_id', e.target.value)} required>
                        <option value="">选择人员</option>
                        {members.map((member) => <option key={member.id} value={member.id}>{member.name} · {member.username}</option>)}
                    </select>
                </label>
                <label className="text-sm text-om-ink md:col-span-2">
                    支援原因
                    <input className={field} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} maxLength={250} required />
                </label>
                <div className="flex flex-wrap items-center gap-3 md:col-span-2">
                    <Button type="submit" variant="accent" disabled={!lines.length || !members.length || form.processing}>授权至本班结束</Button>
                    {Object.values(form.errors).map((message) => <p key={message} className="text-sm text-om-blocked" role="alert">{message}</p>)}
                </div>
            </form>
            <ul className="space-y-2">
                {grants.map((grant) => (
                    <li key={grant.id} className="flex flex-wrap items-center justify-between gap-3 rounded-om-sm border border-om-line bg-om-card p-4">
                        <div>
                            <p className="font-medium text-om-ink">{grant.member} · {grant.line}</p>
                            <p className="text-sm text-om-muted">{grant.reason}</p>
                        </div>
                        <span className="text-sm text-om-ink">{date.format(new Date(grant.expires_at))} · {status[grant.status]}</span>
                        {grant.status === 'active' && <Button variant="secondary" onClick={() => router.delete(`/operator/shift-support/${grant.id}`, { preserveScroll: true })}>撤销授权</Button>}
                    </li>
                ))}
            </ul>
            {!grants.length && <p className="text-sm text-om-muted">暂无支援记录。</p>}
        </section>
    );
}

ShiftSupport.layout = (page) => <OperatorLayout>{page}</OperatorLayout>;
