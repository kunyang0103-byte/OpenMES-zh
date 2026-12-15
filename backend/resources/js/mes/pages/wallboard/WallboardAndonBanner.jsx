import React from 'react';
import { TriangleAlert } from 'lucide-react';
import { api, MES_API } from '../../lib/api.js';
import { usePolledResource } from '../../lib/realtime.js';

export default function WallboardAndonBanner({ refreshKey, paused = false, realtime, enabled = true }) {
    const { data, error } = usePolledResource(({ signal }) => api(`${MES_API}/andon/summary`, { signal }), {
        enabled, deps: [refreshKey], intervalMs: paused ? 0 : 15000, refreshOnVisible: !paused, realtime: paused ? undefined : realtime,
    });
    const { urgent_issues: urgent, active_downtimes: stops } = data?.data ?? {};
    if (!urgent && !stops) return null;
    return <div role="alert" className="flex flex-wrap items-center justify-center gap-4 rounded-lg bg-red-800 px-5 py-3 text-xl font-bold text-white tabular-nums">
        <TriangleAlert aria-hidden="true" />
        <span>安灯告警</span>
        {urgent > 0 && <span>未解决高危异常 {urgent} 起</span>}
        {stops > 0 && <span>进行中停线 {stops} 起</span>}
        {error && <span>数据更新失败</span>}
    </div>;
}
