import { Link } from '@inertiajs/react';
import { useStationReceipts } from '../../lib/stationOperation';

export function StationDraftStatus({ form }) {
    if (form.pending && form.expired) return <p role="status" className="text-sm text-om-muted">暂存内容已过期，请先核对原操作记录。</p>;
    if (form.pending) return <p role="status" className="text-sm text-om-muted">待确认提交结果。恢复连接后，请核对原操作。</p>;
    if (form.hasDraft) return <p role="status" className="text-sm text-om-muted">本标签页已暂存录入内容。</p>;
    return null;
}

export default function StationRecovery({ group }) {
    const { pending, attempts, check, clear } = useStationReceipts(group);
    if (pending.length === 0) return null;
    const status = {
        unknown: '服务器暂无收据。核对表单后可再次确认提交。',
        unavailable: '暂时无法核对收据，请检查连接和登录状态。',
        'actor-changed': '请切回原录入人员的账号核对。',
    };

    return (
        <section className="rounded-om border border-om-line bg-om-card p-3 text-sm space-y-2" aria-live="polite">
            {pending.map(({ key, title, operation, redirect, expired }) => (
                <div key={operation}>
                    <strong className="mr-2">{title}</strong>
                    {redirect ? (
                        <Link href={redirect} className="text-om-accent underline" onClick={() => clear(key)}>
                            服务器已保存，查看记录
                        </Link>
                    ) : (
                        !navigator.onLine ? '连接中断，待恢复。' : expired && attempts[operation] === 'unknown' ? (
                            <>
                                {'暂存内容已过期。服务器暂无收据，请先核对业务记录。'}
                                <button type="button" className="ml-2 text-om-accent underline" onClick={() => clear(key)}>
                                    清除过期录入
                                </button>
                            </>
                        ) : status[attempts[operation]] || '待核对服务器收据。'
                    )}
                </div>
            ))}
            {pending.some((entry) => !entry.redirect) && (
                <button type="button" className="text-om-accent underline" onClick={check} disabled={!navigator.onLine}>
                    核对提交状态
                </button>
            )}
        </section>
    );
}
