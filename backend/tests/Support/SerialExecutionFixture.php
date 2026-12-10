<?php

namespace Tests\Support;

use App\Enums\RevisionLifecycle;
use App\Models\BomItem;
use App\Models\InspectionPlan;
use App\Models\Line;
use App\Models\LotSequence;
use App\Models\Material;
use App\Models\MaterialType;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Support\InspectionPermissions;
use Illuminate\Support\Facades\Hash;

class SerialExecutionFixture
{
    public static function install(string $password): array
    {
        $raw = Warehouse::firstOrCreate(['code' => 'CDU-RAW'], ['name' => 'CDU 原料仓', 'kind' => 'raw_material', 'is_active' => true]);
        Warehouse::firstOrCreate(['code' => 'CDU-FG'], ['name' => 'CDU 成品仓', 'kind' => 'finished_goods', 'is_active' => true]);
        $line = Line::firstOrCreate(['code' => 'CDU-SERIAL'], ['name' => 'CDU 逐台装配线', 'is_active' => true, 'warehouse_id' => $raw->id]);
        $stations = [];
        foreach (['装泵', '气密测试'] as $index => $name) {
            $stations[] = Workstation::firstOrCreate(['line_id' => $line->id, 'code' => 'CDU-S'.($index + 1)], ['name' => $name, 'is_active' => true]);
        }
        $type = MaterialType::firstOrCreate(['code' => 'CDU-RAW'], ['name' => '演练原材料']);
        $material = Material::firstOrCreate(['code' => 'CDU-PUMP'], ['name' => '演练冷却水泵', 'is_active' => true, 'material_type_id' => $type->id, 'unit_of_measure' => '件', 'tracking_type' => 'batch', 'stock_quantity' => 0]);
        Material::firstOrCreate(['code' => 'CDU-WRONG'], ['name' => '非 BOM 泵', 'is_active' => true, 'material_type_id' => $type->id, 'unit_of_measure' => '件', 'tracking_type' => 'batch']);
        InspectionPlan::firstOrCreate(['name' => '泵进货必检', 'material_id' => $material->id], ['criteria' => [
            ['name' => '轴径', 'type' => 'measurement', 'required' => true, 'spec_min' => 9.8, 'spec_max' => 10.2]],
            'is_active' => true, 'published_at' => now()]);
        $product = ProductType::firstOrCreate(['code' => 'CDU-SERIAL'], ['name' => '逐台验收 CDU', 'unit_of_measure' => '台', 'is_active' => true]);
        $revisions = [];
        foreach (['A', 'B'] as $i => $letter) {
            $template = ProcessTemplate::firstOrCreate(['product_type_id' => $product->id, 'name' => 'CDU 工艺 '.$letter],
                ['version' => $i + 1, 'is_active' => true]);
            foreach ($stations as $j => $station) {
                TemplateStep::firstOrCreate(['process_template_id' => $template->id, 'step_number' => $j + 1], [
                    'name' => $station->name, 'instruction' => $j ? '核对设备运行结果。' : '扫描水泵批号并核对安装方向。',
                    'workstation_id' => $station->id, 'requires_confirmation' => ! $j]);
            }
            BomItem::firstOrCreate(['process_template_id' => $template->id, 'material_id' => $material->id], ['quantity_per_unit' => 1, 'scrap_percentage' => 0]);
            $revisions[$letter] = ProductRevision::firstOrCreate(['product_type_id' => $product->id, 'revision_code' => $letter],
                ['process_template_id' => $template->id, 'lifecycle_status' => RevisionLifecycle::Released, 'released_at' => now()]);
        }
        foreach ([['CP', LotSequence::PURPOSE_PROCESS_SERIAL], ['CS', LotSequence::PURPOSE_UNIT_SERIAL]] as [$prefix,$purpose]) {
            LotSequence::firstOrCreate(['product_type_id' => $product->id, 'purpose' => $purpose], [
                'name' => $prefix, 'pattern' => $prefix.'-[seq]', 'prefix' => $prefix.'-', 'pad_size' => 5, 'current_number' => 0, 'is_active' => true]);
        }
        $users = [];
        foreach ([
            'pmc' => ['PMC 计划员', ['create work orders']],
            'receiving' => ['仓库收货员', [InspectionPermissions::RECEIVE, InspectionPermissions::PERFORM]],
            'operator' => ['装配操作员', [Execution::OPERATE, Execution::MATERIAL_SIGN]],
            'tester' => ['气密测试工位', [Execution::DEVICE]],
            'quality' => ['过程质量员', [Execution::QUALITY, InspectionPermissions::DISPOSITION]],
            'fqc' => ['成品质检员', [Execution::FINAL]],
            'engineer' => ['工艺工程师', [Execution::ENGINEER]],
            'supervisor' => ['车间主管', [Execution::SUPERVISE]],
            'buyer' => ['采购员', [InspectionPermissions::CLOSE_RECEIVING]],
            'shipping' => ['发运员', [Execution::SHIP]],
        ] as $name => [$title,$permissions]) {
            $user = User::firstOrCreate(['username' => 'cdu-'.$name], ['name' => $title, 'email' => 'flow-'.$name.'@example.test',
                'password' => Hash::make($password), 'force_password_change' => false, 'account_type' => 'user']);
            if (! $user->hasAnyRole(['Operator', 'Supervisor', 'Admin'])) {
                $user->assignRole('Operator');
            }
            $user->givePermissionTo($permissions);
            $user->lines()->syncWithoutDetaching([$line->id]);
            $users[$name] = $user;
        }

        return compact('line', 'stations', 'material', 'product', 'revisions', 'users');
    }

