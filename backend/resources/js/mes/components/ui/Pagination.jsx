import React from 'react';
import Button from './Button.jsx';

export default function Pagination({ meta, onChange }) {
    if (!meta || meta.last_page < 2) return null;
    return <nav aria-label="记录分页" className="flex flex-wrap items-center justify-end gap-2 tabular-nums">
        <span className="mes-muted">第 {meta.page} / {meta.last_page} 页 · 共 {meta.total} 条</span>
        <Button variant="secondary" disabled={meta.page <= 1} title={meta.page <= 1 ? '已是第一页' : undefined}
            onClick={() => onChange(meta.page - 1)}>上一页</Button>
        <Button variant="secondary" disabled={meta.page >= meta.last_page} title={meta.page >= meta.last_page ? '已是最后一页' : undefined}
            onClick={() => onChange(meta.page + 1)}>下一页</Button>
    </nav>;
}
