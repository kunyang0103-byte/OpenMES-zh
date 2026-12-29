<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; margin: 0; background: #f8fafc; color: #0f172a; }
        header { background: #0f172a; color: #fff; padding: 20px 24px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; }
        header h1 { margin: 0; font-size: 20px; }
        header p { margin: 4px 0 0; color: #cbd5e1; font-size: 13px; }
        .actions { display: flex; gap: 10px; align-items: center; }
        .btn { background: #2563eb; color: #fff; text-decoration: none; padding: 8px 14px; border-radius: 6px; font-size: 13px; font-weight: 600; }
        main { max-width: 1120px; margin: 20px auto; padding: 0 16px 40px; }
        .toolbar { display: flex; gap: 12px; margin-bottom: 16px; flex-wrap: wrap; align-items: center; }
        .search { flex: 1; min-width: 240px; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; }
        .meta { font-size: 13px; color: #475569; }
        .group { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; margin-bottom: 14px; overflow: hidden; }
        .group-title { background: #f1f5f9; padding: 10px 14px; font-weight: 700; font-size: 14px; color: #1e293b; border-bottom: 1px solid #e2e8f0; }
        .row { display: flex; align-items: baseline; gap: 12px; padding: 10px 14px; border-bottom: 1px solid #f1f5f9; font-size: 13px; }
        .row:last-child { border-bottom: none; }
        .method { display: inline-block; min-width: 58px; text-align: center; padding: 2px 6px; border-radius: 4px; font-weight: 700; font-size: 11px; text-transform: uppercase; }
        .m-get { background: #dbeafe; color: #1d4ed8; }
        .m-post { background: #dcfce7; color: #15803d; }
        .m-put, .m-patch { background: #fef3c7; color: #b45309; }
        .m-delete { background: #fee2e2; color: #b91c1c; }
        .path { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-weight: 600; color: #0f172a; }
        .summary { color: #475569; }
    </style>
</head>
<body>
<header>
    <div>
        <h1>{{ $title }} <small style="font-weight:400;opacity:.8;">v{{ $version }}</small></h1>
        @if($description)
            <p>{{ $description }}</p>
        @endif
    </div>
    <div class="actions">
        <a class="btn" href="{{ $specUrl }}" target="_blank" rel="noopener">OpenAPI JSON</a>
    </div>
</header>
<main>
    <div class="toolbar">
        <input id="filter" class="search" type="search" placeholder="按路径、方法或说明筛选接口...">
        <span id="stats" class="meta">正在加载接口规范...</span>
    </div>
    <div id="groups"></div>
</main>
<script>
(function () {
    const specUrl = @json($specUrl);
    const groupsEl = document.getElementById('groups');
    const statsEl = document.getElementById('stats');
    const filterEl = document.getElementById('filter');
    let rows = [];

    function render(query) {
        const q = (query || '').trim().toLowerCase();
        const filtered = q ? rows.filter(r => r.haystack.includes(q)) : rows;
        statsEl.textContent = '共 ' + filtered.length + ' 个接口端点';
        groupsEl.textContent = '';

        const byTag = new Map();
        for (const item of filtered) {
            if (!byTag.has(item.tag)) byTag.set(item.tag, []);
            byTag.get(item.tag).push(item);
        }

        for (const [tag, list] of byTag.entries()) {
            const box = document.createElement('section');
            box.className = 'group';
            const title = document.createElement('div');
            title.className = 'group-title';
            title.textContent = tag + ' (' + list.length + ')';
            box.appendChild(title);

            for (const item of list) {
                const row = document.createElement('div');
                row.className = 'row';
                const badge = document.createElement('span');
                badge.className = 'method m-' + item.method;
                badge.textContent = item.method;
                const path = document.createElement('span');
                path.className = 'path';
                path.textContent = item.path;
                const summary = document.createElement('span');
                summary.className = 'summary';
                summary.textContent = item.summary;
                row.append(badge, path, summary);
                box.appendChild(row);
            }
            groupsEl.appendChild(box);
        }
    }

    fetch(specUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
        .then(doc => {
            const items = [];
            for (const [path, ops] of Object.entries(doc.paths || {})) {
                for (const [method, op] of Object.entries(ops || {})) {
                    const tag = (op.tags && op.tags[0]) || 'general';
                    const summary = op.summary || '';
                    items.push({ tag, method, path, summary, haystack: (tag + ' ' + method + ' ' + path + ' ' + summary).toLowerCase() });
                }
            }
            rows = items;
            render('');
        })
        .catch(err => {
            statsEl.textContent = '加载 OpenAPI 规范失败：' + err.message;
        });

    filterEl.addEventListener('input', e => render(e.target.value));
})();
</script>
</body>
</html>
