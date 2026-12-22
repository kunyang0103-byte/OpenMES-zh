<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;

/** Append-only sync history. Rollback records the compensating action on the original batch. */
class ExecutionErpVoucherSyncBatch extends Model
{
    use HasTenant;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'previous_voucher_erp_state' => 'array',
            'external_references' => 'array',
            'transfer_ids' => 'array',
            'stock_document_ids' => 'array',
            'snapshot_rows' => 'array',
            'synced_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    public static function groupKey(array $row): string
    {
        foreach (['erp_voucher_no', 'erp_job_no', 'erp_transaction_id', 'external_reference'] as $field) {
            if (filled($row[$field] ?? null)) {
                return $field.':'.$row[$field];
            }
        }

        throw new \InvalidArgumentException('缺少 ERP 发料凭据。');
    }

    public static function voucherState(ExecutionMaterialVoucher $voucher): array
    {
        return [
            ...$voucher->only(['erp_voucher_no', 'erp_sync_status', 'erp_notes']),
            'erp_synced_at' => $voucher->erp_synced_at?->toDateTimeString(),
        ];
    }

    public static function voucherNumber(array $row): string
    {
        return filled($row['erp_voucher_no'] ?? null) ? $row['erp_voucher_no']
            : (filled($row['erp_transaction_id'] ?? null) ? $row['erp_transaction_id'] : $row['external_reference']);
    }

    public static function start(ExecutionMaterialVoucher $voucher, array $rows, string $mode, string $match, ?User $actor, array $extra = []): self
    {
        $first = $rows[0];
        $jobs = collect($rows)->pluck('erp_job_no')->filter(fn ($job) => filled($job))->uniqueStrict();
        $previous = self::where('tenant_key', $voucher->tenant_id ?? 0)->where('voucher_id', $voucher->id)
            ->whereNull('rolled_back_at')->latest('id')->value('id');

        return self::create([
            'tenant_id' => $voucher->tenant_id, 'tenant_key' => $voucher->tenant_id ?? 0,
            'work_order_id' => $voucher->work_order_id, 'voucher_id' => $voucher->id,
            'mode' => $mode, 'match_type' => $match, 'group_key' => self::groupKey($first),
            'erp_voucher_no' => self::voucherNumber($first),
            'erp_job_no' => $jobs->count() === 1 ? $jobs->first() : null,
            'erp_project_no' => $first['erp_project_no'] ?? null,
            'previous_voucher_erp_state' => [...self::voucherState($voucher), 'previous_batch_id' => $previous, ...$extra],
            'external_references' => array_column($rows, 'external_reference'),
            'transfer_ids' => [], 'stock_document_ids' => [], 'snapshot_rows' => $rows,
            'synced_at' => now(), 'synced_by' => $actor?->id,
        ]);
    }
}
