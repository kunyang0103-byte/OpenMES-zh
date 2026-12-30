// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api, SESSION_EXPIRED, setApiSession } from '../lib/api.js';
import { prepareTabletPhoto } from '../components/inspection/photoUpload.js';

const csrfURL = '/api/mes/v1/csrf-token';
const operationURL = '/api/mes/v1/operation';
const sessionURL = '/api/mes/v1/me';
const stationSessionURL = '/station-terminal/session';
const actor = { user: { id: 7 }, tenant_id: 12 };
const station = { station: { id: 5 }, worker: { session_id: 'worker-session' }, revision: 3, personal_login: false };

beforeEach(() => {
    document.head.innerHTML = '<meta name="csrf-token" content="expired">';
    setApiSession(actor);
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    document.head.replaceChildren();
    setApiSession();
});

describe('inspection photo upload', () => {
    it('accepts case-insensitive image types and a supported extension when the phone omits its MIME type', async () => {
        const camera = { name: '相机', type: 'IMAGE/JPEG', size: 10 };
        const image = new File(['图片'], '工位.WeBP');
        await expect(prepareTabletPhoto(camera)).resolves.toBe(camera);
        await expect(prepareTabletPhoto(image)).resolves.toBe(image);
        await expect(prepareTabletPhoto(new File(['文档'], '图纸.jpg', { type: 'application/pdf' }))).rejects.toThrow('格式');
    });

    it('draws transparent images over white before JPEG encoding', async () => {
        const bitmap = { width: 800, height: 600, close: vi.fn() };
        const context = { drawImage: vi.fn(), fillRect: vi.fn() };
        vi.stubGlobal('createImageBitmap', vi.fn().mockResolvedValue(bitmap));
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(context);
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done, type) => done(new Blob(['照片'], { type })));
        const file = await prepareTabletPhoto({ name: '照片.PNG', type: '', size: 7 * 1024 * 1024 });
        expect(file.type).toBe('image/jpeg');
        expect(context.fillStyle).toBe('#fff');
        expect(context.fillRect).toHaveBeenCalledWith(0, 0, 800, 600);
        expect(context.fillRect.mock.invocationCallOrder[0]).toBeLessThan(context.drawImage.mock.invocationCallOrder[0]);
        expect(bitmap.close).toHaveBeenCalledTimes(1);
    });

    it('passes normal-sized JPEG through untouched for backend EXIF normalization and uses from-image orientation without double-rotating when resizing', async () => {
        const directJpeg = new File(['raw-exif-jpeg'], 'portrait.jpg', { type: 'image/jpeg' });
        const createBitmap = vi.fn();
        vi.stubGlobal('createImageBitmap', createBitmap);
        await expect(prepareTabletPhoto(directJpeg)).resolves.toBe(directJpeg);
        expect(createBitmap).not.toHaveBeenCalled();

        // Large JPEG (> 6 MB): requests from-image orientation, falls back cleanly on TypeError for older WebViews,
        // and keeps upright portrait dimensions without manual canvas rotation.
        const portraitBitmap = { width: 1500, height: 3000, close: vi.fn() };
        const fallbackBitmap = vi.fn()
            .mockRejectedValueOnce(new TypeError('Unsupported imageOrientation'))
            .mockResolvedValueOnce(portraitBitmap);
        vi.stubGlobal('createImageBitmap', fallbackBitmap);
        const context = { drawImage: vi.fn(), fillRect: vi.fn(), rotate: vi.fn() };
        vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(context);
        vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done, type) => done(new Blob(['upright'], { type })));

        const large = { name: '竖拍原图.jpg', type: 'image/jpeg', size: 7 * 1024 * 1024 };
        const result = await prepareTabletPhoto(large);
        expect(fallbackBitmap).toHaveBeenNthCalledWith(1, large, { imageOrientation: 'from-image' });
        expect(fallbackBitmap).toHaveBeenNthCalledWith(2, large);
        expect(context.drawImage).toHaveBeenCalledWith(portraitBitmap, 0, 0, 1024, 2048);
        expect(context.rotate).not.toHaveBeenCalled();
        expect(result.type).toBe('image/jpeg');
        expect(portraitBitmap.close).toHaveBeenCalledOnce();
    });
});

