/** Carry the active line and order between the native operator screens. */
export function operatorHref(url, { line, workstation, order } = {}) {
    if (!url.startsWith('/operator/') && !url.startsWith('/logistics/loading')) return url;
    const [path, original] = url.split('?');
    const params = new URLSearchParams(original);
    if (line && !params.has('line')) params.set('line', String(line));
    if (line && workstation != null && !params.has('workstation')) params.set('workstation', String(workstation));
    if (path === '/operator/execution' && order && !params.has('order')) params.set('order', order);
    const query = params.toString();
    return path + (query ? '?' + query : '');
}

export function currentOperatorTab(tab, path, area) {
    if (path === '/operator/execution' && tab.area) return tab.area === area;
    return (tab.prefixes ?? [tab.url.split('?')[0]]).some(
        (prefix) => path === prefix || path.startsWith(prefix.endsWith('/') ? prefix : prefix + '/'),
    );
}
