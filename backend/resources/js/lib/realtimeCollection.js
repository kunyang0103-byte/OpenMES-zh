import { createCollection } from '@tanstack/react-db';
import { echo } from './echo';
import { createSharedChannels } from './sharedChannels';
import { appPath } from '../mes/lib/appPath.js';

// Collections for the same shape share one channel (see sharedChannels.js).
const channels = createSharedChannels(echo);

// Refresh active snapshots in place, keeping the table's filters and pagination.
const refreshRequests = new EventTarget();
export function refreshRealtimeCollection(name) {
    refreshRequests.dispatchEvent(new Event(name));
}

const isSeq = (v) => typeof v === 'number' && Number.isFinite(v);

/**
 * A read-only TanStack DB collection synced over Reverb using a monotonic
 * sequence / watermark protocol:
 *
 *   1. Subscribe and buffer live deltas BEFORE fetching the snapshot when the
 *      channel is known (via `options.channel`, cached shape->channel hint, or
 *      every reconnect after the first snapshot).
 *   2. Guard `load()` with `inFlight` (coalescing overlapping reconnects into
 *      a single follow-up reload) + `generation` counter (discarding responses
 *      from superseded or cleaned-up loads).
 *   3. Enforce `watermarkSeq` and per-row `rowSeq` monotonicity so a slow or
 *      stale snapshot never overwrites newer deltas or resurrects deleted rows.
 *   4. Replay buffered deltas with `seq > watermarkSeq` in ascending `seq` order
 *      once the snapshot is applied.
 *
 * Read-only: writes go through Laravel.
 */
