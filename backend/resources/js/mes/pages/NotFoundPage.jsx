import React from 'react';
import { FileQuestion } from 'lucide-react';
import { Link } from 'react-router-dom';
import { PageTransition } from '../components/MotionPrimitives.jsx';
import Card from '../components/ui/Card.jsx';
import EmptyState from '../components/ui/EmptyState.jsx';
import { useAuth } from '../lib/auth.jsx';
import { toMesRoute } from '../lib/navigation.js';

export default function NotFoundPage() {
    const { home, status } = useAuth();
    const signedIn = status === 'authenticated';
    return (
        <PageTransition className={signedIn ? 'mes-stack' : 'mes-standalone-message'}>
            <header className="mes-page-heading"><h1>页面不存在</h1></header>
            <Card>
                <EmptyState
                    icon={FileQuestion}
                    title="找不到此页面"
                    description="请检查链接，或从工作台选择页面。"
                    actions={<Link className="mes-button mes-button--primary" to={signedIn ? toMesRoute(home) : '/login'}>{signedIn ? '返回工作台' : '前往登录'}</Link>}
                />
            </Card>
        </PageTransition>
    );
}
