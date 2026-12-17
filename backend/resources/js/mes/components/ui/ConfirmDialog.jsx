import React from 'react';
import { AnimatedModal } from '../MotionPrimitives.jsx';
import Button from './Button.jsx';

export default function ConfirmDialog({
    open, title, children, onCancel, onConfirm, confirmLabel = '确认', busy = false, destructive = false,
}) {
    return (
        <AnimatedModal open={open} title={title} role="alertdialog" busy={busy} onClose={onCancel}>
            {children}
            <div className="mes-dialog-actions">
                <Button variant="secondary" onClick={onCancel} disabled={busy}>取消</Button>
                <Button variant={destructive ? 'danger' : 'primary'} onClick={onConfirm} disabled={busy}>
                    {busy ? '处理中…' : confirmLabel}
                </Button>
            </div>
        </AnimatedModal>
    );
}
