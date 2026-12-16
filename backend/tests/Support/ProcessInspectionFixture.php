<?php

namespace Tests\Support;

use App\Models\MaterialLot;
use App\Models\WarehouseStock;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StandardActions;
use App\Services\Execution\WorkOrderPlanService;
use Illuminate\Support\Facades\DB;

class ProcessInspectionFixture
{
    public const PASSWORD = 'synthetic-inspection-password';

    public static function design(array $fixture, array $operations, bool $graph = false): array
    {
        $engineer = $fixture['users']['engineer'];
        $catalog = app(StandardActions::class);
        $steps = [];
        $edges = [];
        foreach ($operations as $index => $operation) {
            $number = $index + 1;
            $id = 'operation_'.$number;
            $station = $fixture['stations'][$operation['station']];
            $actions = [];
            foreach ($operation['actions'] as [$actionId, $kind, $parameters]) {
                $version = $catalog->add($engineer, ['code' => $actionId, 'name' => $actionId, 'kind' => $kind, 'parameters' => $parameters]);
                $actions[] = ['id' => $actionId, 'action_version_id' => $version];
            }
            if ($index > 0) {
                $edges[] = ['from' => 'operation_'.$index, 'to' => $id];
            }
            $steps[] = ['id' => $id, 'number' => $number, 'name' => 'Operation '.$number, 'responsible' => 'Assembly',
                'station_id' => $station->id, 'actions' => $actions];
        }

        return ['title' => 'Structured execution trial', 'source' => 'trial', 'line_id' => $fixture['line']->id, 'steps' => $steps,
            'bom' => [['id' => $fixture['material']->id, 'supply_mode' => 'factory_bind', 'step_id' => 'operation_1', 'qty' => 1, 'revision' => 'A']],
            ...($graph ? ['graph' => ['version' => 1, 'edges' => $edges]] : [])];
    }

    public static function save(array $fixture, array $design): array
    {
        $routes = app(RouteDesignService::class);
        $revision = $fixture['revisions']['A'];
        $engineer = $fixture['users']['engineer'];
        $routes->start($revision, $engineer, null);
        $drafts = RouteDesignService::versions($revision->id)->where('version', 0);
        $token = $routes->save($revision, $design, (clone $drafts)->firstOrFail()->edit_token, $engineer);

        return [$token, $routes->inspection($revision, $drafts->firstOrFail(), $engineer)];
    }

    public static function publish(array $fixture, array $design): void
    {
        [$token, $inspection] = self::save($fixture, $design);
        $routes = app(RouteDesignService::class);
        $revision = $fixture['revisions']['A'];
        if ($inspection['requires_quality'] ?? false) {
            $routes->approve($revision, $token, $inspection['fingerprint'], $fixture['users']['quality']);
        }
        $routes->publish($revision, $token, $fixture['users']['engineer']);
    }

    public static function order(array $fixture, string $number, int $quantity = 1): array
    {
        $users = $fixture['users'];
        $order = app(WorkOrderPlanService::class)->create(['order_no' => $number, 'line_id' => $fixture['line']->id, 'quantity' => $quantity],
            $fixture['revisions']['A'], $users['pmc'])['order'];
        $material = $fixture['material'];
        $material->update(['stock_quantity' => $quantity]);
        $lot = MaterialLot::factory()->create(['material_id' => $material->id, 'warehouse_id' => $fixture['line']->warehouse_id,
            'quantity_received' => $quantity, 'unit_of_measure' => $material->unit_of_measure, 'extra_data' => ['revision' => 'A']]);
        WarehouseStock::factory()->create(['warehouse_id' => $lot->warehouse_id, 'material_id' => $material->id,
            'material_lot_id' => $lot->id, 'quantity' => $quantity, 'unit_of_measure' => $material->unit_of_measure]);
        DB::transaction(function () use ($order, $lot, $quantity, $users) {
            $handoff = app(MaterialHandoffService::class);
            $handoff->dispatch($order, $lot->lot_number, $quantity, 'TEST-STOCK', $users['receiving']);
            $transfer = DB::table('execution_transfers')->where('work_order_id', $order->id)->value('id');
            $handoff->sign($order, $transfer, $lot->lot_number, $quantity, $users['operator']);
        });

        return [$order, $lot];
    }

    public static function qualify(array $fixture): void
    {
        foreach ($fixture['stations'] as $station) {
            foreach (['operator', 'quality'] as $role) {
                DB::table('execution_qualifications')->insert(['user_id' => $fixture['users'][$role]->id, 'workstation_id' => $station->id,
                    'assigned_by' => $fixture['users']['supervisor']->id, 'approved_by' => $fixture['users']['engineer']->id,
                    'valid_until' => today()->addMonth()]);
            }
        }
    }
}
