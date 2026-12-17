import {
    btn, createGuestPage, dialog, getRolePage, inspectPageHealth, login, runStep, snap, visit, waitIdle,
} from '../helpers.mjs';

async function checkHeader(page) {
    await page.locator('.mes-topbar').waitFor();
    const { topbarWrapped } = await inspectPageHealth(page, '顶栏布局');
    if (topbarWrapped) throw new Error('顶栏换行或控件超出可用宽度');
}

export async function run(ctx, fixtures) {
    const step = (key, title, action, expectError = false) => {
        const id = 'ch01-' + key;
        return runStep(ctx, { chapter: 'ch01', id, title, expectError }, async () => {
            const frame = (page, suffix = '') => snap(ctx, page, id + suffix + '.png');
            await action(frame);
        });
    };
    for (const [role, pin, name] of [['admin', false, '密码'], ['operator1', true, 'PIN']]) {
        let page;
        await step(role + '-invalid', name + '登录失败提示', async frame => {
            page = await createGuestPage(ctx);
            await visit(page, '/mes/login');
            await login(page, fixtures, role, { pin, invalid: true });
            await frame(page);
        }, true);
        await step(role + '-valid', name + '登录成功', async frame => {
            if (!page || page.isClosed()) page = await createGuestPage(ctx);
            if (!page.url().endsWith('/mes/login')) await visit(page, '/mes/login');
            await login(page, fixtures, role, { pin });
            ctx.roles.set(role, page);
            await frame(page);
        });
    }
    await step('change-password', '初始密码校验与更改', async frame => {
        const page = await createGuestPage(ctx);
        await visit(page, '/mes/login');
        await login(page, fixtures, 'forcePwdChange', { change: true });
        const user = fixtures.users.forcePwdChange;
        const next = fixtures.password;
        await page.locator('[name=current_password]').fill(user.password || fixtures.password);
        await page.locator('[name=new_password]').fill(next);
        const confirm = page.locator('[name=new_password_confirmation]');
        await confirm.fill(next + 'x');
        await btn(page, '保存新密码').click();
        await page.getByText('两次输入的新密码不一致。').waitFor();
        await frame(page, '-mismatch');
        await confirm.fill(next);
        await btn(page, '保存新密码').click();
        await page.waitForURL(url => url.pathname !== '/mes/login');
        await frame(page);
    });
    for (const role of ['guest', 'admin']) {
        await step('404-' + role, '未找到页面及返回入口', async frame => {
            const page = role === 'guest' ? await createGuestPage(ctx) : await getRolePage(ctx, role);
            await visit(page, '/mes/no-such-page');
            await page.getByRole('heading', { name: '页面不存在' }).waitFor();
            await frame(page);
            await page.getByRole('link', { name: role === 'guest' ? '前往登录' : '返回工作台' }).click();
            await waitIdle(page);
        }, true);
    }
    for (const route of ['shipping', 'terminal']) {
        await step('403-' + route, route === 'terminal' ? '售后账号访问终端受限' : '工艺工程师访问发运受限', async frame => {
            const page = await getRolePage(ctx, route === 'terminal' ? 'afterSales' : 'engineer');
            await visit(page, '/mes/' + route);
            await page.getByText('访问受限', { exact: true }).first().waitFor();
            await frame(page);
        }, true);
    }
    await step('shell', '侧栏、导航分组与组织名称', async frame => {
        const page = await getRolePage(ctx, 'admin');
        await visit(page, '/mes');
        await checkHeader(page);
        await page.locator('.mes-topbar .mes-org').getByText('示范智能装备制造厂', { exact: true }).waitFor();
        await btn(page, '收起侧栏').click();
        await frame(page, '-collapsed');
        await btn(page, '展开侧栏').click();
        const toggles = page.locator('.mes-navigation:visible .mes-nav-group__toggle');
        await toggles.first().waitFor();
        for (const toggle of await toggles.all()) {
            await toggle.click();
            await inspectPageHealth(page, await toggle.getAttribute('title'));
            await toggle.click();
        }
        await frame(page);
    });
    await step('mobile', '手机主导航抽屉与页面切换', async frame => {
        const page = await getRolePage(ctx, 'admin', { fresh: true, viewport: { width: 390, height: 844 } });
        await checkHeader(page);
        await btn(page, '打开主导航').click();
        // The drawer title also contains the brand logo and its accessible name.
        const drawer = dialog(page, /主导航/);
        await drawer.waitFor();
        await drawer.getByText('示范智能装备制造厂', { exact: true }).waitFor();
        await frame(page, '-drawer');
        await drawer.getByRole('link', { name: '产品主数据' }).click();
        await drawer.waitFor({ state: 'hidden' });
        await page.waitForURL('**/mes/engineering/products');
        await page.locator('.mes-mobile-menu[aria-expanded=false]').waitFor();
        await checkHeader(page);
        await frame(page);
        await page.context().close();
    });
    await step('logout', '正常退出登录', async frame => {
        const page = await getRolePage(ctx, 'admin');
        await btn(page, '退出登录').click();
        await page.locator('[name=username]').waitFor();
        await frame(page);
        await page.context().close();
    });
}
