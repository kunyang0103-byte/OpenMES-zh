import Action, { amount, choice, field, option, panel, reason } from './ActionForm';

export default function SubstituteApprovals({ order, engineer, quality, person, today }) {
    const fixed = { order_id: order.id };
    const approvals = order.substitutes ?? [];
    const approvable = approvals
        .filter(
            (row) =>
                row.requires_quality &&
                !row.quality_by &&
                !row.revoked_at &&
                (!row.valid_until || row.valid_until >= today) &&
                row.engineering_by !== person,
        )
        .map((row) => option(row.id, row.label));
    const revocable = approvals
        .filter((row) => !row.revoked_at && (!row.valid_until || row.valid_until >= today))
        .map((row) => option(row.id, row.label));
    const bom = (order.plan.direct_bom ?? order.plan.bom).map((line) =>
        option(
            JSON.stringify({ step_no: line.step, primary_material_id: line.id, primary_revision: line.revision }),
            '工序 ' + line.step + ' · ' + line.code + ' · ' + (line.revision ?? '无版号'),
        ),
    );
    return (
        <section className={panel + ' md:col-span-2'}>
            <h2 className="font-semibold">替代料批准</h2>
            <p className="text-sm">
                发现料号、版本或用量差异时，记录原因并交工艺按原渠道办理。获得批准后，在这里登记依据。
            </p>
            <div className="grid gap-3 md:grid-cols-2">
                {engineer && bom.length > 0 && (
                    <Action
                        title="登记替代批准"
                        action="register-substitute"
                        fixed={fixed}
                        area="materials"
                        collapsible
                        fields={[
                            choice('bom_line', '锁定工序与主料版本', bom),
                            choice('scope', '生效范围', [
                                option('long', '长期 · 同产品版本、同工艺、同 BOM'),
                                option('order', '临时 · 本工单本次锁版'),
                            ]),
                            field('actual_material_code', '替代料号'),
                            field('actual_revision', '替代料版本（无版号时留空）', { optional: true }),
                            { ...amount, key: 'primary_quantity', label: '折合主料数量' },
                            { ...amount, key: 'actual_quantity', label: '实际替代料数量' },
                            field('valid_from', '生效日期', { type: 'date', initial: today }),
                            field('valid_until', '有效期截至（临时替代必填）', { type: 'date', optional: true }),
                            field('engineering_reference', '原工艺批准编号或依据'),
                            choice('requires_quality', '影响质量的变动', [option(0, '否'), option(1, '是')]),
                            reason,
                        ]}
                    >
                        <p className="text-sm">关键工序的替代须由另一位质量人员核准。</p>
                    </Action>
                )}
                {quality && approvable.length > 0 && (
                    <Action
                        title="质量核准替代"
                        action="confirm-substitute-quality"
                        fixed={fixed}
                        area="materials"
                        collapsible
                        fields={[
                            choice('substitute_approval_id', '待核准记录', approvable),
                            field('quality_reference', '原质量批准编号或依据'),
                        ]}
                    />
                )}
                {revocable.length > 0 && (
                    <Action
                        title="停用替代批准"
                        action="revoke-substitute"
                        fixed={fixed}
                        area="materials"
                        collapsible
                        fields={[choice('substitute_approval_id', '替代记录', revocable), reason]}
                    />
                )}
            </div>
            {approvals.map((row) => (
                <div key={row.id} className="border-t border-om-line pt-2 text-sm">
                    <p className="font-medium">
                        {row.label} · {row.revoked_at ? '已停用' : row.usable ? '可用' : row.requires_quality && !row.quality_by ? '待质量核准' : '当前不可用'}
                    </p>
                    <p>{row.valid_from} 至 {row.valid_until ?? '长期有效'} · 工艺依据 {row.engineering_reference}{row.quality_reference && ' · 质量依据 ' + row.quality_reference}</p>
                    <p>{row.reason}{row.revocation_reason && ' · 停用原因 ' + row.revocation_reason}</p>
                </div>
            ))}
        </section>
    );
}
