import { formatDateTime } from '../../lib/i18n';

export default function ErpSnapshotWarning({ warning }) {
    if (!warning) return null;
    return (
        <p role="status" className="rounded-om border border-om-line bg-om-card p-3 text-sm">
            {warning.condition === 'missing' ? '当前业务暂缺 ERP 只读快照，请联系负责同步的经办人。' : (
                <>
                    {warning.condition === 'stale' ? 'ERP 只读快照已过时。' : '最近一次 ERP 读取失败。'}
                    {'当前使用上次成功快照，源数据时间 '}{formatDateTime(warning.snapshotAt)}。
                </>
            )}
        </p>
    );
}
