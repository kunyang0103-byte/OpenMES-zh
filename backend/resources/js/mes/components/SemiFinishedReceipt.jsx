import React from 'react';
import Badge from './ui/Badge.jsx';

export default function SemiFinishedReceipt({ receipt }) {
    const { material, lot, location, document } = receipt;
    return <div className="mes-button-row break-all">
        <Badge tone="ok">半成品已入库</Badge>
        <span>{[material?.code, material?.name].filter(Boolean).join(' · ')}</span>
        <span>批次 {lot?.lot_number}</span>
        <span>物料库位 {location?.code}</span>
        <strong>入库单 {document?.document_no}</strong>
    </div>;
}
