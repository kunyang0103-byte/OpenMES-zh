import React from 'react';
import { motion } from 'motion/react';
import { X } from 'lucide-react';

/**
 * Floating dark selection bar (Route Designer BOM view style).
 * Shown while `count` > 0; `children` are mes-buttons for the batch actions.
 * It springs in on selection and leaves at once, so cleared selections never
 * leave stale batch buttons reachable.
 */
export default function BatchBar({ count, label = '项', ariaLabel = '批量操作', onClear, children }) {
    return (
        <>
            {count > 0 && (
                <motion.div
                    key="batchbar"
                    className="ws-batchbar"
                    role="toolbar"
                    aria-label={ariaLabel}
                    initial={{ opacity: 0, y: 24, x: '-50%' }}
                    animate={{ opacity: 1, y: 0, x: '-50%' }}
                    transition={{ type: 'spring', damping: 28, stiffness: 380 }}
                >
                    <span className="sel-n" role="status">已选 {count} {label}</span>
                    {children}
                    {onClear && (
                        <button type="button" className="mes-button mes-button--ghost mes-icon-button" aria-label="清除选择" title="清除选择" onClick={onClear}>
                            <X size={16} aria-hidden="true" />
                        </button>
                    )}
                </motion.div>
            )}
        </>
    );
}
