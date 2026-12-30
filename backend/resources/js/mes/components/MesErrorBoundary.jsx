import React, { Component } from 'react';
import { appPath, storageKey } from '../lib/appPath.js';

const chunkFailure = /Failed to fetch dynamically imported module|error loading dynamically imported module|ChunkLoadError|Loading chunk .* failed|Importing a module script failed|Unable to preload CSS/i;

export function recoverChunk(error, reload = () => window.location.reload()) {
    if (globalThis.navigator?.onLine === false) return false;
    if (!chunkFailure.test(`${error?.name} ${error?.message ?? error}`)) return;
    try {
        const key = storageKey('chunk-reload');
        const now = Date.now();
        const previous = sessionStorage.getItem(key);
        if (previous !== null && now - Number(previous) < 30_000) return false;
        sessionStorage.setItem(key, String(now));
        reload();
        return true;
    } catch {
        // Without a durable guard, only offer manual recovery.
        return false;
    }
}

export function handlePreloadError(event, reload) {
    // If we stay on this page Vite must reject the import, so React or the
    // locale loader can show a usable fallback instead of receiving undefined.
    if (recoverChunk({ name: 'ChunkLoadError' }, reload)) event.preventDefault();
}

export function RecoveryCard({ home = appPath('/mes') }) {
    const [offline, setOffline] = React.useState(() => navigator.onLine === false);
    function retry() {
        if (navigator.onLine === false) return setOffline(true);
        window.location.reload();
    }

    return <div className="mes-standalone-message flex min-h-screen items-center justify-center p-4">
        <section className="mes-card mes-stack max-w-md space-y-4 rounded-lg p-6" role="alert">
            <h1 className="text-xl font-bold">{offline ? '网络已断开' : '页面显示异常'}</h1>
            <p>{offline ? '网络暂时断开，请恢复网络后点击重试。' : '请刷新页面或返回首页。若刚提交过操作，请先核对处理结果。'}</p>
            <div className="mes-button-row flex gap-4">
                <button type="button" className="mes-button mes-button--primary underline" onClick={retry}>{offline ? '重试' : '刷新页面'}</button>
                {!offline && <a className="mes-button mes-button--secondary underline" href={home}>返回首页</a>}
            </div>
        </section>
    </div>;
}

export default class MesErrorBoundary extends Component {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidCatch(error) {
        recoverChunk(error);
    }

    render() {
        if (!this.state.failed) return this.props.children;
        return <RecoveryCard home={this.props.home} />;
    }
}
