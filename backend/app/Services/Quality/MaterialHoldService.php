<?php

namespace App\Services\Quality;

use App\Models\Inspection;
use App\Models\Issue;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Manual quality hold/release on a material lot. Putting a lot on hold moves it
 * to QUARANTINE (so the allocation engine won't pick it); releasing moves it
 * back to RELEASED. A hold can be linked to the Issue (non-conformance) that
 * triggered it. Inbound-inspection dispositions still drive lot status via
 * DispositionService — this is the general, manual path.
 */
class MaterialHoldService
{
    public function hold(MaterialLot $lot, string $reason, User $by, ?Issue $issue = null): MaterialLot
    {
        if (in_array($lot->status, [MaterialLot::STATUS_CONSUMED, MaterialLot::STATUS_REJECTED], true)) {
            throw new \DomainException("Cannot hold a {$lot->status} lot.");
        }

        $lot->update([
            'status' => MaterialLot::STATUS_QUARANTINE,
            'hold_reason' => $reason,
            'held_at' => now(),
            'held_by_id' => $by->id,
            'issue_id' => $issue?->id ?? $lot->issue_id,
            'released_at' => null,
            'released_by_id' => null,
        ]);

        return $lot->fresh();
    }

    public function release(MaterialLot $lot, User $by): MaterialLot
    {
        return DB::transaction(function () use ($lot, $by) {
            $lot = MaterialLot::whereKey($lot->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lot->status, [MaterialLot::STATUS_QUARANTINE, MaterialLot::STATUS_RECEIVED], true)) {
                throw new \DomainException("Only a quarantined/received lot can be released (is {$lot->status}).");
            }

            if (MaterialLotStopService::isStopped($lot->id)) {
                throw new \DomainException(MaterialLotStopService::MESSAGE);
            }

            if ($lot->isExpired()) {
                throw new \DomainException("批次 {$lot->lot_number} 已过有效期，不能解除隔离放行。");
            }

            $this->assertInspectionAllowsRelease($lot);

            $lot->update([
                'status' => MaterialLot::STATUS_RELEASED,
                'released_at' => now(),
                'released_by_id' => $by->id,
            ]);

            return $lot->fresh();
        });
    }

    private function assertInspectionAllowsRelease(MaterialLot $lot): void
    {
        if (data_get($lot->extra_data, 'resolution') === 'sorted_hold'
            || DB::table('receiving_resolutions')->where('held_lot_id', $lot->id)->exists()) {
            throw new \DomainException("批次 {$lot->lot_number} 为收货分拣隔离余量，不能直接解除隔离放行。");
        }

        if ($lot->inspection_id === null) {
            return;
        }

        $inspection = Inspection::whereKey($lot->inspection_id)->lockForUpdate()->first();
        if (! $inspection) {
            throw new \DomainException("批次 {$lot->lot_number} 关联的进货检验记录不存在，不能放行。");
        }

        if ($inspection->isPending()) {
            throw new \DomainException("批次 {$lot->lot_number} 进货检验尚未完成，不能放行。");
        }

        if ($inspection->isFailed()) {
            throw new \DomainException("批次 {$lot->lot_number} 进货检验不合格，不能直接解除隔离放行。");
        }

        if ($inspection->isRejected()
            || in_array($inspection->disposition, [Inspection::DISPOSITION_QUARANTINE, Inspection::DISPOSITION_REWORK], true)) {
            throw new \DomainException("批次 {$lot->lot_number} 进货检验处置为 {$inspection->disposition}，不能直接解除隔离放行。");
        }

        if ($inspection->status === Inspection::STATUS_CONDITIONAL && ! $inspection->isAccepted()) {
            throw new \DomainException("批次 {$lot->lot_number} 进货检验为有条件放行待处置状态，不能直接放行。");
        }

        $receipt = PurchaseReceipt::where('inspection_id', $inspection->id)->first();
        if ($receipt && $receipt->intake_hold !== null) {
            throw new \DomainException("批次 {$lot->lot_number} 关联收货单处于进货暂扣（{$receipt->intake_hold}），不能放行。");
        }
    }
}