describe('MES API transport', () => {
    it.each([
        ['csrf_token', (value, other) => ({ csrf_token: value, data: { csrf_token: other } })],
        ['data.csrf_token', (value, other) => ({ data: { csrf_token: value }, meta: { csrf_token: other } })],
        ['meta.csrf_token', (value, other) => ({ meta: { csrf_token: value }, token: other })],
        ['token', (value, other) => ({ token: value, data: { token: other } })],
        ['data.token', (value) => ({ data: { token: value } })],
        ['跳过空值和非字符串后的 data.token', (value) => ({
            csrf_token: '', data: { csrf_token: 42, token: value }, meta: { csrf_token: false }, token: [],
        })],
    ])('普通响应和 419 刷新都优先使用 %s 而忽略代理令牌', async (_, payload) => {
        const first = crypto.randomUUID();
        const refreshed = crypto.randomUUID();
        const gateway = crypto.randomUUID();
        const response = (value) => Response.json(payload(value, crypto.randomUUID()), { headers: { 'X-CSRF-TOKEN': gateway } });
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(response(first))
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(response(refreshed))
            .mockResolvedValueOnce(Response.json({ data: actor }))
            .mockResolvedValueOnce(Response.json({ ok: true })));

        await api(csrfURL);
        await api(operationURL, { method: 'POST', body: {} });
        expect(fetch.mock.calls.map(([path]) => path)).toEqual([csrfURL, operationURL, csrfURL, sessionURL, operationURL]);
        expect(fetch.mock.calls[1][1].headers.get('X-CSRF-TOKEN')).toBe(first);
        expect(fetch.mock.calls[4][1].headers.get('X-CSRF-TOKEN')).toBe(refreshed);
        expect(document.querySelector('meta[name="csrf-token"]').content).toBe(refreshed);
    });

    it('工位代签授权的顶层令牌不覆盖页面和内存中的 CSRF 令牌', async () => {
        const csrf = crypto.randomUUID();
        const delegated = { token: crypto.randomUUID(), signer: { name: '签收员' } };
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(Response.json({ csrf_token: csrf }))
            .mockResolvedValueOnce(Response.json(delegated))
            .mockResolvedValueOnce(Response.json({ ok: true })));

        await api(csrfURL);
        const result = await api('/station-terminal/material-sign/authorize', { method: 'POST', body: {} });
        expect(result).toEqual(delegated);
        const meta = document.querySelector('meta[name="csrf-token"]');
        expect(meta.content).toBe(csrf);
        meta.remove(); // Force the next write to read the in-memory token.
        await api('/station-terminal/material-sign/scan', {
            method: 'POST', headers: { 'X-Material-Sign-Token': result.token }, body: {},
        });
        const { headers } = fetch.mock.calls[2][1];
        expect(headers.get('X-CSRF-TOKEN')).toBe(csrf);
        expect(headers.get('X-Material-Sign-Token')).toBe(delegated.token);
        expect(fetch).toHaveBeenCalledTimes(3);
    });

    it('导入预览的业务令牌不替换后续写入的会话令牌', async () => {
        const csrf = crypto.randomUUID();
        const preview = { token: crypto.randomUUID(), can_import: true, rows: [] };
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(Response.json({ data: { token: csrf, pin_enabled: true } }))
            .mockResolvedValueOnce(Response.json({ data: preview }))
            .mockResolvedValueOnce(Response.json({ ok: true })));
        await api(csrfURL);
        const result = await api('/api/mes/v1/wallboard/staffing/import-preview', { method: 'POST', body: {} });
        expect(result.data).toEqual(preview);
        await api(operationURL, { method: 'POST', body: {} });
        expect(fetch.mock.calls[2][1].headers.get('X-CSRF-TOKEN')).toBe(csrf);
        expect(document.querySelector('meta[name="csrf-token"]').content).toBe(csrf);
    });

    it('刷新接口没有 JSON 令牌时回退到响应头', async () => {
        const refreshed = crypto.randomUUID();
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: null }, { headers: { 'X-CSRF-TOKEN': refreshed } }))
            .mockResolvedValueOnce(Response.json({ ok: true })));
        await api(operationURL);
        expect(fetch.mock.calls[2][1].headers.get('X-CSRF-TOKEN')).toBe(refreshed);
    });

    it('代理剥离响应头时用注销响应的元数据更新下一次工牌扫描', async () => {
        const token = crypto.randomUUID();
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(Response.json({ data: null, meta: { csrf_token: token } }))
            .mockResolvedValueOnce(Response.json({})));
        await api('/api/mes/v1/auth/logout', { method: 'POST', body: {} });
        await api('/station-terminal/badge', { method: 'POST', body: {} });
        expect(fetch.mock.calls[1][1].headers.get('X-CSRF-TOKEN')).toBe(token);
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('个人会话只过期一次，忽略登录、工位、访客和上次登录的迟到响应', async () => {
        const expired = vi.fn();
        window.addEventListener(SESSION_EXPIRED, expired);
        const unauthorized = () => Response.json({}, { status: 401 });
        let finish;
        vi.stubGlobal('fetch', vi.fn(unauthorized).mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; })));
        try {
            const old = api(operationURL);
            setApiSession(actor);
            finish(unauthorized());
            await expect(old).rejects.toMatchObject({ status: 401 });
            for (const path of [sessionURL + '?refresh=1', '/api/mes/v1/auth/login', '/api/mes/v1/auth/2fa',
                '/api/mes/v1/auth/pin', '/api/mes/v1/auth/logout', '/station-terminal/badge', stationSessionURL]) {
                await expect(api(path)).rejects.toMatchObject({ status: 401 });
            }
            await expect(api(operationURL, { stationSession: station })).rejects.toMatchObject({ status: 401 });
            expect(expired).not.toHaveBeenCalled();
            await Promise.allSettled([api(operationURL + '?page=2'), api(operationURL)]);
            expect(expired).toHaveBeenCalledOnce();
            expect(expired.mock.calls[0][0].detail).toEqual({ source: operationURL });
            await expect(api(operationURL)).rejects.toMatchObject({ status: 401 });
            expect(expired).toHaveBeenCalledOnce();
        } finally {
            window.removeEventListener(SESSION_EXPIRED, expired);
        }
    });

    it('写入 419 后会话核验 401，保留新令牌、通知登录过期且不重放', async () => {
        const onExpired = vi.fn();
        window.addEventListener(SESSION_EXPIRED, onExpired);
        const refreshed = crypto.randomUUID();
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: { csrf_token: refreshed } }))
            .mockResolvedValueOnce(new Response('', { status: 401 })));
        try {
            await expect(api(operationURL, { method: 'POST', body: {} }))
                .rejects.toMatchObject({ status: 401, code: 'session_expired' });
            expect(fetch.mock.calls.map(([url]) => url)).toEqual([operationURL, csrfURL, sessionURL]);
            expect(document.querySelector('meta[name="csrf-token"]').content).toBe(refreshed);
            expect(onExpired).toHaveBeenCalledOnce();
            expect(onExpired.mock.calls[0][0].detail.source).toBe(operationURL);
        } finally {
            window.removeEventListener(SESSION_EXPIRED, onExpired);
        }
    });

    it('旧请求核验时重新登录，即使同一账号也不能注销新会话或写回旧令牌', async () => {
        const onExpired = vi.fn();
        window.addEventListener(SESSION_EXPIRED, onExpired);
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ csrf_token: crypto.randomUUID() }))
            .mockImplementationOnce(async () => {
                setApiSession(actor);
                return Response.json({}, { status: 401 });
            }));
        try {
            await expect(api(operationURL, { method: 'POST', body: {} })).rejects.toMatchObject({ status: 409 });
            expect(onExpired).not.toHaveBeenCalled();
            expect(document.querySelector('meta[name="csrf-token"]').content).toBe('expired');
        } finally {
            window.removeEventListener(SESSION_EXPIRED, onExpired);
        }
    });

    it('刷新令牌后重试收到非 JSON 401 也通知会话过期', async () => {
        const expired = vi.fn();
        window.addEventListener(SESSION_EXPIRED, expired, { once: true });
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ csrf_token: crypto.randomUUID() }))
            .mockResolvedValueOnce(new Response('', { status: 401 })));
        await expect(api(operationURL)).rejects.toMatchObject({ status: 401 });
        expect(expired).toHaveBeenCalledOnce();
    });

    it.each([actor, null, undefined])('refreshes the token and retries logout without a /me challenge (%j)', async (session) => {
        setApiSession(session);
        const logout = '/api/mes/v1/auth/logout';
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: { csrf_token: 'refreshed' } }))
            .mockImplementationOnce(async () => {
                expect(document.querySelector('meta[name="csrf-token"]').content).toBe('refreshed');
                return Response.json({ data: null }, { headers: { 'X-CSRF-TOKEN': 'guest' } });
            });
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(logout, { method: 'POST', body: {} })).resolves.toEqual({ data: null });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([logout, csrfURL, logout]);
        expect(fetchMock.mock.calls[2][1].headers.get('X-CSRF-TOKEN')).toBe('refreshed');
        expect(document.querySelector('meta[name="csrf-token"]').content).toBe('guest');
    });

    it('refreshes CSRF after a 419 and retries the same write once', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({ code: 'CSRF_MISMATCH' }, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: { csrf_token: 'fresh' } }))
            .mockResolvedValueOnce(Response.json({ data: actor }))
            .mockResolvedValueOnce(Response.json({ data: { saved: true } }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST', body: { quantity: 2 }, headers: { 'Idempotency-Key': 'operation-id' } }))
            .resolves.toEqual({ data: { saved: true } });

        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([operationURL, csrfURL, sessionURL, operationURL]);
        const [, first] = fetchMock.mock.calls[0];
        const [, check] = fetchMock.mock.calls[2];
        const [, retry] = fetchMock.mock.calls[3];
        expect(check.cache).toBe('no-store');
        expect(first.headers.get('X-CSRF-TOKEN')).toBe('expired');
        expect(retry.headers.get('X-CSRF-TOKEN')).toBe('fresh');
        expect(retry.headers.get('Idempotency-Key')).toBe('operation-id');
        expect(retry.credentials).toBe('same-origin');
        expect(retry.body).toBe(first.body);
        expect(document.querySelector('meta[name="csrf-token"]').content).toBe('fresh');
    });

    it.each([
        ['user', { ...actor, user: { id: 99 } }],
        ['tenant', { ...actor, tenant_id: 99 }],
        ['tenant selection', { ...actor, tenant_id: null }],
    ])('refuses to replay a write when the %s changes during a CSRF refresh', async (_context, activeActor) => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: { csrf_token: 'different-session-token' } }))
            .mockResolvedValueOnce(Response.json({ data: activeActor }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST', body: { quantity: 2 } }))
            .rejects.toMatchObject({ status: 409, code: 'session_changed' });

        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([operationURL, csrfURL, sessionURL]);
        expect(document.querySelector('meta[name="csrf-token"]').content).toBe('expired');
    });

    it('does not replay a challenge when the pending 2FA identity cannot be confirmed', async () => {
        setApiSession(null);
        const url = '/api/mes/v1/auth/2fa';
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ csrf_token: 'fresh' }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(url, { method: 'POST', body: { code: '123456' } }))
            .rejects.toMatchObject({ code: 'session_changed' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([url, csrfURL]);
    });

    it('revalidates the current badge worker after CSRF refresh and rejects a changed worker', async () => {
        const url = '/station-terminal/action';
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ csrf_token: 'fresh' }))
            .mockResolvedValueOnce(Response.json({ data: { ...station, worker: { session_id: 'next-worker' } } }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(url, { method: 'POST', headers: { 'X-Station-Session': 'worker-session' } }))
            .rejects.toMatchObject({ code: 'session_changed' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([url, csrfURL, stationSessionURL]);
    });

    it('rejects replay of a badge transition if the bound station changes with the same revision', async () => {
        const url = '/station-terminal/badge';
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ csrf_token: 'fresh' }))
            .mockResolvedValueOnce(Response.json({ ...station, station: { id: 9 } }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(url, { method: 'POST', body: { revision: 3 }, stationSession: station }))
            .rejects.toMatchObject({ code: 'session_changed' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([url, csrfURL, stationSessionURL]);
    });

    it('uses the station token endpoint as fallback and stops at a second 419', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({}, { status: 419 }))
            .mockResolvedValueOnce(new Response('<html>missing</html>', { status: 404, headers: { 'Content-Type': 'text/html' } }))
            .mockResolvedValueOnce(Response.json({ token: 'station-token' }))
            .mockResolvedValueOnce(Response.json({ data: actor }))
            .mockResolvedValueOnce(Response.json({ code: 'CSRF_MISMATCH' }, { status: 419 }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST' })).rejects.toMatchObject({ status: 419, code: 'CSRF_MISMATCH' });
        expect(fetchMock.mock.calls.map(([path]) => path)).toEqual([
            operationURL, csrfURL, '/station-terminal/csrf-token', sessionURL, operationURL,
        ]);
    });

    it('lets the browser set the multipart boundary and refuses redirects', async () => {
        const fetchMock = vi.fn().mockResolvedValue(new Response(null, { status: 302 }));
        vi.stubGlobal('fetch', fetchMock);
        const data = new FormData();
        data.append('file', new Blob(['evidence']), 'photo.png');

        await expect(api(operationURL, { method: 'POST', body: data })).rejects.toMatchObject({
            status: 302, code: 'unexpected_redirect',
        });
        const [, options] = fetchMock.mock.calls[0];
        expect(options.headers.get('Content-Type')).toBeNull();
        expect(options.headers.get('Accept')).toBe('application/json');
        expect(options.body).toBe(data);
        expect(options.redirect).toBe('manual');
    });

    it('rejects paths the browser would normalize to a different origin before fetching', async () => {
        const fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);

        await expect(api('/\t/invalid.example/operation')).rejects.toMatchObject({ code: 'invalid_path' });
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it.each([
        [403, 'FORBIDDEN', 'Permission denied.', '您没有执行此操作的权限。'],
        [403, 'FORBIDDEN', 'You do not have permission for this operation.', '您没有执行此操作的权限。'],
        [403, 'FORBIDDEN', 'This account cannot access planning or warehouse operations.', '当前账号无权访问计划或仓储功能。'],
        [403, 'FORBIDDEN', 'Change your password before continuing.', '请先修改初始密码后再继续操作。'],
        [422, 'VALIDATION_FAILED', 'The submitted data is invalid.', '提交的数据格式或内容有误，请核对后重试。'],
        [422, 'VALIDATION_FAILED', 'Enter a valid command UUID.', '请求幂等标识格式无效，请刷新页面后重试。'],
        [409, 'IDEMPOTENCY_MISMATCH', 'This command UUID was used for different input.', '该操作请求编号已被用于其他提交内容，请刷新后重试。'],
        [422, 'VALIDATION_FAILED', 'The issue quantity exceeds the outstanding voucher line quantity.', '发料数量超过该行待发数量。'],
        [422, 'VALIDATION_FAILED', 'The submitted data is invalid. (and 2 more errors)', '提交的数据格式或内容有误，请核对后重试。（另有 2 项校验错误）'],
    ])('translates known backend English errors (%i %s) to Simplified Chinese', async (status, code, rawMessage, expectedMessage) => {
        const fetchMock = vi.fn().mockResolvedValue(Response.json({
            ok: false,
            code,
            message: rawMessage,
            required_permissions: status === 403 ? ['execution.engineer'] : undefined,
            errors: status === 422 ? {
                _: ['The submitted data is invalid.'],
                quantity: ['Enter a valid quantity with up to four decimal places.'],
                lot: ['Scan a lot from the warehouse assigned to this voucher.'],
            } : undefined,
        }, { status }));
        vi.stubGlobal('fetch', fetchMock);

        const error = await api(operationURL, { method: 'POST', body: {} }).catch((failure) => failure);
        expect(error.status).toBe(status);
        expect(error.code).toBe(code);
        expect(error.message).toBe(expectedMessage);
        expect(error.details.message).toBe(expectedMessage);
        if (status === 403) {
            expect(error.details.required_permissions).toEqual(['execution.engineer']);
        }
        if (status === 422) {
            expect(error.details.errors).toEqual({
                _: ['提交的数据格式或内容有误，请核对后重试。'],
                quantity: ['请输入有效数量，最多保留四位小数。'],
                lot: ['请扫描该发料单指定仓库的批次。'],
            });
        }
    });

    it('translates CSRF mismatch English message when a retry still returns 419', async () => {
        const fetchMock = vi.fn()
            .mockResolvedValueOnce(Response.json({ code: 'CSRF_MISMATCH', message: 'Your session has expired. Refresh the CSRF token.' }, { status: 419 }))
            .mockResolvedValueOnce(Response.json({ data: { csrf_token: 'fresh' } }))
            .mockResolvedValueOnce(Response.json({ data: actor }))
            .mockResolvedValueOnce(Response.json({ code: 'CSRF_MISMATCH', message: 'Your session has expired. Refresh the CSRF token.' }, { status: 419 }));
        vi.stubGlobal('fetch', fetchMock);

        await expect(api(operationURL, { method: 'POST' })).rejects.toMatchObject({
            status: 419,
            code: 'CSRF_MISMATCH',
            message: '页面会话已过期，请刷新后重试。',
        });
    });

    it('passes Chinese backend error messages and unknown messages through unchanged', async () => {
        const fetchMock = vi.fn().mockResolvedValue(Response.json({
            ok: false,
            code: 'VALIDATION_FAILED',
            message: '该物料编码已存在。',
            errors: { code: ['该物料编码已存在。'], custom: ['自定义提示信息'] },
        }, { status: 422 }));
        vi.stubGlobal('fetch', fetchMock);

        const error = await api(operationURL, { method: 'POST', body: {} }).catch((failure) => failure);
        expect(error.message).toBe('该物料编码已存在。');
        expect(error.details.errors).toEqual({
            code: ['该物料编码已存在。'],
            custom: ['自定义提示信息'],
        });
    });
});
