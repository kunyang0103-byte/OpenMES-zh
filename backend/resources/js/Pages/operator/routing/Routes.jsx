import { Link, usePage } from '@inertiajs/react';
import RoutingShell, { linkStyle, panel, routesUrl, routingLayout } from './RoutingShell';

export default function Routes() {
    const { revisions, engineer } = usePage().props;
    return (
        <RoutingShell title="产品工艺路线" engineer={engineer}>
            {revisions.length === 0 && <p className={panel}>请从产品模板建立已发布的产品版本。</p>}
            <section aria-label="产品版本" className="grid gap-3 md:grid-cols-2">
                {revisions.map((revision) => (
                    <article key={revision.id} className={panel}>
                        <h2 className="font-semibold">
                            <Link className={linkStyle} href={routesUrl + '/' + revision.id}>
                                {revision.code} · {revision.name} · {revision.revision}
                            </Link>
                        </h2>
                        <p>
                            {revision.published ? '已发布 V' + revision.published.version + ' · ' + (revision.published.source === 'trial' ? '试制' : 'ERP BOM') : '暂无已发布路线'}
                            {revision.has_draft && ' · 有草稿'}
                        </p>
                    </article>
                ))}
            </section>
        </RoutingShell>
    );
}

Routes.layout = routingLayout;