export function realtimeCollection(name, getKey = (row) => row.id, options = {}) {
    const connection = options.echo === undefined ? echo : options.echo;
    const channelManager = options.channels ?? (connection && connection.options?.broadcaster !== 'null'
        ? (connection === echo ? channels : createSharedChannels(connection)) : null);
    const fetcher = options.fetch ?? fetch;
    const initialChannel = options.channel ?? channelManager?.channelFor?.(name) ?? null;
    const fallbackMs = options.fallbackMs ?? 60_000;

    return createCollection({
        id: name,
        getKey,
        gcTime: 1000,
        sync: {
            sync: ({ begin, write, commit, markReady }) => {
                let alive = true;
                let release = null;
                let activeChannel = initialChannel;
                let subscribed = false;
                let snapshotFailed = false;

                const keys = new Set();
                const rowSeqs = new Map();
                let lastWatermarkSeq = -1;

                let generation = 0;
                let inFlight = false;
                let buffering = false;
                let pendingReload = false;
                let deltaBuffer = [];

                const applyDelta = (e) => {
                    if (!alive || !e?.row) return;
                    const key = getKey(e.row);
                    const hasSeq = isSeq(e.seq);
                    if (hasSeq) {
                        const prevSeq = rowSeqs.get(key) ?? -1;
                        if (e.seq <= prevSeq) {
                            return;
                        }
                    }

                    begin();
                    if (e.op === 'delete') {
                        if (keys.has(key)) {
                            write({ type: 'delete', key });
                            keys.delete(key);
                        }
                    } else {
                        write({ type: keys.has(key) ? 'update' : 'insert', value: e.row });
                        keys.add(key);
                    }
                    commit();

                    if (hasSeq) {
                        rowSeqs.set(key, e.seq);
                    }
                };

                const onChanged = (e) => {
                    if (!alive || !e?.row) return;
                    if (buffering) {
                        deltaBuffer.push(e);
                        return;
                    }
                    applyDelta(e);
                };

                const subscribe = (ch) => {
                    if (!ch || !channelManager) return false;
                    if (release && activeChannel === ch) return false;
                    if (release && activeChannel !== ch) {
                        release();
                        release = null;
                    }
                    const alreadyHeld = channelManager.userCount(ch) > 0;
                    activeChannel = ch;
                    channelManager.rememberChannel?.(name, ch);
                    // Re-fetch once subscribed (and on every reconnect) so writes
                    // that landed before subscription aren't lost.
                    subscribed = false;
                    try {
                        release = channelManager.join(ch, '.changed', onChanged, () => {
                            subscribed = true;
                            if (alive) load();
                        });
                    } catch {
                        // A missing transport must not prevent applying the snapshot.
                        activeChannel = null;
                        return false;
                    }
                    return alreadyHeld;
                };

                const resetCollectionRows = () => {
                    if (keys.size > 0) {
                        begin();
                        for (const key of keys) {
                            write({ type: 'delete', key });
                        }
                        commit();
                        keys.clear();
                    }
                    rowSeqs.clear();
                    lastWatermarkSeq = -1;
                };

                const applySnapshot = (rows, watermarkSeq) => {
                    const hasWatermark = isSeq(watermarkSeq);
                    if (hasWatermark && watermarkSeq < lastWatermarkSeq) {
                        return false;
                    }

                    const fresh = new Set();
                    begin();
                    for (const row of rows) {
                        const key = getKey(row);
                        fresh.add(key);
                        const currentRowSeq = rowSeqs.get(key) ?? -1;
                        if (hasWatermark && watermarkSeq < currentRowSeq) {
                            continue;
                        }
                        write({ type: keys.has(key) ? 'update' : 'insert', value: row });
                        keys.add(key);
                        if (hasWatermark) {
                            rowSeqs.set(key, watermarkSeq);
                        }
                    }

                    for (const key of Array.from(keys)) {
                        if (!fresh.has(key)) {
                            const currentRowSeq = rowSeqs.get(key) ?? -1;
                            if (hasWatermark && watermarkSeq < currentRowSeq) {
                                continue;
                            }
                            write({ type: 'delete', key });
                            keys.delete(key);
                            if (hasWatermark) {
                                rowSeqs.set(key, watermarkSeq);
                            }
                        }
                    }
                    commit();

                    if (hasWatermark) {
                        lastWatermarkSeq = watermarkSeq;
                    }
                    return true;
                };

                const flushBuffer = (watermarkSeq) => {
                    const items = deltaBuffer;
                    deltaBuffer = [];
                    buffering = false;

                    if (items.length === 0) return;

                    const hasWatermark = isSeq(watermarkSeq);
                    const sorted = items
                        .map((delta, idx) => ({ delta, idx }))
                        .sort((a, b) => {
                            const aSeq = isSeq(a.delta.seq) ? a.delta.seq : null;
                            const bSeq = isSeq(b.delta.seq) ? b.delta.seq : null;
                            if (aSeq !== null && bSeq !== null && aSeq !== bSeq) {
                                return aSeq - bSeq;
                            }
                            return a.idx - b.idx;
                        });

                    for (const { delta } of sorted) {
                        if (hasWatermark && isSeq(delta.seq) && delta.seq <= watermarkSeq) {
                            continue;
                        }
                        applyDelta(delta);
                    }
                };

                const load = async () => {
                    if (!alive) return;
                    if (inFlight) {
                        pendingReload = true;
                        return;
                    }

                    inFlight = true;
                    const gen = ++generation;
                    buffering = true;
                    deltaBuffer = [];

                    // Subscribe before fetching whenever the channel is already
                    // known so concurrent deltas during the fetch are buffered.
                    if (!release && activeChannel) {
                        subscribe(activeChannel);
                    }

                    let appliedWatermark = lastWatermarkSeq >= 0 ? lastWatermarkSeq : null;

                    try {
                        // X-Requested-With keeps this background read out of
                        // the session's "previous URL": without it, a later
                        // back() redirect (language switch, a failed form)
                        // lands the browser on this JSON instead of the page.
                        const res = await fetcher(appPath(`/api/collections/${name}`), {
                            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin', cache: 'no-store',
                        });
                        if (!res.ok) throw new Error(`snapshot ${name}: HTTP ${res.status}`);
                        const { rows, channel, watermarkSeq } = await res.json();
                        if (!alive || gen !== generation) return;
                        snapshotFailed = false;

                        if (channel && activeChannel && channel !== activeChannel) {
                            resetCollectionRows();
                            deltaBuffer = [];
                            activeChannel = channel;
                            release?.();
                            release = null;
                            subscribe(channel);
                            pendingReload = true;
                            return;
                        }

                        if (!release && channel) {
                            const alreadyHeld = subscribe(channel);
                            if (alreadyHeld) {
                                pendingReload = true;
                            }
                        }

                        const snapshotApplied = applySnapshot(rows, watermarkSeq);
                        if (snapshotApplied && isSeq(watermarkSeq)) {
                            appliedWatermark = watermarkSeq;
                        }
                        flushBuffer(appliedWatermark);
                    } catch (e) {
                        if (alive && gen === generation) {
                            snapshotFailed = true;
                            flushBuffer(lastWatermarkSeq >= 0 ? lastWatermarkSeq : null);
                            // Leave whatever we have; don't hang the UI. Surface the
                            // reason so a failed snapshot (e.g. a 401 auth issue) is
                            // diagnosable instead of a silently empty list. #193
                            console.warn(`[live-sync] snapshot for "${name}" failed:`, e?.message ?? e);
                        }
                    } finally {
                        if (gen === generation) {
                            buffering = false;
                            inFlight = false;
                        }
                        if (alive) {
                            markReady();
                            if (pendingReload && !inFlight) {
                                pendingReload = false;
                                load();
                            }
                        }
                    }
                };

                refreshRequests.addEventListener(name, load);
                if (activeChannel) {
                    subscribe(activeChannel);
                }
                load();

                // Connection alone doesn't imply private-channel authorization.
                // Check the subscription too, including channels shared before this mount.
                const fallback = () => {
                    if (!alive || inFlight || globalThis.document?.hidden) return;
                    const pusher = connection?.connector?.pusher;
                    const live = pusher
                        ? pusher.connection?.state === 'connected' && pusher.channel?.('private-' + activeChannel)?.subscribed
                        : subscribed;
                    if (!release || !live || snapshotFailed) load();
                };
                let timer;
                if (fallbackMs > 0) {
                    timer = setInterval(fallback, fallbackMs);
                    globalThis.document?.addEventListener('visibilitychange', fallback);
                }

                return () => {
                    alive = false;
                    refreshRequests.removeEventListener(name, load);
                    clearInterval(timer);
                    globalThis.document?.removeEventListener('visibilitychange', fallback);
                    generation++;
                    inFlight = false;
                    buffering = false;
                    pendingReload = false;
                    deltaBuffer = [];
                    release?.();
                    release = null;
                };
            },
        },
    });
}

