<?php

namespace App\Http\Controllers\Web\Packaging;

use App\Http\Controllers\Controller;
use App\Http\Requests\PrintMultipleLabelsRequest;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\LabelTemplate;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\UnitCarton;
use App\Models\WorkOrder;
use App\Services\Execution\UnitLabelService;
use App\Services\Packaging\LabelGenerator;
use App\Services\Production\OperatorWorkstationSelection;
use App\Support\DownloadName;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LabelPrintController extends Controller
{
    public function __construct(private LabelGenerator $generator) {}

    public function workOrderPdf(PrintMultipleLabelsRequest $request, WorkOrder $workOrder)
    {
        $request->ensureVisible($workOrder);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_WORK_ORDER);
        $pdf = $this->generator->pdfForWorkOrders(collect([$workOrder]), $template);

        return $pdf->stream('label-wo-'.DownloadName::safe($workOrder->order_no).'.pdf');
    }

    public function workOrderZpl(PrintMultipleLabelsRequest $request, WorkOrder $workOrder)
    {
        $request->ensureVisible($workOrder);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_WORK_ORDER);
        $zpl = $this->generator->zplForWorkOrders(collect([$workOrder]), $template);

        return response($zpl, 200, [
            'Content-Type' => 'application/zpl',
            'Content-Disposition' => 'attachment; filename=label-wo-'.DownloadName::safe($workOrder->order_no).'.zpl',
        ]);
    }

    public function finishedGoodsPdf(PrintMultipleLabelsRequest $request, Batch $batch)
    {
        $request->ensureVisible($batch);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_FINISHED_GOODS);
        $pdf = $this->generator->pdfForFinishedGoods(collect([$batch]), $template);
        $label = DownloadName::safe($batch->lot_number ?: 'batch-'.$batch->id);

        return $pdf->stream("label-fg-{$label}.pdf");
    }

    public function finishedGoodsZpl(PrintMultipleLabelsRequest $request, Batch $batch)
    {
        $request->ensureVisible($batch);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_FINISHED_GOODS);
        $zpl = $this->generator->zplForFinishedGoods(collect([$batch]), $template);
        $label = DownloadName::safe($batch->lot_number ?: 'batch-'.$batch->id);

        return response($zpl, 200, [
            'Content-Type' => 'application/zpl',
            'Content-Disposition' => "attachment; filename=label-fg-{$label}.zpl",
        ]);
    }

    public function batchStepPdf(PrintMultipleLabelsRequest $request, BatchStep $batchStep)
    {
        $request->ensureVisible($batchStep);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_WORKSTATION_STEP);
        $pdf = $this->generator->pdfForBatchSteps(collect([$batchStep]), $template);

        return $pdf->stream("label-step-{$batchStep->id}.pdf");
    }

    public function batchStepZpl(PrintMultipleLabelsRequest $request, BatchStep $batchStep)
    {
        $request->ensureVisible($batchStep);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_WORKSTATION_STEP);
        $zpl = $this->generator->zplForBatchSteps(collect([$batchStep]), $template);

        return response($zpl, 200, [
            'Content-Type' => 'application/zpl',
            'Content-Disposition' => "attachment; filename=label-step-{$batchStep->id}.zpl",
        ]);
    }

    public function palletPdf(PrintMultipleLabelsRequest $request, Pallet $pallet)
    {
        $request->ensureVisible($pallet);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_PALLET);
        $pdf = $this->generator->pdfForPallets(collect([$pallet]), $template);

        return $pdf->stream('label-pallet-'.DownloadName::safe($pallet->pallet_no).'.pdf');
    }

    public function cartonPdf(PrintMultipleLabelsRequest $request, UnitCarton $carton)
    {
        $request->ensureVisible($carton);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_CARTON);
        $pdf = $this->generator->pdfForCartons(collect([$carton]), $template);

        return $pdf->stream('label-carton-'.DownloadName::safe($carton->carton_no).'.pdf');
    }

    /** Render a container label for an already-authorized caller such as the station badge terminal. */
    public function renderContainerForAuthorized(Request $request, Pallet|UnitCarton $container, string $format)
    {
        if ($container instanceof Pallet) {
            $template = $this->resolveTemplate($request, LabelTemplate::TYPE_PALLET);

            return $format === 'pdf'
                ? $this->generator->pdfForPallets(collect([$container]), $template)->stream('label-pallet-'.DownloadName::safe($container->pallet_no).'.pdf')
                : response($this->generator->zplForPallets(collect([$container]), $template), 200, [
                    'Content-Type' => 'application/zpl',
                    'Content-Disposition' => 'attachment; filename=label-pallet-'.DownloadName::safe($container->pallet_no).'.zpl',
                ]);
        }

        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_CARTON);

        return $this->generator->pdfForCartons(collect([$container]), $template)->stream('label-carton-'.DownloadName::safe($container->carton_no).'.pdf');
    }

    public function palletZpl(PrintMultipleLabelsRequest $request, Pallet $pallet)
    {
        $request->ensureVisible($pallet);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_PALLET);
        $zpl = $this->generator->zplForPallets(collect([$pallet]), $template);

        return response($zpl, 200, [
            'Content-Type' => 'application/zpl',
            'Content-Disposition' => 'attachment; filename=label-pallet-'.DownloadName::safe($pallet->pallet_no).'.zpl',
        ]);
    }

    public function serialUnitPdf(PrintMultipleLabelsRequest $request, SerialUnit $serialUnit)
    {
        $request->ensureVisible($serialUnit);
        $template = $this->serialUnitTemplate($request, $serialUnit);
        $pdf = $this->generator->pdfForSerialUnits(collect([$serialUnit]), $template);

        return $pdf->stream('label-unit-'.$this->unitFileName($serialUnit).'.pdf');
    }

    /** A set of unit labels in one file - the batch just issued ahead of production. */
    public function serialUnitsPdf(PrintMultipleLabelsRequest $request)
    {
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_SERIAL_UNIT);

        return $this->generator->pdfForSerialUnits($this->unitsFromIds($request), $template)->stream('labels-serial-units-'.date('Ymd-His').'.pdf');
    }

    public function serialUnitsZpl(PrintMultipleLabelsRequest $request)
    {
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_SERIAL_UNIT);

        return response($this->generator->zplForSerialUnits($this->unitsFromIds($request), $template), 200, [
            'Content-Type' => 'application/zpl',
            'Content-Disposition' => 'attachment; filename=labels-serial-units-'.date('Ymd-His').'.zpl',
        ]);
    }

    /** `ids=1,2,3` (or ids[]=…), at most 500, kept in the order given. */
    private function unitsFromIds(PrintMultipleLabelsRequest $request)
    {
        $input = $request->query('ids', '');
        $ids = collect(is_array($input) ? $input : explode(',', $input))
            ->map(fn ($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))->uniqueStrict()->values();
        abort_if($ids->isEmpty() || $ids->containsStrict(false) || $ids->count() > 500, 422, '请选择 1 至 500 台有效整机。');
        $units = $request->visibleItems(SerialUnit::class, $ids->all())->keyBy('id');
        $this->guardSerialUnitBatch($units->keys()->all());

        return $ids->map(fn ($id) => $units->get($id));
    }

    public function serialUnitZpl(PrintMultipleLabelsRequest $request, SerialUnit $serialUnit)
    {
        $request->ensureVisible($serialUnit);
        $template = $this->serialUnitTemplate($request, $serialUnit);
        $zpl = $this->generator->zplForSerialUnits(collect([$serialUnit]), $template);

        return response($zpl, 200, [
            'Content-Type' => 'application/zpl',
            'Content-Disposition' => 'attachment; filename=label-unit-'.$this->unitFileName($serialUnit).'.zpl',
        ]);
    }

    public function materialLotPdf(PrintMultipleLabelsRequest $request, MaterialLot $materialLot)
    {
        $request->ensureVisible($materialLot);
        $template = $this->materialLotTemplate($request);

        return $this->generator->pdfForMaterialLots(collect([$materialLot]), $template)->stream('label-iqc-'.DownloadName::safe($materialLot->lot_number).'.pdf');
    }

    public function materialLotZpl(PrintMultipleLabelsRequest $request, MaterialLot $materialLot)
    {
        $request->ensureVisible($materialLot);
        $template = $this->materialLotTemplate($request);

        return response($this->generator->zplForMaterialLots(collect([$materialLot]), $template), 200, [
            'Content-Type' => 'application/zpl',
            'Content-Disposition' => 'attachment; filename=label-iqc-'.DownloadName::safe($materialLot->lot_number).'.zpl',
        ]);
    }

    /**
     * The plant's IQC template, else the built-in layout - an install that
     * predates the label type prints without first configuring one.
     */
    private function materialLotTemplate(Request $request): LabelTemplate
    {
        $tenantId = $request->user()->tenant_id;
        $chosen = $request->integer('template') ? LabelTemplate::forScope($tenantId)->find($request->integer('template')) : null;
        if ($chosen && $chosen->type === LabelTemplate::TYPE_MATERIAL_LOT) {
            return $chosen;
        }

        return LabelTemplate::defaultFor(LabelTemplate::TYPE_MATERIAL_LOT, $tenantId) ?? new LabelTemplate([
            'name' => 'Material lot (IQC)',
            'type' => LabelTemplate::TYPE_MATERIAL_LOT,
            'size' => '100x50',
            'fields_config' => LabelTemplate::defaultFieldsFor(LabelTemplate::TYPE_MATERIAL_LOT),
            'barcode_format' => 'code128',
            'is_active' => true,
        ]);
    }

    public function printMultiple(PrintMultipleLabelsRequest $request)
    {
        $validated = $request->validated();
        $tenantId = $request->user()->tenant_id;
        $model = match ($validated['type']) {
            LabelTemplate::TYPE_WORK_ORDER => WorkOrder::class,
            LabelTemplate::TYPE_FINISHED_GOODS => Batch::class,
            LabelTemplate::TYPE_WORKSTATION_STEP => BatchStep::class,
            LabelTemplate::TYPE_PALLET => Pallet::class,
            LabelTemplate::TYPE_CARTON => UnitCarton::class,
            LabelTemplate::TYPE_MATERIAL_LOT => MaterialLot::class,
            LabelTemplate::TYPE_SERIAL_UNIT => SerialUnit::class,
        };
        $items = $request->visibleItems($model, $validated['ids']);

        $template = ! empty($validated['template_id'])
            ? LabelTemplate::forScope($tenantId)->forType($validated['type'])->findOrFail($validated['template_id'])
            : ($validated['type'] === LabelTemplate::TYPE_MATERIAL_LOT
                ? $this->materialLotTemplate($request)
                : $this->defaultTemplate($validated['type'], $tenantId));

        abort_unless($template, 404, __('No label template configured for this type.'));

        return match ($validated['type']) {
            LabelTemplate::TYPE_WORK_ORDER => $this->multiWorkOrders($items, $template, $validated['format']),
            LabelTemplate::TYPE_FINISHED_GOODS => $this->multiFinishedGoods($items, $template, $validated['format']),
            LabelTemplate::TYPE_WORKSTATION_STEP => $this->multiBatchSteps($items, $template, $validated['format']),
            LabelTemplate::TYPE_PALLET => $this->multiPallets($items, $template, $validated['format']),
            LabelTemplate::TYPE_CARTON, LabelTemplate::TYPE_MATERIAL_LOT => $this->multiCartonsOrLots($items, $template, $validated['format']),
            LabelTemplate::TYPE_SERIAL_UNIT => $this->multiSerialUnits($items, $template, $validated['format']),
        };
    }

    private function multiCartonsOrLots(Collection $items, LabelTemplate $template, string $format)
    {
        $cartons = $template->type === LabelTemplate::TYPE_CARTON;
        $filename = 'labels-'.$template->type.'-'.date('Ymd-His');

        if ($format === 'zpl') {
            $zpl = $cartons ? $this->generator->zplForCartons($items, $template) : $this->generator->zplForMaterialLots($items, $template);

            return response($zpl, 200, [
                'Content-Type' => 'application/zpl',
                'Content-Disposition' => "attachment; filename={$filename}.zpl",
            ]);
        }

        $pdf = $cartons ? $this->generator->pdfForCartons($items, $template) : $this->generator->pdfForMaterialLots($items, $template);

        return $pdf->stream("{$filename}.pdf");
    }

    private function multiPallets(Collection $pallets, LabelTemplate $template, string $format)
    {
        $filename = 'labels-pallets-'.date('Ymd-His');

        if ($format === 'zpl') {
            return response($this->generator->zplForPallets($pallets, $template), 200, [
                'Content-Type' => 'application/zpl',
                'Content-Disposition' => "attachment; filename={$filename}.zpl",
            ]);
        }

        return $this->generator->pdfForPallets($pallets, $template)->stream("{$filename}.pdf");
    }

    private function multiSerialUnits(Collection $units, LabelTemplate $template, string $format)
    {
        $this->guardSerialUnitBatch($units->modelKeys());
        $filename = 'labels-serial-units-'.date('Ymd-His');

        if ($format === 'zpl') {
            return response($this->generator->zplForSerialUnits($units, $template), 200, [
                'Content-Type' => 'application/zpl',
                'Content-Disposition' => "attachment; filename={$filename}.zpl",
            ]);
        }

        return $this->generator->pdfForSerialUnits($units, $template)->stream("{$filename}.pdf");
    }

    private function multiWorkOrders(Collection $workOrders, LabelTemplate $template, string $format)
    {
        $filename = 'labels-work-orders-'.date('Ymd-His');

        if ($format === 'zpl') {
            return response($this->generator->zplForWorkOrders($workOrders, $template), 200, [
                'Content-Type' => 'application/zpl',
                'Content-Disposition' => "attachment; filename={$filename}.zpl",
            ]);
        }

        return $this->generator->pdfForWorkOrders($workOrders, $template)->stream("{$filename}.pdf");
    }

    private function multiFinishedGoods(Collection $batches, LabelTemplate $template, string $format)
    {
        $filename = 'labels-finished-goods-'.date('Ymd-His');

        if ($format === 'zpl') {
            return response($this->generator->zplForFinishedGoods($batches, $template), 200, [
                'Content-Type' => 'application/zpl',
                'Content-Disposition' => "attachment; filename={$filename}.zpl",
            ]);
        }

        return $this->generator->pdfForFinishedGoods($batches, $template)->stream("{$filename}.pdf");
    }

    private function multiBatchSteps(Collection $steps, LabelTemplate $template, string $format)
    {
        $filename = 'labels-steps-'.date('Ymd-His');

        if ($format === 'zpl') {
            return response($this->generator->zplForBatchSteps($steps, $template), 200, [
                'Content-Type' => 'application/zpl',
                'Content-Disposition' => "attachment; filename={$filename}.zpl",
            ]);
        }

        return $this->generator->pdfForBatchSteps($steps, $template)->stream("{$filename}.pdf");
    }

    private function guardSerialUnitBatch(array $ids): void
    {
        $controlled = DB::table('execution_unit_labels as l')
            ->join('execution_cards as c', 'c.id', '=', 'l.card_id')->whereIn('c.serial_unit_id', $ids)->exists();
        abort_if($controlled, 403, '请在整机工位逐台打印或补打标签。');
    }

    private function serialUnitTemplate(Request $request, SerialUnit $unit): LabelTemplate
    {
        $selected = app(OperatorWorkstationSelection::class)->storedWorkstationId($request);
        $managed = app(UnitLabelService::class)->authorizePrint($unit, $request->user(), $request->integer('receipt') ?: null, $selected);
        $template = $this->resolveTemplate($request, LabelTemplate::TYPE_SERIAL_UNIT);
        abort_if($managed && ! $template->hasField('barcode') && ! $template->hasField('qr'), 422, '请配置包含条码或二维码的整机标签模板。');

        return $template;
    }

    private function unitFileName(SerialUnit $unit): string
    {
        return DownloadName::safe($unit->display_id, 'unit');
    }

    private function resolveTemplate(Request $request, string $type): LabelTemplate
    {
        $tenantId = $request->user()->tenant_id;
        if ($id = $request->integer('template')) {
            $template = LabelTemplate::forScope($tenantId)->find($id);
            if ($template && $template->type === $type) {
                return $template;
            }
        }

        $template = $this->defaultTemplate($type, $tenantId);
        abort_unless($template, 404, __('No label template configured for type :type. Configure one in Packaging → Label Templates.', ['type' => $type]));

        return $template;
    }

    private function defaultTemplate(string $type, ?int $tenantId): ?LabelTemplate
    {
        $template = LabelTemplate::defaultFor($type, $tenantId);
        if (! $template && $tenantId === null && ! LabelTemplate::forScope(null)->withTrashed()->forType($type)->exists()) {
            LabelTemplate::ensureDefaultsForScope(null);
            $template = LabelTemplate::defaultFor($type);
        }

        return $template;
    }
}
