import { Link, useForm } from '@inertiajs/react';
import { Button } from '@openmes/ui';
import Action, { choice, field, option, panel, reason, url } from './ActionForm';

const stateLabels = {
    before: '未到变更点',
    arrived: '已到变更点，尚未执行',
    affected: '已有作业或检验证据，需逐台处置',
    closed: '已发运或报废，保留履历',
};
const requestLabels = { SUBMITTED: '待批准', APPROVED: '待实施', APPLIED: '已实施', REJECTED: '已驳回', CANCELLED: '已撤回' };

function ApplyChange({ order, change }) {
    const form = useForm({ order_id: order.id, change_id: change.id, impact_token: change.impact_token, migrate_cards: [], confirm_units: false });

    return (
        <form className={panel} onSubmit={(event) => {
            event.preventDefault();
            form.post(url + '/engineering-change/apply', { preserveScroll: true });
        }}>
            <h3 className="font-semibold">选择本次换版整机</h3>
            <p>勾选可换版的整机。已有受影响证据的整机按原版冻结，逐台确认后继续作业。后续新上线采用新版本。</p>
            {change.units.filter((unit) => unit.can_migrate).map((unit) => (
                <label key={unit.card} className="block">
                    <input type="checkbox" className="mr-2" checked={form.data.migrate_cards.includes(unit.card)} onChange={(event) => {
                        form.setData('migrate_cards', event.target.checked
                            ? [...form.data.migrate_cards, unit.card]
                            : form.data.migrate_cards.filter((id) => id !== unit.card));
                    }} />
                    {unit.serial} · {stateLabels[unit.state]}
                </label>
            ))}
            <label className="block">
                <input type="checkbox" className="mr-2" required checked={form.data.confirm_units}
                    onChange={(event) => form.setData('confirm_units', event.target.checked)} />已核对逐台实际进度及处置范围
            </label>
            <Button type="submit" disabled={form.processing || !form.data.confirm_units}>实施工程变更</Button>
        </form>
    );
}

export default function EngineeringChange({ order, change, revisions, engineer, quality, approver, actorId }) {
    const available = ['ACCEPTED', 'IN_PROGRESS', 'PAUSED'].includes(order.status);
    const active = ['SUBMITTED', 'APPROVED'].includes(change?.status);
    const fixed = { order_id: order.id, change_id: change?.id };
    const action = (name, title, fields, extra = {}) => <Action title={title} action={'engineering-change/' + name}
        area="setup" fixed={{ ...fixed, ...extra }} fields={fields} collapsible />;

    return (
        <section className={panel}>
            <h2 className="font-semibold">逐台工程变更</h2>
            {engineer && available && !active && revisions.length > 0 && action('propose', '发起变更并暂挂工单', [
                choice('revision_id', '目标产品版本', revisions), reason,
            ])}
            {change && <>
                {change.history.length > 1 && <nav aria-label="工单工程变更记录" className="flex flex-wrap gap-2">
                    {change.history.map((ticket) => <Link key={ticket.id} className="text-om-accent" href={url + '?' + new URLSearchParams({
                        area: 'setup', order: order.order_no, engineering_change: ticket.id,
                    })}>{ticket.code} · {requestLabels[ticket.status]}</Link>)}
                </nav>}
                <p>{change.code} · {requestLabels[change.status]} · {change.prior_revision} / 工艺 {change.prior_version} → {change.target_revision} / 工艺 {change.target_version}</p>
                <p>{change.reason}</p>
                {active && <p>未上线 {change.unlaunched} 台{change.boundary && ` · 首个受影响工序 ${change.boundary}`}</p>}
                {change.quality_required && <p>检验或放行规则变更，质量签署{change.quality_signed ? '已完成' : '待完成'}</p>}
                {change.units.length > 0 && <ul className="space-y-2">
                    {change.units.map((unit) => {
                        const canRetain = change.quality_required || unit.inspected ? quality : approver;
                        const choices = [...(canRetain ? [option('retain', '继续按原版作业或放行')] : []),
                            ...(quality ? [option('retest', '按原版发起返工复测')] : [])];
                        return <li key={unit.card} className="border-t border-om-line pt-2">
                        {unit.serial} · 原工艺 {unit.prior_version} · {stateLabels[unit.state]}
                        {unit.boundary && ` · 变更工序 ${unit.boundary}`}{unit.last_evidence_step > 0 && unit.last_evidence_step < 2147483647 && ` · 最近证据工序 ${unit.last_evidence_step}`}
                        {unit.disposition?.disposition === 'migrated' && ' · 已换版'}
                        {unit.disposition?.disposition === 'retained' && ' · 保留旧版'}
                        {unit.disposition?.resolution && <p>{unit.disposition.resolution === 'retest' ? '原版返工复测已建单' : '已确认按原版处置'} · {unit.disposition.notes}</p>}
                        {unit.disposition?.disposition === 'held' && !unit.disposition.resolution && choices.length > 0 && (
                            action('resolve', '确认单台处置', [
                                choice('resolution', '处置决定', choices),
                                ...(quality ? [field('target_step', '返工工序号（发起复测时填写）', { type: 'number', min: 1, optional: true }),
                                    field('test_step', '复测工序号（发起复测时填写）', { type: 'number', min: 1, optional: true })] : []),
                                field('notes', '处置依据与复检要求', { type: 'textarea' }),
                            ], { card_id: unit.card })
                        )}
                    </li>; })}
                </ul>}
                {active && quality && change.quality_required && !change.quality_signed && change.requested_by !== actorId && action('quality', '签署检验或放行变更', [])}
                {change.status === 'SUBMITTED' && approver && action('approve', '批准工程变更', [])}
                {change.status === 'SUBMITTED' && approver && action('reject', '驳回工程变更', [reason])}
                {active && (approver || (engineer && change.requested_by === actorId)) && action('cancel', '撤回工程变更', [])}
                {change.status === 'APPROVED' && approver && (!change.quality_required || change.quality_signed) && (
                    <ApplyChange key={change.id + '-' + change.impact_token} order={order} change={change} />
                )}
            </>}
        </section>
    );
}
