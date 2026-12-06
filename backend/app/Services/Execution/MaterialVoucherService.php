<?php

namespace App\Services\Execution;

use App\Models\ExecutionBadPartCase as BadPartCase;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine as VoucherLine;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\InspectionPermissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MaterialVoucherService
{
    public function __construct(private MaterialHandoffService $handoff, private SubstituteApprovals $substitutes) {}

    public function ensureReleaseVoucher(WorkOrder $wo, ?User $actor = null): ?Voucher
    {
        return DB::transaction(function () use ($wo, $actor) {
            $order = WorkOrder::where('tenant_id', $wo->tenant_id)->lockForUpdate()->findOrFail($wo->id);
            abort_if($actor && $order->tenant_id !== $actor->tenant_id, 404);
            if (! $order->execution_release_id) {
                return null;
            }

            $source = "release:{$order->id}:{$order->execution_release_id}";
            $existing = Voucher::where('tenant_id', $order->tenant_id)->where('source_key', $source)->first();
            if ($existing) {
                return $existing;
            }

            $plan = Execution::plan($order->execution_release_id);
            if (empty($plan['direct_bom'] ?? $plan['bom'] ?? [])) {
                return null;
            }

            $bom = Execution::directBom($plan);
            $materials = Material::withTrashed()->where('tenant_id', $order->tenant_id)->whereKey(array_column($bom, 'id'))->get()->keyBy('id');
            $lines = array_map(fn (array $row) => $this->lineData($materials->get($row['id']), $row, round($row['qty'] * $order->planned_qty, 4)), $bom);

            return $this->create($order, $lines, $actor, ['voucher_type' => Voucher::AUTO_ON_RELEASE, 'source_key' => $source]);
        });
    }

    public function createProductionRequest(WorkOrder $wo, array $lines, User $actor, ?string $notes = null, string $priority = 'normal'): Voucher
    {
        Execution::authorize($actor, Execution::OPERATE);
        Execution::require($lines !== [] && in_array($priority, ['normal', 'urgent'], true), 'Provide materials and a valid priority.');

        return DB::transaction(function () use ($wo, $lines, $actor, $notes, $priority) {
            $order = Execution::order($wo->id, $actor);
            Execution::require($order->execution_release_id && in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true),
                'Select a released work order that can receive material.');
            $bom = collect(Execution::directBom(Execution::plan($order->execution_release_id)));
            $materials = Material::where('tenant_id', $order->tenant_id)->whereKey(array_column($lines, 'material_id'))->get()->keyBy('id');
            $rows = [];
            foreach ($lines as $line) {
                $material = $materials->get($line['material_id'] ?? null);
                $matches = $bom->where('id', $material?->id)
                    ->when(isset($line['step_no']), fn ($rows) => $rows->where('step', $line['step_no']))
                    ->when(array_key_exists('material_revision', $line), fn ($rows) => $rows->whereStrict('revision', $line['material_revision']));
                Execution::require($matches->count() === 1, 'Select one matching material, revision and step from the locked BOM.');
                $rows[] = $this->lineData($material, $matches->first(), $this->quantity($line['qty_requested'] ?? $line['quantity'] ?? null))
                    + ['notes' => $line['notes'] ?? null];
            }

            return $this->create($order, $rows, $actor, ['voucher_type' => Voucher::PRODUCTION_REQUEST, 'notes' => $notes, 'priority' => $priority]);
        });
    }

    public function createEmergencyReissue(BadPartCase $case, User $actor, ?float $qty = null, ?string $notes = null): Voucher
    {
        Execution::authorize($actor, Execution::OPERATE);

        return DB::transaction(function () use ($case, $actor, $qty, $notes) {
            $order = Execution::order($case->work_order_id, $actor);
            $case = BadPartCase::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($case->id);
            if ($case->emergency_voucher_id) {
                $voucher = Voucher::where('tenant_id', $actor->tenant_id)->where('bad_part_case_id', $case->id)->findOrFail($case->emergency_voucher_id);
                Execution::require($qty === null || (float) $voucher->lines()->sole()->qty_requested === $qty, 'The existing emergency voucher has a different quantity.');

                return $voucher;
            }
            Execution::require($case->status === BadPartCase::QUARANTINED && $case->quarantine_scanned_at && $case->material_id && $case->card_id,
                'Scan the bad part into quarantine and identify its BOM material first.');
            $quantity = $this->quantity($qty ?? $case->quantity);
            Execution::require($quantity <= (float) $case->quantity, 'The emergency quantity exceeds the registered defective quantity.');

            $card = DB::table('execution_cards')->where(['id' => $case->card_id, 'work_order_id' => $order->id, 'serial_unit_id' => $case->serial_unit_id])->firstOrFail();
            $material = Material::withTrashed()->where('tenant_id', $order->tenant_id)->findOrFail($case->material_id);
            $voucher = $this->create($order, [$this->lineData($material, [
                'id' => $material->id, 'code' => $case->material_code, 'revision' => $case->material_revision, 'step' => $case->step_no,
            ], $quantity)], $actor, [
                'voucher_type' => Voucher::EMERGENCY_REISSUE,
                'priority' => 'urgent',
                'execution_release_id' => $card->release_id,
                'serial_unit_id' => $case->serial_unit_id,
                'bad_part_case_id' => $case->id,
                'notes' => $notes,
            ]);
            $case->update(['emergency_voucher_id' => $voucher->id, 'status' => BadPartCase::REISSUE_REQUESTED]);

            return $voucher;
        });
    }

    public function issueLine(Voucher $voucher, VoucherLine $line, array $payload, User $issuer): VoucherLine
    {
        Execution::authorize($issuer, InspectionPermissions::RECEIVE);
        $quantity = $this->quantity($payload['quantity'] ?? null);
        $lotCode = trim((string) ($payload['lot'] ?? ''));
        $reference = trim((string) ($payload['reference'] ?? Str::ulid()));
        Execution::require($reference !== '', 'Provide a valid dispatch reference.');
        $approvalId = isset($payload['substitute_approval_id']) ? (int) $payload['substitute_approval_id'] : null;

        return DB::transaction(function () use ($voucher, $line, $quantity, $lotCode, $reference, $approvalId, $issuer) {
            [$order, $voucher] = $this->lockVoucher($voucher, $issuer);
            $line = $voucher->lines()->where('tenant_id', $issuer->tenant_id)->lockForUpdate()->findOrFail($line->id);
            $reference = $voucher->voucher_no.'/'.$line->line_no.'/'.$reference;
            Execution::require(mb_strlen($reference) <= 100, 'The tagged dispatch reference exceeds 100 characters.');
            $prior = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('reference', $reference)->first();
            if ($prior) {
                abort_unless(in_array($prior->id, $line->linked_transfer_ids ?? [], true), 409);
                $this->handoff->dispatch($order, $lotCode, $quantity, $reference, $issuer, $approvalId, $voucher->execution_release_id, $line);

                return $line;
            }
            Execution::require(! in_array($voucher->status, [Voucher::CLOSED, Voucher::CANCELLED], true), 'This voucher is closed for issue.');
            $lot = MaterialLot::where('tenant_id', $issuer->tenant_id)->where('lot_number', $lotCode)->lockForUpdate()->first();
            Execution::require($lot && ($voucher->warehouse_id === null || $voucher->warehouse_id === $lot->warehouse_id),
                'Scan a lot from the warehouse assigned to this voucher.');
            $revision = $this->handoff->revision($lot);
            $approval = $approvalId === null ? null : $this->substitutes->match(
                $order, $voucher->execution_release_id, $approvalId, $lot->material_id, $revision, $line->step_no
            );
            Execution::require((int) ($approval->primary_material_id ?? $lot->material_id) === $line->material_id
                && ($approval ? $approval->primary_revision : $revision) === $line->material_revision,
                'The scanned material and revision do not match the voucher line.');
            $equivalent = $approval ? $this->substitutes->equivalent($approval, $quantity) : $quantity;
            $issued = round($line->qty_issued + $equivalent, 4);
            Execution::require($issued <= (float) $line->qty_requested, 'The issue quantity exceeds the outstanding voucher line quantity.');

            $transfer = $this->handoff->dispatch($order, $lotCode, $quantity, $reference, $issuer, $approvalId,
                $voucher->execution_release_id, $line->setRelation('voucher', $voucher));
            $line->update([
                'qty_issued' => $issued,
                'linked_transfer_ids' => [...($line->linked_transfer_ids ?? []), $transfer->id],
                'linked_stock_document_ids' => [...($line->linked_stock_document_ids ?? []), $transfer->stock_document_id],
            ]);
            $voucher->fill(['issued_by' => $issuer->id, 'issued_at' => now()]);
            if ($voucher->erp_sync_status === 'posted') {
                $voucher->fill(['erp_sync_status' => 'pending', 'erp_synced_at' => null]);
            }
            $this->refreshStatus($voucher);

            return $line->refresh();
        });
    }

    public function receiveLine(Voucher $voucher, VoucherLine $line, array $payload, User $receiver): VoucherLine
    {
        Execution::authorize($receiver, Execution::OPERATE);
        $quantity = $this->quantity($payload['quantity'] ?? null, allowZero: true);

        return DB::transaction(function () use ($voucher, $line, $payload, $receiver, $quantity) {
            [$order, $voucher] = $this->lockVoucher($voucher, $receiver);
            $line = $voucher->lines()->where('tenant_id', $receiver->tenant_id)->lockForUpdate()->findOrFail($line->id);
            $ids = $line->linked_transfer_ids ?? [];
            $transferId = (int) ($payload['transfer_id'] ?? (count($ids) === 1 ? $ids[0] : 0));
            Execution::require(in_array($transferId, $ids, true), 'Select a transfer issued for this voucher line.');
            $transfer = DB::table('execution_transfers')->where('work_order_id', $order->id)->where('id', $transferId)->lockForUpdate()->firstOrFail();
            Execution::require($voucher->status !== Voucher::CANCELLED
                && ($voucher->status !== Voucher::CLOSED || $transfer->signed_at), 'This voucher is closed for receipt.');
            if (! $transfer->signed_at && $quantity < (float) $transfer->quantity) {
                $line->update(['discrepancy_reason' => trim((string) ($payload['discrepancy_reason'] ?? '')) ?: 'Received quantity is below the issued quantity.']);
            }
            $this->handoff->sign($order, $transferId, trim((string) ($payload['lot'] ?? '')), $quantity, $receiver);

            return $line->refresh();
        });
    }

    public function syncTransfer(WorkOrder $order, object $transfer, ?User $receiver = null): void
    {
        if (! $transfer->voucher_line_id) {
            return;
        }
        $line = VoucherLine::withTrashed()->where('tenant_id', $order->tenant_id)->findOrFail($transfer->voucher_line_id);
        $voucher = Voucher::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->find($line->voucher_id);
        if ($voucher) {
            if ($receiver) {
                $voucher->fill(['received_by' => $receiver->id, 'received_at' => now()]);
            }
            $this->refreshStatus($voucher);
        }
    }

    public function stampErpVoucher(Voucher $voucher, array $payload, User $actor): Voucher
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);
        $number = trim((string) ($payload['erp_voucher_no'] ?? ''));
        $status = $payload['erp_sync_status'] ?? 'posted';
        Execution::require(in_array($status, ['pending', 'posted', 'discrepancy', 'not_required'], true)
            && mb_strlen($number) <= 128 && ($status !== 'posted' || $number !== ''), 'Provide a valid ERP number and sync status.');

        return DB::transaction(function () use ($voucher, $payload, $actor, $number, $status) {
            [, $voucher] = $this->lockVoucher($voucher, $actor);
            Execution::require($voucher->status !== Voucher::CANCELLED, 'A cancelled voucher cannot be stamped.');
            if ($status === 'posted') {
                $docs = $voucher->lines()->withTrashed()->get()->flatMap(fn (VoucherLine $line) => $line->linked_stock_document_ids ?? [])->unique()->values();
                StockDocument::where('tenant_id', $actor->tenant_id)->where('work_order_id', $voucher->work_order_id)
                    ->whereKey($docs->all())->where('type', StockDocument::TYPE_MATERIAL_ISSUE)->where('status', StockDocument::STATUS_POSTED)
                    ->where(fn ($query) => $query->whereNull('erp_reference')->orWhere('erp_reference', $voucher->erp_voucher_no))
                    ->update(['erp_reference' => $number]);
            }
            $voucher->update([
                'erp_voucher_no' => $number === '' ? null : $number,
                'erp_sync_status' => $status,
                'erp_synced_at' => $status === 'posted' ? now() : null,
                'erp_notes' => $payload['erp_notes'] ?? null,
            ]);

            return $voucher;
        });
    }

    public function closeVoucher(Voucher $voucher, User $actor): Voucher
    {
        Execution::authorize($actor, InspectionPermissions::RECEIVE);

        return DB::transaction(function () use ($voucher, $actor) {
            [, $voucher] = $this->lockVoucher($voucher, $actor);
            if ($voucher->status !== Voucher::CLOSED) {
                Execution::require($voucher->status !== Voucher::CANCELLED, 'A cancelled voucher cannot be closed.');
                $settled = $this->refreshStatus($voucher);
                Execution::require($voucher->status === Voucher::RECEIVED
                    || ($voucher->voucher_type !== Voucher::EMERGENCY_REISSUE && $settled), 'Complete issue and settle receipts before closing the voucher.');
                $voucher->update(['status' => Voucher::CLOSED]);
            }

            return $voucher;
        });
    }

    public function cancelVoucher(Voucher $voucher, User $actor, string $reason): Voucher
    {
        abort_unless(Execution::can($actor, InspectionPermissions::RECEIVE) || Execution::can($actor, Execution::OPERATE), 403);
        Execution::require(trim($reason) !== '', 'Enter a cancellation reason.');

        return DB::transaction(function () use ($voucher, $actor, $reason) {
            [, $voucher] = $this->lockVoucher($voucher, $actor);
            if ($voucher->status !== Voucher::CANCELLED) {
                Execution::require(! $voucher->lines()->withTrashed()->where('qty_issued', '>', 0)->exists(), 'Material has already been issued for this voucher.');
                $voucher->update(['status' => Voucher::CANCELLED, 'cancelled_reason' => trim($reason)]);
                $voucher->badPartCase()->where('tenant_id', $actor->tenant_id)->where('emergency_voucher_id', $voucher->id)
                    ->where('status', BadPartCase::REISSUE_REQUESTED)
                    ->update(['status' => BadPartCase::QUARANTINED, 'emergency_voucher_id' => null]);
            }

            return $voucher;
        });
    }

    public function listQueue(int $tenantId, array $filters): array
    {
        $query = Voucher::where('tenant_id', $tenantId === 0 ? null : $tenantId);
        foreach (['warehouse_id', 'line_id', 'work_order_id', 'voucher_type'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $active = [Voucher::REQUESTED, Voucher::PICKING, Voucher::ISSUED, Voucher::PARTIAL_RECEIVED, Voucher::DISCREPANCY];
        $pending = (clone $query)->whereIn('status', $active);
        $counts = [];
        foreach ([Voucher::REQUESTED, Voucher::PICKING, Voucher::ISSUED, Voucher::DISCREPANCY] as $status) {
            $counts[$status] = (clone $pending)->where('status', $status)->count();
        }
        $counts['urgent'] = (clone $pending)->where('priority', 'urgent')->count();
        $vouchers = $query->whereIn('status', (array) ($filters['status'] ?? $active))
            ->when(isset($filters['priority']), fn ($query) => $query->where('priority', $filters['priority']))
            ->with('lines')->orderByDesc('priority')->orderBy('requested_at')->orderBy('id')->get();

        return ['vouchers' => $vouchers, 'counts' => $counts];
    }

    private function lockVoucher(Voucher $voucher, User $actor): array
    {
        $order = Execution::order($voucher->work_order_id, $actor);
        $voucher = Voucher::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($voucher->id);

        return [$order, $voucher];
    }

    private function create(WorkOrder $order, array $lines, ?User $actor, array $attributes): Voucher
    {
        $voucher = Voucher::create($attributes + [
            'tenant_id' => $order->tenant_id,
            'voucher_no' => 'ISS-'.now()->format('Ym').'-'.Str::ulid(),
            'work_order_id' => $order->id,
            'execution_release_id' => $order->execution_release_id,
            'line_id' => $order->line_id,
            'warehouse_id' => $order->line?->warehouse_id,
            'status' => Voucher::REQUESTED,
            'priority' => 'normal',
            'requested_by' => $actor?->id,
            'requested_at' => now(),
        ]);
        foreach (array_values($lines) as $index => $line) {
            $voucher->lines()->create($line + ['tenant_id' => $order->tenant_id, 'line_no' => $index + 1]);
        }

        return $voucher->load('lines');
    }

    private function lineData(?Material $material, array $row, float $quantity): array
    {
        return [
            'material_id' => $row['id'],
            'material_code' => $row['code'] ?? $material?->code,
            'material_name' => $row['name'] ?? $material?->name ?? $row['code'],
            'material_revision' => $row['revision'],
            'step_no' => $row['step'],
            'uom' => $row['uom'] ?? $material?->unit_of_measure,
            'qty_requested' => $quantity,
        ];
    }

    private function quantity(mixed $value, bool $allowZero = false): float
    {
        $quantity = is_numeric($value) ? (float) $value : NAN;
        Execution::require(is_finite($quantity) && $quantity >= ($allowZero ? 0 : 0.001)
            && $quantity <= 99999999999.999 && round($quantity, 3) === $quantity, 'Enter a valid quantity with up to three decimal places.');

        return $quantity;
    }

    private function linkedTransfers(Collection $lines, int $orderId): Collection
    {
        $ids = $lines->flatMap(fn (VoucherLine $line) => $line->linked_transfer_ids ?? []);

        return DB::table('execution_transfers as t')->leftJoin('execution_substitute_approvals as a', 'a.id', '=', 't.substitute_approval_id')
            ->where('t.work_order_id', $orderId)->whereIn('t.id', $ids)
            ->get(['t.*', 'a.primary_quantity', 'a.actual_quantity'])->keyBy('id');
    }

    private function refreshStatus(Voucher $voucher): bool
    {
        $lines = $voucher->lines()->withTrashed()->get();
        $transfers = $this->linkedTransfers($lines, $voucher->work_order_id);
        $allIssued = $lines->isNotEmpty();
        $hasSigned = false;
        $hasShortage = false;
        $settled = true;
        foreach ($lines as $line) {
            $received = $returned = $shortage = 0.0;
            foreach ($line->linked_transfer_ids ?? [] as $id) {
                $transfer = $transfers->get($id);
                $hasSigned = $hasSigned || (bool) $transfer->signed_at;
                $totals = $this->handoff->transferQuantities($transfer);
                $settled = $settled && $transfer->signed_at && $totals['pending_qty'] <= 0;
                $factor = $transfer->substitute_approval_id ? $this->substitutes->project($transfer, 1.0) : 1.0;
                $received += $totals['total_received_qty'] * $factor;
                $returned += $transfer->returned_qty * $factor;
                $shortage += $transfer->signed_at ? max(0, $transfer->quantity - $totals['total_received_qty']) * $factor : 0;
            }
            $line->update(['qty_received' => round($received, 4), 'qty_returned' => round($returned, 4), 'qty_discrepancy' => round($shortage, 4)]);
            if ((float) $line->qty_discrepancy > 0 && ! $line->discrepancy_reason) {
                $line->update(['discrepancy_reason' => 'Received quantity is below the issued quantity.']);
            }
            $hasShortage = $hasShortage || (float) $line->qty_discrepancy > 0;
            $allIssued = $allIssued && (float) $line->qty_issued >= (float) $line->qty_requested;
        }

        if (in_array($voucher->status, [Voucher::CLOSED, Voucher::CANCELLED], true)) {
            return $allIssued && $settled;
        }
        $voucher->status = match (true) {
            $hasShortage => Voucher::DISCREPANCY,
            $allIssued && $settled => Voucher::RECEIVED,
            $hasSigned => Voucher::PARTIAL_RECEIVED,
            $allIssued => Voucher::ISSUED,
            $transfers->isNotEmpty() => Voucher::PICKING,
            default => Voucher::REQUESTED,
        };
        $voucher->save();
        if ($voucher->status === Voucher::RECEIVED) {
            $case = $voucher->badPartCase()->where('tenant_id', $voucher->tenant_id)->where('emergency_voucher_id', $voucher->id)
                ->where('status', BadPartCase::REISSUE_REQUESTED)->first();
            if ($case) {
                $case->update([
                    'status' => BadPartCase::REISSUED,
                    'replacement_binding_after_id' => SerialUnitComponent::where('tenant_id', $case->tenant_id)
                        ->where('serial_unit_id', $case->serial_unit_id)->max('id') ?? 0,
                ]);
            }
        }

        return $allIssued && $settled;
    }
}
