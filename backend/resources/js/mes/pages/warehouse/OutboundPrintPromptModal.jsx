import React, { useRef, useState } from 'react';
import { Printer } from 'lucide-react';
import { AnimatedModal } from '../../components/MotionPrimitives.jsx';
import Button from '../../components/ui/Button.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';
import { MES_API } from '../../lib/api.js';

export default function OutboundPrintPromptModal({ voucher, onClose }) {
    const ids = voucher.last_issued_transfer_ids ?? [];
    const [currentOnly, setCurrentOnly] = useState(ids.length > 0);
    const [loaded, setLoaded] = useState(null);
    const [failed, setFailed] = useState(false);
    const frame = useRef(null);
    const query = currentOnly ? `transfer_ids=${ids.join(',')}&` : '';
    const url = `${MES_API}/warehouse/vouchers/${voucher.id}/outbound-pdf?${query}disposition=`;
    const rows = (voucher.execution_transfers ?? []).filter((row) => !currentOnly || ids.includes(row.id));

    function print() {
        try {
            frame.current.contentWindow.print();
        } catch {
            setFailed(true);
        }
    }

    return <AnimatedModal open size="lg" title="出库单打印引导" onClose={onClose}>
        <div className="mes-form">
            {voucher.last_issued_transfer_ids?.length === 0 && <InlineAlert tone="warning">
                这张凭据已发料，本次没有新增出库记录。下方预览为整张发料单。
            </InlineAlert>}
            <div>
                <strong>{voucher.voucher_no}</strong> · 工单 {voucher.work_order?.order_no ?? '—'}
                <p className="mes-muted">{currentOnly ? '本次出库' : '整张发料单'}共 {currentOnly ? ids.length : rows.length} 笔
                    {rows.length > 0 && ` · ${rows.slice(0, 3).map((row) => `${row.lot} × ${Number(row.quantity)}`).join('、')}${rows.length > 3 ? ' 等' : ''}`}
                </p>
            </div>
            {ids.length > 0 && <div className="mes-button-row" role="group" aria-label="打印范围">
                {[true, false].map((only) => <Button key={String(only)} aria-pressed={currentOnly === only}
                    variant={currentOnly === only ? 'primary' : 'secondary'} onClick={() => {
                        if (only === currentOnly) return;
                        setLoaded(null);
                        setFailed(false);
                        setCurrentOnly(only);
                    }}>{only ? '仅本次出库' : '整张发料单'}</Button>)}
            </div>}
            <iframe ref={frame} key={url} title="出库单 PDF 预览" src={url + 'inline'}
                style={{ width: '100%', height: 'min(42vh, 26rem)', border: '1px solid var(--rd-line)' }}
                onLoad={() => setLoaded(url)} onError={() => setFailed(true)} />
            {failed && <InlineAlert tone="warning">当前浏览器无法直接打印，请在新窗口预览或下载 PDF 后打印。</InlineAlert>}
            <div className="mes-button-row">
                <Button disabled={loaded !== url || failed} onClick={print} title={loaded !== url ? '正在载入出库单' : undefined}>
                    <Printer size={16} aria-hidden="true" />立即打印出库单
                </Button>
                <a className="mes-button mes-button--secondary" href={url + 'inline'} target="_blank" rel="noopener noreferrer">新窗口预览</a>
                <a className="mes-button mes-button--secondary" href={url + 'attachment'} download>下载出库单 PDF</a>
                <Button variant="ghost" onClick={onClose}>稍后打印</Button>
            </div>
        </div>
    </AnimatedModal>;
}
