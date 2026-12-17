import { chromium } from '@playwright/test';
import { mkdir } from 'node:fs/promises';
import { basename, join } from 'node:path';

export const OUT_DIR = process.env.OUT_DIR || '/tmp/mes-walkthrough-out';
const viewport = { width: 1440, height: 900 };
const owners = new WeakMap();
const now = () => new Date().toISOString();
const collectors = () => ({ console: [], pageErrors: [], http500: [], unexpected4xx: [], health: [], notes: [] });

export async function initContext(fixtures) {
    await mkdir(join(OUT_DIR, 'screenshots'), { recursive: true });
    const browser = await chromium.launch({ headless: true, args: ['--no-sandbox'] });
    const secrets = [fixtures.password, fixtures.pin, ...Object.values(fixtures.users).flatMap(u => [u.password, u.pin, u.badge])]
        .filter(Boolean).map(String);
    return {
        browser, fixtures, roles: new Map(), currentStep: null, page: null, pending: new Set(),
        steps: [], screenshots: [], background: collectors(), secrets, startedAt: now(),
    };
}

export function redact(ctx, value) {
    let text = String(value)
        .replace(/((?:password|pin|secret|token|signature|authorization|cookie|api[_-]?key)["']?\s*[:=]\s*["']?)(?:Bearer )?[^"'&\s,}]+/gi, '$1[redacted]')
        .replace(/(https?:\/\/)[^/@\s]+:[^/@\s]+@/gi, '$1[redacted]@');
    for (const secret of ctx.secrets) text = text.replaceAll(secret, '[redacted]');
    return text;
}

function attach(ctx, page) {
    owners.set(page, ctx);
    const target = () => ctx.currentStep ?? ctx.background;
    page.on('console', msg => {
        if (msg.type() === 'error' || (msg.type() === 'warning' && /error|fail|exception|violation|blocked|crash|错误|失败/i.test(msg.text()))) {
            target().console.push({ type: msg.type(), message: redact(ctx, msg.text()).slice(0, 900), url: redact(ctx, page.url()) });
        }
    });
    page.on('pageerror', error => target().pageErrors.push(redact(ctx, error.stack || error).slice(0, 1500)));
    page.on('response', response => {
        const status = response.status();
        const step = target();
        if (status < 400 || (status < 500 && step.expectError)) return;
        const entry = { method: response.request().method(), url: redact(ctx, response.url()), status };
        step[status >= 500 ? 'http500' : 'unexpected4xx'].push(entry);
        if (/json/i.test(response.headers()['content-type'] ?? '')) {
            // The next step may have started before the body arrives.
            const read = response.text().then(body => { entry.body = redact(ctx, body).slice(0, 400); })
                .catch(() => {}).finally(() => ctx.pending.delete(read));
            ctx.pending.add(read);
        }
    });
}

export async function closeAll(ctx) {
    await ctx.browser.close();
    await Promise.allSettled([...ctx.pending]);
    ctx.roles.clear();
}

export async function createGuestPage(ctx, opts = {}) {
    const context = await ctx.browser.newContext({
        viewport: opts.viewport ?? viewport, locale: 'zh-CN', timezoneId: 'Asia/Shanghai',
        reducedMotion: 'reduce', baseURL: ctx.fixtures.baseUrl,
    });
    context.setDefaultTimeout(6000);
    context.setDefaultNavigationTimeout(15000);
    context.on('page', page => attach(ctx, page));
    const page = await context.newPage();
    ctx.page = page;
    return page;
}

export async function waitIdle(page, ms = 400) {
    // Polling and live subscriptions can prevent a permanent networkidle state.
    await page.waitForLoadState('domcontentloaded');
    await page.waitForLoadState('networkidle', { timeout: 1200 }).catch(error => {
        if (error.name !== 'TimeoutError') throw error;
    });
    await page.waitForTimeout(ms);
}

export async function visit(page, path) {
    await page.goto(path, { waitUntil: 'domcontentloaded' });
    await waitIdle(page, 180);
}

