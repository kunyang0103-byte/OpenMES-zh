import React, { Component } from 'react';
import { appPath, storageKey } from '../lib/appPath.js';

const chunkFailure = /Failed to fetch dynamically imported module|ChunkLoadError|Loading chunk .* failed|Importing a module script failed|Unable to preload CSS/i;

export function recoverChunk(error, reload = () => window.location.reload()) {
    if (!chunkFailure.test(`${error?.name} ${error?.message ?? error}`)) return;
    try {
        const key = storageKey('chunk-reload');
        const now = Date.now();
        const previous = Number(sessionStorage.getItem(key));
        if (previous && now - previous < 30_000) return;
        sessionStorage.setItem(key, String(now));
        reload();
    } catch {
        // Without a durable guard, only offer manual recovery.
    }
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
        return <div className="mes-standalone-message">
            <section className="mes-card mes-stack" role="alert">
                <h1>页面显示异常</h1>
                <p>请刷新页面或返回首页。若刚提交过操作，请先核对处理结果。</p>
                <div className="mes-button-row">
                    <button type="button" className="mes-button mes-button--primary" onClick={() => window.location.reload()}>刷新页面</button>
                    <a className="mes-button mes-button--secondary" href={appPath('/mes')}>返回首页</a>
                </div>
            </section>
        </div>;
    }
}
