import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { realtimeCollection, refreshRealtimeCollection } from '../realtimeCollection.js';

vi.mock('../echo', () => ({ echo: null }));
const snapshot = (watermarkSeq, ...ids) => ({
    ok: true, json: async () => ({ watermarkSeq, rows: ids.map((id) => ({ id })) }),
});

beforeEach(() => vi.useFakeTimers());
afterEach(() => vi.useRealTimers());

it('删除墓碑溢出后防止旧推送和旧快照复活数据，按水位清理，定时重取滚动窗口', async () => {
    let emit;
    const channels = {
        userCount: () => 0,
        join: (_, __, onChange) => { emit = onChange; return vi.fn(); },
    };
    const fetch = vi.fn().mockResolvedValueOnce(snapshot(5, 1, 2, 3))
        .mockResolvedValueOnce(snapshot(6, 1, 2, 3))
        .mockResolvedValueOnce(snapshot(12, 4));
    const name = 'oee_records_recent';
    const collection = realtimeCollection(name, undefined, { fetch, channels, channel: 'oee', tombstoneLimit: 1, fallbackMs: 0 });
    const subscription = collection.subscribeChanges(() => {});
    try {
        await collection.stateWhenReady();
        emit({ seq: 8, op: 'delete', row: { id: 1 } });
        emit({ seq: 9, op: 'delete', row: { id: 2 } });
        emit({ seq: 7, op: 'upsert', row: { id: 1 } });
        expect(collection.get(1)).toBeUndefined();
        refreshRealtimeCollection(name);
        await vi.advanceTimersByTimeAsync(0);
        expect(collection.toArray.map((row) => row.id)).toEqual([3]);
        await vi.advanceTimersByTimeAsync(6 * 60 * 60_000);
        expect(fetch).toHaveBeenCalledTimes(3);
        expect(collection.toArray.map((row) => row.id)).toEqual([4]);
        emit({ seq: 11, op: 'upsert', row: { id: 2 } });
        expect(collection.get(2)).toBeUndefined();
        emit({ seq: 13, op: 'upsert', row: { id: 2 } });
        expect(collection.get(2)).toMatchObject({ id: 2 });
    } finally {
        subscription.unsubscribe();
        await collection.cleanup();
    }
});

it('显式刷新中止大快照，保留期间推送；最后一个订阅者退出后才中止并驱逐', async () => {
    const name = 'material_lots';
    let emit;
    const leave = vi.fn();
    const channels = {
        userCount: () => 0,
        join: (_, __, onChange) => { emit = onChange; return leave; },
    };
    const fetch = vi.fn(() => new Promise(() => {}))
        .mockImplementationOnce(() => new Promise(() => {}))
        .mockResolvedValueOnce(snapshot(4, 1));
    const collection = realtimeCollection(name, undefined, { fetch, channels, channel: 'lots' });
    const first = collection.subscribeChanges(() => {});
    const second = collection.subscribeChanges(() => {});
    emit({ seq: 5, op: 'upsert', row: { id: 2 } });
    refreshRealtimeCollection(name);
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(true);
    await collection.stateWhenReady();
    expect(collection.get(2)).toMatchObject({ id: 2 });
    refreshRealtimeCollection(name);
    const pending = fetch.mock.calls[2][1].signal;
    first.unsubscribe();
    expect(pending.aborted).toBe(false);
    second.unsubscribe();
    expect(pending.aborted).toBe(true);
    await vi.advanceTimersByTimeAsync(3000);
    expect(leave).toHaveBeenCalledOnce();
    expect(collection.toArray).toEqual([]);
    refreshRealtimeCollection(name);
    expect(fetch).toHaveBeenCalledTimes(3);
});
