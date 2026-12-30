// @vitest-environment jsdom
import React, { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import ShiftMonitor from '../../Pages/production/shift-monitor/Index.jsx';
import { apiCall } from '../http.js';

const screen = vi.hoisted(() => ({}));
vi.mock('@inertiajs/react', () => ({ usePage: () => ({ props: screen.props }), Head: () => null }));
vi.mock('../../layouts/AppLayout', () => ({ default: ({ children }) => children }));
vi.mock('../../components/PageTitle', () => ({ default: () => null }));
vi.mock('../../components/shift-monitor/AnalysisView', () => ({ default: () => null }));
vi.mock('../../components/shift-monitor/HourRow', () => ({ default: () => null }));
vi.mock('../../components/shift-monitor/StopPanel', () => ({ default: () => null }));
vi.mock('../../components/shift-monitor/TopStrip', () => ({
    default: (props) => { screen.strip = props; return props.snapshot.shift.label; },
}));
vi.mock('../echo', () => ({ echo: {
    private: () => ({
        listen: (_, changed) => { screen.changed = changed; },
        subscribed: (subscribed) => { screen.subscribed = subscribed; },
    }),
    leave: vi.fn(),
} }));

const snapshot = (label) => ({ shift: { label }, hours: [], summary: {}, events: [] });
const selection = (shiftId, date) => ({ workstationId: 4, shiftId, date });
const now = selection(2, '2027-01-01');
const advance = (ms) => act(async () => vi.advanceTimersByTimeAsync(ms));
let root;
let node;
let hidden;

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('React', React);
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true);
    hidden = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    vi.stubGlobal('fetch', vi.fn(async () => Response.json({ data: snapshot('新年白班'), selected: now })));
    screen.props = {
        basePath: '/admin/shift-monitor', selected: selection(1, '2026-12-31'),
        stations: [{ id: 4 }], snapshot: snapshot('跨年夜班'),
    };
    node = document.createElement('div');
    root = createRoot(node);
});

afterEach(async () => {
    await act(async () => root.unmount());
    window.history.replaceState(null, '', '/');
    document.head.replaceChildren();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

it('实时轮询、重新订阅与推送只提交工位，跨年后可固定历史、再回到当前', async () => {
    await act(async () => root.render(<ShiftMonitor />));
    await advance(30_000);
    expect(node.textContent).toContain('新年白班');
    await act(async () => screen.subscribed());
    screen.changed();
    screen.changed();
    await advance(400);
    const live = '/admin/shift-monitor/check?workstation=4';
    expect(fetch.mock.calls.map(([url]) => url)).toEqual([live, live, live]);
    const historical = selection(2, '2026-12-31');
    fetch.mockResolvedValueOnce(Response.json({ data: snapshot('历史白班'), selected: historical }));
    await act(async () => screen.strip.onShiftStep(-1));
    expect(fetch.mock.calls.at(-1)[0]).toBe(live + '&shift=2&date=2026-12-31');
    expect(node.textContent).toContain('历史白班');
    await act(async () => screen.subscribed());
    expect(fetch.mock.calls.at(-1)[0]).toBe(live + '&shift=2&date=2026-12-31');
    await act(async () => screen.strip.onJumpLive());
    await advance(30_000);
    expect(fetch.mock.calls.slice(-2).map(([url]) => url)).toEqual([live, live]);
});

it.each(['shift=1', 'date=2026-12-31'])('打开历史链接 %s 时固定班次，手动切换中止旧请求', async (query) => {
    screen.props.basePath = '/supervisor/shift-monitor';
    window.history.replaceState(null, '', screen.props.basePath + '?' + query);
    let finish;
    fetch.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
    await act(async () => root.render(<ShiftMonitor />));
    await advance(90_000);
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(fetch.mock.calls[0][0]).toBe('/supervisor/shift-monitor/check?workstation=4&shift=1&date=2026-12-31');
    await act(async () => screen.strip.onJumpLive());
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(true);
    await act(async () => finish(Response.json({ data: snapshot('过时回复') })));
    expect(node.textContent).toContain('新年白班');
});

it('隐藏中止、恢复补拉、服务错误退避，401 后推送和轮询都停止', async () => {
    fetch.mockImplementationOnce(() => new Promise(() => {}))
        .mockResolvedValueOnce(Response.json({}, { status: 503 }))
        .mockResolvedValueOnce(Response.json({}, { status: 401 }));
    await act(async () => root.render(<ShiftMonitor />));
    await advance(30_000);
    hidden.mockReturnValue(true);
    document.dispatchEvent(new Event('visibilitychange'));
    expect(fetch.mock.calls[0][1].signal.aborted).toBe(true);
    screen.changed();
    await advance(90_000);
    expect(fetch).toHaveBeenCalledTimes(1);
    hidden.mockReturnValue(false);
    await act(async () => document.dispatchEvent(new Event('visibilitychange')));
    screen.changed();
    await advance(59_999);
    expect(fetch).toHaveBeenCalledTimes(2);
    await advance(1);
    expect(node.textContent).toContain('登录已过期，请刷新重新登录');
    screen.changed();
    await advance(90_000);
    expect(fetch).toHaveBeenCalledTimes(3);
});

it('旧工位写入 419 仅重试一次并保留会话、操作编号与请求体', async () => {
    document.head.innerHTML = '<meta name="csrf-token">';
    const value = crypto.randomUUID();
    const session = crypto.randomUUID();
    fetch.mockResolvedValueOnce(Response.json({}, { status: 419 }))
        .mockResolvedValueOnce(Response.json({ csrf_token: value }))
        .mockResolvedValueOnce(Response.json({}, { status: 419 }));
    const endpoint = '/station-terminal/action';
    const response = await apiCall(endpoint, 'POST', { operation: crypto.randomUUID() }, { headers: { 'X-Station-Session': session } });
    expect(response.status).toBe(419);
    expect(fetch.mock.calls.map(([url]) => url)).toEqual([endpoint, '/station-terminal/csrf-token', endpoint]);
    expect(fetch.mock.calls[2][1].headers).toMatchObject({ 'X-CSRF-TOKEN': value, 'X-Station-Session': session });
    expect(fetch.mock.calls[2][1].body).toBe(fetch.mock.calls[0][1].body);
    expect(document.querySelector('meta').content).toBe(value);
});
