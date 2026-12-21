import React from 'react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import MaterialBindChecklist, { remainingToBind } from './MaterialBindChecklist.jsx';
import { useBadPartOptions } from './TerminalUI.jsx';

export function TargetedReworkAlert({ job }) {
    const labels = job.rework?.recheck_step_labels ?? job.recheck_step_labels;
    if ((job.rework?.recheck_scope ?? job.recheck_scope) !== 'targeted' || !labels?.length) return null;
    return <InlineAlert tone="info" title="定向重检">
        {labels.join(' → ')}。请按顺序重做，未选的已完工工序自动跳过。
    </InlineAlert>;
}

export default function TerminalReworkPanel({ job, busy, action, request, openBadPart, binding, FeederFields }) {
    const claimed = job.mode === 'rework_claimed';
    const handover = job.mode === 'rework_handover';
    const defect = job.defect_code;
    const claimant = job.claimed_by_name || '未签收';
    const missing = binding.materials.some((row) => remainingToBind(row, false) !== 0 || row.invalid);
    const needsComponents = claimed && !job.installed_components && binding.materials.some((row) => row.installed > 0);
    const version = needsComponents && JSON.stringify(binding.materials.map((row) => [row.installed, row.bound_identifiers]));
    const options = useBadPartOptions(needsComponents ? job.order_id : null, job, version);
    const installedComponents = job.installed_components ?? options.installedComponents;

    function submit(event) {
        event.preventDefault();
        if (busy) return;
        const reason = new FormData(event.currentTarget).get('reason')?.trim();
        const command = claimed ? 'repair' : handover ? 'handover' : 'claim';
        request('/rework/' + command, {
            rework_id: job.rework_id,
            ...(!claimed && !handover && { scanned_unit: job.serial }),
            ...(reason && { reason }),
        }, 'POST', { message: claimed ? '返工修复已提交，请按要求复测。' : handover ? '已接手返工单。' : '已签收返工单。' });
    }

    return <section className="st-work st-stack" aria-label="本站返工">
        <header className="st-rework st-stack" role="alert">
            <div className="st-heading">
                <h3>返工单 #{job.rework_id}</h3>
                {defect && <Badge tone="danger">{typeof defect === 'string' ? defect : [defect.code, defect.name].filter(Boolean).join(' · ')}</Badge>}
            </div>
            <p>返工工序：{job.target_step_name}　复测工序：{job.test_step_name}</p>
            <p>返工原因：{job.reason}</p>
            <p>当前签收人：{claimant}{handover && '，可直接在当前工位接手返工'}</p>
        </header>
        <TargetedReworkAlert job={job} />
        {claimed && <>
            {options.error && <InlineAlert tone="warning" actions={<Button variant="secondary" onClick={options.refresh}>重新读取</Button>}>
                无法读取在装件明细。{options.error.message}
            </InlineAlert>}
            {(binding.materials.length > 0 || installedComponents.length > 0) &&
                <MaterialBindChecklist {...binding} allowShortage={false} installedComponents={installedComponents} onUndoMistake={undefined} />}
            {job.next?.kind === 'stock_feeders' && <>
                <p className="mes-muted">请逐件扫描替换件和仍在装的原件，核对整套预装件。</p>
                <FeederFields next={job.next} action={action} busy={busy} />
            </>}
            {missing && <InlineAlert tone="warning">提交复测前须补齐实物并核对在装数量，已授权的欠料也需扫码补齐。</InlineAlert>}
            <div><Button variant="secondary" disabled={busy} onClick={openBadPart}>登记不良件</Button></div>
        </>}
        <form key={job.mode} className="mes-form" onSubmit={submit}>
            {(claimed || handover) && <label className="st-field">{claimed ? '返工修复记录' : '交接说明（选填）'}
                <textarea name="reason" maxLength={1500} required={claimed} />
            </label>}
            <Button type="submit" disabled={busy || (claimed && missing)}>
                {claimed ? '完成返工修复并提交复测' : handover ? '接手返工单' : '签收本台返工单'}
            </Button>
        </form>
    </section>;
}
