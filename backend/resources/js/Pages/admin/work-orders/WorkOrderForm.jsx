import ResourceForm from '../../../components/ResourceForm';
import { woFields } from './fields';

export const WO_FORM_INITIAL = {
    order_no: '', customer_order_no: '', customer_id: '', line_id: '', product_type_id: '',
    product_revision_id: '',
    bom_template_ids: [],
    planned_qty: '', unit_price: '', counting_source: 'operator', priority: 0, planned_start_at: '', due_date: '', description: '', custom_fields: {},
};

// THE work-order create form — the full Create page and the planner's
// "+ New order" modal both render this, so a field added here (or in
// woFields) shows up in both places.
//
// `stay` posts a `stay` flag the controller answers with back() instead of
// redirecting to the work-orders index — the caller keeps its page (planner).
//
// `action` is what lets the supervisor tree render the same form: same fields,
// posted to /supervisor/work-orders so the request stays in its own section.
export default function WorkOrderForm({ action = '/admin/work-orders', lines = [], productTypes = [], customers = [], bomTemplates = [], productRevisions = [], customFields = [], cancelHref, onCancel, onSuccess, stay = false, initial = {} }) {
    const onlyProduct = productTypes.length === 1 && productTypes[0].unit_controlled ? productTypes[0] : null;
    const revisions = onlyProduct ? productRevisions.filter((r) => String(r.product_type_id) === String(onlyProduct.id)) : [];
    const defaults = onlyProduct ? {
        product_type_id: String(onlyProduct.id),
        line_id: lines.length === 1 ? String(lines[0].id) : '',
        product_revision_id: revisions.length === 1 ? String(revisions[0].id) : '',
    } : {};
    return (
        <ResourceForm
            action={action}
            method="post"
            fields={woFields(lines, productTypes, { customers, bomTemplates, productRevisions })}
            customFields={customFields}
            initial={{ ...WO_FORM_INITIAL, ...defaults, ...(stay ? { stay: 1 } : {}), ...initial }}
            submitLabel="Create"
            cancelHref={cancelHref}
            onCancel={onCancel}
            onSuccess={onSuccess}
        />
    );
}
