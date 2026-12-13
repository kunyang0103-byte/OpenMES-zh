import React from 'react';
import Badge from './ui/Badge.jsx';

export default function ErpOrderBadges({ order, compact = false }) {
    const jobs = order?.erp_job_nos ?? [];
    if (!order?.erp_project_no && !jobs.length) return compact ? '—' : null;

    return <div className="mes-button-row">
        {order.erp_project_no && <Badge>ERP 项目号 {order.erp_project_no}</Badge>}
        {(compact ? jobs.slice(0, 2) : jobs).map((job) => <Badge key={job} tone="info">ERP 任务号 {job}</Badge>)}
        {compact && jobs.length > 2 && <Badge>等 {jobs.length} 个</Badge>}
    </div>;
}
