import { useEffect, useRef } from 'react';
import { LOGIN_EXPIRED, pollJson, useVisiblePoll } from '../lib/useVisiblePoll';
import ShapeChangeWatcher from './ShapeChangeWatcher';

/**
 * Cross-window live refresh for SERVER-PROP pages — the reusable form of the
 * schedule planner's sync.
 *
 *  - Mounts a `ShapeChangeWatcher` for INSTANT push over the shared Reverb
 *    WebSocket (no held-connection cost, so it's always on when enabled).
 *  - Also SHORT-POLLS `pollUrl` (an endpoint returning `{ last_updated }`) every
 *    `intervalMs` as a cross-window fallback and calls `onRefresh` on change.
 *
 * `onRefresh` should be idempotent and guarded by the caller (e.g. skip while
 * the user is mid-drag/save, then flush).
 *
 * Props:
 *   pollUrl   — JSON endpoint returning { last_updated } (fallback poll)
 *   shape     — collection to watch (default work_orders_all)
 *   intervalMs— poll cadence (default 10000)
 *   enabled   — gate the whole thing
 *   onRefresh — called when a change is detected
 */
export default function LiveRefresh({
    pollUrl,
    shape = 'work_orders_all',
    intervalMs = 10000,
    enabled = true,
    onRefresh,
    onExpired,
}) {
    const cbRef = useRef(onRefresh);
    cbRef.current = onRefresh;
    const lastUpdate = useRef(null);

    useEffect(() => { lastUpdate.current = null; }, [pollUrl]);
    const { expired } = useVisiblePoll(async (signal) => {
        const data = await pollJson(pollUrl, signal);
        if (!data.last_updated) return;
        const previous = lastUpdate.current;
        lastUpdate.current = data.last_updated;
        if (previous !== null && previous !== data.last_updated) await cbRef.current?.();
    }, intervalMs, { enabled: enabled && Boolean(pollUrl), resource: pollUrl });

    useEffect(() => {
        if (expired) onExpired?.();
    }, [expired, onExpired]);

    // Instant push over the shared Reverb socket — always on when enabled.
    if (!enabled) return null;
    if (expired) return <p role="alert" className="text-om-blocked">{LOGIN_EXPIRED}</p>;
    return <ShapeChangeWatcher shape={shape} onChange={() => { if (!document.hidden) cbRef.current?.(); }} />;
}
