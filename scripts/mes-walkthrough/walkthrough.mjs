import { mkdir, open, readFile, readdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { OUT_DIR, closeAll, initContext, redact } from './helpers.mjs';

const fixturesPath = process.env.FIXTURES_PATH || '/tmp/walkthrough-fixtures.json';
const chapters = new URL('./chapters/', import.meta.url);
const all = Array.from({ length: 20 }, (_, i) => 'ch' + String(i + 1).padStart(2, '0'));

function selection() {
    const only = process.argv.slice(2).find(arg => arg.startsWith('--only='))?.slice(7) ?? process.env.ONLY_CHAPTERS;
    if (!only) return all;
    const ids = new Set(only.split(',').map(s => s.trim()).filter(Boolean));
    if (!ids.size || [...ids].some(id => !all.includes(id))) throw new Error('章节参数无效，请使用 --only=ch01,ch17');
    return all.filter(id => ids.has(id));
}

async function logTail(ctx) {
    let file;
    try {
        file = await open(new URL('../../backend/storage/logs/laravel.log', import.meta.url));
        const { size } = await file.stat();
        const buffer = Buffer.alloc(Math.min(size, 65536));
        const { bytesRead } = await file.read(buffer, 0, buffer.length, size - buffer.length);
        return redact(ctx, buffer.toString('utf8', 0, bytesRead).split('\n').slice(-160).join('\n'));
    } catch (error) {
        return error.code === 'ENOENT' ? '' : '无法读取日志 ' + error.code;
    } finally {
        await file?.close();
    }
}

async function main() {
    const selected = selection();
    const fixtures = JSON.parse(await readFile(fixturesPath, 'utf8'));
    if (!fixtures.users || !/^https?:$/.test(new URL(fixtures.baseUrl).protocol)) throw new Error('请核对夹具中的 baseUrl 和 users');
    const files = await readdir(chapters);
    const ctx = await initContext(fixtures);
    const fatalErrors = [];
    try {
        for (const id of selected) {
            try {
                const matches = files.filter(file => file.startsWith(id + '-') && file.endsWith('.mjs'));
                if (matches.length !== 1) throw new Error('缺少章节文件或章节文件重名');
                const module = await import(new URL(matches[0], chapters));
                if (typeof module.run !== 'function') throw new Error('章节缺少 run 导出');
                await module.run(ctx, fixtures);
            } catch (error) {
                // Failures handled by runStep are findings. An unexecuted chapter is a harness failure.
                fatalErrors.push({ chapter: id, error: redact(ctx, error.stack || error) });
            }
        }
    } finally {
        await closeAll(ctx).catch(error => fatalErrors.push({ error: redact(ctx, error.message) }));
        const report = {
            startedAt: ctx.startedAt, finishedAt: new Date().toISOString(), chapters: selected,
            totalSteps: ctx.steps.length, failedSteps: ctx.steps.filter(step => step.status === 'failed').length,
            screenshotCount: ctx.screenshots.length, steps: ctx.steps, background: ctx.background,
            fatalErrors, laravelLogTail: await logTail(ctx),
        };
        await mkdir(OUT_DIR, { recursive: true });
        await Promise.all([
            writeFile(join(OUT_DIR, 'audit-report.json'), JSON.stringify(report, (_, v) => typeof v === 'string' ? redact(ctx, v) : v, 2)),
            writeFile(join(OUT_DIR, 'screenshot-manifest.json'), JSON.stringify(ctx.screenshots, null, 2)),
        ]);
        console.log('已记录 ' + report.totalSteps + ' 个步骤，失败 ' + report.failedSteps + ' 个，截图 ' + report.screenshotCount + ' 张');
        if (fatalErrors.length) {
            console.error('运行器错误，请查看 audit-report.json');
            process.exitCode = 1;
        }
    }
}

main().catch(error => {
    console.error('无法执行走查', error instanceof SyntaxError ? '请检查夹具 JSON 和脚本语法' : error.message);
    process.exitCode = 1;
});
