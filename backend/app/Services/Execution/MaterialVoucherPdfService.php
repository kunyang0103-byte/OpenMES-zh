<?php

namespace App\Services\Execution;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Material;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Services\Packaging\LabelGenerator;
use App\Services\Packaging\SerialUnitPdfFontMetrics;
use Barryvdh\DomPDF\Facade\Pdf;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class MaterialVoucherPdfService
{
    public function __construct(
        private MaterialPrepListService $prepLists,
        private LabelGenerator $labels,
    ) {}

    public function prepList(array $list): Response
    {
        return $this->render('material-prep-list', $list, 'erp-prep-list-'.$list['voucher']['id'], 'attachment');
    }

    public function outbound(Voucher $voucher, User $actor, ?array $ids, string $disposition): Response
    {
        $order = Execution::order($voucher->work_order_id, $actor, lock: false);
        $order->load([
            'erpJobs' => fn ($q) => $q->where('tenant_id', $actor->tenant_id),
            'productType' => fn ($q) => $q->withTrashed()->where('tenant_id', $actor->tenant_id),
            'productRevision' => fn ($q) => $q->withTrashed()->where('product_type_id', $order->product_type_id),
        ]);
        $voucher->setRelation('workOrder', $order);
        $lines = $voucher->lines()->where('tenant_id', $actor->tenant_id)->get()->keyBy('id');
        $transfers = DB::table('execution_transfers as t')
            ->join('material_lots as l', 'l.id', '=', 't.material_lot_id')
            ->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->where('t.work_order_id', $order->id)->whereIn('t.voucher_line_id', $lines->keys())
            ->where('l.tenant_id', $actor->tenant_id)->where('d.tenant_id', $actor->tenant_id)
            ->where('d.work_order_id', $order->id)->whereNull('d.deleted_at')
            ->where('d.status', StockDocument::STATUS_POSTED)->where('d.type', StockDocument::TYPE_MATERIAL_ISSUE)
            ->when($ids !== null, fn ($query) => $query->whereIn('t.id', $ids))
            ->orderBy('t.voucher_line_id')->orderBy('t.id')
            ->get(['t.*', 'l.lot_number', 'l.material_id', 'd.erp_reference']);
        Execution::require($transfers->isNotEmpty(), '暂无已过账的发料记录，无法打印出库单。');
        Execution::require($ids === null || $transfers->count() === count($ids), '所选批次不属于当前发料单或尚未过账。');

        $plan = $this->prepLists->frozenPlan($voucher, $voucher->execution_release_id ?? $order->execution_release_id);
        $steps = $this->prepLists->stepLocations($voucher, $lines, $actor, $plan);
        $materials = Material::withTrashed()->where('tenant_id', $actor->tenant_id)
            ->whereIn('id', $transfers->pluck('material_id')->unique())->get()->keyBy('id');
        $serialRows = $transfers->filter(function ($row) use ($lines, $materials) {
            if ($row->requires_serial !== null) {
                return (bool) $row->requires_serial;
            }
            // Legacy transfers predate the per-transfer snapshot. Prefer the frozen line.
            $line = $lines[$row->voucher_line_id];
            $capture = $row->material_id === $line->material_id ? ($line->capture_mode ?? $line->tracking_type) : null;

            return ! $line->is_consumable && ($line->supply_mode ?? 'factory_bind') === 'factory_bind'
                && ($capture ?? $materials->get($row->material_id)?->tracking_type) === 'serial';
        });
        $serials = $this->serials($serialRows, $actor);
        $rows = [];
        $totals = [];
        $seenLines = [];
        foreach ($transfers as $row) {
            $line = $lines[$row->voucher_line_id];
            $delivery = $line->issue_step_no ?? $line->step_no;
            $material = $materials->get($row->material_id);
            $substitute = $row->substitute_approval_id !== null;
            $unit = ($substitute ? $material?->unit_of_measure : $line->uom) ?: '—';
            $totals[$unit] = ($totals[$unit] ?? BigDecimal::zero())->plus((string) $row->quantity);
            $rows[] = [
                'delivery_step_no' => $delivery,
                'delivery_step_name' => $steps[$delivery]['step_name'] ?? null,
                'step_no' => $line->step_no,
                'install_step_name' => $steps[$line->step_no]['step_name'] ?? null,
                'code' => $substitute ? $material?->code : $line->material_code,
                'name' => $substitute ? $material?->name : $line->material_name,
                'specification' => mb_strimwidth((string) ($material?->extra_data['specification'] ?? $material?->description), 0, 80, '…'),
                'revision' => $row->actual_revision ?? ($substitute ? null : $line->material_revision),
                'primary_code' => $substitute ? $line->material_code : null,
                'lot' => $row->lot_number,
                'serials' => $serials[$row->id] ?? [],
                'requested' => isset($seenLines[$line->id]) ? null : $this->quantity($line->qty_requested).' '.$line->uom,
                'issued' => $this->quantity($row->quantity).' '.$unit,
                'status' => $row->auto_signed ? '免签自动签收' : ($row->signed_at ? '已签收' : '待签收'),
                'issued_at' => $this->timestamp($row->created_at),
            ];
            $seenLines[$line->id] = true;
        }

        return $this->render('material-outbound-slip', [
            'voucher' => $voucher, 'order' => $order, 'productionLine' => $this->prepLists->voucherLine($voucher),
            'type' => match ($voucher->voucher_type) {
                Voucher::AUTO_ON_RELEASE => '工单下达发料',
                Voucher::EMERGENCY_REISSUE => '紧急补料',
                default => '生产请领',
            },
            'status' => match ($voucher->status) {
                Voucher::REQUESTED => '待备料', Voucher::PICKING => '备料中', Voucher::ISSUED => '待签收',
                Voucher::PARTIAL_RECEIVED => '部分签收', Voucher::RECEIVED => '已签收',
                Voucher::DISCREPANCY => '差异待核', Voucher::CLOSED => '已关闭', default => '—',
            },
            'jobs' => $transfers->pluck('erp_job_no')->filter()->whenEmpty(fn () => $order->erpJobs->pluck('erp_job_no'))->unique()->implode('、'),
            'projects' => $transfers->pluck('erp_project_no')->push($order->erp_project_no)->filter()->unique()->implode('、'),
            'references' => $transfers->pluck('erp_reference')->push($voucher->erp_voucher_no)->filter()->unique()->implode('、'),
            'issuedAt' => $this->timestamp($transfers->max('created_at')),
            'qr' => $this->labels->qrPng($voucher->voucher_no),
            'rows' => $rows, 'filtered' => $ids !== null,
            'totals' => collect($totals)->map(fn ($qty, $unit) => $this->quantity($qty).' '.$unit)->implode('、'),
        ], 'material-outbound-'.$voucher->id, $disposition);
    }

    private function serials(Collection $serialRows, User $actor): array
    {
        if ($serialRows->isEmpty()) {
            return [];
        }
        $lotIds = $serialRows->pluck('material_lot_id')->unique();
        $units = SerialUnit::where('tenant_id', $actor->tenant_id)
            ->whereIn('material_id', $serialRows->pluck('material_id')->unique())
            ->whereIn('extra_data->received_lot_id', $lotIds->concat($lotIds->map(fn ($id) => (string) $id)))
            ->whereNotNull('serial_no')->orderBy('id')->get(['serial_no', 'extra_data', 'material_id'])
            ->groupBy(fn ($unit) => $unit->extra_data['received_lot_id']);
        $serials = [];
        foreach ($serialRows->groupBy('material_lot_id') as $lotId => $rows) {
            $byTransfer = $rows->keyBy('id');
            $byErp = $rows->whereNotNull('erp_external_key')->groupBy('erp_external_key');
            foreach ($units->get($lotId, []) as $unit) {
                $extra = is_array($unit->extra_data) ? $unit->extra_data : [];
                $transferId = $extra['issue_transfer_id'] ?? null;
                $erpKey = $extra['erp_external_key'] ?? null;
                if ($transferId === null && ! empty($extra['registered_at_station'])) {
                    continue;
                }
                // Show a shared lot or ERP document's serials once, under its first selected row.
                $row = match (true) {
                    $transferId !== null => $byTransfer->get($transferId),
                    $erpKey !== null => $byErp->get($erpKey)?->first(),
                    default => $rows->first(),
                };
                if (! $row || $unit->material_id !== $row->material_id
                    || (int) ($unit->extra_data['issue_voucher_line_id'] ?? $row->voucher_line_id) !== $row->voucher_line_id) {
                    continue;
                }
                $label = $transferId !== null ? '出库 SN' : ($erpKey !== null ? 'ERP 单据 SN' : '批次登记 SN');
                $serials[$row->id][$label][] = $unit->serial_no;
            }
        }

        return $serials;
    }

    private function quantity(mixed $value): string
    {
        return (string) BigDecimal::of((string) $value)->stripTrailingZeros();
    }

    private function timestamp(mixed $time): string
    {
        return Carbon::parse($time)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    private function render(string $view, array $data, string $filename, string $disposition): Response
    {
        $printedAt = $this->timestamp(now());
        $pdf = Pdf::loadView('execution.pdf.'.$view, $data)->setPaper('a4');
        $dompdf = $pdf->getDomPDF();
        $metrics = new SerialUnitPdfFontMetrics($dompdf->getCanvas(), $dompdf->getOptions());
        $dompdf->setFontMetrics($metrics);
        $dompdf->getCss()->setFontMetrics($metrics);
        $pdf->render();
        $canvas = $dompdf->getCanvas();
        $font = $metrics->getFont('OpenMES Label Sans', 'normal');
        $canvas->page_text(30, 812, '打印时间 '.$printedAt.'（工厂时间）', $font, 8);
        $canvas->page_text(453, 812, '第 {PAGE_NUM} 页 / 共 {PAGE_COUNT} 页', $font, 8);

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$filename.'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
