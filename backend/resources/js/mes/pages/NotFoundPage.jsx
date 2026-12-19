import React from 'react';
import { FileQuestion, LayoutDashboard } from 'lucide-react';
import { Link, useNavigate } from 'react-router-dom';
import { PageTransition } from '../components/MotionPrimitives.jsx';
import Card from '../components/ui/Card.jsx';
import EmptyState from '../components/ui/EmptyState.jsx';
import Workbench from '../components/workbench/Workbench.jsx';
import { useWorkbenchCommands } from '../components/workbench/WorkbenchContext.jsx';
import { useAuth } from '../lib/auth.jsx';
import { toMesRoute } from '../lib/navigation.js';

export default function NotFoundPage() {
    const { home, status } = useAuth();
    const navigate = useNavigate();
    const signedIn = status === 'authenticated';
    const target = signedIn ? toMesRoute(home) : '/login';
    const label = signedIn ? '返回工作台' : '前往登录';

    useWorkbenchCommands(signedIn ? [
        { id: 'not-found:home', group: '页面不存在', title: label, icon: LayoutDashboard, shortcut: 'h', run: () => navigate(target) },
    ] : []);

    const card = (
        <Card>
            <EmptyState
                icon={FileQuestion}
                title="找不到此页面"
                description="请检查链接，或从工作台选择页面。"
                actions={<Link className="mes-button mes-button--primary" to={target} title={signedIn ? '返回工作台（H）' : undefined}>{label}</Link>}
            />
        </Card>
    );

    // Outside the shell (signed out) the standalone message layout stays; inside it the studio frame applies.
    if (!signedIn) {
        return (
            <PageTransition className="mes-standalone-message">
                <header className="mes-page-heading"><h1>页面不存在</h1></header>
                {card}
            </PageTransition>
        );
    }

    return (
        <Workbench icon={FileQuestion} tone="slate" title="页面不存在" subtitle="链接无效、已移动或当前账号无权访问" layout="narrow">
            {card}
        </Workbench>
    );
}
