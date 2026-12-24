<?php

namespace App\Services\Warehouse;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\OpeningStockCount;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Support\InspectionPermissions;
use App\Support\UnitSerialisation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OpeningStockService
{
    public function __construct(private StockDocumentService $stock, private UnitSerialisation $identifiers) {}

    public function counts(User $actor): Builder
    {
        abort_unless(Execution::can($actor, InspectionPermissions::RECEIVE) || Execution::can($actor, InspectionPermissions::DISPOSITION), 403);

        return OpeningStockCount::where('tenant_id', $actor->tenant_id)->where('tenant_key', $actor->tenant_id ?? 0);
    }

    public function preview(array $input, User $actor): array
    {
        $counts = $this->counts($actor);
        $data = $this->validate($input);
        $source = $this->source($data);
        $existing = $counts->where($source)->first();
        $this->checkInput($existing, $data, $actor);
        [$material, $location] = $this->resolve($data, $actor);

        if ($data['quality_state'] === OpeningStockCount::CLEARED && ! $existing?->stock_document_id) {
            $this->checkIdentifiers($data, $actor);
        }

        return [
            'data' => $data,
            'material' => $material?->only('id', 'code', 'name', 'unit_of_measure'),
            'location' => $location?->only('id', 'code', 'name', 'warehouse_id'),
            'warehouse' => $location?->warehouse?->code,
        ];
    }

    public function confirm(array $preview, User $actor): OpeningStockCount
    {
        $data = $preview['data'];
        $source = $this->source($data);

        try {
            return DB::transaction(function () use ($data, $source, $preview, $actor) {
                $count = $this->counts($actor)->where($source)->lockForUpdate()->first();
                $this->checkInput($count, $data, $actor);

                if ($count && (! $data['review_id'] || $count->review_count === $data)) {
                    return $count;
                }

                [$material, $location] = $this->resolve($data, $actor, lock: true);
                if ($material?->id !== ($preview['material']['id'] ?? null)
                    || $material?->unit_of_measure !== ($preview['material']['unit_of_measure'] ?? null)
                    || $location?->id !== ($preview['location']['id'] ?? null)
                    || $location?->warehouse_id !== ($preview['location']['warehouse_id'] ?? null)) {
                    throw ValidationException::withMessages(['preview' => '物料或库位资料已变更，请重新核对预览。']);
                }

                if (! $count) {
                    $count = OpeningStockCount::create([
                        ...$source,
                        'tenant_id' => $actor->tenant_id,
                        'tenant_key' => $actor->tenant_id ?? 0,
                        'quality_state' => $data['quality_state'],
                        'initial_count' => $data,
                        'initial_unit' => $material?->unit_of_measure,
                        'recorded_by_id' => $actor->id,
                    ]);
                }

                if ($data['quality_state'] === OpeningStockCount::CLEARED) {
                    $this->checkIdentifiers($data, $actor);
                    $this->book($count, $data, $material, $location, $actor);
                }

                return $count;
            }, 3);
        } catch (UniqueConstraintViolationException $error) {
            // A simultaneous confirmation may win the source or label claim.
            $count = $this->counts($actor)->where($source)->first();
            if ($count) {
                $this->checkInput($count, $data, $actor);
                if ((! $data['review_id'] && $count->initial_count === $data) || $count->review_count === $data) {
                    return $count;
                }
            }
            $this->checkIdentifiers($data, $actor);

            throw $error;
        }
    }

    private function validate(array $input): array
    {
        $data = Validator::make($input, [
            'source_reference' => ['required', 'string', 'max:100'],
            'source_row' => ['required', 'string', 'max:80'],
            'review_id' => ['nullable', 'integer', 'min:1'],
            'material_code' => ['required_unless:quality_state,pending', 'nullable', 'string', 'max:100'],
            'revision' => ['nullable', 'string', 'max:80'],
            'no_revision' => ['sometimes', 'boolean'],
            'location_code' => ['required_unless:quality_state,pending', 'nullable', 'string', 'max:100'],
            'lot_number' => ['nullable', 'string', 'max:100'],
            'serial_labels' => ['nullable', 'string', 'max:10000'],
            'original_label' => ['required_unless:quality_state,pending', 'nullable', 'string', 'max:500'],
            'quantity' => ['required_unless:quality_state,pending', 'nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:99999999.999'],
            'quality_state' => ['required', 'in:'.implode(',', OpeningStockCount::STATES)],
            'quality_reference' => ['required_unless:quality_state,pending', 'nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], [
            'source_reference' => '盘点来源', 'source_row' => '来源行号', 'material_code' => '物料编码', 'revision' => '版本',
            'location_code' => '库位编码', 'lot_number' => '原批号', 'serial_labels' => '原序列号', 'original_label' => '原标签',
            'quantity' => '实点数量', 'quality_state' => '核对状态', 'quality_reference' => '已有质量依据', 'notes' => '备注',
        ])->validate();

        foreach (['material_code', 'revision', 'location_code', 'lot_number', 'serial_labels', 'original_label', 'quality_reference', 'notes'] as $key) {
            $data[$key] = $data[$key] ?? null;
        }
        $data['quantity'] = isset($data['quantity']) ? number_format((float) $data['quantity'], 3, '.', '') : null;
        $data['review_id'] = isset($data['review_id']) ? (int) $data['review_id'] : null;
        $data['no_revision'] = (bool) ($data['no_revision'] ?? false);

        // JSON object order is not stable across supported databases. Preserve a
        // single canonical order so an exact retry compares by value and type.
        ksort($data);

        return $data;
    }

    private function source(array $data): array
    {
        return ['source_reference' => $data['source_reference'], 'source_row' => $data['source_row']];
    }

    private function checkInput(?OpeningStockCount $count, array $data, User $actor): void
    {
        abort_if($data['quality_state'] === OpeningStockCount::CLEARED && ! Execution::can($actor, InspectionPermissions::DISPOSITION), 403);

        if ($data['review_id'] !== null) {
            if ($count?->id !== $data['review_id'] || $data['quality_state'] !== OpeningStockCount::CLEARED) {
                throw ValidationException::withMessages(['review_id' => '请选择同一来源的待核或冻结记录进行复核。']);
            }
            if ($count->quality_state === OpeningStockCount::CLEARED && $count->review_count !== $data) {
                throw ValidationException::withMessages(['review_id' => '该来源已经核清入账，请查看原登记。']);
            }
            if ($count->quality_state === OpeningStockCount::FROZEN && $count->initial_count['quality_reference'] === $data['quality_reference']) {
                throw ValidationException::withMessages(['quality_reference' => '请填写解除原冻结的已有放行依据。']);
            }
        } elseif ($count && $count->initial_count !== $data) {
            throw ValidationException::withMessages(['source_row' => '该盘点来源行已登记，请查看原记录或从原记录发起复核。']);
        }
    }

    /** @return array{?Material, ?ReceivingLocation} */
    private function resolve(array $data, User $actor, bool $lock = false): array
    {
        $material = $data['material_code'] === null ? null : Material::where('tenant_id', $actor->tenant_id)->active()
            ->where('code', $data['material_code'])->when($lock, fn ($q) => \App\Services\Execution\Execution::lockForNoKeyUpdate($q))->first();
        $warehouse = fn ($q) => $q->where('tenant_id', $actor->tenant_id)->active()->forMaterials();
        $location = $data['location_code'] === null ? null : ReceivingLocation::where('tenant_id', $actor->tenant_id)
            ->where('code', $data['location_code'])->where('is_active', true)
            ->whereHas('warehouse', $warehouse)
            ->with(['warehouse' => fn ($q) => $warehouse($q)->when($lock, fn ($q) => $q->sharedLock())])
            ->when($lock, fn ($q) => \App\Services\Execution\Execution::lockForNoKeyUpdate($q))->first();

        if ($data['quality_state'] !== OpeningStockCount::PENDING) {
            if ((float) $data['quantity'] <= 0) {
                throw ValidationException::withMessages(['quantity' => '已核对的库存数量必须大于零。']);
            }
            if (! $material || ! $location?->warehouse) {
                throw ValidationException::withMessages(array_filter([
                    'material_code' => $material ? null : '未匹配到启用的物料。',
                    'location_code' => $location?->warehouse ? null : '未匹配到启用的原料库位。',
                ]));
            }
            if ($data['revision'] === null && ! $data['no_revision']) {
                throw ValidationException::withMessages(['revision' => '请填写实物版本，或者确认该物料无版本。']);
            }
            $serials = $this->serials($data);
            if ($material->tracking_type === 'serial') {
                Validator::make(['serials' => $serials], ['serials.*' => $this->identifiers->serialRules()], [], ['serials.*' => '序列号'])->validate();
                if (count(array_unique($serials)) !== count($serials) || (float) count($serials) !== (float) $data['quantity']) {
                    throw ValidationException::withMessages(['serial_labels' => '序列号物料须逐件录入，去重后的序列号数量必须与实点数量一致。']);
                }
            } elseif ($data['lot_number'] === null || $serials !== []) {
                throw ValidationException::withMessages(['lot_number' => '批次物料须录入原批号。']);
            }
        }
        if ($data['no_revision'] && $data['revision'] !== null) {
            throw ValidationException::withMessages(['revision' => '选择无版本时，版本栏须留空。']);
        }

        return [$material, $location];
    }

    private function serials(array $data): array
    {
        $lines = preg_split('/\R/u', $data['serial_labels'] ?? '', -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(array_map($this->identifiers->normalize(...), $lines), fn ($serial) => $serial !== null));
    }

    private function checkIdentifiers(array $data, User $actor): void
    {
        $serials = $this->serials($data);
        $lotCode = $data['lot_number'] ?? (count($serials) === 1 ? $serials[0] : null);
        if ($lotCode !== null && MaterialLot::withTrashed()->where('tenant_id', $actor->tenant_id)->where('lot_number', $lotCode)->exists()) {
            throw ValidationException::withMessages(['lot_number' => '该批号已经登记，请以原批次和原盘点记录核对。']);
        }

        if ($serials !== [] && (SerialUnit::where('tenant_id', $actor->tenant_id)
            ->where(fn ($q) => $q->whereIn('serial_no', $serials)->orWhereIn('psn', $serials))->exists()
            || DB::table('execution_identifiers')->where('tenant_key', $actor->tenant_id ?? 0)->whereIn('identifier', $serials)->exists())) {
            throw ValidationException::withMessages(['serial_labels' => '至少一个序列号已经登记，请以原记录核对。']);
        }
    }

    private function book(OpeningStockCount $count, array $data, Material $material, ReceivingLocation $location, User $actor): void
    {
        if ((float) $material->stock_quantity + (float) $data['quantity'] > 99999999.999) {
            throw ValidationException::withMessages(['quantity' => '登记后的库存数量超出库存台账上限。']);
        }

        $serials = $this->serials($data);
        $lotCode = $data['lot_number'] ?? (count($serials) === 1 ? $serials[0] : 'OPEN-'.Str::ulid());
        // Claim the physical lot before posting. This also covers standalone
        // installs where material_lots has a nullable tenant in its unique index.
        $count->update(['lot_number' => $lotCode]);
        $lot = MaterialLot::create([
            'tenant_id' => $actor->tenant_id,
            'material_id' => $material->id,
            'warehouse_id' => $location->warehouse_id,
            'lot_number' => $lotCode,
            'unit_of_measure' => $material->unit_of_measure,
            'quantity_received' => $data['quantity'],
            'quantity_available' => 0,
            'received_at' => now(),
            'status' => MaterialLot::STATUS_RELEASED,
            'created_by_id' => $actor->id,
            'extra_data' => ['opening_stock_count_id' => $count->id, 'revision' => $data['revision'], 'receiving_location_id' => $location->id],
        ]);

        foreach ($serials as $sn) {
            $unit = SerialUnit::create([
                'serial_no' => $sn, 'tenant_id' => $actor->tenant_id, 'material_id' => $material->id,
                'status' => SerialUnit::STATUS_COMPLETED,
                'extra_data' => ['opening_stock_count_id' => $count->id, 'revision' => $data['revision'], 'received_lot_id' => $lot->id],
            ]);
            Execution::claim($unit, $sn);
        }

        $document = $this->stock->createDraft([
            'tenant_id' => $actor->tenant_id,
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'warehouse_id' => $location->warehouse_id,
            'notes' => "MES 期初盘点 {$count->source_reference} / {$count->source_row}",
            'lines' => [[
                'material_id' => $material->id, 'material_lot_id' => $lot->id, 'lot_number' => $lot->lot_number,
                'quantity' => $data['quantity'], 'unit_of_measure' => $material->unit_of_measure,
            ]],
        ], $actor);
        $this->stock->post($document, $actor);

        $count->update([
            'quality_state' => OpeningStockCount::CLEARED,
            'review_count' => $data['review_id'] !== null ? $data : null,
            'review_unit' => $data['review_id'] !== null ? $material->unit_of_measure : null,
            'reviewed_by_id' => $actor->id,
            'reviewed_at' => now(),
            'material_lot_id' => $lot->id,
            'stock_document_id' => $document->id,
        ]);
    }
}
