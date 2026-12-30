<?php

namespace App\Import\Importers;

use App\Import\AbstractEntityImporter;
use App\Services\CsvImport\WorkOrderImportService;
use Illuminate\Support\Facades\DB;

class WorkOrderImporter extends AbstractEntityImporter
{
    public function __construct(private WorkOrderImportService $service) {}

    public function key(): string
    {
        return 'work_orders';
    }

    public function label(): string
    {
        return __('Work orders');
    }

    public function description(): string
    {
        return __('Production orders, identified by order number. Any column can also be kept as a custom field on the order.');
    }

    public function fields(): array
    {
        return [
            'order_no' => ['label' => __('Order number'), 'required' => true, 'type' => 'text', 'aliases' => ['工单号', '工单编号', '工单编码', '生产工单号', '生产订单号', 'order no', 'orderno', 'order_number', 'wo_no', 'wo no', 'work_order', 'work order', 'nr zlecenia', 'numer zlecenia', 'zlecenie']],
            'quantity' => ['label' => __('Quantity'), 'required' => true, 'type' => 'number', 'description' => __('Planned quantity, greater than 0.'), 'aliases' => ['数量', '计划数量', '计划产量', '工单数量', 'qty', 'planned_qty', 'planned qty', 'amount', 'ilość', 'ilosc']],
            'product_name' => ['label' => __('Product name'), 'required' => false, 'type' => 'text', 'description' => __('Free text, stored on the order.'), 'aliases' => ['产品名称', '产品名', '品名', 'product', 'item', 'item name', 'produkt', 'nazwa produktu']],
            'line_code' => ['label' => __('Line code'), 'required' => false, 'type' => 'text', 'description' => __('Must match an existing production line code.'), 'aliases' => ['产线编码', '产线代码', '产线编号', '产线', '生产线编码', 'line', 'linecode', 'production_line', 'production line', 'linia']],
            'product_type_code' => ['label' => __('Product type code'), 'required' => false, 'type' => 'text', 'description' => __('Must match an existing product type code.'), 'aliases' => ['产品编码', '产品编号', '产品代码', '产品型号编码', '产品类型编码', '成品编码', 'product_type', 'product type', 'type code', 'type', 'kod produktu', 'indeks']],
            'priority' => ['label' => __('Priority'), 'required' => false, 'type' => 'integer', 'aliases' => ['优先级', '优先顺序', 'prio', 'priorytet']],
            'due_date' => ['label' => __('Due date'), 'required' => false, 'type' => 'date', 'aliases' => ['交期', '交货日期', '交付日期', '到期日', '截止日期', 'due date', 'duedate', 'deadline', 'target date', 'delivery_date', 'termin']],
            'description' => ['label' => __('Description'), 'required' => false, 'type' => 'text', 'aliases' => ['备注', '描述', '说明', 'desc', 'notes', 'comment', 'remarks', 'opis', 'uwagi']],
            'customer_order_no' => ['label' => __('Customer order number'), 'required' => false, 'type' => 'text', 'aliases' => ['客户订单号', '客户单号', 'customer order', 'customer_order', 'po number', 'nr zamówienia', 'zamówienie']],
            'unit_price' => ['label' => __('Unit price'), 'required' => false, 'type' => 'number', 'aliases' => ['单价', '价格', 'price', 'cena']],
        ];
    }

    public function allowsCustomFields(): bool
    {
        return true;
    }

    public function warnings(): array
    {
        return [
            __('Orders whose product type has an active process template get that process attached; the rest are created without one.'),
            __('Orders that are already done or cancelled are never updated.'),
        ];
    }

    public function options(): array
    {
        $period = $this->productionPeriod();

        $options = [
            $this->strategyOption($this->erpStrategyChoices()),
            ['key' => 'target_line_id', 'type' => 'line', 'label' => __('Assign all rows to line'), 'nullable' => true, 'help' => __('Overrides any line code column in the file.')],
        ];

        if ($period === 'weekly') {
            $options[] = ['key' => 'import_week', 'type' => 'number', 'label' => __('Week number'), 'min' => 1, 'max' => 53, 'nullable' => true];
        } elseif ($period === 'monthly') {
            $options[] = ['key' => 'import_month', 'type' => 'number', 'label' => __('Month number'), 'min' => 1, 'max' => 12, 'nullable' => true];
        }

        if ($period !== 'none') {
            $options[] = ['key' => 'production_year', 'type' => 'number', 'label' => __('Year'), 'min' => 2000, 'max' => 2100, 'default' => now()->year];
        }

        return $options;
    }

    public function optionRules(): array
    {
        return [
            'options.strategy' => ['nullable', 'in:update_or_create,skip_existing,error_on_duplicate'],
            'options.target_line_id' => ['nullable', 'integer', 'exists:lines,id'],
            'options.import_week' => ['nullable', 'integer', 'min:1', 'max:53'],
            'options.import_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'options.production_year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ];
    }

    public function sample(): array
    {
        return [
            'headers' => ['order_no', 'product_type_code', 'quantity', 'line_code', 'due_date', 'priority', 'description'],
            'rows' => [
                ['WO-2026-0001', 'WIDGET-A', '500', 'ASSEMBLY', '2026-09-30', '3', 'First batch'],
                ['WO-2026-0002', 'BRACKET-S', '1200', 'CNC-1', '2026-10-05', '1', ''],
            ],
        ];
    }

    public function import(array $rows, array $options): array
    {
        return $this->service->importFromFile($rows, $options);
    }

    /** The plant's planning split: none | weekly | monthly (system_settings.production_period). */
    private const PERIODS = ['none', 'weekly', 'monthly'];

    private function productionPeriod(): string
    {
        try {
            $raw = DB::table('system_settings')->where('key', 'production_period')->value('value');

            if ($raw === null) {
                return 'none';
            }

            // Settings are JSON-encoded, but a bare `weekly` survives a raw
            // table copy on a driver that does not enforce the column type
            // (settings import, an older export). Decoding that yields null and
            // would silently drop the week/month option from the screen, so
            // fall back to the raw value — the same tolerance the timezone
            // setting reads with.
            $value = json_decode((string) $raw, true) ?? trim((string) $raw, '"');

            return in_array($value, self::PERIODS, true) ? $value : 'none';
        } catch (\Throwable) {
            return 'none';
        }
    }
}
