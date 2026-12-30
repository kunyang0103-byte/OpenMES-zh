import { useMemo } from 'react';
import { useLiveQuery } from '@tanstack/react-db';
import { realtimeCollection } from './realtimeCollection';

/**
 * Collections share Reverb. Set fallbackMs to tune the disconnected snapshot
 * interval (default 60 seconds), or to zero to opt out.
 *
 *   useLiveShape(name)   — live collection.
 *   useSyncedShape(name) — same; kept as a separate name for call-site intent.
 *
 * Both return { data, isLoading }, drop-in for each other.
 */
function useLiveCollection(name, { fallbackMs } = {}) {
    const collection = useMemo(() => realtimeCollection(name, undefined, { fallbackMs }), [name, fallbackMs]);
    const { data = [], isLoading, isIdle } = useLiveQuery({
        query: (q) => q.from({ r: collection }), startSync: false,
    }, [collection]);
    return { data, isLoading: isIdle || isLoading };
}

export function useLiveShape(name, options) {
    return useLiveCollection(name, options);
}

export function useSyncedShape(name, options) {
    return useLiveCollection(name, options);
}
