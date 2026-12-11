import { describe, expect, it, vi } from 'vitest';

vi.mock('./echo', () => ({
    echo: {
        private: vi.fn(),
        leave: vi.fn(),
    },
}));

import { createSharedChannels } from './sharedChannels';
import { realtimeCollection, staticCollection } from './realtimeCollection';

function fakeEcho() {
    const channels = new Map();
    const echo = {
        private: (name) => {
            if (!channels.has(name)) {
                const handlers = new Map();
                const bind = (event, cb) => {
                    if (!handlers.has(event)) handlers.set(event, new Set());
                    handlers.get(event).add(cb);
                };
                const unbind = (event, cb) => handlers.get(event)?.delete(cb);
                channels.set(name, {
                    subscribed: true,
                    listen: (event, cb) => bind(event, cb),
                    stopListening: (event, cb) => unbind(event, cb),
                    on: (event, cb) => bind(event, cb),
                    subscription: { unbind },
                    emit: (event, payload) => handlers.get(event)?.forEach((cb) => cb(payload)),
                    count: (event) => handlers.get(event)?.size ?? 0,
                });
            }
            return channels.get(name);
        },
        leave: vi.fn((name) => {
            channels.delete(name);
        }),
    };
    return { echo, channels };
}

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

const jsonResponse = (body, ok = true, status = 200) => ({
    ok,
    status,
    json: async () => body,
});

const flushMicrotasks = async () => {
    for (let i = 0; i < 6; i++) {
        await Promise.resolve();
    }
};

