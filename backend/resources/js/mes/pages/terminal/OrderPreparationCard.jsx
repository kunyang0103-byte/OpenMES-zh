import React from 'react';
import Button from '../../components/ui/Button.jsx';
import Card from '../../components/ui/Card.jsx';
import InlineAlert from '../../components/ui/InlineAlert.jsx';

export default function OrderPreparationCard({ pending, detail, busy, action, onBack }) {
    const { order_id, release, preparation, continuation_token } = pending;
    const order = detail?.order_id === order_id ? detail : null;
    return <Card className="st-stack" aria-label="贴码前工单准备">
        <div className="st-heading">
            <h2>贴码前工单准备</h2>
            <strong>设备 SN · {pending.serial || order?.serial}</strong>
        </div>
        <p>工单号 · {pending.order_no || order?.order_no || `工单编号 #${order_id}`}</p>
        <h3>第 {preparation.step_no} 工序 · {preparation.step_name}</h3>
        <strong>{preparation.name}</strong>
        <p className="whitespace-pre-wrap">{preparation.text}</p>
        {!preparation.station_allowed && <InlineAlert tone="warning" title="本站无法办理此项准备">
            请前往{preparation.required_station_names?.join('、') || '指定工位'}办理。
        </InlineAlert>}
        <div className="mes-button-row">
            {preparation.station_allowed && <Button disabled={busy} onClick={() => action('preparation', {
                order_id, release, preparation: preparation.id, continuation_token,
            })}>确认工单准备并继续贴码开工</Button>}
            <Button variant="secondary" disabled={busy} onClick={onBack}>返回扫码</Button>
        </div>
    </Card>;
}
