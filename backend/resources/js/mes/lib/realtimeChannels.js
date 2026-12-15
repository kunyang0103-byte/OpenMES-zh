export const MES_REALTIME_EVENT = '.mes.updated';
export const MES_REALTIME_TOPICS = Object.freeze([
    'wallboard', 'orders', 'quality', 'andon', 'maintenance', 'terminal',
]);

export function mesRealtimeChannel(user, topic) {
    if (!user?.id || user.is_after_sales || user.account_type === 'workstation'
        || !MES_REALTIME_TOPICS.includes(topic)) return null;

    const tenantKey = user.tenant_id == null ? 'g' : String(user.tenant_id);
    return { channel: `mes.tenant.${tenantKey}.${topic}`, event: MES_REALTIME_EVENT };
}

export function mesRealtime(user, topic, options = {}) {
    const descriptor = mesRealtimeChannel(user, topic);
    if (!descriptor) return undefined;

    const echo = options.echo ?? (typeof window !== 'undefined' ? window.Echo : undefined);
    if (user.realtime_enabled === false && !options.echo && !options.force) return undefined;

    // Avoid loading the real Echo client from usePolledResource in page tests.
    const testing = import.meta.env?.MODE === 'test' || Boolean(import.meta.env?.VITEST);
    if (testing && !echo && !options.force) return undefined;

    return echo ? { ...descriptor, echo } : descriptor;
}
