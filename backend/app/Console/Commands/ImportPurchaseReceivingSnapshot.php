<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\PurchaseDeliveryLine;
use App\Models\PurchaseOrderLine;
use App\Models\ReceivingLocation;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Services\Erp\ErpTimestamp;
use App\Services\Warehouse\PurchaseDeliveryIntakeService;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ImportPurchaseReceivingSnapshot extends Command
{
    protected $signature = 'receiving:import-snapshot {file : Approved normalized purchase snapshot JSON} {--tenant= : Tenant ID for the imported data}';

    protected $description = 'Load local purchase lines and optional receiving locations without writing to ERP';

    public function handle(): int
    {
        $file = $this->argument('file');
        if (! is_file($file) || ! is_readable($file)) {
            $this->error('The snapshot file cannot be read.');

            return self::FAILURE;
        }

        $tenant = $this->option('tenant');
        if ($tenant !== null && (! ctype_digit($tenant) || ! Tenant::whereKey((int) $tenant)->exists())) {
            $this->error('The selected tenant does not exist.');

            return self::FAILURE;
        }
        $tenantId = $tenant === null ? null : (int) $tenant;

        try {
            $data = $this->importData(json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR), $tenantId);
        } catch (\JsonException|\TypeError|ValidationException|\DomainException $error) {
            $this->error($error instanceof ValidationException ? implode(' ', $error->validator->errors()->all()) : $error->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Loaded %d purchase lines and %d receiving locations.', count($data['lines'] ?? []), count($data['locations'] ?? [])));

        return self::SUCCESS;
    }

    public function importData(array $payload, ?int $tenantId): array
    {
        $data = Validator::make($payload, [
            'snapshot_at' => ['required', 'date'],
            'lines' => ['required_without:delivery_lines', 'array', 'min:1'],
            'lines.*' => ['array:organization_code,order_no,line_no,material_code,supplier_code,project_no,revision,ordered_qty,baseline_received_qty,erp_receivable'],
            'lines.*.organization_code' => ['required', 'string', 'max:40'],
            'lines.*.order_no' => ['required', 'string', 'max:80'],
            'lines.*.line_no' => ['required', 'string', 'max:40'],
            'lines.*.material_code' => ['required', 'string', 'max:100'],
            'lines.*.supplier_code' => ['required', 'string', 'max:80'],
            'lines.*.project_no' => ['nullable', 'string', 'max:80'],
            'lines.*.revision' => ['nullable', 'string', 'max:80'],
            'lines.*.ordered_qty' => ['required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:999999999999.999'],
            'lines.*.baseline_received_qty' => ['required', 'numeric', 'decimal:0,3', 'min:0', 'max:999999999999.999'],
            'lines.*.erp_receivable' => ['required', 'boolean'],
            'delivery_lines' => ['sometimes', 'array', 'min:1'],
            'delivery_lines.*' => ['array:supplier_code,delivery_no,delivery_line_no,organization_code,order_no,purchase_line_no,material_code,material_revision,expected_qty'],
            'delivery_lines.*.supplier_code' => ['required', 'string', 'max:80'],
            'delivery_lines.*.delivery_no' => ['required', 'string', 'max:80'],
            'delivery_lines.*.delivery_line_no' => ['required', 'string', 'max:40'],
            'delivery_lines.*.organization_code' => ['nullable', 'string', 'max:40'],
            'delivery_lines.*.order_no' => ['required', 'string', 'max:80'],
            'delivery_lines.*.purchase_line_no' => ['nullable', 'string', 'max:40'],
            'delivery_lines.*.material_code' => ['required', 'string', 'max:100'],
            'delivery_lines.*.material_revision' => ['nullable', 'string', 'max:80'],
            'delivery_lines.*.expected_qty' => ['required', 'numeric', 'decimal:0,3', 'min:0.001', 'max:999999999999.999'],
            'locations' => ['sometimes', 'array'],
            'locations.*' => ['array:warehouse_code,code,name,is_quarantine'],
            'locations.*.warehouse_code' => ['required', 'string', 'max:100'],
            'locations.*.code' => ['required', 'string', 'max:128', 'distinct:strict'],
            'locations.*.name' => ['required', 'string', 'max:160'],
            'locations.*.is_quarantine' => ['sometimes', 'boolean'],
        ])->validate();

        DB::transaction(function () use ($data, $tenantId) {
            $at = ErpTimestamp::local($data['snapshot_at'])->startOfSecond();
            $seen = [];
            foreach ($data['lines'] ?? [] as $line) {
                $key = json_encode([$line['organization_code'], $line['order_no'], $line['line_no']], JSON_THROW_ON_ERROR);
                if (isset($seen[$key])) {
                    throw new \DomainException('The snapshot contains a duplicate purchase line.');
                }
                $seen[$key] = true;
                $this->syncLine($line, $tenantId, $at);
            }
            $seenDelivery = [];
            foreach ($data['delivery_lines'] ?? [] as $line) {
                $key = ['tenant_key' => $tenantId ?? 0, ...Arr::only($line, ['supplier_code', 'delivery_no', 'delivery_line_no'])];
                $identity = json_encode($key, JSON_THROW_ON_ERROR);
                if (isset($seenDelivery[$identity])) {
                    throw new \DomainException('The snapshot contains a duplicate supplier delivery row.');
                }
                $seenDelivery[$identity] = true;

                $source = array_replace(array_fill_keys(PurchaseDeliveryIntakeService::SOURCE_FIELDS, null),
                    Arr::only($line, PurchaseDeliveryIntakeService::SOURCE_FIELDS));
                $source['expected_qty'] = PurchaseDeliveryIntakeService::decimal($line['expected_qty']);
                $previous = PurchaseDeliveryLine::where($key)->lockForUpdate()->first();
                if ($previous && ($previous->snapshot_at->gt($at) || Arr::sortRecursive($previous->source_line) !== Arr::sortRecursive($source))) {
                    throw new \DomainException('The snapshot changes a supplier delivery row or is older than its loaded version.');
                }
                ($previous ?? new PurchaseDeliveryLine($key))->fill(['source_line' => $source, 'snapshot_at' => $at])->save();
            }
            foreach ($data['locations'] ?? [] as $location) {
                $this->syncLocation($location, $tenantId);
            }
        });

        return $data;
    }

    private function syncLine(array $row, ?int $tenantId, Carbon $at): void
    {
        $material = Material::where('tenant_id', $tenantId)->where('code', $row['material_code'])->sole();
        $key = [
            'tenant_id' => $tenantId,
            'organization_code' => $row['organization_code'],
            'order_no' => $row['order_no'],
            'line_no' => $row['line_no'],
        ];
        $line = PurchaseOrderLine::where($key)->lockForUpdate()->first();
        $baseline = (float) $row['baseline_received_qty'];
        if ($baseline > (float) $row['ordered_qty']) {
            throw new \DomainException('The pre-pilot quantity cannot exceed the ordered quantity.');
        }
        $values = [
            'material_id' => $material->id,
            'supplier_code' => $row['supplier_code'],
            'project_no' => $row['project_no'] ?? null,
            'revision' => $row['revision'] ?? null,
            'ordered_qty' => number_format((float) $row['ordered_qty'], 3, '.', ''),
            'baseline_received_qty' => number_format($baseline, 3, '.', ''),
            'erp_receivable' => (bool) $row['erp_receivable'],
        ];

        if (! $line) {
            PurchaseOrderLine::create([...$key, ...$values, 'snapshot_at' => $at]);

            return;
        }

        if ($line->snapshot_at->gt($at)) {
            throw new \DomainException('An older purchase snapshot cannot replace the active version.');
        }

        if ($line->material_id !== $material->id || $line->supplier_code !== $row['supplier_code']
            || (float) $line->baseline_received_qty !== $baseline
            || ($line->revision !== $values['revision'] && $line->receipts()->exists())) {
            throw new \DomainException('The snapshot changes a purchase-line identity, a received revision or the pre-pilot balance.');
        }

        $line->fill($values);
        if ($line->snapshot_at->equalTo($at) && $line->isDirty()) {
            throw new \DomainException('Conflicting purchase snapshots have the same source timestamp.');
        }
        $line->snapshot_at = $at;
        $line->save();
    }

    private function syncLocation(array $row, ?int $tenantId): void
    {
        $warehouse = Warehouse::where('tenant_id', $tenantId)
            ->where('code', $row['warehouse_code'])->active()->sole();
        if (($row['is_quarantine'] ?? false) && ! $warehouse->acceptsMaterials()) {
            throw new \DomainException('隔离区须设置在可存放原料的仓库。');
        }
        $key = ['tenant_id' => $tenantId, 'code' => $row['code']];
        $location = ReceivingLocation::where($key)->lockForUpdate()->first();
        if ($location && $location->warehouse_id !== $warehouse->id) {
            throw new \DomainException('A receiving location already belongs to a different warehouse.');
        }

        ($location ?? new ReceivingLocation($key + ['warehouse_id' => $warehouse->id]))
            ->fill(Arr::only($row, ['name', 'is_quarantine']))->save();
    }
}