    public static function snapshot(): array
    {
        $boms = [];
        foreach (['A', 'B'] as $revision) {
            $boms[] = ['product' => 'CDU-SERIAL', 'revision' => $revision, 'source_ref' => 'DEMO-ERP-BOM-'.$revision,
                'materials' => [['code' => 'CDU-PUMP', 'revision' => $revision, 'qty' => 1, 'step' => 1]]];
        }

        return ['snapshot_at' => '2026-12-02T02:00:00Z', 'boms' => $boms,
            'lines' => [['organization_code' => 'DEMO', 'order_no' => 'CDU-PO', 'line_no' => '10', 'material_code' => 'CDU-PUMP',
                'supplier_code' => 'CDU-SUP', 'revision' => 'A', 'ordered_qty' => 100, 'baseline_received_qty' => 0, 'erp_receivable' => true]],
            'locations' => [['warehouse_code' => 'CDU-RAW', 'code' => 'CDU-R01', 'name' => '原料 01'], ['warehouse_code' => 'CDU-FG', 'code' => 'CDU-F01', 'name' => '成品 01']],
            'sales' => [['order_no' => 'CDU-SO', 'line_no' => '10', 'customer_code' => 'DEMO-CUST', 'product' => 'CDU-SERIAL', 'revision' => 'A', 'quantity' => 100, 'active' => true],
                ['order_no' => 'CDU-SO', 'line_no' => '20', 'customer_code' => 'DEMO-CUST', 'product' => 'CDU-SERIAL', 'revision' => 'B', 'quantity' => 100, 'active' => true],
                ['order_no' => 'CDU-OTHER', 'line_no' => '10', 'customer_code' => 'OTHER', 'product' => 'CDU-SERIAL', 'revision' => 'A', 'quantity' => 20, 'active' => true]]];
    }

    public static function rules(): array
    {
        return [
            ['number' => 1, 'critical' => true, 'timed' => false, 'test' => false, 'ipqc_every' => 1, 'checks' => ['装配方向正确']],
            ['number' => 2, 'critical' => true, 'timed' => true, 'test' => true, 'ipqc_every' => 0, 'checks' => []],
        ];
    }
}
