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

// These shapes have a time window or a snapshot row limit on the server.
// Falling out of that window does not generate a delete event.
const rollingShapes = new Set([
    'oee_records_recent', 'serial_units', 'serial_units_recent', 'pallet_movements',
    'shipment_items', 'shipment_scans', 'data_imports', 'work_orders_all',
    'stock_documents', 'webhook_deliveries', 'issues_all',
]);
const WINDOW_REFRESH_MS = 6 * 60 * 60 * 1000;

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

    const refreshMs = options.refreshMs ?? (rollingShapes.has(name) ? WINDOW_REFRESH_MS : 0);
    const tombstoneLimit = options.tombstoneLimit ?? 2000;

    const collection = createCollection({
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
                let unauthorized = false;
                let idle = false;
                let controller = null;
                let nextRefresh = Infinity;

                const keys = new Set();
                const rowSeqs = new Map();
                const tombstones = new Map();
                let forgottenSeq = -1;
                let lastWatermarkSeq = -1;

                let generation = 0;
                let inFlight = false;
                let buffering = false;
                let pendingReload = false;
                let deltaBuffer = [];

                const rememberDelete = (key, seq) => {
                    rowSeqs.delete(key);
                    tombstones.delete(key);
                    tombstones.set(key, seq);
                    if (tombstones.size > tombstoneLimit) {
                        const oldest = tombstones.keys().next().value;
                        // Until a fresh snapshot covers this delete, an old
                        // delta or lagging snapshot must not resurrect it.
                        forgottenSeq = Math.max(forgottenSeq, tombstones.get(oldest));
                        tombstones.delete(oldest);
                    }
                };

                const applyDelta = (e) => {
                    if (!alive || !e?.row) return;
                    const key = getKey(e.row);
                    const hasSeq = isSeq(e.seq);
                    if (hasSeq) {
                        const prevSeq = rowSeqs.get(key) ?? tombstones.get(key) ?? -1;
                        if (e.seq <= Math.max(lastWatermarkSeq, prevSeq)) return;
                        if (!keys.has(key) && e.seq <= forgottenSeq) {
                            // It could also be a legitimate late insert. Ask
                            // the server to disambiguate on the next check.
                            snapshotFailed = true;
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

                    if (e.op === 'delete') {
                        if (hasSeq) rememberDelete(key, e.seq);
                        else rowSeqs.delete(key);
                    } else {
                        tombstones.delete(key);
                        if (hasSeq) rowSeqs.set(key, e.seq);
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
                    tombstones.clear();
                    forgottenSeq = -1;
                    lastWatermarkSeq = -1;
                };

                const applySnapshot = (rows, watermarkSeq) => {
                    const hasWatermark = isSeq(watermarkSeq);
                    if (hasWatermark && watermarkSeq < Math.max(lastWatermarkSeq, forgottenSeq)) {
                        return false;
                    }

                    const fresh = new Set();
                    begin();
                    for (const row of rows) {
                        const key = getKey(row);
                        fresh.add(key);
                        const currentRowSeq = rowSeqs.get(key) ?? tombstones.get(key) ?? -1;
                        if (hasWatermark && watermarkSeq < currentRowSeq) {
                            continue;
                        }
                        write({ type: keys.has(key) ? 'update' : 'insert', value: row });
                        keys.add(key);
                        tombstones.delete(key);
                        rowSeqs.delete(key);
                    }

                    for (const key of Array.from(keys)) {
                        if (!fresh.has(key)) {
                            const currentRowSeq = rowSeqs.get(key) ?? -1;
                            if (hasWatermark && watermarkSeq < currentRowSeq) {
                                continue;
                            }
                            write({ type: 'delete', key });
                            keys.delete(key);
                            rowSeqs.delete(key);
                        }
                    }
                    commit();

                    if (hasWatermark) {
                        lastWatermarkSeq = watermarkSeq;
                        forgottenSeq = -1;
                        for (const [key, seq] of tombstones) {
                            if (seq <= watermarkSeq) tombstones.delete(key);
                        }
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

                const load = async (replace = false) => {
                    if (!alive || idle || unauthorized) return;
                    if (inFlight && !replace) {
                        pendingReload = true;
                        return;
                    }

                    // Explicit invalidation supersedes an outstanding read.
                    // Keep its buffered deltas until the new snapshot settles.
                    controller?.abort();
                    controller = new AbortController();
                    const { signal } = controller;
                    pendingReload = false;
                    inFlight = true;
                    const gen = ++generation;
                    buffering = true;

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
                            credentials: 'same-origin', cache: 'no-store', signal,
                        });
                        if (signal.aborted) return;
                        if (res.status === 401 || res.status === 403) {
                            unauthorized = true;
                            release?.();
                            release = null;
                            deltaBuffer = [];
                            resetCollectionRows();
                        }
                        if (!res.ok) throw new Error(`snapshot ${name}: HTTP ${res.status}`);
                        const { rows, channel, watermarkSeq } = await res.json();
                        if (!alive || gen !== generation) return;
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
                        snapshotFailed = !snapshotApplied;
                        if (snapshotApplied && refreshMs > 0) nextRefresh = Date.now() + refreshMs;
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
                        if (gen === generation && alive) {
                            controller = null;
                            buffering = false;
                            inFlight = false;
                            markReady();
                            if (pendingReload && !inFlight) {
                                pendingReload = false;
                                load();
                            }
                        }
                    }
                };

                const invalidate = () => load(true);
                refreshRequests.addEventListener(name, invalidate);
                // TanStack evicts the row store via gcTime after the last
                // subscriber leaves. Abort the large transfer immediately,
                // even if GC is delayed waiting for browser idle time.
                const offSubscribers = collection.on('subscribers:change', ({ subscriberCount }) => {
                    if (subscriberCount === 0) {
                        idle = true;
                        generation++;
                        controller?.abort();
                        controller = null;
                        inFlight = buffering = pendingReload = false;
                        deltaBuffer = [];
                    } else if (idle) {
                        idle = false;
                        load();
                    }
                });
                if (activeChannel) {
                    subscribe(activeChannel);
                }
                load();

                // Connection alone doesn't imply private-channel authorization.
                // Check the subscription too, including channels shared before this mount.
                const fallback = () => {
                    if (!alive || idle || unauthorized || inFlight || globalThis.document?.hidden) return;
                    const pusher = connection?.connector?.pusher;
                    const live = pusher
                        ? pusher.connection?.state === 'connected' && pusher.channel?.('private-' + activeChannel)?.subscribed
                        : subscribed;
                    if (Date.now() >= nextRefresh || (fallbackMs > 0 && (!release || !live || snapshotFailed))) load();
                };
                let timer;
                if (fallbackMs > 0 || refreshMs > 0) {
                    const interval = Math.min(fallbackMs || Infinity, refreshMs || Infinity);
                    timer = setInterval(fallback, interval);
                    globalThis.document?.addEventListener('visibilitychange', fallback);
                }

                return () => {
                    alive = false;
                    offSubscribers();
                    controller?.abort();
                    controller = null;
                    keys.clear();
                    rowSeqs.clear();
                    tombstones.clear();
                    refreshRequests.removeEventListener(name, invalidate);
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
    return collection;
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
                    keys.clear();
                    pending = null;
                    api = null;
                };
            },
        },
    });

    collection.applyRows = applyRows;
    return collection;
}