/**
 * A TanStack DB collection fed by rows the page already has — Inertia props
 * rather than a Reverb shape.
 *
 * `ResourceTable` renders every admin list, but its rows came exclusively from
 * a synced collection, so a list whose records aren't in `ShapeRegistry` (a BOM
 * belongs to one process template; nothing broadcasts it) had to fall back to a
 * bare `DataTable` and lost the list chrome with it — breadcrumbs, the toolbar's
 * create button, the action rail. This collection closes that gap: same live
 * query, same table, rows pushed in instead of pulled down.
 *
 * `applyRows` is the push side, called whenever the props change (an Inertia
 * visit after a create/edit/delete re-renders with a fresh array). It diffs
 * against the keys already held so an unchanged row isn't rewritten.
 */
export function staticCollection(id, getKey = (row) => row.id) {
    // Set by `sync` once TanStack subscribes. Rows handed over before that
    // (the first render happens before the effect) wait here.
    let api = null;
    let pending = null;
    const keys = new Set();

    const applyRows = (rows) => {
        if (!api) {
            pending = rows;
            return;
        }
        const { begin, write, commit } = api;
        const fresh = new Set();
        begin();
        for (const row of rows) {
            const key = getKey(row);
            write({ type: keys.has(key) ? 'update' : 'insert', value: row });
            fresh.add(key);
        }
        for (const key of keys) {
            if (!fresh.has(key)) write({ type: 'delete', key });
        }
        commit();
        keys.clear();
        for (const k of fresh) keys.add(k);
    };

    const collection = createCollection({
        id,
        getKey,
        gcTime: 1000,
        sync: {
            sync: ({ begin, write, commit, markReady }) => {
                api = { begin, write, commit };
                if (pending) {
                    applyRows(pending);
                    pending = null;
                }
                markReady();
                return () => {
                    api = null;
                };
            },
        },
    });

    collection.applyRows = applyRows;
    return collection;
}
