import { useState } from 'react';
import CreateTemplateDrawer from '../process-templates/CreateDrawer';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Button, Icon } from '@openmes/ui';
import AppDataTable from '../../../components/AppDataTable';
import ResourceFormDrawer, { useResourceDrawer } from '../../../components/ResourceFormDrawer';
import { PRODUCT_TYPE_FIELDS, productTypeInitial } from './fields';
import AppLayout from '../../../layouts/AppLayout';
import CustomFieldsDisplay from '../../../components/CustomFieldsDisplay';
// Explicit extension: `components/engineeringDocuments.js` (the helper module)
// differs only in case, so an extensionless import resolves to the wrong file on a
// case-insensitive filesystem (macOS) and breaks the build.
import EngineeringDocuments from '../../../components/EngineeringDocuments.jsx';
import { __ } from '../../../lib/i18n';
import PageTrail from '../../../components/PageTrail';
import { lifecycleLabel } from '../product-revisions/fields';

const WO_STATUS_LABELS = {
    PENDING:     'Pending',
    ACCEPTED:    'Accepted',
    IN_PROGRESS: 'In Progress',
    BLOCKED:     'Blocked',
    PAUSED:      'Paused',
    CHANGE_HOLD: 'Change hold',
    DONE:        'Done',
    REJECTED:    'Rejected',
    CANCELLED:   'Cancelled',
};

const WO_STATUS_STYLES = {
    PENDING:     'bg-om-downtime-bg text-om-downtime',
    IN_PROGRESS: 'bg-om-chip text-om-accent',
    COMPLETED:   'bg-om-running-bg text-om-running',
    BLOCKED:     'bg-om-blocked-bg text-om-blocked',
    DONE:        'bg-om-running-bg text-om-running',
    REJECTED:    'bg-om-blocked-bg text-om-blocked',
    CANCELLED:   'bg-om-line2 text-om-muted',
    ACCEPTED:    'bg-om-chip text-om-accent',
    PAUSED:      'bg-om-downtime-bg text-om-downtime',
    CHANGE_HOLD: 'bg-om-downtime-bg text-om-downtime',
};

const SERIAL_STATUS_STYLES = {
    in_production: 'bg-om-chip text-om-accent',
    completed:    'bg-om-running-bg text-om-running',
    scrapped:     'bg-om-blocked-bg text-om-blocked',
    shipped:      'bg-om-line2 text-om-muted',
};

function trimQty(val) {
    if (val == null) return '0';
    return parseFloat(Number(val).toFixed(4)).toString();
}

function ucWords(str) {
    if (!str) return '—';
    return str.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
}

const linkButton = 'inline-flex items-center justify-center gap-2 rounded-om-sm border border-om-line bg-om-card px-3 py-2 text-[12px] font-medium text-om-ink transition-colors hover:bg-om-chip';

function SetupLink({ icon, href, children, detail, onClick }) {
    const content = <>
        <Icon name={icon} size={16} className="shrink-0 text-om-muted" />
        <span className="min-w-0 flex-1 text-[13px]">{children}</span>
        {detail != null && <span className="shrink-0 font-mono text-[11px] text-om-muted">{detail}</span>}
    </>;
    const className = 'flex min-w-0 items-center gap-3 rounded-om-sm px-3 py-2.5';
    return href
        ? <Link href={href} onClick={onClick} className={className + ' transition-colors hover:bg-om-chip'}>
            {content}<Icon name="chevron-right" size={14} className="shrink-0 text-om-faint" />
        </Link>
        : <span className={className + ' text-om-muted'}>{content}</span>;
}

