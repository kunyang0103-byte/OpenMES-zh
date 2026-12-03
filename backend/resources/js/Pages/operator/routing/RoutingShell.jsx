import { Head, Link, usePage } from '@inertiajs/react';
import ShopfloorShell from '../../../components/operator/ShopfloorShell';

export const actionsUrl = '/operator/standard-actions';
export const routesUrl = '/operator/product-routes';
export const field = 'block w-full rounded-md border border-om-line bg-om-card px-3 py-2 text-om-ink';
export const panel = 'rounded-lg border border-om-line bg-om-card p-4 space-y-3';
export const linkStyle = 'text-om-accent hover:underline';
export const labelStyle = 'block space-y-1 text-sm';

export default function RoutingShell({ title, engineer = true, wide = false, children }) {
    const { errors = {} } = usePage().props;
    const messages = [...new Set(Object.values(errors))];
    return (
        <main className={`mx-auto space-y-4 px-4 pb-10 ${wide ? 'max-w-[1680px]' : 'max-w-6xl'}`}>
            <Head title={title} />
            <nav className="flex flex-wrap items-center gap-4 text-sm" aria-label="工艺配置">
                {engineer && <Link className={linkStyle} href={actionsUrl}>标准动作库</Link>}
                <Link className={linkStyle} href={routesUrl}>产品工艺路线</Link>
                <Link className={linkStyle} href="/operator/execution?area=setup">计划与授权</Link>
            </nav>
            <h1 className="text-2xl font-semibold">{title}</h1>
            {messages.length > 0 && (
                <ul role="alert" className="rounded-lg border border-red-400 bg-red-50 p-3 text-red-800">
                    {messages.map((message) => <li key={message}>{message}</li>)}
                </ul>
            )}
            {children}
        </main>
    );
}

export const routingLayout = (page) => <ShopfloorShell>{page}</ShopfloorShell>;

export function Field({ label, children }) {
    return <label className={labelStyle}><span>{label}</span>{children}</label>;
}

export function Select({ label, value, onChange, options, empty = '请选择', required, disabled }) {
    return (
        <Field label={label}>
            <select className={field} value={value ?? ''} onChange={(event) => onChange(event.target.value)}
                required={required} disabled={disabled}>
                <option value="">{empty}</option>
                {options.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}
            </select>
        </Field>
    );
}

export function options(rows, label = (row) => row.name) {
    return rows.map((row) => ({ value: row.id, label: label(row) }));
}

export function uniqueId(prefix) {
    const seed = globalThis.crypto?.randomUUID?.().replaceAll('-', '') ?? Date.now().toString(36) + Math.random().toString(36).slice(2);
    return prefix + '_' + seed;
}
