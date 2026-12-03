import { useState } from 'react';
import QualitySignatureDialog from '../../../components/QualitySignatureDialog';

function Disposition({ offer, unit, steps }) {
    const [reason, setReason] = useState('');
    const [signature, setSignature] = useState(null);
    const test = steps.find((step) => step.number === offer.test_step);
    const target = steps.find((step) => step.number === offer.target_step);
    const direct = offer.mode === 'direct_retest';
    const title = direct ? '签字批准直接复测' : '签字开返工单';
    const process = direct ? '按锁定标准直接复测' : `完成 ${target?.name ?? offer.target_step} 返工后，按锁定标准复测`;
    const actionUrl = '/operator/execution/authorize-retest';

    return (
        <section className="tr-panel">
            <h3>{test?.name ?? offer.test_step} · 测试不合格</h3>
            <p>原测试运行号 {offer.run_key}</p>
            <p>{process}</p>
            {offer.pending_review && <p role="status">本次返工范围内仍有报告待质量复核。</p>}
            {offer.can_sign && (
                <>
                    <a href={'/operator/execution/test-reports/' + offer.report_id + '/original'}>获取原始测试报告</a>
                    <form className="tr-action" onSubmit={(event) => {
                        event.preventDefault();
                        setSignature({ actionUrl, challengeUrl: actionUrl + '/signature', data: {
                            serial: unit.serial_no || unit.psn,
                            number: offer.test_step,
                            report_id: offer.report_id,
                            reason: reason.trim(),
                            return_traveler: 1,
                            traveler_tab: '质量与返工',
                        } });
                    }}>
                        <label className="tr-input">
                            <span>质量处置说明</span>
                            <input required maxLength={1500} value={reason} onChange={(event) => setReason(event.target.value)} />
                        </label>
                        <button type="submit" className="tr-button" disabled={!reason.trim()}>{title}</button>
                    </form>
                </>
            )}
            {signature && (
                <QualitySignatureDialog request={signature} title={title} description={process}
                    onClose={() => setSignature(null)} onSuccess={() => setSignature(null)} />
            )}
        </section>
    );
}

export default function QualityDispositionActions({ offers = [], unit, steps }) {
    return offers.map((offer) => <Disposition key={offer.report_id} offer={offer} unit={unit} steps={steps} />);
}