export async function login(page, fixtures, role, { pin = false, invalid = false, change = false } = {}) {
    const user = fixtures.users[role];
    if (!user) throw new Error('夹具中缺少账号 ' + role);
    const credential = pin ? user.pin ?? fixtures.pin : user.password || fixtures.password;
    if (!credential) throw new Error('夹具中缺少登录凭据 ' + role);
    if (pin) await tab(page, 'PIN 登录').click();
    await page.locator('[name=username]').fill(user.username ?? user);
    const field = page.locator(pin ? '[name=pin]' : '[name=password]');
    const wrong = pin ? (String(credential) === '000000' ? '111111' : '000000') : 'wrong-' + Date.now();
    await field.fill(invalid ? wrong : String(credential));
    for (let attempt = 0; ; attempt++) {
        const [response] = await Promise.all([
            page.waitForResponse(r => r.request().method() === 'POST' && r.url().endsWith('/auth/' + (pin ? 'pin' : 'login')), { timeout: 15000 }),
            page.locator('button[type=submit]').click(),
        ]);
        if (response.status() === 429 && attempt < 2) {
            const retry = response.headers()['retry-after'];
            const delay = Number(retry) * 1000 || Date.parse(retry) - Date.now() || 60000;
            await page.waitForTimeout(Math.max(1000, delay + 500));
            continue;
        }
        if (invalid && [401, 403, 422].includes(response.status())) {
            await page.locator('[role=alert], .mes-field__error').first().waitFor();
            return;
        }
        if (!response.ok() || invalid) throw new Error('登录结果与预期不符 ' + role + ' HTTP ' + response.status());
        if (change) await page.locator('[name=current_password]').waitFor();
        else await page.waitForURL(url => !/^\/mes\/login\/?$/.test(url.pathname));
        await waitIdle(page, 120);
        return;
    }
}

export async function getRolePage(ctx, roleKey, opts = {}) {
    const cached = ctx.roles.get(roleKey);
    if (!opts.fresh && cached && !cached.isClosed() && !cached.url().includes('/mes/login')) {
        ctx.page = cached;
        return cached;
    }
    const page = await createGuestPage(ctx, opts);
    await visit(page, '/mes/login');
    await login(page, ctx.fixtures, roleKey);
    if (!opts.fresh) ctx.roles.set(roleKey, page);
    return page;
}

export async function inspectPageHealth(ctx, page, label) {
    if (typeof ctx?.evaluate === 'function') {
        label = page;
        page = ctx;
        ctx = owners.get(page);
    }
    const step = ctx?.currentStep;
    const used = step?.health.reduce((sum, h) => sum + h.unexplainedDisabledButtons.length, 0) ?? 0;
    const findings = await page.evaluate(limit => {
        const visible = el => el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden'
            && getComputedStyle(el).opacity !== '0';
        const text = el => (el.innerText || el.getAttribute('aria-label') || '无文字').trim().slice(0, 120);
        const pattern = /App\\+Models\\+|\[object Object\]|\bNaN\b|\bundefined\b|Cancelled with the work order|Process inspection hold|Operational stop|is not a known pallet|is not on this shipment|来料检验方案 Plans|组织 #\d+|员工 #\d+|整机 #\d+/g;
        const bar = document.querySelector('.mes-topbar');
        const wrapped = () => {
            if (!bar || !visible(bar)) return false;
            const bounds = bar.getBoundingClientRect();
            // The compact header has a 56px row, the desktop header a 68px row.
            // Check the actual control positions too, including overflow within a flex item.
            return bounds.height > (window.innerWidth <= 640 ? 64 : 76)
                || [...bar.querySelectorAll(':scope > *, .mes-topbar__controls > *, .mes-account > *')]
                    .filter(visible).some(el => {
                        const rect = el.getBoundingClientRect();
                        return rect.left < bounds.left - 2 || rect.right > Math.min(bounds.right, window.innerWidth) + 2
                            || Math.abs(rect.top + rect.height / 2 - bounds.top - bounds.height / 2) > 4;
                    });
        };
        return {
            horizontalOverflow: document.documentElement.scrollWidth > window.innerWidth + 2,
            topbarWrapped: wrapped(),
            brokenImages: [...document.images].filter(img => img.complete && img.naturalWidth === 0)
                .map(img => (img.currentSrc || img.src || img.alt).slice(0, 200)),
            badTextMatches: document.body.innerText.match(pattern) ?? [],
            unexplainedDisabledButtons: [...document.querySelectorAll('main button:disabled:not([title])')]
                .filter(visible).slice(0, limit).map(text),
            obscuredToasts: document.querySelector('dialog[open]')
                ? [...document.querySelectorAll('.mes-toasts > div')].filter(visible).map(text) : [],
        };
    }, Math.max(0, 15 - used));
    const record = { label, url: ctx ? redact(ctx, page.url()) : page.url(), ...findings };
    (step ?? ctx?.background)?.health.push(record);
    return record;
}