export default function ProductTypeShow({
    productType,
    recentWorkOrders = [],
    componentsUsed = [],
    serials = { total: 0, status_counts: {}, recent: [] },
    customFields = [],
    setup = {},
    routing = [],
    unassignedRevisions = [],
    canManageProducts,
    canCreateTemplate,
    canDesignRoutes = false,
    canViewEngineeringDocuments = true,
}) {
    const { props: { auth }, url } = usePage();
    const admin = canManageProducts ?? auth?.user?.roles?.includes('Admin');
    const canCreate = canCreateTemplate ?? admin;
    const tabs = auth?.user?.accessibleTabs ?? [];
    const canAccess = (tab) => admin || tabs.includes(tab);
    const drawer = useResourceDrawer();
    const [creatingTemplate, setCreatingTemplate] = useState(false);
    const openTemplate = e => { e.preventDefault(); setCreatingTemplate(true); };
    const [selection, select] = useState(() => {
        const revision = new URLSearchParams(url.split('?')[1]).get('revision');
        return revision ? 'revision-' + revision : '';
    });
    const templates = productType.process_templates ?? [];
    const templatesUrl = `/admin/product-types/${productType.id}/process-templates`;
    const templateCount = templates.length;
    const workOrderCount = productType.work_order_count ?? recentWorkOrders.length;
    const totalWorkOrders = productType.total_work_order_count ?? workOrderCount;
    const serialStatusCounts = serials.status_counts ?? {};
    const effective = routing.filter((row) => row.is_effective ?? row.status === 'released')
        .filter((row) => templates.some((template) => template.id === row.process_template_id));
    const drafts = canDesignRoutes && !effective.length ? routing.filter((row) => row.status === 'draft') : [];
    const revisionsForSetup = effective.length ? effective : drafts;
    const legacy = routing.length === 0 ? templates.filter((template) => template.is_active) : [];
    const choices = revisionsForSetup.length > 0
        ? revisionsForSetup.map((row) => {
            const template = templates.find(({ id }) => id === row.process_template_id);
            return { row, template, value: 'revision-' + row.id, label: `${row.revision_code} · ${template.name} v${template.version}` };
        })
        : legacy.map((template) => ({ template, value: 'template-' + template.id, label: `${template.name} v${template.version}` }));
    const selected = choices.find(({ value }) => value === selection) ?? (choices.length === 1 ? choices[0] : null);
    const selectedTemplate = selected?.template;
    const selectedRoute = selected?.row;
    const templateUrl = (template) => `${templatesUrl}/${template.id}`;
    const phaseUrl = selectedRoute?.show_url ?? (selectedTemplate && templateUrl(selectedTemplate));
    const createUrl = !templateCount && canCreate ? templatesUrl + '/create' : undefined;
    const openDraft = canDesignRoutes && selectedRoute?.has_draft;
    const processSection = (section, draft = openDraft) => {
        if (!phaseUrl) return undefined;
        const [path, query] = phaseUrl.split('?');
        const params = new URLSearchParams(query);
        params.set('section', section);
        if (draft) params.set('version', '0');
        return path + '?' + params;
    };
    const bomUrl = selectedRoute?.has_draft || selectedRoute?.latest_version
        ? processSection('bom')
        : selectedTemplate && canAccess('production') && templateUrl(selectedTemplate) + '/bom';
    const steps = selectedRoute?.view_step_count ?? selectedRoute?.step_count ?? selectedTemplate?.steps_count ?? selectedTemplate?.steps?.length;
    const assigned = selectedRoute?.view_assigned_station_count ?? selectedRoute?.assigned_station_count
        ?? selectedTemplate?.assigned_station_count ?? selectedTemplate?.steps?.filter((step) => step.workstation_id).length;
    const stationSteps = openDraft ? selectedRoute.draft_step_count : steps;
    const stationAssigned = openDraft ? selectedRoute.draft_assigned_station_count : assigned;
    const stationCount = stationSteps == null || stationAssigned == null ? undefined : `${stationAssigned}/${stationSteps}`;

    const handleToggleActive = () => {
        router.post(`/admin/product-types/${productType.id}/toggle-active`, {}, { preserveScroll: true });
    };

    return (
        <>
            <Head title={__("Product Type Details")} />

            {/* Breadcrumbs */}
            <PageTrail append={[{ label: productType.name }]} />

            <div className="w-full px-4 py-5 sm:px-6 sm:py-6">
                <header className="mb-5 flex flex-col justify-between gap-4 xl:flex-row">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-3">
                            {productType.image_url && <img src={productType.image_url} alt={productType.name} className="size-12 rounded-om-sm border border-om-line object-cover" />}
                            <h1 className="text-[26px] font-semibold tracking-tight text-om-ink break-words">{productType.name}</h1>
                            <span className={`rounded-full px-2.5 py-1 font-mono text-[10px] uppercase ${productType.is_active ? 'bg-om-running-bg text-om-running' : 'bg-om-chip text-om-muted'}`}>{__(productType.is_active ? 'Active' : 'Inactive')}</span>
                        </div>
                        <div className="mt-2 flex flex-wrap items-center gap-3 text-xs text-om-muted">
                            <span className="font-mono">{productType.code}</span>
                            {productType.unit_of_measure && <span>{__('Unit')}: {productType.unit_of_measure}</span>}
                            <span className="inline-flex items-center gap-1.5"><Icon name="workflow" size={14} />{__('Process Templates')}: {templateCount}</span>
                            <span className="inline-flex items-center gap-1.5"><Icon name="clipboard-list" size={14} />{__('Work Orders')}: {totalWorkOrders}</span>
                        </div>
                        {productType.description && <p className="mt-2 text-sm text-om-muted">{productType.description}</p>}
                    </div>
                    <div className="flex flex-wrap items-start gap-2">
                        <Link href="/admin/product-types" className={linkButton}><Icon name="arrow-left" size={14} />{__('Back')}</Link>
                        {admin && <>
                            <Button size="sm" variant="outline" onClick={() => drawer.edit(productType)} leftIcon={<Icon name="pencil" size={14} />}>{__('Edit Product Type')}</Button>
                            <Button size="sm" variant="outline" onClick={handleToggleActive} leftIcon={<Icon name={productType.is_active ? 'circle-slash' : 'circle-check'} size={14} />}>{__(productType.is_active ? 'Deactivate' : 'Activate')}</Button>
                        </>}
                    </div>
                </header>

                <details open className="group/setup mb-4 rounded-om border border-om-line bg-om-card">
                    <summary className="flex cursor-pointer list-none items-center gap-2 px-5 py-4 [&::-webkit-details-marker]:hidden">
                        <Icon name="list-checks" size={17} className="text-om-muted" />
                        <h2 className="flex-1 text-[15px] font-semibold">{__('Prepare this product for production')}</h2>
                        <Icon name="chevron-down" size={16} className="text-om-muted transition-transform group-open/setup:rotate-180" />
                    </summary>
                    <div className="border-t border-om-line px-2 py-2 sm:px-3">
                        <p className="px-3 py-2 text-xs text-om-muted">{__('Follow these links to configure the product. A BOM is optional; assign stations only when using station routing.')}</p>
                        {choices.length > 1 && <label className="flex flex-wrap items-center gap-2 px-3 py-2 text-sm">
                            <span>{__(revisionsForSetup.length ? 'Product Revision' : 'Process Template')}</span>
                            <select value={selected?.value ?? ''} onChange={(event) => select(event.target.value)}
                                className="max-w-full rounded-om-sm border border-om-line bg-om-card px-2 py-1.5">
                                <option value="">{__('Select a revision or template')}</option>
                                {choices.map(({ value, label }) => <option key={value} value={value}>{label}</option>)}
                            </select>
                        </label>}
                        {unassignedRevisions.length > 0 && <p className="px-3 py-2 text-xs text-om-muted">
                            {__('Open a process template to associate an unassigned product revision.')}
                        </p>}
                        {!unassignedRevisions.length && !choices.length && templateCount > 0 && <p className="px-3 py-2 text-xs text-om-muted">
                            {__('Choose a process template below to view its production steps.')}
                        </p>}
                        <div className="grid grid-cols-1 lg:grid-cols-2">
                            {admin && <SetupLink icon="clock" href="/settings/system?tab=general" detail={setup.timezone}>{__('Check plant timezone')}</SetupLink>}
                            {(phaseUrl || createUrl) && <SetupLink icon="workflow" href={processSection('steps') ?? createUrl} onClick={createUrl ? openTemplate : undefined} detail={openDraft ? selectedRoute.draft_step_count : steps}>{__('Define the process steps')}</SetupLink>}
                            {bomUrl && <SetupLink icon="layers" href={bomUrl} detail={selectedRoute?.bom_count ?? (!selectedRoute?.latest_version && !selectedRoute?.has_draft ? selectedTemplate?.bom_count : undefined)}>{__('Configure the BOM')}</SetupLink>}
                            {canAccess('materials') && <SetupLink icon="package-plus" href="/admin/materials">{__('Receive the materials required by the BOM')}</SetupLink>}
                            {(canDesignRoutes || canAccess('production')) && <SetupLink icon="factory" href="/admin/lines">{__('Create the line and its workstations')}</SetupLink>}
                            {phaseUrl && <SetupLink icon="monitor" href={processSection('workstations')} detail={stationCount}>{__('Assign a workstation to each process step')}</SetupLink>}
                            {canAccess('admin') && <SetupLink icon="users" href="/admin/users">{__('Configure operator accounts and assignments')}</SetupLink>}
                            {canAccess('orders') && <SetupLink icon="clipboard-plus" href="/admin/work-orders">{__('Create a work order')}</SetupLink>}
                            {canAccess('schedule') && <SetupLink icon="calendar-days" href="/admin/schedule">{__('Plan the production start')}</SetupLink>}
                        </div>
                        {(canDesignRoutes || canAccess('production')) && setup.lines?.length > 0 && <div className="mt-2 flex flex-wrap items-center gap-2 border-t border-om-line px-3 pt-3 pb-2 text-xs text-om-muted">
                            {__('Lines')}:
                            {setup.lines.map(line => <Link key={line.id} className={linkButton} href={`/admin/lines/${line.id}`}><Icon name="factory" size={13} />{line.name}</Link>)}
                        </div>}
                    </div>
                </details>
                <div className="mb-6">
                    <CustomFieldsDisplay definitions={customFields} values={productType.custom_fields ?? {}} />
                </div>

                <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                    {/* Process Templates */}
                    <div className="min-w-0 rounded-om border border-om-line bg-om-card p-5">
                        <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
                            <h2 className="text-[15px] font-semibold text-om-ink">{__("Process Templates")}</h2>
                            <div className="flex gap-2">
                                <Link
                                    href={`/admin/product-types/${productType.id}/process-templates`}
                                    className={linkButton}
                                >
                                    {__("View All")}
                                </Link>
                                {canCreate && <Link
                                    href={templatesUrl + '/create'} onClick={openTemplate}
                                    className="inline-flex items-center gap-2 rounded-om-sm bg-om-ink px-3 py-2 text-[12px] font-semibold text-om-on-ink hover:bg-om-ink-hover"
                                >
                                    <Icon name="plus" size={16} className="shrink-0" />
                                    {__("Create")}
                                </Link>}
                            </div>
                        </div>

                        {templates.length > 0 ? (
                            <div className="space-y-2">
                                {templates.map((template) => {
                                    const revisions = routing.filter((row) => row.process_template_id === template.id);
                                    const contextual = selectedRoute?.process_template_id === template.id ? selectedRoute : null;
                                    const route = contextual ?? (revisions.length === 1 ? revisions[0] : null);
                                    const url = route?.show_url ?? template.show_url ?? templateUrl(template);
                                    const count = route?.view_step_count ?? route?.step_count
                                        ?? (revisions.length === 0 ? template.steps_count ?? template.steps?.length : null);
                                    return (
                                        <div key={template.id} className="rounded-om-sm bg-om-panel">
                                            <Link href={url} className="flex items-start justify-between gap-2 rounded-om-sm p-3 hover:bg-om-chip">
                                                <div className="min-w-0">
                                                    <div className="mb-1 flex flex-wrap items-center gap-2">
                                                        <p className="font-medium text-om-ink">{template.name}</p>
                                                        <span className={`rounded-full px-2 py-1 text-xs font-medium ${template.is_active ? 'bg-om-running-bg text-om-running' : 'bg-om-chip text-om-muted'}`}>
                                                            {__(template.is_active ? 'Active' : 'Inactive')}
                                                        </span>
                                                    </div>
                                                    <p className="text-xs text-om-muted">
                                                        {__('Version')} {template.version}
                                                        {route && <> &bull; {route.revision_code}</>}
                                                        {count != null && <> &bull; {__(':count steps', { count })}</>}
                                                        {route?.has_draft && <> &bull; {__('Draft')}</>}
                                                        {route?.latest_version > 0 && <> &bull; {__('Published')} V{route.latest_version}</>}
                                                    </p>
                                                </div>
                                                <Icon name="chevron-right" size={16} className="shrink-0 text-om-faint" />
                                            </Link>
                                            {revisions.length > 1 && <ul className="flex flex-wrap gap-2 px-3 pb-3 text-xs">
                                                {revisions.map((revision) => <li key={revision.id}>
                                                    <Link className="text-om-accent hover:underline" href={revision.show_url}>
                                                        {revision.revision_code} · {lifecycleLabel(revision.status)} · {__(':count steps', { count: revision.view_step_count ?? revision.step_count })}
                                                    </Link>
                                                </li>)}
                                            </ul>}
                                        </div>
                                    );
                                })}
                            </div>
                        ) : (
                            <div className="text-center py-8 bg-om-panel rounded-om-sm">
                                <Icon name="file-text" size={24} className="mx-auto mb-3 text-om-faint" />
                                <p className="text-om-muted mb-2">{__("No process templates yet")}</p>
                                <p className="text-sm text-om-muted">{__("Process templates define how this product is manufactured.")}</p>
                            </div>
                        )}
                    </div>

                    {/* Recent Work Orders */}
                    <div className="min-w-0 rounded-om border border-om-line bg-om-card p-5">
                        <h2 className="text-[15px] font-semibold text-om-ink mb-4">{__("Recent Work Orders")}</h2>
                        {recentWorkOrders.length > 0 ? (
                            <>
                                <div className="space-y-2">
                                    {recentWorkOrders.map((wo) => (
                                        <div key={wo.id} className="p-3 bg-om-panel rounded-om-sm">
                                            <div className="flex items-start justify-between">
                                                <div className="flex-1">
                                                    <p className="font-medium text-om-ink">{wo.work_order_number}</p>
                                                    <p className="text-sm text-om-muted">{wo.product_name}</p>
                                                    <p className="text-xs text-om-muted mt-1">
                                                        {__("Quantity:")} {wo.planned_qty} | {wo.created_at ? wo.created_at.substring(0, 16).replace('T', ' ') : '—'}
                                                    </p>
                                                </div>
                                                <span className={`px-2 py-1 text-xs font-medium rounded-full ${WO_STATUS_STYLES[wo.status] ?? 'bg-om-chip text-om-ink'}`}>
                                                    {__(WO_STATUS_LABELS[wo.status] ?? wo.status)}
                                                </span>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                                {totalWorkOrders > 10 && (
                                    <p className="text-sm text-om-muted text-center mt-4">
                                        {__("Showing 10 most recent of :total total work orders", { total: totalWorkOrders })}
                                    </p>
                                )}
                            </>
                        ) : (
                            <div className="text-center py-8 bg-om-panel rounded-om-sm">
                                <Icon name="clipboard-list" size={24} className="mx-auto mb-3 text-om-faint" />
                                <p className="text-om-muted">{__("No work orders yet")}</p>
                            </div>
                        )}
                    </div>
                </div>

                {/* Components & serials used */}
                <div className="mt-6">
                    <h2 className="text-[15px] font-semibold text-om-ink mb-1">{__('Components & serials used')}</h2>
                    <p className="text-sm text-om-muted mb-4">
                        {__("Materials actually consumed and serialized units produced across this product's work orders.")}
                    </p>

                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
                        {/* Components consumed */}
                        <div className="min-w-0 rounded-om border border-om-line bg-om-card p-5">
                            <h3 className="text-sm font-semibold text-om-muted uppercase tracking-wide mb-4">
                                {__('Components consumed')} ({componentsUsed.length})
                            </h3>
                            {componentsUsed.length > 0 ? (
                                <AppDataTable
                                    data={componentsUsed}
                                    searchable={false}
                                    columnToggle={false}
                                    paginated={false}
                                    bodyMaxHeight="none"
                                    columns={[
                                        { accessorKey: 'name', header: __('Material'), cell: ({ row }) => <Link href={`/admin/materials/${row.original.id}`} className="font-medium hover:underline">{row.original.name}<span className="block text-xs font-mono text-om-muted">{row.original.code}</span></Link> },
                                        { accessorKey: 'total_consumed', header: __('Consumed'), meta: { align: 'right' }, cell: ({ row }) => <span className="font-mono">{trimQty(row.original.total_consumed)} {row.original.unit_of_measure}</span> },
                                        { accessorKey: 'lot_count', header: __('Lots'), meta: { align: 'right' } },
                                    ]}
                                />
                            ) : (
                                <div className="text-center py-8 bg-om-panel rounded-om-sm">
                                    <p className="text-om-muted">{__('No material consumption recorded yet')}</p>
                                    <p className="text-sm text-om-muted mt-1">
                                        {__("Components appear here once lots are consumed against this product's batches.")}
                                    </p>
                                </div>
                            )}
                        </div>

                        {/* Serialized units */}
                        <div className="min-w-0 rounded-om border border-om-line bg-om-card p-5">
                            <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
                                <h3 className="text-sm font-semibold text-om-muted uppercase tracking-wide">
                                    {__('Serialized units')} ({serials.total ?? 0})
                                </h3>
                                {Object.keys(serialStatusCounts).length > 0 && (
                                    <div className="flex flex-wrap gap-1 justify-end">
                                        {Object.entries(serialStatusCounts).map(([status, count]) => (
                                            <span
                                                key={status}
                                                className={`px-2 py-0.5 rounded-full text-xs font-medium ${SERIAL_STATUS_STYLES[status] ?? 'bg-om-chip text-om-muted'}`}
                                            >
                                                {__(ucWords(status))}: {count}
                                            </span>
                                        ))}
                                    </div>
                                )}
                            </div>
                            {serials.recent && serials.recent.length > 0 ? (
                                <>
                                    <div className="space-y-2">
                                        {serials.recent.map((s) => (
                                            <Link
                                                key={s.id}
                                                href={`/admin/traceability?q=${encodeURIComponent(s.serial_no)}`}
                                                className="block p-3 bg-om-panel rounded-om-sm hover:bg-om-chip transition-colors"
                                            >
                                                <div className="flex items-start justify-between gap-2">
                                                    <div className="flex-1 min-w-0">
                                                        <p className="font-mono font-medium text-om-ink truncate">{s.serial_no}</p>
                                                        <p className="text-xs text-om-muted mt-0.5">
                                                            {s.work_order ?? '—'}
                                                            {s.batch && <> &bull; {s.batch}</>}
                                                        </p>
                                                    </div>
                                                    <span className={`px-2 py-1 text-xs font-medium rounded-full whitespace-nowrap ${SERIAL_STATUS_STYLES[s.status] ?? 'bg-om-chip text-om-muted'}`}>
                                                        {__(ucWords(s.status))}
                                                    </span>
                                                </div>
                                            </Link>
                                        ))}
                                    </div>
                                    {(serials.total ?? 0) > serials.recent.length && (
                                        <p className="text-sm text-om-muted text-center mt-4">
                                            {__('Showing :count most recent of :total units', { count: serials.recent.length, total: serials.total })}
                                        </p>
                                    )}
                                </>
                            ) : (
                                <div className="text-center py-8 bg-om-panel rounded-om-sm">
                                    <p className="text-om-muted">{__('No serialized units yet')}</p>
                                    <p className="text-sm text-om-muted mt-1">
                                        {__("Units registered against this product's work orders will be listed here.")}
                                    </p>
                                </div>
                            )}
                        </div>
                    </div>
                </div>

                {canViewEngineeringDocuments && <EngineeringDocuments entityType="product_type" entityId={productType.id} />}
                {canCreate && <CreateTemplateDrawer productType={productType} initialActive={Boolean(admin)} open={creatingTemplate} onClose={() => setCreatingTemplate(false)} />}
                {admin && <ResourceFormDrawer
                    {...drawer.props}
                    action="/admin/product-types"
                    fields={PRODUCT_TYPE_FIELDS}
                    initial={productTypeInitial}
                    customFields={customFields}
                    title={{ edit: __('Edit Product Type') }}
                />}
            </div>
        </>
    );
}

ProductTypeShow.layout = (page) => <AppLayout>{page}</AppLayout>;
