import React, { useMemo } from 'react';
import QRCode from 'qrcode';

export default function QrCodeSvg({ value, size = 176, label = '手机上传二维码' }) {
    const qr = useMemo(() => {
        if (!value) return null;
        try {
            const { modules } = QRCode.create(value, { errorCorrectionLevel: 'M' });
            const segments = [];
            for (let row = 0; row < modules.size; row++) {
                for (let column = 0; column < modules.size; column++) {
                    if (modules.get(row, column)) segments.push(`M${column + 4} ${row + 4}h1v1h-1z`);
                }
            }
            return { viewBox: modules.size + 8, path: segments.join('') };
        } catch {
            return null;
        }
    }, [value]);

    if (!qr) return <span role="status">二维码不可用</span>;
    return (
        <svg role="img" aria-label={label} width={size} height={size} viewBox={`0 0 ${qr.viewBox} ${qr.viewBox}`} shapeRendering="crispEdges">
            <rect width="100%" height="100%" fill="#fff" />
            <path d={qr.path} fill="#0F2740" />
        </svg>
    );
}
