import React, { useState } from 'react';
import { ChevronDown, ChevronRight, List } from 'lucide-react';
import Badge from '../../components/ui/Badge.jsx';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import { UNIT_IDENTIFIER_MAX_LENGTH } from '../../../lib/unitSerialisation.js';

export default function WaitingQueue({ job, waiting, busy, action, focusScanner, previewUnit, issue }) {
    const [expanded, setExpanded] = useState(true);
    const next = job?.next;
    const available = job && !job.mine && !job.waiting;
    const launching = ['issue_label', 'launch_process'].includes(job?.mode);
    const preparing = job?.mode === 'preparation';
    const orderFocus = job ? { order_id: job.order_id, release: job.release } : null;
    return <Card as="aside" className="st-queue">
        <button className="st-queue-toggle" type="button" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>
            <List size={18} /> 待作业 <Badge tone={available ? 'teal' : 'neutral'}>{available ? 1 : 0}</Badge>
            {expanded ? <ChevronDown size={17} /> : <ChevronRight size={17} />}
        </button>
        {expanded && <div className="st-stack">
            {available && <div className="st-queue-item">
                <span className="st-kicker">{job.order_no}</span><strong>{job.serial || job.product || job.step_name}</strong>
                <span>{job.step_name}</span>
                {job.unit && <Button variant="secondary" onClick={focusScanner} disabled={busy}>回扫实物</Button>}
            </div>}
            {!available && <p className="mes-muted">{job?.mine ? '当前设备作业中。' : waiting || job?.waiting || '暂无待作业设备。'}</p>}
            {preparing && <div className="st-subpanel st-stack">
                <h3>工单准备</h3><p>{job.text || job.name}</p>
                <Button disabled={busy || Boolean(job.waiting)} onClick={() => action('preparation', { ...orderFocus, preparation: job.preparation })}>确认准备完成</Button>
            </div>}
            {launching && <form className="st-stack st-subpanel" onSubmit={(event) => {
                event.preventDefault();
                const code = new FormData(event.currentTarget).get('code').trim();
                issue(job.mode, { ...orderFocus, code: code || null });
            }}>
                <h3>{job.mode === 'issue_label' ? '签发整机 SN' : '登记过程码'}</h3>
                <label className="st-field">{job.mode === 'issue_label' ? '整机 SN（可由系统生成）' : '过程码（选填）'}
                    <input name="code" autoComplete="off" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} />
                </label>
                <Button type="submit" disabled={busy || Boolean(job.waiting)}>
                    {job.mode === 'issue_label' ? '签发 SN 并打开标签' : '登记过程码'}
                </Button>
            </form>}
            {job?.mode === 'confirm_label' && <div className="st-stack st-subpanel">
                <h3>打印 · 粘贴 · 回扫</h3>
                <Button disabled={!job.can_print || busy} onClick={() => previewUnit(job)}>打印整机标签</Button>
                {!job.can_print && <p className="mes-muted">请管理员配置带条码或二维码的整机标签模板。</p>}
                <Button variant="secondary" disabled={busy} onClick={focusScanner}>回扫整机 SN 确认</Button>
            </div>}
            {next?.kind === 'bind_final_sn' && <div className="st-subpanel st-stack">
                <h3>绑定最终 SN</h3>
                {next.pending_final_sn ? <>
                    <p className="mes-numeric">{next.pending_final_sn}</p><p>请贴标后回扫最终 SN 确认。</p>
                    <Button disabled={busy} onClick={focusScanner}>回扫最终 SN</Button>
                    <Button variant="secondary" disabled={busy || !job.mine} onClick={() => action('cancel_bind_final_sn')}>取消待确认 SN</Button>
                </> : <form className="st-stack" onSubmit={(event) => {
                    event.preventDefault();
                    const code = new FormData(event.currentTarget).get('code').trim();
                    if (code) action('bind_final_sn', { code });
                }}>
                    <label className="st-field">扫描最终 SN<input name="code" required autoComplete="off" maxLength={UNIT_IDENTIFIER_MAX_LENGTH} /></label>
                    <Button type="submit" disabled={busy || !job.mine}>{next.rescan ? '登记最终 SN' : '绑定最终 SN'}</Button>
                </form>}
            </div>}
        </div>}
    </Card>;
}