describe('realtimeCollection watermark sync protocol', () => {
    it('subscribes before snapshot fetch when channel is known and replays buffered deltas with seq > watermarkSeq', async () => {
        const { echo, channels } = fakeEcho();
        const shared = createSharedChannels(echo);
        const snap1 = deferred();
        const fetchMock = vi.fn().mockImplementation(() => snap1.promise);

        const col = realtimeCollection('work_orders', (r) => r.id, {
            channel: 'col.g.work_orders',
            channels: shared,
            fetch: fetchMock,
        });

        const sub = col.subscribeChanges(() => {});

        // Channel must already be subscribed BEFORE the slow snapshot finishes.
        expect(channels.has('col.g.work_orders')).toBe(true);
        const ch = channels.get('col.g.work_orders');
        expect(ch.count('.changed')).toBe(1);

        // Emit deltas while the snapshot is still in flight:
        // seq 9 (older than snapshot 10) -> should be ignored
        // seq 12 and 11 (out of order arrival, newer than 10) -> should replay 11 then 12
        // seq 13 -> deletes id=2 before snapshot even completes
        ch.emit('.changed', { op: 'upsert', row: { id: 1, name: 'Stale-9' }, seq: 9 });
        ch.emit('.changed', { op: 'upsert', row: { id: 1, name: 'Final-12' }, seq: 12 });
        ch.emit('.changed', { op: 'upsert', row: { id: 1, name: 'Mid-11' }, seq: 11 });
        ch.emit('.changed', { op: 'delete', row: { id: 2 }, seq: 13 });
        ch.emit('.changed', { op: 'upsert', row: { id: 3, name: 'Inserted-14' }, seq: 14 });

        snap1.resolve(
            jsonResponse({
                channel: 'col.g.work_orders',
                watermarkSeq: 10,
                rows: [
                    { id: 1, name: 'Snapshot-10' },
                    { id: 2, name: 'Snapshot-ToDelete' },
                ],
            }),
        );

        await col.stateWhenReady();
        await flushMicrotasks();

        expect(col.get(1)).toMatchObject({ id: 1, name: 'Final-12' });
        expect(col.get(2)).toBeUndefined();
        expect(col.get(3)).toMatchObject({ id: 3, name: 'Inserted-14' });

        sub.unsubscribe();
    });

    it('guards load() with inFlight coalescing and ignores stale snapshots via watermarkSeq and rowSeq', async () => {
        const { echo, channels } = fakeEcho();
        const shared = createSharedChannels(echo);
        const snap1 = deferred();
        const snap2 = deferred();
        const snap3 = deferred();

        const fetchMock = vi
            .fn()
            .mockImplementationOnce(() => snap1.promise)
            .mockImplementationOnce(() => snap2.promise)
            .mockImplementationOnce(() => snap3.promise);

        const col = realtimeCollection('issues_open', (r) => r.id, {
            channel: 'col.g.issues_open',
            channels: shared,
            fetch: fetchMock,
        });
        const sub = col.subscribeChanges(() => {});
        const ch = channels.get('col.g.issues_open');

        // Reconnect fires twice while load #1 is still inFlight -> coalesced into ONE follow-up load!
        expect(fetchMock).toHaveBeenCalledTimes(1);
        ch.emit('pusher:subscription_succeeded');
        ch.emit('pusher:subscription_succeeded');
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Snapshot #1 resolves at watermarkSeq=5.
        snap1.resolve(
            jsonResponse({
                channel: 'col.g.issues_open',
                watermarkSeq: 5,
                rows: [
                    { id: 1, title: 'v5' },
                    { id: 2, title: 'will-be-deleted' },
                ],
            }),
        );

        await flushMicrotasks();
        await col.stateWhenReady();

        // Coalesced load #2 is now in flight; emit seq=10, 11, 12 while #2 is slow,
        // and simulate a stale/lagged snapshot #2 with watermarkSeq=8 (higher than 5,
        // lower than rowSeq 10/11/12).
        expect(fetchMock).toHaveBeenCalledTimes(2);
        ch.emit('.changed', { op: 'upsert', row: { id: 1, title: 'v10' }, seq: 10 });
        ch.emit('.changed', { op: 'delete', row: { id: 2 }, seq: 11 });
        ch.emit('.changed', { op: 'upsert', row: { id: 9, title: 'new-12' }, seq: 12 });

        snap2.resolve(
            jsonResponse({
                channel: 'col.g.issues_open',
                watermarkSeq: 8,
                rows: [
                    { id: 1, title: 'stale-v8' },
                    { id: 2, title: 'zombie-v8' },
                ],
            }),
        );
        await flushMicrotasks();

        expect(col.get(1)).toMatchObject({ id: 1, title: 'v10' });
        expect(col.get(2)).toBeUndefined();
        expect(col.get(9)).toMatchObject({ id: 9, title: 'new-12' });

        // Out-of-order older delta seq=9 must be ignored by per-row rowSeq monotonicity.
        ch.emit('.changed', { op: 'upsert', row: { id: 1, title: 'old-9' }, seq: 9 });
        expect(col.get(1)).toMatchObject({ id: 1, title: 'v10' });

        // Stale snapshot #3 with watermarkSeq < lastWatermarkSeq (7 < 8) must be rejected
        // and not delete row 9 or overwrite row 1.
        ch.emit('pusher:subscription_succeeded');
        await flushMicrotasks();
        expect(fetchMock).toHaveBeenCalledTimes(3);

        snap3.resolve(
            jsonResponse({
                channel: 'col.g.issues_open',
                watermarkSeq: 7,
                rows: [{ id: 1, title: 'ancient-v7' }],
            }),
        );
        await flushMicrotasks();

        expect(col.get(1)).toMatchObject({ id: 1, title: 'v10' });
        expect(col.get(9)).toMatchObject({ id: 9, title: 'new-12' });

        sub.unsubscribe();
    });

    it('converges across initial subscribe, missed offline deltas, and reconnect', async () => {
        const { echo, channels } = fakeEcho();
        const shared = createSharedChannels(echo);
        const snap1 = deferred();
        const snap2 = deferred();

        const fetchMock = vi
            .fn()
            .mockImplementationOnce(() => snap1.promise)
            .mockImplementationOnce(() => snap2.promise);

        // Cold start without pre-known channel: learns channel from snap1, subscribes,
        // then subscription_succeeded triggers snap2 to cover any missed gap.
        const col = realtimeCollection('pallets', (r) => r.id, {
            channels: shared,
            fetch: fetchMock,
        });
        const sub = col.subscribeChanges(() => {});

        snap1.resolve(
            jsonResponse({
                channel: 'col.42.pallets',
                watermarkSeq: 20,
                rows: [{ id: 1, qty: 5 }],
            }),
        );
        await col.stateWhenReady();
        await flushMicrotasks();

        expect(col.get(1)).toMatchObject({ id: 1, qty: 5 });
        const ch = channels.get('col.42.pallets');
        expect(ch).toBeDefined();

        // Simulate offline gap where seq 21 & 22 happened on server without client seeing them,
        // then client reconnects (pusher:subscription_succeeded) while seq 24 arrives live.
        ch.emit('pusher:subscription_succeeded');
        await flushMicrotasks();
        expect(fetchMock).toHaveBeenCalledTimes(2);

        ch.emit('.changed', { op: 'upsert', row: { id: 1, qty: 99 }, seq: 24 });

        snap2.resolve(
            jsonResponse({
                channel: 'col.42.pallets',
                watermarkSeq: 22,
                rows: [
                    { id: 1, qty: 10 },
                    { id: 2, qty: 20 },
                ],
            }),
        );
        await flushMicrotasks();

        expect(col.get(1)).toMatchObject({ id: 1, qty: 99 });
        expect(col.get(2)).toMatchObject({ id: 2, qty: 20 });

        // Cleanup increments generation and leaves channel.
        sub.unsubscribe();
        await col.cleanup();
        expect(echo.leave).toHaveBeenCalledWith('col.42.pallets');
    });

    it('pre-subscribes subsequent mounts using remembered channel hints and flushes buffered deltas if snapshot fails', async () => {
        const { echo, channels } = fakeEcho();
        const shared = createSharedChannels(echo);
        shared.rememberChannel('materials', 'col.7.materials');

        const snap1 = deferred();
        const fetchMock = vi.fn().mockImplementation(() => snap1.promise);
        const warnSpy = vi.spyOn(console, 'warn').mockImplementation(() => {});

        const col = realtimeCollection('materials', (r) => r.id, {
            channels: shared,
            fetch: fetchMock,
        });
        const sub = col.subscribeChanges(() => {});

        const ch = channels.get('col.7.materials');
        expect(ch).toBeDefined();
        ch.emit('.changed', { op: 'upsert', row: { id: 5, code: 'MAT-5' }, seq: 15 });

        snap1.resolve(jsonResponse({}, false, 503));
        await col.stateWhenReady();
        await flushMicrotasks();

        // Buffered live delta still survives a failed reconnect snapshot fetch.
        expect(col.get(5)).toMatchObject({ id: 5, code: 'MAT-5' });
        warnSpy.mockRestore();
        sub.unsubscribe();
    });

    it('discards in-flight snapshot response if cleaned up before fetch resolves (generation guard)', async () => {
        const { echo } = fakeEcho();
        const shared = createSharedChannels(echo);
        const snap1 = deferred();
        const fetchMock = vi.fn().mockImplementation(() => snap1.promise);

        const col = realtimeCollection('lines_all', (r) => r.id, {
            channel: 'col.g.lines_all',
            channels: shared,
            fetch: fetchMock,
        });
        const sub = col.subscribeChanges(() => {});
        sub.unsubscribe();
        await col.cleanup();

        snap1.resolve(
            jsonResponse({
                channel: 'col.g.lines_all',
                watermarkSeq: 1,
                rows: [{ id: 1, name: 'ShouldNotApply' }],
            }),
        );
        await flushMicrotasks();

        expect(col.toArray).toEqual([]);
    });

    it('keeps staticCollection diffing API compatible', async () => {
        const col = staticCollection('page:boms', (r) => r.id);
        col.applyRows([{ id: 1, name: 'A' }, { id: 2, name: 'B' }]);
        const sub = col.subscribeChanges(() => {});
        await col.stateWhenReady();

        expect(col.get(1)).toMatchObject({ id: 1, name: 'A' });
        expect(col.get(2)).toMatchObject({ id: 2, name: 'B' });

        col.applyRows([{ id: 1, name: 'A2' }, { id: 3, name: 'C' }]);
        expect(col.get(1)).toMatchObject({ id: 1, name: 'A2' });
        expect(col.get(2)).toBeUndefined();
        expect(col.get(3)).toMatchObject({ id: 3, name: 'C' });

        sub.unsubscribe();
    });
});
