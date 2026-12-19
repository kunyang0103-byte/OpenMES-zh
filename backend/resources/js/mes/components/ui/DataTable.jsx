import React, { useMemo, useState } from 'react';
import { ArrowDown, ArrowDownUp, ArrowUp } from 'lucide-react';
import Button from './Button.jsx';
import EmptyState from './EmptyState.jsx';
import Input from './Input.jsx';
import ContextMenu, { useContextMenu } from '../workbench/ContextMenu.jsx';

const collator = new Intl.Collator('zh-CN', { numeric: true, sensitivity: 'base' });
const defaultRowKey = (row) => row.id;

function columnValue(column, row) {
    if (column.value) return column.value(row);
    const value = row[column.key];
    return typeof value === 'object' ? undefined : value;
}

function decimal(value) {
    if (typeof value === 'number') return value;
    if (typeof value === 'string' && /^[+-]?(?:\d+\.?\d*|\.\d+)$/.test(value.trim())) return Number(value);
    return NaN;
}

function compare(a, b, numeric) {
    const left = decimal(a);
    const right = decimal(b);
    if (Number.isFinite(left) && Number.isFinite(right)) {
        // Quantities use decimal magnitude. Dotted text identifiers keep natural order (1.2, 1.10).
        if (numeric || left < 0 || right < 0) return left - right;
    }
    return collator.compare(a, b);
}

/**
 * @typedef {{key: string, label: string, value?: (row: object) => unknown,
 *   render?: (row: object) => React.ReactNode, sortable?: boolean,
 *   searchable?: boolean, numeric?: boolean, nowrap?: boolean}} Column
 * @param {{columns: Column[], rows?: object[], loading?: boolean, searchable?: boolean,
 *   label?: string, rowKey?: (row: object) => string | number,
 *   rowMenu?: (row: object) => Array<object|string>, onRowOpen?: (row: object) => void,
 *   isRowSelected?: (row: object) => boolean, emptyTitle?: string, emptyDescription?: string,
 *   emptyActions?: React.ReactNode}} props
 *
 * rowMenu adds the workbench right-click / Shift+F10 menu to every row;
 * onRowOpen runs on double-click (the studio's "open in drawer" gesture).
 */
export default function DataTable({
    columns, rows = [], loading = false, searchable = true, label = '记录列表', rowKey = defaultRowKey,
    rowMenu, onRowOpen, isRowSelected, emptyTitle = '暂无记录', emptyDescription, emptyActions,
}) {
    const menu = useContextMenu();
    const [query, setQuery] = useState('');
    const [sort, setSort] = useState(null);
    const term = searchable ? query.trim().toLowerCase() : '';
    const sortable = useMemo(() => new Set(columns.filter((column) => column.sortable !== false
        && (!column.render || column.value || rows.some((row) => columnValue(column, row) != null)))), [columns, rows]);

    const visibleRows = useMemo(() => {
        const filtered = term ? rows.filter((row) => columns.some((column) => (
            column.searchable !== false && String(columnValue(column, row) ?? '').toLowerCase().includes(term)
        ))) : rows;
        const column = columns.find((item) => sortable.has(item) && item.key === sort?.key);
        if (!column) return filtered;

        const numeric = column.numeric || rows.some((row) => typeof columnValue(column, row) === 'number');
        return [...filtered].sort((left, right) => {
            const a = columnValue(column, left);
            const b = columnValue(column, right);
            if (a == null) return b == null ? 0 : 1;
            if (b == null) return -1;
            const order = compare(a, b, numeric);
            return sort.direction === 'ascending' ? order : -order;
        });
    }, [rows, columns, sortable, term, sort]);

    function sortBy(key) {
        setSort((previous) => ({
            key, direction: previous?.key === key && previous.direction === 'ascending' ? 'descending' : 'ascending',
        }));
    }

    return (
        <div className="mes-table">
            {searchable && (
                <div className="mes-table__filters">
                    <Input type="search" aria-label={`搜索${label}`} placeholder="搜索记录" value={query} onChange={(event) => setQuery(event.target.value)} />
                </div>
            )}
            <div className="mes-table__scroll" aria-busy={loading}>
                <table aria-label={label}>
                    <thead>
                        <tr>
                            {columns.map((column) => {
                                const direction = sortable.has(column) && sort?.key === column.key ? sort.direction : undefined;
                                const Icon = direction === 'ascending' ? ArrowUp : direction === 'descending' ? ArrowDown : ArrowDownUp;
                                return (
                                    <th key={column.key} scope="col" aria-sort={direction}
                                        className={[column.numeric && 'mes-table__number', column.nowrap && 'whitespace-nowrap'].filter(Boolean).join(' ')}>
                                        {!sortable.has(column) ? column.label : (
                                            <button type="button" onClick={() => sortBy(column.key)}>{column.label}<Icon size={14} aria-hidden="true" /></button>
                                        )}
                                    </th>
                                );
                            })}
                        </tr>
                    </thead>
                    <tbody>
                        {loading && Array.from({ length: 4 }, (_, index) => (
                            <tr key={index} aria-hidden="true">
                                {columns.map(({ key }) => <td key={key}><span className="mes-skeleton" /></td>)}
                            </tr>
                        ))}
                        {!loading && visibleRows.map((row) => {
                            const items = rowMenu?.(row);
                            const selected = isRowSelected?.(row);
                            return (
                            <tr
                                key={rowKey(row)}
                                aria-selected={isRowSelected ? Boolean(selected) : undefined}
                                tabIndex={items?.length ? 0 : undefined}
                                title={items?.length ? '右键或 Shift+F10 打开操作菜单' : undefined}
                                onContextMenu={items?.length ? (event) => menu.open(event, items) : undefined}
                                onKeyDown={items?.length ? (event) => {
                                    if (event.target === event.currentTarget) menu.keyboard(items)(event);
                                } : undefined}
                                onDoubleClick={onRowOpen ? (event) => {
                                    if (!event.target.closest?.('button, a, input, select, textarea, label')) onRowOpen(row);
                                } : undefined}
                            >
                                {columns.map((column) => (
                                    <td key={column.key} className={[column.numeric && 'mes-table__number', column.nowrap && 'whitespace-nowrap'].filter(Boolean).join(' ')}>
                                        {column.render ? column.render(row) : columnValue(column, row) ?? '—'}
                                    </td>
                                ))}
                            </tr>
                            );
                        })}
                        {!loading && !visibleRows.length && (
                            <tr><td colSpan={columns.length}><EmptyState title={term ? '未找到匹配记录' : emptyTitle}
                                description={term ? '换个关键词，或清空搜索查看全部记录。' : emptyDescription}
                                actions={term ? <Button variant="secondary" onClick={() => setQuery('')}>清空搜索</Button> : emptyActions} /></td></tr>
                        )}
                    </tbody>
                </table>
            </div>
            {loading && <span className="sr-only" role="status">正在加载记录</span>}
            <ContextMenu {...menu.props} />
        </div>
    );
}
