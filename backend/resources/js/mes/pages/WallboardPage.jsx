import React, { useEffect, useRef, useState } from 'react';
import { LayoutDashboard, Maximize, Minimize } from 'lucide-react';
import { Link } from 'react-router-dom';
import { AnimatedNumber, AnimatedProgressBar, PageTransition, StaggerItem, StaggerList } from '../components/MotionPrimitives.jsx';
import Badge from '../components/ui/Badge.jsx';
import Button from '../components/ui/Button.jsx';
import Card from '../components/ui/Card.jsx';
import EmptyState from '../components/ui/EmptyState.jsx';
import InlineAlert from '../components/ui/InlineAlert.jsx';
import { api, MES_API } from '../lib/api.js';
import { useAuth } from '../lib/auth.jsx';
import { pages } from '../lib/navigation.js';
import { usePolledResource } from '../lib/realtime.js';

export default function WallboardPage() {
    const board = useRef(null);
    const [fullscreen, setFullscreen] = useState(false);
    const [immersive, setImmersive] = useState(false);
    const { user, home, role, hasAny } = useAuth();
    const expanded = fullscreen || immersive;
    const snapshot = usePolledResource(async ({ signal }) => (
        (await api(`${MES_API}/wallboard`, { signal, cache: 'no-store' })).data
    ), { deps: [user?.id], intervalMs: 15_000 });
    const canOpenOverview = (home === '/mes' || role === 'supervisor') && hasAny(pages.home.permissions);

    useEffect(() => {
        const sync = () => setFullscreen(document.fullscreenElement === board.current);
        const onEscape = (event) => { if (event.key === 'Escape') setImmersive(false); };
        document.addEventListener('fullscreenchange', sync);
        window.addEventListener('keydown', onEscape);
        return () => {
            document.removeEventListener('fullscreenchange', sync);
            window.removeEventListener('keydown', onEscape);
        };
    }, []);

    async function toggleFullscreen() {
        if (fullscreen) {
            if (document.fullscreenElement === board.current) await document.exitFullscreen();
        } else if (immersive) {
            setImmersive(false);
        } else if (board.current.requestFullscreen) {
            try { await board.current.requestFullscreen(); } catch { setImmersive(true); }
        } else {
            setImmersive(true);
        }
    }

    return (
        <main ref={board} className={`mes-wallboard ${immersive ? 'mes-wallboard--immersive' : ''}`}>
            <PageTransition className="mes-stack">
                <header className="mes-page-heading mes-page-heading--row">
                    <div><h1>电视大屏</h1>{snapshot.data && <p className="mes-numeric">生产日期 {snapshot.data.business_date}</p>}</div>
                    <div className="mes-button-row">
                        {!expanded && canOpenOverview && <Link className="mes-button mes-button--secondary" to="/">生产总览</Link>}
                        <Button variant="secondary" aria-pressed={expanded} onClick={toggleFullscreen}>
                            {expanded ? <Minimize size={18} aria-hidden="true" /> : <Maximize size={18} aria-hidden="true" />}
                            {expanded ? '退出全屏' : '全屏显示'}
                        </Button>
                    </div>
                </header>
                {snapshot.error && (
                    <InlineAlert tone="warning" title="暂时无法获取班次数据" actions={<Button variant="secondary" onClick={snapshot.refresh}>重试</Button>}>
                        {snapshot.error.message}
                    </InlineAlert>
                )}
                {snapshot.loading && !snapshot.data && <p role="status">正在读取班次数据…</p>}
                {snapshot.data?.lines.length === 0 && (
                    <Card><EmptyState icon={LayoutDashboard} title="暂无产线数据" /></Card>
                )}
                {snapshot.data?.lines.length > 0 && <StaggerList className="mes-wallboard__lines">
                    {snapshot.data.lines.map(({ line, shift, planned_qty: planned, completed_qty: completed, open_holds: holds }) => (
                        <StaggerItem key={line.id}>
                            <Card
                                title={line.name}
                                className="mes-wallboard__line"
                                actions={holds > 0 && <Badge tone="danger">质量冻结 {holds}</Badge>}
                            >
                                <p className="mes-muted">{shift?.name ?? '未排班'}</p>
                                <p className="mes-wallboard__count mes-numeric"><AnimatedNumber value={completed} /> <span>/ {planned} 台</span></p>
                                <AnimatedProgressBar value={completed} max={planned} label={`${line.name}班次产量`} />
                            </Card>
                        </StaggerItem>
                    ))}
                </StaggerList>}
            </PageTransition>
        </main>
    );
}