export async function snap(ctx, page, filename, meta = {}) {
    if (basename(filename) !== filename) throw new Error('截图文件名无效');
    ctx.page = page;
    const step = ctx.currentStep;
    await waitIdle(page, 100);
    await page.waitForFunction(() => document.fonts.status === 'loaded', null, { timeout: 3000 }).catch(error => {
        if (error.name !== 'TimeoutError') throw error;
        step?.notes.push('字体加载未在 3 秒内完成');
    });
    // A fixed dialog over a long table otherwise prints as a tiny patch at
    // the top of several screens of background. Keep the active view legible.
    const fullPage = meta.fullPage ?? await page.evaluate(() => window.innerWidth > 640
        && !document.querySelector('dialog[open]') && document.documentElement.scrollHeight <= window.innerHeight * 2);
    await page.screenshot({
        path: join(OUT_DIR, 'screenshots', filename), fullPage,
        animations: 'disabled', timeout: 10000, maskColor: '#cbd5e1',
        mask: [page.locator('input[type=password]:visible, input[name=badge_code]:visible, input[autocomplete=one-time-code]:visible, svg[aria-label="手机上传二维码"]:visible')],
    });
    ctx.screenshots.push({
        filename, chapter: meta.chapter ?? step?.chapter, step: meta.step ?? step?.id, title: meta.title ?? step?.title,
        url: redact(ctx, page.url()), viewport: page.viewportSize(), timestamp: now(),
    });
    await inspectPageHealth(ctx, page, filename);
}

export async function runStep(ctx, meta, fn) {
    const step = { expectError: false, ...meta, startedAt: now(), ...collectors() };
    ctx.steps.push(step);
    ctx.currentStep = step;
    let timer;
    let timedOut = false;
    const execute = async () => {
        await fn(ctx);
        if (!timedOut && ctx.page && !ctx.page.isClosed()) await inspectPageHealth(ctx, ctx.page, meta.id);
    };
    try {
        await Promise.race([
            execute(),
            new Promise((_, reject) => {
                timer = setTimeout(() => {
                    timedOut = true;
                    reject(new Error('步骤超时 ' + meta.id));
                }, meta.timeout ?? 180000);
            }),
        ]);
        step.status = 'passed';
    } catch (error) {
        step.status = 'failed';
        step.error = redact(ctx, error.stack || error).slice(0, 2200);
        if (ctx.page && !ctx.page.isClosed()) {
            try {
                await snap(ctx, ctx.page, meta.id + '-FAIL.png');
            } catch (captureError) {
                step.notes.push(redact(ctx, captureError.message));
            }
            // Abort any pending Playwright actions before handing the browser to the next step.
            if (timedOut) await ctx.page.context().close().catch(() => {});
        }
    } finally {
        clearTimeout(timer);
        step.finishedAt = now();
        ctx.currentStep = null;
        console.log('[' + step.status + '] ' + meta.id + ' ' + meta.title);
    }
    return step;
}

// Strings match complete accessible names. Use a RegExp for dynamic labels and counts.
const byName = name => ({ name, exact: typeof name === 'string' });
export const btn = (root, name) => root.getByRole('button', byName(name));
export const tab = (root, name) => root.getByRole('tab', byName(name));
export const field = (root, name) => root.getByLabel(name, { exact: typeof name === 'string' });
export const dialog = (page, name) => {
    const opts = byName(name);
    return page.getByRole('dialog', opts).or(page.getByRole('alertdialog', opts));
};
export const row = (root, text) => root.locator('tbody tr').filter({ hasText: text });

export async function choose(select, pattern) {
    const option = select.locator('option:not([disabled]):not([value=""])').filter({ hasText: pattern }).first();
    await option.waitFor({ state: 'attached' });
    await select.selectOption(await option.getAttribute('value'));
}

export async function clickAndWait(page, locator, opts = {}) {
    await locator.click(opts);
    await waitIdle(page, 200);
}

export async function closeDialog(root) {
    await btn(root, '关闭').first().click();
    await root.waitFor({ state: 'hidden' });
}

// Each scenario starts from a real navigation, so a failed modal never blocks later steps.
export function chapter(ctx, chapterId, role, path) {
    return async (key, title, actions, options = {}) => {
        const id = chapterId + '-' + key;
        return runStep(ctx, { chapter: chapterId, id, title, expectError: options.expectError ?? false }, async () => {
            const page = await getRolePage(ctx, options.role ?? role, options);
            await visit(page, options.path ?? path);
            const frame = (suffix, caption = title) => snap(ctx, page, id + (suffix ? '-' + suffix : '') + '.png', { title: caption });
            await actions(page, frame);
            await frame();
        });
    };
}
