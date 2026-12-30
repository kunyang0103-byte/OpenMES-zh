// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { useLabelQueue } from '../pages/terminal/LabelPrintQueueDrawer.jsx';
import { useCountdown } from '../pages/terminal/TerminalUI.jsx';
import { useEngineeringData } from '../pages/engineering/MaterialsDrawer.jsx';
import useStationDesk from '../pages/terminal/useStationDesk.js';
import { usePolledResource } from '../lib/realtime.js';
import { api } from '../lib/api.js';
import { getServerNow, syncServerClock } from '../lib/serverClock.js';
import { fmtWeek, monthStartAt } from '../../Pages/admin/schedule/calendar.js';
import { setTimezone } from '../../lib/i18n.js';
import { usePlantDate } from '../../lib/usePlantDate.js';

let root;
let node;
let result;

function Hook({ read }) {
    result = read();
    return null;
}
const render = (read) => act(async () => root.render(<Hook read={read} />));
const advance = (ms) => act(async () => vi.advanceTimersByTimeAsync(ms));

beforeEach(() => {
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-31T15:59:59Z'));
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    node = document.createElement('div');
    root = createRoot(node);
});
afterEach(async () => {
    await act(async () => root.unmount());
    syncServerClock(new Response(null, { headers: { Date: new Date().toUTCString() } }));
    setTimezone();
    localStorage.clear();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
});

it('跨年 ISO 周、31 号跨月与工厂零点不会跳日或漏月', async () => {
    expect(fmtWeek('2027-01-01')).toBe('2026-W53');
    expect(fmtWeek('2027-01-04', -1)).toBe('2026-W53');
    expect(fmtWeek('2026-12-28', 1)).toBe('2027-W01');
    expect(fmtWeek('2024-12-30')).toBe('2025-W01');
    expect(monthStartAt('2027-01-31', 1)).toBe('2027-02-01');
    expect(monthStartAt('2028-03-31', -1)).toBe('2028-02-01');
    expect(monthStartAt('2026-12-31', 1)).toBe('2027-01-01');
    setTimezone('Asia/Shanghai');
    await render(usePlantDate);
    expect(result).toBe('2026-12-31');
    await advance(1000);
    expect(result).toBe('2027-01-01');
});

it.each([60, -90])('设备偏差 %i 分钟，按 HTTP Date 校准倒计时，到零释放定时器', async (minutes) => {
    const serverTime = Date.now() + minutes * 60_000;
    syncServerClock(new Response(null, { headers: { Date: 'invalid' } }));
    expect(getServerNow()).toBe(Date.now());
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(Response.json({}, {
        headers: { Date: new Date(serverTime).toUTCString() },
    })));
    await api('/api/mes/v1/me');
    expect(getServerNow()).toBe(serverTime);
    const baseline = vi.getTimerCount();
    const expiry = new Date(serverTime + 2000).toISOString();
    await render(() => useCountdown(expiry));
    expect(result).toBe(2);
    await advance(2000);
    expect(result).toBe(0);
    expect(vi.getTimerCount()).toBe(baseline);
});

it('标签队列保留待打项，清理同班过期历史、清理标记和上班次历史', async () => {
    const key = 'mes:station-labels:1';
    const owner = '1:2';
    const old = Date.now() - 86_400_000;
    localStorage.setItem(key, JSON.stringify({
        a: { id: 'a', status: 'queued', queuedAt: old },
        b: { id: 'b', status: 'printed', printedAt: old, owner },
        c: { cleared: true, clearedAt: old, owner },
        d: { id: 'd', status: 'printed', printedAt: Date.now(), owner },
    }));
    const sessionId = crypto.randomUUID();
    await render(() => useLabelQueue(1, owner, sessionId));
    expect(result.jobs.map(({ id }) => id)).toEqual(['a', 'd']);
    expect(Object.keys(JSON.parse(localStorage.getItem(key)))).toEqual(['a', 'd']);
    await act(async () => result.clearPrinted());
    await act(async () => result.add([{ id: 'd', status: 'queued' }]));
    expect(result.jobs.map(({ id }) => id)).toEqual(['a']);
    await act(async () => result.add([{ id: 'e', status: 'printed' }]));
    expect(localStorage.getItem(key)).not.toContain(sessionId);
    await advance(86_400_000);
    expect(Object.keys(JSON.parse(localStorage.getItem(key)))).toEqual(['a']);
    await act(async () => result.add([{ id: 'f', status: 'printed' }]));
    await render(() => useLabelQueue(1, '1:3', sessionId));
    expect(result.jobs.map(({ id }) => id)).toEqual(['a']);
    await act(async () => result.add([{ id: 'g', status: 'printed' }]));
    await render(() => useLabelQueue(1, '1:3', 'changed'));
    expect(result.jobs.map(({ id }) => id)).toEqual(['a']);
    await render(() => useLabelQueue(2));
    expect(result.jobs).toEqual([]);
    expect(Object.keys(JSON.parse(localStorage.getItem(key)))).toEqual(['a']);
});

