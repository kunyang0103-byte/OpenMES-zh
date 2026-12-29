<?php

namespace App\Services\Execution;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionMaterialVoucherLine as VoucherLine;
use App\Models\MaterialLot;
use App\Models\StationBadge;
use App\Models\StationTerminal;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class TerminalMaterialSignService
{
    public const DELEGATION_TTL_SECONDS = 300;

    private const TOKEN_PURPOSE = 'terminal_material_sign';

    public function __construct(
        private MaterialVoucherService $vouchers,
        private StationBadgeAccess $badges,
    ) {}

    public function pendingCount(Workstation $station, User $activeUser): int
    {
        $query = $this->unsignedLineTransfersQuery($station, $activeUser->tenant_id)
            ->whereIn('l.status', [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED])
            ->where(fn ($q) => $q->whereNull('l.expiry_date')->orWhereDate('l.expiry_date', '>', today()))
            ->whereNotIn('l.id', MaterialLotStopService::stoppedLots());
        if (Execution::can($activeUser, Execution::MATERIAL_SIGN)) {
            $query->where(fn ($q) => $q->whereNull('t.issued_by')->orWhere('t.issued_by', '!=', $activeUser->id));
        }

        return (int) $query->count();
    }

    public function issueDelegationToken(StationTerminal $terminal, User $signer, StationBadge $badge): array
    {
        $expiresAt = now()->addSeconds(self::DELEGATION_TTL_SECONDS);
        $payload = [
            'v' => 1,
            'purpose' => self::TOKEN_PURPOSE,
            'terminal_id' => $terminal->id,
            'workstation_id' => $terminal->workstation_id,
            'station_session_hash' => hash('sha256', (string) $terminal->session_id),
            'signer_id' => $signer->id,
            'badge_fingerprint_hash' => hash('sha256', (string) $badge->fingerprint),
            'expires_at' => $expiresAt->timestamp,
        ];

        return [
            'token' => Crypt::encryptString(Execution::json($payload)),
            'signer' => [
                'user_id' => $signer->id,
                'name' => $signer->name,
            ],
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function resolveDelegatedSigner(StationTerminal $terminal, string $token): ?User
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return null;
        }

        if (! is_array($payload)
            || ($payload['purpose'] ?? null) !== self::TOKEN_PURPOSE
            || (int) ($payload['terminal_id'] ?? 0) !== (int) $terminal->id
            || (int) ($payload['workstation_id'] ?? 0) !== (int) $terminal->workstation_id
            || ! $terminal->session_id
            || ! is_string($payload['station_session_hash'] ?? null)
            || ! hash_equals($payload['station_session_hash'], hash('sha256', $terminal->session_id))
            || (int) ($payload['expires_at'] ?? 0) <= now()->timestamp) {
            return null;
        }

        $signerId = (int) ($payload['signer_id'] ?? 0);
        if ($signerId <= 0) {
            return null;
        }

        $badge = StationBadge::where('tenant_id', $terminal->tenant_id)
            ->where('user_id', $signerId)
            ->whereNotNull('fingerprint')
            ->first();
        if (! $badge || ! is_string($payload['badge_fingerprint_hash'] ?? null)
            || ! hash_equals($payload['badge_fingerprint_hash'], hash('sha256', $badge->fingerprint))) {
            return null;
        }

        $signer = User::where('tenant_id', $terminal->tenant_id)
            ->where('worker_id', $badge->worker_id)
            ->find($signerId);
        if (! $signer || ! $this->badges->canMaterialSign($signer) || ! $this->badges->hasLineAccess($signer, $terminal)) {
            return null;
        }

        return $signer;
    }

    public function queue(Workstation $station, User $signer, ?int $voucherId = null): array
    {
        $rows = $this->unsignedLineTransfersQuery($station, $signer->tenant_id)
            ->whereIn('wo.id', WorkOrder::where('tenant_id', $signer->tenant_id)->forUser($signer)->select('id'))
            ->leftJoin('users as issuer', 'issuer.id', '=', 't.issued_by')
            ->orderByRaw("case when v.priority = 'urgent' then 0 else 1 end")
            ->orderBy('v.requested_at')
            ->orderBy('v.id')
            ->orderBy('vl.line_no')
            ->orderBy('t.id')
            ->get([
                't.id as transfer_id',
                't.quantity',
                't.reference',
                't.issued_by',
                't.issued_source',
                't.erp_job_no',
                't.erp_transaction_id',
                't.erp_project_no',
                't.created_at as issued_at',
                't.substitute_approval_id',
                't.actual_revision',
                'vl.id as voucher_line_id',
                'vl.line_no',
                'vl.material_id',
                'vl.material_code',
                'vl.material_name',
                'vl.material_revision',
                'vl.supply_mode',
                'vl.is_consumable',
                'vl.tracking_type as voucher_tracking_type',
                'vl.capture_mode as voucher_capture_mode',
                'm.tracking_type as master_tracking_type',
                'vl.step_no',
                'vl.issue_step_no',
                'vl.uom',
                'v.id as voucher_id',
                'v.voucher_no',
                'v.voucher_type',
                'v.status as voucher_status',
                'v.priority',
                'v.requested_at',
                'wo.id as work_order_id',
                'wo.order_no',
                'l.id as lot_id',
                'l.lot_number',
                'l.status as lot_status',
                'issuer.name as issued_by_name',
            ]);

        $presented = $this->presentTransfers($rows, $signer);

        $vouchers = $presented->groupBy('voucher_id')->map(function (Collection $items) {
            $first = $items->first();

            return [
                'id' => $first['voucher_id'],
                'voucher_no' => $first['voucher_no'],
                'voucher_type' => $first['voucher_type'],
                'status' => $first['voucher_status'],
                'priority' => $first['priority'],
                'work_order_id' => $first['work_order_id'],
                'order_no' => $first['order_no'],
                'requested_at' => $this->iso($first['requested_at']),
                'pending_count' => $items->count(),
                'signable_count' => $items->where('can_sign', true)->count(),
                'items' => $items->map(fn (array $item) => collect($item)->except([
                    'voucher_type', 'voucher_status', 'priority', 'requested_at', 'lot_id', 'lot_status',
                ])->all())->values()->all(),
            ];
        })->values();

        $activeVoucher = null;
        if ($voucherId !== null) {
            $activeVoucher = $vouchers->firstWhere('id', $voucherId);
            if (! $activeVoucher) {
                $selected = Voucher::where('tenant_id', $signer->tenant_id)
                    ->whereIn('work_order_id', WorkOrder::where('tenant_id', $signer->tenant_id)->forUser($signer)->where('line_id', $station->line_id)->select('id'))
                    ->with('workOrder:id,order_no')
                    ->find($voucherId);
                if ($selected && ! in_array($selected->status, [Voucher::CLOSED, Voucher::CANCELLED], true)) {
                    $activeVoucher = [
                        'id' => $selected->id,
                        'voucher_no' => $selected->voucher_no,
                        'voucher_type' => $selected->voucher_type,
                        'status' => $selected->status,
                        'priority' => $selected->priority,
                        'work_order_id' => $selected->work_order_id,
                        'order_no' => $selected->workOrder?->order_no,
                        'requested_at' => $selected->requested_at?->toIso8601String(),
                        'pending_count' => 0,
                        'signable_count' => 0,
                        'items' => [],
                    ];
                }
            }
        }

        $recentSigned = DB::table('execution_transfers as t')
            ->join('execution_material_voucher_lines as vl', 'vl.id', '=', 't.voucher_line_id')
            ->join('execution_material_vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->join('work_orders as wo', 'wo.id', '=', 'v.work_order_id')
            ->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
            ->where('v.tenant_id', $signer->tenant_id)
            ->where('wo.line_id', $station->line_id)
            ->where('t.signed_by', $signer->id)
            ->where('t.auto_signed', false)
            ->whereDate('t.signed_at', today())
            ->whereNull('v.deleted_at')
            ->whereNull('vl.deleted_at')
            ->whereNull('wo.deleted_at')
            ->orderByDesc('t.signed_at')
            ->orderByDesc('t.id')
            ->limit(8)
            ->get([
                't.id as transfer_id',
                't.quantity',
                't.received_qty',
                't.signed_at',
                'v.voucher_no',
                'wo.order_no',
                'vl.material_code',
                'vl.material_revision',
                'vl.uom',
                'l.lot_number',
            ])
            ->map(fn (object $row) => [
                'transfer_id' => (int) $row->transfer_id,
                'voucher_no' => $row->voucher_no,
                'order_no' => $row->order_no,
                'material_code' => $row->material_code,
                'material_revision' => $row->material_revision,
                'lot_number' => $row->lot_number,
                'issued_qty' => (float) $row->quantity,
                'received_qty' => (float) ($row->received_qty ?? $row->quantity),
                'uom' => $row->uom,
                'signed_at' => $this->iso($row->signed_at),
            ])->values()->all();

        return [
            'pending_count' => $presented->count(),
            'vouchers' => $vouchers->all(),
            'active_voucher' => $activeVoucher,
            'recent_signed' => $recentSigned,
        ];
    }

    public function batchSign(Workstation $station, User $signer, array $data): array
    {
        Execution::authorize($signer, Execution::MATERIAL_SIGN);
        $voucherId = $data['voucher_id'] ?? null;
        $ids = $data['transfer_ids'] ?? null;
        Execution::require($voucherId !== null || ! empty($ids), '请选择发料单或勾选待签收批次。');

        return app(LinesideWarehouseService::class)->transaction(function () use ($station, $signer, $voucherId, $ids) {
            if ($voucherId !== null) {
                $targets = $this->scopedLineVoucher($station, $signer, $voucherId);
                abort_unless($targets, 404);
            } else {
                $targets = Voucher::where('tenant_id', $signer->tenant_id)
                    ->whereIn('work_order_id', WorkOrder::where('tenant_id', $signer->tenant_id)->forUser($signer)
                        ->where('line_id', $station->line_id)->select('id'))
                    ->whereIn('id', VoucherLine::where('tenant_id', $signer->tenant_id)
                        ->whereIn('id', DB::table('execution_transfers')->whereIn('id', $ids)->select('voucher_line_id'))
                        ->select('voucher_id'))->get();
            }
            $result = $this->vouchers->batchReceive($targets, ['transfer_ids' => $ids], $signer, $station);
            $message = "已足量签收 {$result['signed_count']} 个批次。";
            if ($result['skipped']) {
                $message .= '已跳过 '.count($result['skipped']).' 个批次：'.implode('、', array_unique(array_column($result['skipped'], 'reason'))).'。';
            }

            return [
                'status' => 'signed', 'message' => $message, 'batch_result' => $result,
                'queue' => $this->queue($station, $signer, $voucherId),
            ];
        });
    }

    public function scan(Workstation $station, User $signer, array $data): array
    {
        Execution::authorize($signer, Execution::MATERIAL_SIGN);

        $rawCode = trim((string) ($data['code'] ?? ''));
        $compactCode = $this->normalizeCode($rawCode);
        Execution::require($compactCode !== '', '请扫描发料单号或物料批次条码。');

        $mode = ($data['mode'] ?? 'quick') === 'verify' ? 'verify' : 'quick';
        $voucherFilterId = isset($data['voucher_id']) ? (int) $data['voucher_id'] : null;
        if ($voucherFilterId !== null) {
            $filtered = $this->scopedLineVoucher($station, $signer, $voucherFilterId);
            Execution::require((bool) $filtered, '未找到当前产线对应的锁定发料单。');
            Execution::require(! in_array($filtered->status, [Voucher::CLOSED, Voucher::CANCELLED], true),
                "发料单 {$filtered->voucher_no} 已关闭或已取消，无法继续签收。");
        }

        // Branch A: Explicit verification / discrepancy confirmation submission.
        if ($mode === 'verify' && isset($data['transfer_id']) && array_key_exists('quantity', $data) && $data['quantity'] !== null && $data['quantity'] !== '') {
            return $this->submitVerified($station, $signer, (int) $data['transfer_id'], $compactCode, $data, $voucherFilterId);
        }

        // Branch B: Voucher barcode scan (ISS-...) — filter & locate only, never auto-sign.
        $voucherHit = $this->findVoucherByCode($signer, $compactCode);
        if ($voucherHit) {
            Execution::require((int) $voucherHit->workOrder?->line_id === (int) $station->line_id,
                "发料单 {$voucherHit->voucher_no} 不属于当前产线（{$station->line?->name}），无法在本终端签收。");
            Execution::require(
                WorkOrder::where('tenant_id', $signer->tenant_id)->forUser($signer)->whereKey($voucherHit->work_order_id)->exists(),
                '当前签收账号没有该发料单所属产线的正式权限。'
            );
            Execution::require(! in_array($voucherHit->status, [Voucher::CLOSED, Voucher::CANCELLED], true),
                "发料单 {$voucherHit->voucher_no} 已关闭或已取消，无需签收。");

            return [
                'status' => 'voucher_selected',
                'voucher_id' => $voucherHit->id,
                'voucher_no' => $voucherHit->voucher_no,
                'order_no' => $voucherHit->workOrder?->order_no,
                'message' => "已锁定发料单 {$voucherHit->voucher_no}，可一键整单签收、勾选批量签收，或继续逐批核量签收。",
                'queue' => $this->queue($station, $signer, $voucherHit->id),
            ];
        }

        // Branch C: Material lot barcode scan.
        $allMatches = $this->unsignedLineTransfersQuery($station, $signer->tenant_id)
            ->whereIn('wo.id', WorkOrder::where('tenant_id', $signer->tenant_id)->forUser($signer)->select('id'))
            ->leftJoin('users as issuer', 'issuer.id', '=', 't.issued_by')
            ->whereRaw("UPPER(REPLACE(l.lot_number, ' ', '')) = ?", [$compactCode])
            ->orderByRaw("case when v.priority = 'urgent' then 0 else 1 end")
            ->orderBy('v.requested_at')
            ->orderBy('t.id')
            ->get([
                't.id as transfer_id',
                't.quantity',
                't.reference',
                't.issued_by',
                't.issued_source',
                't.erp_job_no',
                't.erp_transaction_id',
                't.erp_project_no',
                't.created_at as issued_at',
                't.substitute_approval_id',
                't.actual_revision',
                'vl.id as voucher_line_id',
                'vl.line_no',
                'vl.material_id',
                'vl.material_code',
                'vl.material_name',
                'vl.material_revision',
                'vl.supply_mode',
                'vl.is_consumable',
                'vl.tracking_type as voucher_tracking_type',
                'vl.capture_mode as voucher_capture_mode',
                'm.tracking_type as master_tracking_type',
                'vl.step_no',
                'vl.issue_step_no',
                'vl.uom',
                'v.id as voucher_id',
                'v.voucher_no',
                'v.voucher_type',
                'v.status as voucher_status',
                'v.priority',
                'v.requested_at',
                'wo.id as work_order_id',
                'wo.order_no',
                'l.id as lot_id',
                'l.lot_number',
                'l.status as lot_status',
                'issuer.name as issued_by_name',
            ]);

        if ($voucherFilterId !== null) {
            $scoped = $allMatches->where('voucher_id', $voucherFilterId)->values();
            if ($scoped->isEmpty() && $allMatches->isNotEmpty()) {
                $other = $allMatches->first();
                Execution::require(false,
                    "该批次不属于当前锁定的发料单，它属于发料单 {$other->voucher_no}（工单 {$other->order_no}）。请先清除发料单筛选再扫。");
            }
            $allMatches = $scoped;
        }

        if ($allMatches->isEmpty()) {
            $alreadySigned = $this->findSignedLineTransfer($station, $signer, $compactCode, $voucherFilterId);
            if ($alreadySigned) {
                $isAutoSigned = (bool) ($alreadySigned->auto_signed ?? false);

                return [
                    'status' => 'already_signed',
                    'message' => $isAutoSigned
                        ? "批次 {$alreadySigned->lot_number} 为免产线签收物料，已于发料时自动签收，可直接投用。"
                        : "批次 {$alreadySigned->lot_number}（发料单 {$alreadySigned->voucher_no} / 工单 {$alreadySigned->order_no}）已完成签收，无需重复扫码。",
                    'signed' => [
                        'transfer_id' => (int) $alreadySigned->transfer_id,
                        'voucher_no' => $alreadySigned->voucher_no,
                        'order_no' => $alreadySigned->order_no,
                        'material_code' => $alreadySigned->material_code,
                        'material_name' => $alreadySigned->material_name,
                        'material_revision' => $alreadySigned->material_revision,
                        'lot_number' => $alreadySigned->lot_number,
                        'issued_qty' => (float) $alreadySigned->quantity,
                        'received_qty' => (float) ($alreadySigned->received_qty ?? $alreadySigned->quantity),
                        'uom' => $alreadySigned->uom,
                        'signed_at' => $this->iso($alreadySigned->signed_at),
                    ],
                    'queue' => $this->queue($station, $signer, $voucherFilterId),
                ];
            }

            $existingLot = MaterialLot::where('tenant_id', $signer->tenant_id)
                ->whereRaw("UPPER(REPLACE(lot_number, ' ', '')) = ?", [$compactCode])
                ->first();
            Execution::require(false, $existingLot
                ? "批次 {$existingLot->lot_number} 在本产线当前没有待签收的发料记录。"
                : '未识别到有效的发料单号或物料批次条码。');
        }

        $presented = $this->presentTransfers($allMatches, $signer)->values();

        if (isset($data['transfer_id'])) {
            $presented = $presented->where('transfer_id', (int) $data['transfer_id'])->values();
            Execution::require($presented->isNotEmpty(), '所选待签发料记录已不存在或已被处理，请重新扫码。');
        }

        $signable = $presented->where('can_sign', true)->values();
        if ($signable->isEmpty()) {
            Execution::require(false, $presented->first()['blocked_reason'] ?? '该批物料当前不可签收。');
        }

        if ($signable->count() > 1) {
            return [
                'status' => 'choose_transfer',
                'message' => '同一批次发给了多个工单/发料记录，请选择本次要签收的记录。',
                'candidates' => $signable->all(),
                'queue' => $this->queue($station, $signer, $voucherFilterId),
            ];
        }

        $target = $signable->first();
        if ($mode === 'verify') {
            return [
                'status' => 'verify_required',
                'message' => '请核对实收数量并确认签收。',
                'transfer' => $target,
                'queue' => $this->queue($station, $signer, $voucherFilterId),
            ];
        }

        return $this->performReceive($station, $signer, $target, (float) $target['quantity'], null, $voucherFilterId);
    }

    private function submitVerified(Workstation $station, User $signer, int $transferId, string $compactCode, array $data, ?int $voucherFilterId): array
    {
        $row = $this->unsignedLineTransfersQuery($station, $signer->tenant_id)
            ->whereIn('wo.id', WorkOrder::where('tenant_id', $signer->tenant_id)->forUser($signer)->select('id'))
            ->leftJoin('users as issuer', 'issuer.id', '=', 't.issued_by')
            ->where('t.id', $transferId)
            ->first([
                't.id as transfer_id',
                't.quantity',
                't.reference',
                't.issued_by',
                't.issued_source',
                't.erp_job_no',
                't.erp_transaction_id',
                't.erp_project_no',
                't.created_at as issued_at',
                't.substitute_approval_id',
                't.actual_revision',
                'vl.id as voucher_line_id',
                'vl.line_no',
                'vl.material_id',
                'vl.material_code',
                'vl.material_name',
                'vl.material_revision',
                'vl.supply_mode',
                'vl.is_consumable',
                'vl.tracking_type as voucher_tracking_type',
                'vl.capture_mode as voucher_capture_mode',
                'm.tracking_type as master_tracking_type',
                'vl.step_no',
                'vl.issue_step_no',
                'vl.uom',
                'v.id as voucher_id',
                'v.voucher_no',
                'v.voucher_type',
                'v.status as voucher_status',
                'v.priority',
                'v.requested_at',
                'wo.id as work_order_id',
                'wo.order_no',
                'l.id as lot_id',
                'l.lot_number',
                'l.status as lot_status',
                'issuer.name as issued_by_name',
            ]);
        Execution::require((bool) $row, '该待签收发料记录不存在或已签收。');
        Execution::require($this->normalizeCode($row->lot_number) === $compactCode, '扫描批次与待签收发料记录不一致。');
        if ($voucherFilterId !== null) {
            Execution::require((int) $row->voucher_id === $voucherFilterId, '该记录不属于当前锁定的发料单。');
        }

        $target = $this->presentTransfers(collect([$row]), $signer)->sole();
        Execution::require($target['can_sign'], $target['blocked_reason'] ?? '该批物料当前不可签收。');

        $quantity = (float) $data['quantity'];
        $issuedQty = (float) $target['quantity'];
        Execution::require($quantity >= 0 && $quantity <= $issuedQty, '实收数量须介于零和仓库发料数量之间。');

        $reason = trim((string) ($data['discrepancy_reason'] ?? ''));
        if ($quantity < $issuedQty) {
            Execution::require($reason !== '', '实收少于仓发数量时，请填写差异原因。');
        }

        return $this->performReceive($station, $signer, $target, $quantity, $quantity < $issuedQty ? $reason : null, $voucherFilterId);
    }

    private function performReceive(Workstation $station, User $signer, array $target, float $quantity, ?string $reason, ?int $voucherFilterId): array
    {
        $voucher = Voucher::where('tenant_id', $signer->tenant_id)->findOrFail($target['voucher_id']);
        $line = VoucherLine::where('tenant_id', $signer->tenant_id)->where('voucher_id', $voucher->id)->findOrFail($target['voucher_line_id']);

        $payload = [
            'transfer_id' => $target['transfer_id'],
            'lot' => $target['lot_number'],
            'quantity' => $quantity,
        ];
        if ($reason !== null && $reason !== '') {
            $payload['discrepancy_reason'] = $reason;
        }

        $this->vouchers->receiveLine($voucher, $line, $payload, $signer);

        $issuedQty = (float) $target['quantity'];
        $hasDiscrepancy = $quantity < $issuedQty;
        $revText = $target['material_revision'] ?? '无版本';
        $qtyText = $this->formatQty($quantity);
        $issuedText = $this->formatQty($issuedQty);
        $message = $hasDiscrepancy
            ? "已差异签收 {$target['material_code']}（{$revText}）实收 {$qtyText} / 仓发 {$issuedText} {$target['uom']}"
            : "已签收 {$target['material_code']}（{$revText}）× {$qtyText} {$target['uom']}";

        return [
            'status' => 'signed',
            'discrepancy' => $hasDiscrepancy,
            'message' => $message,
            'signed' => [
                'transfer_id' => $target['transfer_id'],
                'voucher_id' => $target['voucher_id'],
                'voucher_no' => $target['voucher_no'],
                'order_no' => $target['order_no'],
                'material_code' => $target['material_code'],
                'material_name' => $target['material_name'],
                'material_revision' => $target['material_revision'],
                'step_no' => $target['step_no'],
                'issue_step_no' => $target['issue_step_no'],
                'delivery_step_no' => $target['delivery_step_no'],
                'lot_number' => $target['lot_number'],
                'issued_qty' => $issuedQty,
                'received_qty' => $quantity,
                'discrepancy_qty' => round($issuedQty - $quantity, 4),
                'discrepancy_reason' => $reason,
                'uom' => $target['uom'],
                'signer_name' => $signer->name,
                'signed_at' => now()->toIso8601String(),
            ],
            'queue' => $this->queue($station, $signer, $voucherFilterId),
        ];
    }

    private function unsignedLineTransfersQuery(Workstation $station, ?int $tenantId): Builder
    {
        return DB::table('execution_transfers as t')
            ->join('execution_material_voucher_lines as vl', 'vl.id', '=', 't.voucher_line_id')
            ->leftJoin('materials as m', fn ($join) => $join->on('m.id', '=', 'vl.material_id')->where('m.tenant_id', $tenantId))
            ->join('execution_material_vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->join('work_orders as wo', 'wo.id', '=', 'v.work_order_id')
            ->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
            ->where('v.tenant_id', $tenantId)
            ->where('vl.tenant_id', $tenantId)
            ->where('wo.tenant_id', $tenantId)
            ->where('l.tenant_id', $tenantId)
            ->where('wo.line_id', $station->line_id)
            ->whereColumn('t.work_order_id', 'wo.id')
            ->whereColumn('d.work_order_id', 'wo.id')
            ->where('d.tenant_id', $tenantId)
            ->where('d.type', StockDocument::TYPE_MATERIAL_ISSUE)
            ->whereNull('d.deleted_at')
            ->whereNull('l.deleted_at')
            ->where('t.auto_signed', false)
            ->where('vl.requires_line_sign', true)
            ->whereNull('v.deleted_at')
            ->whereNull('vl.deleted_at')
            ->whereNull('wo.deleted_at')
            ->whereNotIn('v.status', [Voucher::CLOSED, Voucher::CANCELLED])
            ->where('d.status', StockDocument::STATUS_POSTED)
            ->whereNull('t.signed_at');
    }

    private function findVoucherByCode(User $signer, string $compactCode): ?Voucher
    {
        return Voucher::where('tenant_id', $signer->tenant_id)
            ->whereRaw("UPPER(REPLACE(voucher_no, ' ', '')) = ?", [$compactCode])
            ->with('workOrder:id,order_no,line_id')
            ->first();
    }

    private function scopedLineVoucher(Workstation $station, User $signer, int $voucherId): ?Voucher
    {
        return Voucher::where('tenant_id', $signer->tenant_id)
            ->whereIn('work_order_id', WorkOrder::where('tenant_id', $signer->tenant_id)->forUser($signer)->where('line_id', $station->line_id)->select('id'))
            ->with('workOrder:id,order_no,line_id')
            ->find($voucherId);
    }

    private function findSignedLineTransfer(Workstation $station, User $signer, string $compactCode, ?int $voucherFilterId): ?object
    {
        return DB::table('execution_transfers as t')
            ->join('execution_material_voucher_lines as vl', 'vl.id', '=', 't.voucher_line_id')
            ->join('execution_material_vouchers as v', 'v.id', '=', 'vl.voucher_id')
            ->join('work_orders as wo', 'wo.id', '=', 'v.work_order_id')
            ->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
            ->where('v.tenant_id', $signer->tenant_id)
            ->where('wo.line_id', $station->line_id)
            ->whereIn('wo.id', WorkOrder::where('tenant_id', $signer->tenant_id)->forUser($signer)->select('id'))
            ->when($voucherFilterId !== null, fn ($q) => $q->where('v.id', $voucherFilterId))
            ->whereRaw("UPPER(REPLACE(l.lot_number, ' ', '')) = ?", [$compactCode])
            ->whereNotNull('t.signed_at')
            ->whereNull('v.deleted_at')
            ->whereNull('vl.deleted_at')
            ->whereNull('wo.deleted_at')
            ->orderByDesc('t.signed_at')
            ->orderByDesc('t.id')
            ->first([
                't.id as transfer_id',
                't.auto_signed',
                't.quantity',
                't.received_qty',
                't.signed_at',
                'v.voucher_no',
                'wo.order_no',
                'vl.material_code',
                'vl.material_name',
                'vl.material_revision',
                'vl.uom',
                'l.lot_number',
            ]);
    }

    private function presentTransfers(Collection $rows, User $signer): Collection
    {
        if ($rows->isEmpty()) {
            return collect();
        }
        $lotIds = $rows->pluck('lot_id')->unique();
        $lots = MaterialLot::where('tenant_id', $signer->tenant_id)->whereIn('id', $lotIds)
            ->get(['id', 'status', 'expiry_date', 'inspection_id', 'extra_data'])->keyBy('id');
        $stopped = MaterialLotStopService::stoppedLots()->whereIn('l.material_lot_id', $lotIds)
            ->pluck('l.material_lot_id')->flip();

        return $rows->map(fn ($row) => $this->presentTransfer($row,
            $this->vouchers->pendingReceiptBlock($row, $lots->get($row->lot_id), $signer, $stopped->has($row->lot_id))));
    }

    private function presentTransfer(object $row, ?string $blockedReason): array
    {
        $materialTracking = $row->voucher_tracking_type ?? $row->master_tracking_type;
        $capture = $row->voucher_capture_mode ?? $materialTracking;

        return [
            'transfer_id' => (int) $row->transfer_id,
            'voucher_id' => (int) $row->voucher_id,
            'voucher_no' => $row->voucher_no,
            'voucher_type' => $row->voucher_type,
            'voucher_status' => $row->voucher_status,
            'priority' => $row->priority,
            'requested_at' => $row->requested_at,
            'voucher_line_id' => (int) $row->voucher_line_id,
            'line_no' => (int) $row->line_no,
            'work_order_id' => (int) $row->work_order_id,
            'order_no' => $row->order_no,
            'material_id' => (int) $row->material_id,
            'material_code' => $row->material_code,
            'material_name' => $row->material_name,
            'material_revision' => $row->material_revision,
            'supply_mode' => $row->supply_mode ?? 'factory_bind',
            'is_consumable' => (bool) ($row->is_consumable ?? false),
            'tracking_type' => $capture,
            'capture_mode' => $capture,
            'material_tracking_type' => $materialTracking,
            'step_no' => $row->step_no === null ? null : (int) $row->step_no,
            'issue_step_no' => $row->issue_step_no === null ? null : (int) $row->issue_step_no,
            'delivery_step_no' => ($row->issue_step_no ?? $row->step_no) === null ? null : (int) ($row->issue_step_no ?? $row->step_no),
            'uom' => $row->uom,
            'lot_id' => (int) $row->lot_id,
            'lot_status' => $row->lot_status,
            'lot_number' => $row->lot_number,
            'quantity' => (float) $row->quantity,
            'reference' => $row->reference,
            'issued_by' => $row->issued_by === null ? null : (int) $row->issued_by,
            'issued_source' => $row->issued_source,
            'erp_job_no' => $row->erp_job_no,
            'erp_transaction_id' => $row->erp_transaction_id,
            'erp_project_no' => $row->erp_project_no,
            'issued_by_name' => $row->issued_by_name ?? ($row->issued_source === 'erp' ? 'ERP 自动发料' : null),
            'issued_at' => $this->iso($row->issued_at),
            'substitute_approval_id' => $row->substitute_approval_id === null ? null : (int) $row->substitute_approval_id,
            'actual_revision' => $row->actual_revision,
            'can_sign' => $blockedReason === null,
            'blocked_reason' => $blockedReason,
        ];
    }

    private function normalizeCode(string $code): string
    {
        return strtoupper(str_replace(' ', '', trim($code)));
    }

    private function formatQty(float $qty): string
    {
        $formatted = number_format($qty, 4, '.', '');

        return rtrim(rtrim($formatted, '0'), '.') ?: '0';
    }

    private function iso(mixed $value): ?string
    {
        return $value ? Carbon::parse($value, config('app.timezone'))->toIso8601String() : null;
    }
}
