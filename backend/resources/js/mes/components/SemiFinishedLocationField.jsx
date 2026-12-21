import React, { useState } from 'react';
import { Link } from 'react-router-dom';
import { LockKeyhole } from 'lucide-react';
import { useAuth } from '../lib/auth.jsx';
import { canAccessPage, pages } from '../lib/navigation.js';
import Button from './ui/Button.jsx';
import InlineAlert from './ui/InlineAlert.jsx';
import Input from './ui/Input.jsx';

export function NoSemiFinishedLocations() {
    const auth = useAuth();
    const path = '库存查询 → 库位管理';
    return <InlineAlert tone="warning" title="暂无可用的半成品库位">
        {canAccessPage(pages.inventory, auth)
            ? <>请前往 <Link className="font-semibold underline" to="/warehouse/inventory?tab=bins">{path}</Link></>
            : <>请联系仓库管理员，在「{path}」</>}
        创建或启用半成品仓及其非隔离库位。
    </InlineAlert>;
}

export default function SemiFinishedLocationField({ locations, busy = false }) {
    const [input, setInput] = useState(null);
    if (!locations.length) return <NoSemiFinishedLocations />;

    const single = locations.length === 1;
    const code = input ?? (single ? locations[0].code : '');
    const selected = locations.find((location) => location.code === code.trim());
    const multipleWarehouses = locations.some((location) => location.warehouse_id !== locations[0].warehouse_id);
    const target = multipleWarehouses ? selected : locations[0];

    return <>
        <div className="flex flex-wrap items-center gap-2 break-all" aria-live="polite">
            <LockKeyhole size={15} aria-hidden="true" />
            <span className="mes-muted">目标仓库</span>
            <strong>{[target?.warehouse_name, target?.warehouse_code].filter(Boolean).join(' · ') || '半成品仓（按库位自动匹配）'}</strong>
        </div>
        <Input name="location_code" label="半成品库位码" scanner autoFocus autoComplete="off" required maxLength={128}
            readOnly={busy} value={code} onChange={(event) => setInput(event.target.value)}
            onFocus={(event) => event.currentTarget.select()} placeholder="扫描或输入半成品库位码"
            hint={single ? `仅可使用「${locations[0].code} · ${locations[0].name}」，核对后按回车确认。` : '可扫描库位码或点选下方库位，核对后确认入库。'} />
        {!single && <div role="group" aria-label="可用半成品库位" className="mes-button-row max-h-48 overflow-y-auto">
            {locations.map((location) => (
                <Button key={location.id} variant={location === selected ? 'primary' : 'secondary'} disabled={busy}
                    aria-pressed={location === selected} className="whitespace-normal break-all" onClick={(event) => {
                        setInput(location.code);
                        event.currentTarget.form.elements.namedItem('location_code').focus();
                    }}>
                    {[location.code, location.name, multipleWarehouses && location.warehouse_name].filter(Boolean).join(' · ')}
                </Button>
            ))}
        </div>}
    </>;
}