it('标签硬上限 200，超配额时优先裁掉已处理记录并重试，保留内存中的待打任务', async () => {
    await render(() => useLabelQueue(1));
    const setItem = Storage.prototype.setItem;
    const save = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(function (key, value) {
        if (Object.keys(JSON.parse(value)).length > 100) throw new DOMException('空间不足', 'QuotaExceededError');
        return setItem.call(this, key, value);
    });
    const jobs = Array.from({ length: 210 }, (_, i) => ({ id: 'job-' + i, status: i < 90 ? 'queued' : 'printed' }));
    await act(async () => result.add(jobs));
    expect(result.jobs).toHaveLength(200);
    expect(result.jobs.filter((job) => job.status === 'queued')).toHaveLength(90);
    expect(save).toHaveBeenCalledTimes(2);
    const saved = Object.values(JSON.parse(localStorage.getItem('mes:station-labels:1')));
    expect(saved).toHaveLength(100);
    expect(saved.filter((job) => job.status === 'queued')).toHaveLength(90);
    expect(result.storageLimited).toBe(true);
    await act(async () => result.add(Array.from({ length: 250 }, (_, i) => ({ id: 'pending-' + i, status: 'queued' }))));
    expect(result.jobs).toHaveLength(200);
    expect(result.jobs.some((job) => job.id === 'pending-249')).toBe(true);
});

it('工程列表限制 25 页，切换路径中止尚未结束的请求', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => Response.json({ data: [{ id: 1 }], meta: { last_page: 10000 } })));
    await render(() => useEngineeringData('/materials', { list: true }));
    expect(result.truncated).toBe(true);
    expect(result.data).toHaveLength(25);
    expect(fetch).toHaveBeenCalledTimes(25);
    fetch.mockImplementationOnce(() => new Promise(() => {}));
    await render(() => useEngineeringData('/products', { list: true }));
    const signal = fetch.mock.calls.at(-1)[1].signal;
    await render(() => useEngineeringData(null, { list: true }));
    expect(signal.aborted).toBe(true);
    expect(result.data).toBeNull();
});

it.each(['resource', 'station'])('%s 网络和服务异常退避到 60 秒，权限拒绝后仅允许手动恢复', async (kind) => {
    const read = vi.fn().mockRejectedValueOnce(new TypeError('断网'))
        .mockImplementation(async () => { throw Object.assign(new Error('不可用'), { status: 503 }); });
    vi.stubGlobal('fetch', vi.fn(async () => {
        try { await read(); return Response.json({ station: { id: 1 } }); }
        catch (error) {
            if (!error.status) throw error;
            return Response.json({}, { status: error.status });
        }
    }));
    if (kind === 'station') await render(() => useStationDesk({ gateOnly: true }));
    else await render(() => usePolledResource(read, { intervalMs: 5000 }));
    expect(read).toHaveBeenCalledOnce();
    for (const [index, delay] of [10000, 20000, 40000, 60000].entries()) {
        await advance(delay - 1);
        expect(read).toHaveBeenCalledTimes(index + 1);
        await advance(1);
        expect(read).toHaveBeenCalledTimes(index + 2);
    }
    read.mockRejectedValueOnce(Object.assign(new Error('登录失效'), { status: kind === 'station' ? 401 : 403 }));
    await advance(60000);
    expect(read).toHaveBeenCalledTimes(6);
    await advance(180000);
    expect(read).toHaveBeenCalledTimes(6);
    read.mockResolvedValueOnce({});
    await act(async () => result.refresh());
    expect(read).toHaveBeenCalledTimes(7);
    expect(result.error).toBeNull();
});
