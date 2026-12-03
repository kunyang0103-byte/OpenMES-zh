<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Traceability\TestLog\TestLogImporter;
use App\Services\Traceability\TestLog\TestRun;
use Carbon\CarbonImmutable;

class LocalTrainingTester
{
    public static function enabledFor(SerialUnit $unit): bool
    {
        $previewProduct = config('execution.preview_training_product');
        $code = $unit->workOrder?->productType?->code;
        if (filled($previewProduct) && $code === $previewProduct) {
            return true;
        }

        $product = config('execution.local_training_product');
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return filled($product) && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            && in_array(request()->ip(), ['127.0.0.1', '::1'], true)
            && $code === $product;
    }

    public function record(SerialUnit $unit, int $number, string $verdict, User $actor): void
    {
        Execution::authorize($actor, Execution::DEVICE);
        abort_unless(self::enabledFor($unit), 403);
        $card = Execution::card($unit);
        $next = Execution::readyStep($card, Execution::plan($card->release_id), $number);
        Execution::require($next && $next['test'], '该台当前工序没有待上报的测试。');
        $station = Workstation::findOrFail(app(StationAssignments::class)->at($unit, $card, $next, $actor, null, true, requireCraft: false));
        $run = new TestRun($unit->display_id, $unit->psn, 'TRAIN-'.$card->id.'-'.Execution::stepCycle($card, $number).'-'.$number, $verdict, null, CarbonImmutable::now(), $station->code,
            null, $actor->username, [['id' => 'SIM', 'name' => '本机演练判定', 'verdict' => $verdict, 'duration_ms' => null, 'measurements' => []]]);
        app(TestLogImporter::class)->import($run, ['operator' => $actor, 'workstation' => $station, 'source' => 'local_training_simulator', 'operation_number' => $number]);
    }
}
