<?php

declare(strict_types=1);

// Run after migrate:fresh and db:seed on a disposable walkthrough database.
// Seed and serve with the same APP_ENV=local, APP_TIMEZONE=Asia/Shanghai and APP_KEY.
use App\Enums\RevisionLifecycle;
use App\Models\Attachment;
use App\Models\BomItem;
use App\Models\EngineeringDocument;
use App\Models\ExecutionDefectCode;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionShiftStaffing;
use App\Models\InspectionPlan;
use App\Models\LabelTemplate;
use App\Models\Line;
use App\Models\LotSequence;
use App\Models\MachineConnection;
use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\MqttConnection;
use App\Models\Pallet;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\PurchaseDeliveryLine;
use App\Models\PurchaseIntakeStandard;
use App\Models\PurchaseOrderLine;
use App\Models\ReceivingLocation;
use App\Models\ScrapReason;
use App\Models\SerialUnit;
use App\Models\StationBadge;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\Tool;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\InspectionPhotoUpload;
use App\Services\Execution\LinesideWarehouseService;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\PersonnelCapabilities;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ProductionTimeCorrections;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitShortageService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Logistics\ShipmentLoadingService;
use App\Services\Quality\ReceivingSamplingService;
use App\Services\Traceability\SerialTraceService;
use App\Services\Warehouse\PurchaseDeliveryIntakeService;
use App\Support\LoginPin;
use App\Support\TenantContext;
use Database\Seeders\ExecutionDefectCodesSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__, 2).'/backend/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/backend/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

final class Walkthrough
{
    private const FACTORY = '示范智能装备制造厂';
    private const MANIFEST = 'mes_walkthrough_fixture_ids_v2';
    private const PASSWORD = 'Walkthrough123!';
    private const USERS = [
        'admin' => ['username' => 'wt_admin', 'pin' => '123456', 'badge' => 'BDG-WT-ADMIN'],
        'engineer' => ['username' => 'wt_eng', 'pin' => '111222', 'badge' => 'BDG-WT-ENG'],
        'pmc' => ['username' => 'wt_pmc', 'pin' => '222333'],
        'warehouse' => ['username' => 'wt_wh', 'pin' => '333444'],
        'whManagerShip' => ['username' => 'wt_whmgr', 'pin' => '333555'],
        'operator1' => ['username' => 'wt_op1', 'pin' => '444555', 'badge' => 'BDG-WT-OP1'],
        'operator2' => ['username' => 'wt_op2', 'pin' => '555666', 'badge' => 'BDG-WT-OP2'],
        'quality' => ['username' => 'wt_qa', 'pin' => '666777', 'badge' => 'BDG-WT-QA'],
        'fqcOnly' => ['username' => 'wt_fqc_only', 'pin' => '777888', 'badge' => 'BDG-WT-FQC1'],
        'fqcFull' => ['username' => 'wt_fqc', 'pin' => '777999', 'badge' => 'BDG-WT-FQC2'],
        'shipping' => ['username' => 'wt_ship', 'pin' => '888999'],
        'supervisor1' => ['username' => 'wt_sup1', 'pin' => '999111', 'badge' => 'BDG-WT-SUP1'],
        'supervisor2' => ['username' => 'wt_sup2', 'pin' => '999222', 'badge' => 'BDG-WT-SUP2'],
        'afterSales' => ['username' => 'wt_aftersales'],
        'forcePwdChange' => ['username' => 'wt_forcepwd', 'password' => 'TempChange123!'],
        'customOp' => ['username' => 'wt_customop', 'pin' => '444666'],
    ];
    private const FILES = [
        'photoPng' => '/tmp/wt-sample-photo.png',
        'testLogCsv' => '/tmp/wt-testlog.csv',
        'bomCsv' => '/tmp/wt-bom.csv',
    ];
    private const SALES = [
        'main' => ['orderNo' => 'SO-2026-001', 'line1' => '10', 'line2' => '20'],
        'other' => ['orderNo' => 'SO-2026-002', 'line1' => '10'],
        'small' => ['orderNo' => 'SO-2026-SMALL', 'line1' => '10'],
    ];
    // Only the two loose cartons need a choice between the main and small sales orders.
    private const SHIPPING_MODULES = ['shipReady' => 7, 'shipLoose' => 2, 'shipOther' => 1];
    private const UNITS = [
        'terminalRun' => 'CDU200-TERM-001', 'travelerRun' => 'CDU200-TRV-001',
        'ipqcPending' => 'CDU200-IPQC-001', 'heldRework' => 'CDU200-HOLD-001',
        'fqcPending1' => 'CDU200-FQC-001', 'fqcPending2' => 'CDU200-FQC-002',
        'packReady' => 'CDU200-PACK-001', 'shippedRef' => 'CDU200-SHIPPED-REF',
        'scrapCandidate' => 'CDU200-SCRAP-001', 'unpacked' => 'CDU200-UNPACKED-01',
        'noFqc' => 'CDU200-NOFQC-01', 'shortageBlocked' => 'CDU200-SHORT-01',
    ];
    private const CONTAINERS = [
        'palletSingle' => ['palletNo' => 'PAL-WT-001', 'units' => ['CDU200-SP-001', 'CDU200-SP-002']],
        'cartonLoose1' => ['cartonNo' => 'CTN-WT-001', 'units' => ['CDU200-SC-001']],
        'cartonLoose2' => ['cartonNo' => 'CTN-WT-002', 'units' => ['CDU200-SC-002']],
        'cartonByUnitSn' => ['cartonNo' => 'CTN-WT-003', 'unitSn' => 'CDU200-SU-001'],
        'mixedPallet' => ['palletNo' => 'PAL-WT-002', 'units' => ['CDU200-SM-001']],
        'mixedCarton' => ['cartonNo' => 'CTN-WT-004', 'units' => ['CDU200-SM-002']],
        'otherSalesOrderCarton' => ['cartonNo' => 'CTN-WT-OTHER-SO', 'units' => ['CDU200-SO2-001']],
        'palletWithScrap' => ['palletNo' => 'PAL-WT-SCRAP'],
        'palletCancelTest' => ['palletNo' => 'PAL-WT-CANCEL'],
        'alreadyShippedPallet' => ['palletNo' => 'PAL-WT-REF'],
    ];

    private Tenant $tenant;
    private array $fixtures = [];
    private array $users = [];
    private array $lines = [];
    private array $stations = [];
    private array $bins = [];
    private array $materials = [];
    private array $lots = [];
    private array $orders = [];
    private array $parts = [];
    private array $actions = [];
    private string $photo;

    public function run(): void
    {
        if (! app()->environment('local', 'testing') || ! filled(config('app.key'))) {
            throw new RuntimeException('请在独立演示环境运行，填充与服务端须使用相同的 APP_ENV=local、APP_KEY 和工厂时区。');
        }
        $path = getenv('FIXTURES_PATH') ?: '/tmp/walkthrough-fixtures.json';
        $this->photo = $this->drawPhoto();
        $fixtures = DB::transaction(function () {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', [self::MANIFEST]);
            }
            $existing = DB::table('system_settings')->where('key', self::MANIFEST)->value('value');
            if ($existing !== null) {
                $data = json_decode($existing, true, flags: JSON_THROW_ON_ERROR);
                $this->tenant = Tenant::where('name', self::FACTORY)->findOrFail($data['tenant']['id']);
                $this->verifyBadges();

                return $data;
            }

            // The global Operator grants and PIN policy must only change on a fresh demo installation.
            if (Tenant::where('name', '!=', 'Default')->exists() || Tenant::count() > 1 || DB::table('users')->exists()
                || DB::table('lines')->exists() || DB::table('work_orders')->exists()) {
                throw new RuntimeException('请在刚完成迁移和基础填充的独立演示库运行，已有用户或组织的库不能导入。');
            }
            // The initial migration inserts an empty Default tenant even on migrate:fresh.
            $this->tenant = Tenant::first() ?? new Tenant;
            $this->tenant->fill(['name' => self::FACTORY])->save();
            app(TenantContext::class)->set($this->tenant->id);
            $this->fixtures['tenant'] = $this->tenant->only('id', 'name');
            LoginPin::setEnabled(true);
            LabelTemplate::ensureDefaultsForScope($this->tenant->id);
            (new ExecutionDefectCodesSeeder)->run();
            $this->people();
            $this->plant();
            $this->verifyBadges();
            $this->inventory();
            $this->purchases();
            $this->engineering();
            $this->planning();
            $this->supply();
            $this->production();
            $this->equipment();

            // The database transaction publishes only non-secret identifiers. Re-exporting never replays a movement.
            DB::table('system_settings')->insert([
                'key' => self::MANIFEST, 'value' => Execution::json($this->fixtures), 'updated_at' => now(),
            ]);

            return $this->fixtures;
        });

        $data = ['baseUrl' => 'http://127.0.0.1:18080', 'tenant' => $fixtures['tenant'],
            'password' => self::PASSWORD, 'users' => self::USERS, ...$fixtures,
            'salesOrders' => self::SALES, 'shippingContainers' => self::CONTAINERS, 'sampleFiles' => self::FILES];
        $this->write(self::FILES['photoPng'], $this->photo);
        // MultiRunTestLogSplitter reads JSONL regardless of extension. Keep the same bytes for a repeated run_id.
        $snapshot = Carbon::parse(DB::table('system_settings')->where('key', self::MANIFEST)->value('updated_at'));
        $this->write(self::FILES['testLogCsv'], $this->testLog(self::UNITS['travelerRun'], endedAt: $snapshot)."\n");
        $this->write(self::FILES['bomCsv'], "material_code,quantity_per_unit,step_number,supply_mode,notes\r\n"
            ."MAT-ALT-TUBE,1,20,factory_bind,备用管路核验\r\n");
        $this->write($path, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        fwrite(STDOUT, "示范工厂演练数据已就绪 {$path}\n");
    }

    private function write(string $path, string $contents): void
    {
        $temp = tempnam(dirname($path), '.wt-');
        if (! $temp || file_put_contents($temp, $contents) !== strlen($contents) || ! rename($temp, $path)) {
            if ($temp && is_file($temp)) {
                unlink($temp);
            }
            throw new RuntimeException("无法写入 {$path}");
        }
    }

    private function drawPhoto(): string
    {
        $image = imagecreatetruecolor(640, 480);
        $blue = imagecolorallocate($image, 22, 53, 87);
        $green = imagecolorallocate($image, 12, 144, 124);
        $white = imagecolorallocate($image, 237, 246, 249);
        imagefill($image, 0, 0, $white);
        imagefilledrectangle($image, 0, 0, 639, 68, $blue);
        imagestring($image, 5, 32, 26, 'CDU-200   /   WT-20   /   20.0 N.m', $white);
        imagesetthickness($image, 16);
        imagerectangle($image, 74, 130, 564, 373, $blue);
        imageline($image, 74, 250, 564, 250, $green);
        foreach ([192, 446] as $x) {
            imagefilledellipse($image, $x, 250, 110, 110, $blue);
            imagefilledellipse($image, $x, 250, 66, 66, $white);
            imagefilledellipse($image, $x, 250, 36, 36, $green);
        }
        imagestring($image, 5, 220, 417, '18.0  <  20.0  <  22.0', $blue);
        ob_start();
        imagepng($image);

        return ob_get_clean();
    }

    private function people(): void
    {
        $operate = ['execution.operate', 'execution.material_sign', 'view work orders', 'view engineering documents', 'start batch step', 'complete batch step'];
        $warehouse = ['receiving.receive', 'receiving.close', 'warehouse.issue', 'warehouse.inventory', 'tab:warehouse', 'view work orders'];
        $supervise = ['execution.supervise', 'execution.operate', 'execution.quality', 'approve work order changes', 'view work orders', 'create work orders', 'edit work orders'];
        $accounts = [
            'admin' => ['示范厂管理员', 'Admin', []],
            'engineer' => ['工艺工程师', 'Operator', ['execution.engineer', 'tab:product_engineering', 'tab:materials', 'tab:production',
                'view products', 'manage products', 'view process templates', 'manage process templates', 'view lines', 'manage lines',
                'view engineering documents', 'manage engineering documents', 'view work orders', 'view tools', 'manage tools',
                'view maintenance events', 'manage maintenance events', 'execution.operate']],
            'pmc' => ['生产计划员', 'Operator', ['create work orders', 'edit work orders', 'view work orders', 'approve work order changes', 'execution.operate', 'tab:orders']],
            'warehouse' => ['仓库收发员', 'Operator', $warehouse],
            'whManagerShip' => ['仓库主管', 'Warehouse Manager', [...$warehouse, 'execution.ship']],
            'operator1' => ['装配一岗', 'Operator', $operate],
            'operator2' => ['装配二岗', 'Operator', $operate],
            'quality' => ['过程质量员', 'Operator', ['execution.quality', 'inspections.perform', 'inspections.disposition', 'receiving.receive', 'execution.operate', 'view work orders', 'view process templates', 'view tools']],
            'fqcOnly' => ['终检专岗', 'Operator', ['execution.fqc']],
            'fqcFull' => ['终检放行员', 'Operator', ['execution.fqc', 'execution.quality', 'view work orders', 'inspections.perform']],
            'shipping' => ['发运员', 'Operator', ['execution.ship', 'view work orders', 'tab:warehouse', 'warehouse.inventory']],
            'supervisor1' => ['一班主管', 'Supervisor', $supervise],
            'supervisor2' => ['二班主管', 'Supervisor', $supervise],
            'afterSales' => ['售后服务员', 'After Sales', ['trace.after-sales']],
            'forcePwdChange' => ['新入职员工', 'Operator', ['view work orders']],
            'customOp' => ['专岗操作员', '产线专岗操作员', ['execution.operate', 'view work orders', 'start batch step', 'complete batch step']],
        ];
        // Spatie permissions are additive. Preserve the original grants on every other operator.
        $operator = Role::findByName('Operator', 'web');
        $defaults = $operator->permissions->pluck('name')->all();
        $operator->syncPermissions([]);
        foreach ($accounts as $key => [$name, $roleName, $permissions]) {
            $account = self::USERS[$key];
            $user = User::create([
                'name' => $name, 'username' => $account['username'], 'email' => $account['username'].'@example.test',
                'account_type' => 'user', 'tenant_id' => $this->tenant->id, 'workbench_login_enabled' => true,
                'password' => $account['password'] ?? self::PASSWORD, 'force_password_change' => $key === 'forcePwdChange',
                'pin' => isset($account['pin']) ? Hash::make($account['pin']) : null,
            ]);
            $role = Role::findOrCreate($roleName, 'web');
            foreach ($permissions as $permission) {
                Permission::findOrCreate($permission, 'web');
            }
            if ($roleName === 'Operator' && $key !== 'fqcOnly') {
                $permissions = array_unique([...$permissions, ...$defaults]);
            }
            if (in_array($roleName, ['Warehouse Manager', 'After Sales', '产线专岗操作员'], true)) {
                $role->syncPermissions($permissions);
            } else {
                $user->givePermissionTo($permissions);
            }
            $user->assignRole($role);
            $this->users[$key] = $user;
        }
        Role::findByName('Admin', 'web')->givePermissionTo(['warehouse.inventory', 'warehouse.issue', 'tab:warehouse']);
        // The shared dictionary is read-only even for a tenant Admin. Keep the factory
        // account scoped and use a separate standalone dictionary editor for ch16.
        app(TenantContext::class)->within(null, function () use ($operator) {
            $username = self::USERS['admin']['username'].'_reasons';
            $editor = User::create(['name' => '共享字典维护员', 'username' => $username, 'email' => $username.'@example.test',
                'account_type' => 'user', 'tenant_id' => null, 'workbench_login_enabled' => true, 'password' => self::PASSWORD]);
            $editor->assignRole($operator);
            $editor->givePermissionTo(['manage system settings', 'inspections.perform']);
        });
        foreach (['DIM-OOS' => '尺寸超差', 'SURF-DEF' => '表面缺陷', 'WRONG-MAT' => '用料错误',
            'MACH-FAIL' => '设备故障', 'OP-ERR' => '操作失误'] as $code => $name) {
            ScrapReason::where('code', $code)->update(['name' => $name]);
        }
        $admin = $this->users['admin'];
        auth()->setUser($admin);
        $badges = app(StationBadgeAccess::class);
        foreach (self::USERS as $key => $account) {
            if (! isset($account['badge'])) {
                continue;
            }
            $user = $this->users[$key];
            if ($badges->canIssue($user)) {
                $badges->assign($admin, $user->id, $account['badge']);
            } else {
                // Administrative badges can exist, but terminal access still excludes Admin and Supervisor.
                $worker = Worker::forceCreate(['code' => 'WT-'.$user->id, 'name' => $user->name, 'is_active' => true, 'tenant_id' => $this->tenant->id]);
                $user->update(['worker_id' => $worker->id]);
                StationBadge::create(['tenant_id' => $this->tenant->id, 'worker_id' => $worker->id, 'user_id' => $user->id,
                    'fingerprint' => hash_hmac('sha256', "station-badge|{$this->tenant->id}|".$account['badge'], config('app.key'))]);
            }
            $user->refresh();
        }
    }

    private function verifyBadges(): void
    {
        $badges = app(StationBadgeAccess::class);
        foreach (['operator1', 'operator2', 'quality'] as $role) {
            $account = self::USERS[$role];
            $worker = $badges->signingUser($this->tenant->id, $account['badge']);
            Execution::require($worker?->username === $account['username'] && $badges->canEnterTerminal($worker),
                '演示工牌无法识别，请核对填充和服务端是否使用相同的 APP_KEY 与本地环境。');
        }
    }

    private function plant(): void
    {
        $warehouses = [];
        foreach (['raw' => ['WH-RAW', '原料主仓'], 'aux' => ['WH-AUX', '原料辅仓'], 'fg' => ['WH-FG', '成品仓']] as $key => [$code, $name]) {
            $warehouses[$key] = Warehouse::create([
                'code' => $code, 'name' => $name, 'kind' => $key === 'fg' ? Warehouse::KIND_FINISHED_GOODS : Warehouse::KIND_RAW_MATERIAL,
                'is_default' => $key === 'raw', 'is_active' => true,
            ]);
            $this->fixtures['warehouses'][$key] = $warehouses[$key]->only('id', 'code');
        }
        foreach ([
            'rawMain' => ['raw', 'RAW-A01', '原料一号位'], 'rawAux' => ['aux', 'AUX-B01', '辅仓一号位'],
            'quarantine' => ['raw', 'QUAR-01', '隔离区'], 'fgMain' => ['fg', 'FG-A01', '成品一号位'],
            'preasm' => ['raw', 'PA-A01', '预装交接位'],
        ] as $key => [$warehouse, $code, $name]) {
            $this->bins[$key] = ReceivingLocation::create([
                'tenant_id' => $this->tenant->id, 'warehouse_id' => $warehouses[$warehouse]->id, 'code' => $code,
                'name' => $name, 'is_active' => true, 'is_quarantine' => $key === 'quarantine',
            ]);
            $this->fixtures['bins'][$key] = $code;
        }
        foreach (['main' => ['L1-CDU', '冷却机组一线'], 'second' => ['L2-CDU', '冷却机组二线'], 'inactive' => ['L3-OLD', '停用试制线']] as $key => [$code, $name]) {
            $line = Line::create(['code' => $code, 'name' => $name, 'is_active' => $key !== 'inactive', 'warehouse_id' => $warehouses['raw']->id]);
            $this->lines[$key] = $line;
            $this->fixtures['lines'][$key] = $line->only('id', 'code');
        }
        $main = $this->lines['main']->id;
        $second = $this->lines['second']->id;
        foreach ($this->users as $key => $user) {
            if (! in_array($key, ['afterSales', 'forcePwdChange'], true)) {
                $user->lines()->sync($key === 'customOp' ? [$main] : [$main, $second]);
            }
        }
        $admin = $this->users['admin'];
        $lineside = app(LinesideWarehouseService::class)->store($admin, [
            'scope' => 'lines', 'line_ids' => [$main], 'code' => 'WH-LS-01', 'name' => '一线线边仓', 'high_value_threshold' => 500,
        ]);
        $this->fixtures['warehouses']['lineside'] = $lineside->only('id', 'code');
        $crafts = array_map(fn ($name) => StationCrafts::create($admin, $name)->id, ['电工', '管路', '终检']);
        $names = ['prep' => '作业准备', 'asm' => '整机装配', 'test' => '性能测试', 'fqc' => '终检放行', 'pack' => '包装入库', 'preasm' => '模组预装'];
        foreach ($names as $key => $name) {
            $type = WorkstationType::forceCreate(['tenant_key' => $this->tenant->id, 'code' => 'CAP-'.strtoupper($key), 'name' => $name, 'is_active' => true]);
            // Three assemblies stay open. Two unpacked units share the packing bench with a two-unit pallet.
            $station = Workstation::create(['line_id' => $main, 'code' => 'WS-'.strtoupper($key), 'name' => $name.'工位',
                'is_active' => true, 'workstation_type_id' => $type->id, 'execution_capacity' => in_array($key, ['asm', 'pack'], true) ? 4 : 1]);
            $station->executionCapabilities()->attach($type->id);
            $this->stations[$key] = $station;
            $this->fixtures['workstations'][$key] = $station->only('id', 'code');
        }
        $backup = Workstation::create(['line_id' => $second, 'code' => 'WS-CDU-02', 'name' => '二线综合工位',
            'is_active' => true, 'workstation_type_id' => $this->stations['asm']->workstation_type_id]);
        $backup->executionCapabilities()->sync(array_column($this->stations, 'workstation_type_id'));
        $qualifications = app(UnitQualityService::class);
        foreach (['operator1', 'operator2', 'quality', 'fqcFull', 'fqcOnly', 'engineer'] as $key) {
            $user = $this->users[$key];
            $finalOnly = $key === 'fqcOnly';
            app(PersonnelCapabilities::class)->syncUserCrafts($admin, $user, $finalOnly ? [$crafts[2]] : $crafts);
            $approver = $this->users[$key === 'engineer' ? 'quality' : 'engineer'];
            foreach ($finalOnly ? [$this->stations['fqc']] : [...$this->stations, $backup] as $station) {
                $qualifications->assign($user, $station, today()->addYear()->toDateString(), $this->users['supervisor1']);
                $id = DB::table('execution_qualifications')->where(['user_id' => $user->id, 'workstation_id' => $station->id])->sole()->id;
                $qualifications->certify($id, $approver);
            }
        }
        Workstation::create(['line_id' => $main, 'code' => 'WS-WT-OLD', 'name' => '旧装配工位', 'is_active' => false])->delete();
        ExecutionDefectCode::create(['tenant_id' => $this->tenant->id, 'code' => 'WT-OLD', 'name' => '旧版外观缺陷',
            'category' => 'appearance', 'severity' => 'minor', 'is_active' => false])->delete();
    }

    private function inventory(): void
    {
        $type = MaterialType::create(['code' => 'WT-RAW', 'name' => '冷却机组配件']);
        $items = [
            // Keep the 48 traceable pumps and leave ten received pieces for new SN registrations.
            'pump' => ['MAT-PUMP', '循环水泵', 'serial', 1200, 'LOT-PUMP-01', 58, 48],
            'valve' => ['MAT-VALVE', '流量调节阀', 'serial', 360, 'LOT-VALVE-01', 48],
            'tube' => ['MAT-TUBE', '耐压软管', 'batch', 28, 'LOT-TUBE-01', 200],
            'altTube' => ['MAT-ALT-TUBE', '耐压软管替代件', 'batch', 30, 'LOT-ALT-01', 100],
            'bolt' => ['MAT-BOLT', '不锈钢螺栓', 'none', 1, 'LOT-BOLT-01', 500],
            'supplierCable' => ['MAT-SUP-CABLE', '随件电缆', 'none', 12],
            'module' => ['CDU-MOD', '预装阀组', 'serial', 680],
        ];
        foreach ($items as $key => $item) {
            [$code, $name, $tracking, $price] = $item;
            $material = Material::create(['code' => $code, 'name' => $name, 'material_type_id' => $type->id, 'tracking_type' => $tracking,
                'unit_of_measure' => '件', 'unit_price' => $price, 'price_currency' => 'CNY', 'is_active' => true, 'stock_quantity' => 0]);
            $this->materials[$key] = $material;
            if ($key === 'module') {
                continue;
            }
            $data = $material->only('id', 'code');
            if (isset($item[4])) {
                $lot = $this->lot($material, $item[4], $item[5], 'rawMain');
                $this->lots[$key] = $lot;
                $data += ['lot' => $lot->lot_number, 'lotId' => $lot->id];
                if ($tracking === 'serial') {
                    $serials = array_map(fn ($i) => sprintf('%s-SN-%03d', strtoupper($key), $i), range(1, $item[6] ?? $item[5]));
                    app(LotSerialRegistry::class)->supplementLotSerials($lot, $serials, actor: $this->users['warehouse']);
                    $data['serials'] = array_slice($serials, 0, $key === 'pump' ? 4 : 2);
                }
            }
            if ($key === 'tube') {
                $data['auxLot'] = $this->lot($material, 'LOT-TUBE-AUX', 100, 'rawAux')->lot_number;
                $data['heldLot'] = $this->lot($material, 'LOT-TUBE-HELD', 50, 'quarantine')->lot_number;
            }
            $this->fixtures['materials'][$key] = $data;
        }
        Material::create(['code' => 'MAT-WT-OLD', 'name' => '旧版密封圈', 'material_type_id' => $type->id, 'tracking_type' => 'batch',
            'unit_of_measure' => '件', 'stock_quantity' => 0, 'is_active' => false])->delete();
    }

    private function lot(Material $material, string $code, int $qty, string $bin): MaterialLot
    {
        $location = $this->bins[$bin];
        $held = $location->is_quarantine;
        $lot = MaterialLot::create([
            'material_id' => $material->id, 'lot_number' => $code, 'warehouse_id' => $location->warehouse_id,
            'quantity_received' => $qty, 'quantity_available' => $qty, 'unit_of_measure' => $material->unit_of_measure,
            'status' => $held ? MaterialLot::STATUS_QUARANTINE : MaterialLot::STATUS_RELEASED, 'received_at' => now()->subDays(7),
            'held_at' => $held ? now() : null, 'held_by_id' => $held ? $this->users['quality']->id : null,
            'hold_reason' => $held ? '隔离复核耐压等级' : null, 'created_by_id' => $this->users['warehouse']->id,
            'extra_data' => ['location_code' => $location->code, 'receiving_location_id' => $location->id],
        ]);
        WarehouseStock::create(['warehouse_id' => $location->warehouse_id, 'material_id' => $material->id,
            'material_lot_id' => $lot->id, 'quantity' => $qty, 'unit_of_measure' => $material->unit_of_measure]);
        $material->increment('stock_quantity', $qty);

        return $lot;
    }

    private function purchases(): void
    {
        $quality = $this->users['quality'];
        $pump = $this->materials['pump'];
        $plan = InspectionPlan::create(['name' => '水泵进货抽样检验', 'material_id' => $pump->id, 'is_active' => true,
            'published_at' => now(), 'version' => 1, 'criteria' => [
                ['name' => '轴径', 'type' => 'measurement', 'required' => true, 'spec_min' => 9.8, 'spec_max' => 10.2, 'unit' => '毫米'],
                ['name' => '外观无磕碰', 'type' => 'pass_fail', 'required' => true],
            ]]);
        app(ReceivingSamplingService::class)->publish($pump, $plan, '', 'SIP-WT-001', '1.0', [
            ['min' => 1, 'max' => 4, 'size' => 1, 'accept' => 0, 'reject' => 1],
            ['min' => 5, 'max' => 1000, 'size' => 5, 'accept' => 0, 'reject' => 1],
        ], false, $quality);
        foreach (['valve' => ['ordinary', '出厂合格证'], 'altTube' => ['quality', null], 'bolt' => ['ordinary', null]] as $key => [$mode, $cert]) {
            PurchaseIntakeStandard::create(['material_id' => $this->materials[$key]->id, 'revision' => '', 'mode' => $mode,
                'certificate_name' => $cert, 'published_by_id' => $quality->id]);
        }
        $normal = ['poNo' => 'PO-2026-001', 'deliveryNo' => 'DN-2026-001'];
        $exceptions = ['poNo' => 'PO-2026-002'];
        $rows = [
            ['pump', '10', 'normal'], ['tube', '20', 'normal'],
            ['tube', '10', 'over'], ['valve', '20', 'certificate_pending'], ['altTube', '30', 'standard_pending'],
            ['bolt', '40', 'putaway'], ['pump', '50', 'iqc'],
        ];
        foreach ($rows as [$key, $number, $kind]) {
            $isNormal = $kind === 'normal';
            $material = $this->materials[$key];
            $line = PurchaseOrderLine::create(['tenant_id' => $this->tenant->id, 'organization_code' => 'WT',
                'order_no' => $isNormal ? $normal['poNo'] : $exceptions['poNo'], 'line_no' => $number,
                'supplier_code' => 'SUP-WT-001', 'material_id' => $material->id, 'ordered_qty' => 100, 'baseline_received_qty' => 0,
                'erp_receivable' => true, 'snapshot_at' => now()]);
            $source = ['organization_code' => 'WT', 'order_no' => $line->order_no, 'purchase_line_no' => $number,
                'material_code' => $material->code, 'material_revision' => null, 'expected_qty' => PurchaseDeliveryIntakeService::decimal(10)];
            $header = ['supplier_code' => $line->supplier_code, 'delivery_no' => $isNormal ? $normal['deliveryNo'] : 'DN-2026-002',
                'delivery_line_no' => $number];
            if ($isNormal) {
                PurchaseDeliveryLine::create($header + ['tenant_key' => $this->tenant->id, 'source_line' => $source, 'snapshot_at' => now()]);
                continue;
            }
            $qty = $kind === 'over' ? 12 : 10;
            $receipt = app(PurchaseDeliveryIntakeService::class)->register($header + $source + [
                'received_qty' => $qty, 'delivery_date' => today()->toDateString(),
                'supplier_lots' => [['reference' => 'WT-IN-'.$number, 'quantity' => $qty]],
            ], $this->users['warehouse']);
            if ($kind === 'iqc') {
                $this->fixtures['iqc'] = ['pendingInspectionId' => $receipt->inspection()->firstOrFail()->id];
                continue;
            }
            Execution::require($kind === 'putaway' ? $receipt->canPutAway() : $receipt->intake_hold === $kind, "收货状态不符 {$kind}");
            $field = match ($kind) {
                'over' => 'overReceiptId', 'certificate_pending' => 'certReceiptId',
                'standard_pending' => 'stdReceiptId', 'putaway' => 'putawayReceiptId',
            };
            $exceptions[$field] = $receipt->id;
        }
        $this->fixtures['purchaseOrders'] = compact('normal', 'exceptions');
    }

    private function engineering(): void
    {
        $sheet = ['title' => '整机装配过程检验', 'sign_policy' => 'both', 'self_role' => '装配员', 'mutual_role' => '复核员',
            'items' => [
                ['id' => 'torque', 'label' => '接头拧紧扭矩', 'type' => 'numeric', 'unit' => 'N·m', 'min' => '18.0',
                    'max' => '22.0', 'precision' => 1, 'required' => true, 'ipqc_verify' => true],
                ['id' => 'direction', 'label' => '水泵方向正确', 'type' => 'boolean', 'required' => true],
                ['id' => 'seal', 'label' => '密封圈状态', 'type' => 'enum', 'options' => ['完好', '破损'], 'ok_values' => ['完好'], 'required' => true],
                ['id' => 'photo', 'label' => '安装标记与现场照片', 'type' => 'text', 'photo_policy' => 'required', 'required' => true],
            ]];
        foreach ([
            'unit_label_confirm' => ['首件贴码回扫', []], 'timed_operation' => ['预装扫码开工', []],
            'finish_step' => ['扫码完工', []],
            'material_bind' => ['扫码装配', []], 'inspection_sheet' => ['装配过程检', $sheet],
            'device_test' => ['读取性能报告', []], 'pack_to_stock' => ['包装入库', []],
            'check_item' => ['预装件检查', ['label' => '阀组连接可靠']],
        ] as $kind => [$name, $parameters]) {
            $this->actions[$kind] = app(StandardActions::class)->add($this->users['engineer'],
                ['code' => 'WT-'.strtoupper($kind), 'name' => $name, 'kind' => $kind, 'parameters' => $parameters]);
        }
        $label = $this->action('label', 'unit_label_confirm');
        $module = $this->product('module', 'CDU-MOD', '预装阀组', [
            $this->step(10, '阀组准备', 'preasm', [$label, $this->action('start_10', 'timed_operation')]),
            $this->step(20, '预装与交接', 'preasm', [$this->action('start_20', 'timed_operation'), $this->action('verify', 'check_item')]),
        ], ['bolt' => [2, 'factory_consumable']]);
        $binding = $this->action('install', 'material_bind') + ['parallel_preassembly' => [[
            'station' => $this->stations['preasm']->id, 'label' => '预装阀组', 'responsible' => '预装员',
            'item_code' => $module->code, 'revision' => '1', 'quantity' => 1, 'requires_quality' => true, 'bom_mode' => 'module',
        ]]];
        $this->product('cdu', 'CDU-200', '智能液冷机组', [
            $this->step(10, '作业前准备', 'prep', [$label]),
            $this->step(20, '整机装配与过程检', 'asm', [$binding, $this->action('inspect', 'inspection_sheet')])
                + ['class' => 'key', 'tools' => [['name' => '扭矩扳手', 'quantity' => 1]], 'ppe' => ['防护手套']],
            // TestReportService requires one exact source per step. Manual mode rejects device logs.
            $this->step(30, '性能测试', 'test', [$this->action('performance', 'device_test')
                + ['test_report' => ['mode' => 'device', 'min_reports' => 1]]]),
            // The compiler uses the last non-packing step and the route's fqc list for final signatures.
            $this->step(40, '终检放行', 'fqc', []),
            $this->step(50, '包装入库', 'pack', [$this->action('store', 'pack_to_stock')]),
        ], ['pump' => [1, 'factory_bind'], 'valve' => [1, 'factory_bind'], 'tube' => [1, 'factory_bind'],
            'bolt' => [4, 'factory_consumable'], 'supplierCable' => [1, 'supplier_provided'], 'module' => [1, 'factory_bind']]);
    }

    private function action(string $id, string $kind): array
    {
        return ['id' => $id, 'action_version_id' => $this->actions[$kind]];
    }

    private function step(int $number, string $name, string $key, array $actions): array
    {
        $station = $this->stations[$key];
        $actions[] = $this->action('finish_'.$number, 'finish_step');

        // A capability resolves on the order's line. Keep L1 as the design default and the module on its dedicated bench.
        return ['id' => 'step_'.$number, 'number' => $number, 'name' => $name, 'station_id' => $station->id,
            'capability_id' => $key === 'preasm' ? null : $station->workstation_type_id,
            'responsible' => $station->name, 'actions' => $actions];
    }

    private function product(string $key, string $code, string $name, array $steps, array $bom): ProductType
    {
        $product = ProductType::create(['code' => $code, 'name' => $name, 'unit_of_measure' => '台', 'is_active' => true]);
        $product->lines()->sync([$this->lines['main']->id, $this->lines['second']->id]);
        foreach (['PSN' => LotSequence::PURPOSE_PROCESS_SERIAL, 'SN' => LotSequence::PURPOSE_UNIT_SERIAL] as $prefix => $purpose) {
            $prefix = $code.'-'.$prefix.'-';
            LotSequence::create(['product_type_id' => $product->id, 'purpose' => $purpose, 'name' => $name.'发号',
                'pattern' => $prefix.'[seq]', 'prefix' => $prefix, 'pad_size' => 5, 'next_number' => 1]);
        }
        $isMain = $key === 'cdu';
        $data = $product->only('id', 'code');
        $engineer = $this->users['engineer'];
        foreach ($isMain ? [1, 2] : [1] as $version) {
            $template = ProcessTemplate::create(['product_type_id' => $product->id, 'name' => $name.'工艺第'.$version.'版',
                'version' => $version, 'is_active' => true]);
            foreach ($steps as $step) {
                $native = TemplateStep::create(['process_template_id' => $template->id, 'step_number' => $step['number'],
                    'name' => $step['name'], 'instruction' => '按作业指导完成'.$step['name'].'。', 'workstation_id' => $step['station_id'],
                    'workstation_type_id' => $step['capability_id'],
                    'kind' => $step['number'] === 50 ? 'packing' : 'production', 'requires_confirmation' => false]);
                if ($step['number'] === 20) {
                    $assembly = $native;
                }
            }
            $rows = $assignments = [];
            foreach ($bom as $item => [$qty, $mode]) {
                $material = $this->materials[$item];
                $component = $item === 'module' ? ['product_type_id' => $this->fixtures['products']['module']['id']] : ['material_id' => $material->id];
                BomItem::create($component + ['process_template_id' => $template->id, 'template_step_id' => $assembly->id,
                    'quantity_per_unit' => $qty, 'supply_mode' => $mode, 'scrap_percentage' => 0, 'sort_order' => count($rows)]);
                $rows[] = ['id' => $material->id, 'code' => $material->code, 'revision' => $item === 'module' ? '1' : null,
                    'qty' => $qty, 'step' => 20, 'supply_mode' => $mode];
                $assignments[] = ['key' => 'm'.$material->id.'_s20', 'step_id' => 'step_20', 'supply_mode' => $mode];
            }
            $revision = ProductRevision::create(['product_type_id' => $product->id, 'revision_code' => (string) $version,
                'process_template_id' => $template->id, 'lifecycle_status' => RevisionLifecycle::Released,
                'released_at' => now(), 'released_by_id' => $engineer->id]);
            DB::table('execution_boms')->insert(['product_revision_id' => $revision->id, 'source_ref' => 'WT-BOM-'.$code.'-'.$version,
                'snapshot_at' => now(), 'materials' => Execution::json($rows)]);
            $design = ['title' => $template->name, 'source' => 'erp', 'line_id' => $this->lines['main']->id, 'steps' => $steps,
                'bom' => $assignments, 'end_mode' => $isMain ? 'standard' : 'semi_finished',
                'fqc' => $isMain ? ['外观与铭牌合格', '性能测试合格'] : []];
            if ($version === 1) {
                $data += ['releasedRevisionId' => $revision->id, 'templateId' => $template->id];
                if ($isMain) {
                    $design['steps'][1]['sop_media_ids'] = [$this->documents($product, $revision)];
                }
            } else {
                $data['draftRevisionId'] = $revision->id;
            }
            $routes = app(RouteDesignService::class);
            $routes->start($revision, $engineer, null, $design['line_id']);
            $draft = RouteDesignService::versions($revision->id)->where('version', 0);
            $token = $routes->save($revision, $design, (clone $draft)->firstOrFail()->edit_token, $engineer);
            $review = $routes->inspection($revision, $draft->firstOrFail(), $this->users['quality']);
            Execution::require($review['may_approve'] ?? false, implode('，', $review['errors'] ?? ['路线不具备质量签审条件']));
            if ($version === 1) {
                $routes->approve($revision, $token, $review['fingerprint'], $this->users['quality']);
                $routes->publish($revision, $token, $engineer);
            }
        }
        $this->fixtures['products'][$key] = $data;

        return $product;
    }

    private function documents(ProductType $product, ProductRevision $revision): int
    {
        $path = 'walkthrough/'.$this->tenant->id.'/assembly.png';
        Execution::require(Storage::disk('local')->put($path, $this->photo), '无法存放工艺图');
        $hash = hash('sha256', $this->photo);
        $engineer = $this->users['engineer']->id;
        EngineeringDocument::create(['entity_type' => 'product_type', 'entity_id' => $product->id,
            'original_filename' => '机组装配图.png', 'package_type' => 'image', 'mime_type' => 'image/png',
            'file_size' => strlen($this->photo), 'revision' => '1', 'checksum' => $hash, 'storage_path' => $path,
            'lifecycle_status' => 'released', 'released_at' => now(), 'released_by_id' => $engineer, 'uploaded_by_id' => $engineer]);

        return DB::table('execution_route_sop_media')->insertGetId(['tenant_id' => $this->tenant->id,
            'product_revision_id' => $revision->id, 'step_id' => 'step_20', 'caption' => '接头安装方向与扭矩范围',
            'disk' => 'local', 'path' => $path, 'mime_type' => 'image/png', 'size_bytes' => strlen($this->photo),
            'sha256' => $hash, 'original_name' => '装配要点.png', 'uploaded_by' => $engineer, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function planning(): void
    {
        $product = $this->fixtures['products']['cdu'];
        $revision = ProductRevision::findOrFail($product['releasedRevisionId']);
        $planner = app(WorkOrderPlanService::class);
        $pmc = $this->users['pmc'];
        $options = $planner->options($pmc, $planner->availableLines($pmc)->get());
        $cdu = collect($options)->firstWhere('id', $revision->id);
        Execution::require(! array_diff([$this->lines['main']->id, $this->lines['second']->id], $cdu['line_ids'] ?? []),
            'CDU-200 已发布版本须支持一线和二线跨线拆单。');
        $sales = [];
        foreach (self::SALES as $key => $sale) {
            foreach (array_slice($sale, 1) as $number) {
                $sales[$key][$number] = DB::table('execution_sales_lines')->insertGetId([
                    'tenant_key' => $this->tenant->id, 'order_no' => $sale['orderNo'], 'line_no' => $number,
                    'customer_code' => $key === 'other' ? 'CUST-B' : 'CUST-A', 'product_type_id' => $product['id'],
                    'revision' => $revision->revision_code, 'quantity' => ['main' => 20, 'other' => 10, 'small' => 1][$key],
                    'active' => true, 'snapshot_at' => now(),
                ]);
            }
        }
        foreach ([
            'active' => ['WO-WT-ACTIVE-01', 12, today()], 'accepted' => ['WO-WT-ACCEPT-01', 5, now()->subMinutes(10)],
            'unscheduled' => ['WO-WT-UNSCHED-01', 3, null], 'shipReady' => ['WO-WT-SHIP-01', 15, today()->subDay()],
            'shipOther' => ['WO-WT-SHIP-SO2', 1, today()->subDay()], 'shipLoose' => ['WO-WT-SHIP-LOOSE', 2, today()->subDay()],
        ] as $key => [$number, $qty, $start]) {
            $order = $planner->create([
                'order_no' => $number, 'line_id' => $this->lines['main']->id, 'quantity' => $qty,
                'sales_line_id' => match ($key) {
                    'shipReady', 'shipLoose' => null,
                    'shipOther' => $sales['other']['10'],
                    default => $sales['main']['20'],
                },
            ], $revision, $pmc)['order'];
            if ($key === 'shipReady') {
                // The manifest intersects all eligible orders, even after the user selects one.
                // Restrict the order number while leaving both main sales lines selectable.
                $order->customer_order_no = self::SALES['main']['orderNo'];
            }
            $order->update(['planned_start_at' => $start, 'planned_end_at' => $start?->copy()->addHours(20),
                'due_date' => $start === null ? null : today()->addDays(5), 'description' => '示范厂逐台生产演练']);
            $this->orders[$key] = $order->refresh();
            if (! in_array($key, ['shipOther', 'shipLoose'], true)) {
                $this->fixtures['orders'][$key] = ['id' => $order->id, 'orderNo' => $number];
            }
        }
        $substitutes = app(SubstituteApprovals::class);
        $order = $this->orders['active'];
        $substitutes->register($order, ['step_no' => 20, 'primary_material_id' => $this->materials['tube']->id,
            'actual_material_code' => 'MAT-ALT-TUBE', 'scope' => 'order', 'primary_quantity' => 1, 'actual_quantity' => 1,
            'valid_from' => today()->toDateString(), 'valid_until' => today()->addMonth()->toDateString(), 'requires_quality' => true,
            'reason' => '等规格管路替代试装', 'engineering_reference' => 'WT-EC-001'], $this->users['engineer']);
        $approval = DB::table('execution_substitute_approvals')->where('temporary_release_id', $order->execution_release_id)->sole();
        $substitutes->confirmQuality($order, $approval->id, 'WT-QA-001', $this->users['quality']);
    }

    private function supply(): void
    {
        $order = $this->orders['active'];
        $service = app(MaterialVoucherService::class);
        $operator = $this->users['operator1'];
        $requests = [
            'pendingIssue' => [['tube' => 1, 'pump' => 1], Voucher::REQUESTED, '下班次补领'],
            'awaitingSign' => [['bolt' => 6], Voucher::ISSUED, '待扫码交接'],
            'discrepancy' => [['bolt' => 6], Voucher::DISCREPANCY, '实收数量待复核'],
            'signedReturnable' => [['tube' => 11, 'pump' => 11, 'valve' => 12, 'bolt' => 36], Voucher::RECEIVED, '装配备料及可退余料'],
        ];
        foreach ($requests as $key => [$amounts, $status, $note]) {
            $lines = [];
            foreach ($amounts as $material => $quantity) {
                $lines[] = ['material_id' => $this->materials[$material]->id, 'quantity' => $quantity];
            }
            $voucher = $service->createProductionRequest($order, $lines, $operator, $note);
            if ($status !== Voucher::REQUESTED) {
                $this->transfer($voucher, $status);
            }
            Execution::require($voucher->refresh()->status === $status, "发料单状态不符 {$key}");
            $this->fixtures['vouchers'][$key] = ['id' => $voucher->id, 'voucherNo' => $voucher->voucher_no];
        }

        $bad = app(BadPartWorkflowService::class);
        $case = $bad->register(['work_order_id' => $order->id, 'material_id' => $this->materials['valve']->id,
            'material_lot_id' => $this->lots['valve']->id, 'quantity' => 1, 'step_no' => 20, 'defective_identifier' => 'VALVE-SN-048',
            'defect_code_id' => ExecutionDefectCode::where('code', 'IN-DAMAGE')->firstOrFail()->id,
            'defect_reason' => '开箱发现阀体接头磕损'], $operator);
        $case = $bad->scanToQuarantine($case, $this->bins['quarantine']->code, $this->users['warehouse']);
        // This advances the quarantined case to reissue_requested, required to issue the replacement.
        $urgent = $service->createEmergencyReissue($case, $operator, 1, '隔离坏件后紧急补发');
        $this->fixtures['badParts'] = ['openCaseId' => $case->id, 'caseNo' => $case->case_no];
        $this->fixtures['vouchers']['urgent'] = ['id' => $urgent->id, 'voucherNo' => $urgent->voucher_no];
        foreach (array_keys(self::SHIPPING_MODULES) as $key) {
            $this->transfer($service->ensureReleaseVoucher($this->orders[$key], $this->users['pmc']));
        }
        $this->preassembly();
    }

    private function transfer(Voucher $voucher, string $state = Voucher::RECEIVED): void
    {
        $service = app(MaterialVoucherService::class);
        foreach ($voucher->lines()->get() as $line) {
            $lot = collect($this->lots)->firstWhere('material_id', $line->material_id);
            $quantity = (float) $line->qty_requested;
            $issued = $service->issueLine($voucher, $line, ['lot' => $lot->lot_number, 'quantity' => $quantity,
                'reference' => 'WT-ISSUE-'.$line->id], $this->users['warehouse']);
            if ($state !== Voucher::ISSUED) {
                $transfer = DB::table('execution_transfers')->where('voucher_line_id', $line->id)->sole();
                $service->receiveLine($voucher, $issued, ['lot' => $lot->lot_number, 'transfer_id' => $transfer->id,
                    'quantity' => $state === Voucher::DISCREPANCY ? $quantity - 1 : $quantity,
                    'discrepancy_reason' => '清点少一件，待仓库复核'], $this->users['operator1']);
            }
        }
    }

    private function preassembly(): void
    {
        $inventory = app(PreassemblyInventory::class);
        $planner = $this->users['pmc'];
        $option = $inventory->catalog($planner)->firstWhere('item_code', 'CDU-MOD');
        // Twenty installed modules have their own history. Two more are left in stock for live scans.
        $batch = $inventory->create(['request_id' => (string) Str::uuid(), 'option' => $option['option'],
            'location' => $this->bins['preasm']->id, 'quantity' => 22], $planner);
        $order = WorkOrder::findOrFail($batch->work_order_id);
        $this->transfer(app(MaterialVoucherService::class)->ensureReleaseVoucher($order, $planner));
        $operator = $this->users['operator1'];
        $station = $this->stations['preasm']->id;
        for ($i = 1; $i <= $batch->planned_qty; $i++) {
            $unit = $this->prepare($order, sprintf('WT-MOD-%03d', $i), $station);
            app(UnitProductionService::class)->start($unit, 20, $station, $operator, 'scan');
            app(UnitProductionService::class)->finish($unit, 20, $station, ['verify'], $operator);
            $inventory->receive($batch->id, $unit->serial_no, $operator);
        }
        $inventory->inspect($batch->id, true, '预装接头检验合格', $this->users['quality']);
        foreach (['active' => 11, ...self::SHIPPING_MODULES] as $key => $quantity) {
            $target = $this->orders[$key];
            $inventory->allocate($batch->id, ['request_id' => (string) Str::uuid(), 'target_order' => $target->id,
                'release' => $target->execution_release_id, 'step' => 20, 'feeder' => 'install', 'quantity' => $quantity, 'reason' => '按整机计划配套'], $planner);
        }
        $this->parts = DB::table(PreassemblyInventory::PARTS)->where('preassembly_batch_id', $batch->id)->orderBy('id')->pluck('code')->all();
        $this->fixtures['preassembly'] = ['batchId' => $batch->id, 'batchCode' => $batch->code,
            'partCode' => array_pop($this->parts)];
    }

    private function prepare(WorkOrder $order, string $sn, int $station): SerialUnit
    {
        $production = app(UnitProductionService::class);
        $operator = $this->users['operator1'];
        $unit = $production->launch($order, '', $operator, $station, $sn, (string) Str::uuid());
        app(UnitLabelService::class)->confirm($unit, $station, $sn, $operator);
        if ($station === $this->stations['preasm']->id) {
            $production->start($unit, 10, $station, $operator, 'scan');
        }
        $production->finish($unit, 10, $station, [], $operator);

        return $unit->refresh();
    }

    private function production(): void
    {
        $order = $this->orders['active'];
        $station = $this->stations['prep']->id;
        $index = 20; // Leave the advertised component serials untouched.
        foreach (self::UNITS as $key => $sn) {
            if ($key === 'shippedRef') {
                continue;
            }
            $unit = $this->prepare($order, $sn, $station);
            $this->fixtures['units'][$key] = ['id' => $unit->id, 'sn' => $sn];
            if ($key === 'terminalRun') {
                $this->timeCorrection($unit);
            }
            if ($key !== 'scrapCandidate') {
                $this->advance($unit, $key, ++$index);
            }
        }

        foreach (self::CONTAINERS as $key => $container) {
            $shippingOrder = $this->orders[match ($key) {
                'otherSalesOrderCarton' => 'shipOther',
                'cartonLoose1', 'cartonLoose2' => 'shipLoose',
                default => 'shipReady',
            }];
            $serials = $container['units'] ?? [match ($key) {
                'cartonByUnitSn' => $container['unitSn'], 'palletWithScrap' => 'CDU200-PAL-SCRAP',
                'palletCancelTest' => 'CDU200-CANCEL-01', 'alreadyShippedPallet' => self::UNITS['shippedRef'],
            }];
            $members = [];
            foreach ($serials as $sn) {
                $unit = $this->prepare($shippingOrder, $sn, $station);
                if ($key === 'alreadyShippedPallet') {
                    $this->fixtures['units']['shippedRef'] = ['id' => $unit->id, 'sn' => $sn];
                }
                if ($key !== 'palletWithScrap') {
                    $this->advance($unit, $key, ++$index);
                }
                $members[] = $unit->refresh();
            }
            $this->pack($members, $container, $key === 'palletWithScrap');
        }
        $this->dispatch();
    }

    private function advance(SerialUnit $unit, string $key, int $index): void
    {
        $assembly = $this->stations['asm']->id;
        $operator = $this->users['operator1'];
        $production = app(UnitProductionService::class);
        $trace = app(SerialTraceService::class);
        $quality = app(UnitQualityService::class);
        $context = ['workstation_id' => $assembly, 'step_number' => 20];
        $production->start($unit, 20, $assembly, $operator, 'scan');
        // The traveler binds all three raw components. The terminal only scans a pump and a tube.
        if ($key !== 'travelerRun') {
            $trace->bindComponent($unit, sprintf('VALVE-SN-%03d', $index), $operator, $context);
        }
        $part = array_shift($this->parts);
        if ($key === 'heldRework') {
            $this->fixtures['preassembly']['boundPartCode'] = $part;
        }
        $production->installPreassembly($unit, 20, $assembly, ['install' => [$part]], $operator);
        if (in_array($key, ['terminalRun', 'travelerRun'], true)) {
            return;
        }
        $trace->bindComponent($unit, sprintf('PUMP-SN-%03d', $index), $operator, $context);
        if ($key === 'shortageBlocked') {
            app(UnitShortageService::class)->authorize($unit, 20, $this->materials['tube']->id, null, 1,
                'missing_material', '待补本台冷却软管', $this->users['supervisor1']);
        } else {
            $trace->bindComponent($unit, $this->lots['tube']->lot_number, $operator, $context);
        }
        $this->inspect($unit, $key === 'ipqcPending');
        if ($key === 'ipqcPending') {
            return;
        }
        $production->finish($unit, 20, $assembly, [], $operator);
        if (in_array($key, ['heldRework', 'alreadyShippedPallet'], true)) {
            $this->report($unit, false);
            $quality->openRework($unit, 20, 30, '流量不足，复核阀组安装方向', $this->users['quality']);
            if ($key === 'heldRework') {
                return;
            }
            $quality->claimRework($unit, $operator, $assembly, $unit->serial_no);
            $quality->repair($unit, 'repair', '调整阀组方向并重新紧固', $operator, $assembly);
            $production->installPreassembly($unit, 20, $assembly, ['install' => [$part]], $operator);
            $this->inspect($unit, false);
            $production->finish($unit, 20, $assembly, [], $operator);
        }
        $this->report($unit, true);
        $production->finish($unit, 30, $this->stations['test']->id, [], $operator);
        $production->start($unit, 40, $this->stations['fqc']->id, $operator, 'scan');
        $production->finish($unit, 40, $this->stations['fqc']->id, [], $operator);
        if (! in_array($key, ['fqcPending1', 'fqcPending2', 'noFqc', 'shortageBlocked'], true)) {
            $this->signFinal($unit->refresh());
            $production->start($unit, 50, $this->stations['pack']->id, $operator, 'scan');
        }
    }

    private function inspect(SerialUnit $unit, bool $pending): void
    {
        $service = app(ProcessInspectionService::class);
        $station = $this->stations['asm']->id;
        $operator = $this->users['operator1'];
        $cycle = Execution::stepCycle(Execution::card($unit), 20);
        $torque = ['item_id' => 'torque', 'value' => '20.0'];
        $service->recordItems($unit, 20, $cycle, 'inspect', [$torque, ['item_id' => 'direction', 'value' => true],
            ['item_id' => 'seal', 'value' => '完好'], ['item_id' => 'photo', 'value' => '接头标记清晰']], $station, $operator);
        $service->uploadEvidence($unit, 20, $cycle, 'inspect', 'photo',
            new InspectionPhotoUpload($this->photo, 'image/png', 'png', '装配检查.png'), $station, $operator);
        if (! $pending) {
            $service->recordItems($unit, 20, $cycle, 'inspect', [$torque], $station, $this->users['quality'], inspectorRole: 'ipqc');
            $service->signInspection($unit, 20, $cycle, 'inspect', 'self', $station, $operator);
            $service->signInspection($unit, 20, $cycle, 'inspect', 'mutual', $station, $this->users['operator2']);
        }
    }

    private function testLog(string $sn, bool $passed = true, ?string $task = null, ?Carbon $endedAt = null): string
    {
        $verdict = $passed ? 'pass' : 'fail';

        return Execution::json(['serial_no' => $sn, 'run_id' => 'WT-'.$sn.'-'.$verdict, 'station' => 'WS-TEST',
            'line' => 'L1-CDU', 'verdict' => $verdict, 'ended_at' => ($endedAt ?? now()->addSeconds(2))->toIso8601String(),
            ...($task ? ['task_id' => $task] : []),
            'steps' => [['id' => 'flow', 'name' => '额定流量', 'verdict' => $verdict, 'duration_ms' => 1200,
                'measurements' => [['name' => '流量', 'value' => $passed ? 200 : 148, 'unit' => 'L/min', 'low' => 190, 'high' => 210]]]]]);
    }

    private function report(SerialUnit $unit, bool $passed): void
    {
        $reports = app(TestReportService::class);
        $station = $this->stations['test'];
        $tester = $this->users['admin'];
        app(UnitProductionService::class)->start($unit, 30, $station->id, $this->users['operator1'], 'scan');
        $task = $reports->open($unit->serial_no, $unit->id, 30, $station->id, $tester);
        $log = $this->testLog($unit->serial_no, $passed, $task->id);
        [$report] = $reports->ingest($log, '性能测试.jsonl', $station, $tester, 'upload');
        Execution::require($report->status === 'recorded', $report->reason ?? '未成功记录性能测试');
        if ($unit->serial_no === self::UNITS['shippedRef']) {
            $file = 'walkthrough/'.$this->tenant->id.'/test-'.$report->id.'.jsonl';
            Execution::require(Storage::disk('local')->put($file, $log), '无法存放性能报告附件');
            Attachment::create(['tenant_id' => $this->tenant->id, 'entity_type' => \App\Models\UnitStepHistory::class,
                'entity_id' => $report->history_id, 'original_name' => '性能测试结果.jsonl', 'storage_path' => $file,
                'mime_type' => 'application/x-ndjson', 'file_size' => strlen($log), 'uploaded_by_id' => $tester->id]);
        }
    }

    private function signFinal(SerialUnit $unit): void
    {
        $quality = app(UnitQualityService::class);
        $actor = $this->users['fqcFull'];
        $payload = ['station_id' => $this->stations['fqc']->id, 'checks' => Execution::plan(Execution::card($unit)->release_id)['fqc']];
        $request = \Illuminate\Http\Request::create('/walkthrough/fqc', 'POST');
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $actor);
        $challenge = $quality->finishSignature($request, 'fqc', $unit, $payload, $actor, true);
        $request->merge(['quality_method' => 'pin', 'quality_credential' => self::USERS['fqcFull']['pin'],
            'quality_challenge' => $challenge['challenge']]);
        $quality->finishSignature($request, 'fqc', $unit, $payload, $actor, false);
    }

    private function pack(array $members, array $container, bool $scrap): void
    {
        $operator = $this->users['operator1'];
        $first = $members[0];
        $attributes = ['work_order_id' => $first->work_order_id, 'qty' => count($members), 'status' => 'closed'];
        if (isset($container['palletNo'])) {
            $pallet = Pallet::create($attributes + ['pallet_no' => $container['palletNo'], 'batch_id' => $first->batch_id, 'quality_status' => Pallet::QUALITY_PASS]);
            $link = ['pallet_id' => $pallet->id];
        } else {
            $carton = UnitCarton::create($attributes + ['carton_no' => $container['cartonNo'], 'created_by_id' => $operator->id,
                'closed_by_id' => $operator->id, 'closed_at' => now()]);
            $link = ['carton_id' => $carton->id];
        }
        $goods = app(FinishedGoodsService::class);
        foreach ($members as $member) {
            if ($scrap) {
                // Deliberately retain a stale pallet association for the rejected scan.
                $member->update($link + ['packed_at' => now(), 'status' => SerialUnit::STATUS_SCRAPPED]);
                return;
            }
            $goods->assertPackable($member);
            $member->update($link + ['packed_at' => now(), 'status' => SerialUnit::STATUS_COMPLETED]);
        }
        $goods->storePackage($first->fresh(), $this->bins['fgMain']->code, $operator, station: $this->stations['pack']->id);
        foreach ($members as $member) {
            $goods->assertStored($member->fresh());
        }
    }

    private function dispatch(): void
    {
        $actor = $this->users['shipping'];
        $sales = app(SalesDispatchService::class);
        foreach (['main' => self::CONTAINERS['palletCancelTest']['palletNo'], 'other' => self::CONTAINERS['otherSalesOrderCarton']['cartonNo']] as $key => $code) {
            $choices = $sales->scanPackage($code, $actor)['rows'][0]['choices'];
            Execution::require($choices->pluck('order_no')->unique()->all() === [self::SALES[$key]['orderNo']], "发运容器销售单匹配异常 {$code}");
        }
        $shipment = $sales->create('WT-DISPATCH-001', self::SALES['main']['orderNo'], [
            ['line' => '10', 'serial' => self::UNITS['shippedRef']],
        ], $actor);
        $loading = app(ShipmentLoadingService::class);
        $scan = $loading->scan($shipment, self::CONTAINERS['alreadyShippedPallet']['palletNo'], $actor);
        Execution::require($scan->result === 'loaded', $scan->message ?? '参考托盘装车失败');
        $loading->confirm($shipment->refresh(), $actor);
        $dispatch = DB::table('execution_dispatch_units')->where('shipment_id', $shipment->id)->sole();
        Execution::require($dispatch->issue_document_id && $dispatch->packing_list_snapshot
            && hash_equals($dispatch->packing_list_snapshot_sha256, hash('sha256', $dispatch->packing_list_snapshot)), '发运出库或装箱单快照缺失');
    }

    private function timeCorrection(SerialUnit $unit): void
    {
        $card = Execution::card($unit);
        $pass = DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', 10)->sole();
        // Use full plant minutes in one shift. Before 06:00 the current night
        // shift belongs to the preceding business date, including after midnight.
        $now = now('Asia/Shanghai')->startOfMinute();
        $window = app(ProductionTimeService::class)->window($this->lines['main']->id, $now);
        $end = $now->copy()->subMinute();
        if ($end->copy()->subMinutes(4)->lt($window->start)) {
            $end = $window->start->copy();
        }
        $start = $end->copy()->subMinutes(4);
        $start->setTimezone(config('app.timezone'));
        $end->setTimezone(config('app.timezone'));
        DB::table('execution_cards')->where('id', $card->id)->update(['created_at' => $start]);
        $unit->forceFill(['created_at' => $start])->save();
        $corrections = app(ProductionTimeCorrections::class);
        $id = $corrections->request($unit, $pass->id, $this->users['supervisor1'], [
            'kind' => 'labor', 'user_id' => $this->users['operator1']->id, 'started_at' => $start->toDateTimeString(),
            'ended_at' => $end->toDateTimeString(), 'reason' => '补录首件准备工时',
        ]);
        // A pending request has no reportable segment. Post this baseline first,
        // leaving both the approval and rejection test requests to the browser.
        $corrections->review($unit, $id, $this->users['supervisor2'], true, '核对首件准备记录');
    }

    private function equipment(): void
    {
        $admin = $this->users['admin'];
        $station = $this->stations['asm'];
        $links = ['workstation_id' => $station->id, 'line_id' => $station->line_id, 'assigned_to_id' => $this->users['engineer']->id];
        $tool = Tool::create(['code' => 'WT-TORQUE', 'name' => '数显扭矩扳手', 'status' => Tool::STATUS_AVAILABLE,
            'workstation_type_id' => $station->workstation_type_id, 'next_service_at' => today()->subDays(3)]);
        $retired = Tool::create(['code' => 'WT-RETIRED', 'name' => '已退役扭矩扳手', 'status' => Tool::STATUS_RETIRED,
            'workstation_type_id' => $station->workstation_type_id, 'next_service_at' => today()->subMonth()]);
        $schedule = MaintenanceSchedule::create($links + ['tool_id' => $tool->id, 'name' => '装配扭矩扳手点检', 'event_type' => 'inspection',
            'frequency' => 'daily', 'interval_value' => 1, 'next_due_at' => today()->addDay(), 'is_active' => true, 'created_by_id' => $admin->id]);
        $event = MaintenanceEvent::create($links + ['tool_id' => $tool->id, 'title' => '扭矩扳手校准', 'event_type' => 'inspection',
            'status' => MaintenanceEvent::STATUS_PENDING, 'scheduled_at' => now(), 'schedule_id' => $schedule->id]);
        $this->fixtures['maintenance'] = ['overdueToolId' => $tool->id, 'retiredToolId' => $retired->id,
            'scheduleId' => $schedule->id, 'eventId' => $event->id];

        $device = MachineConnection::create(['name' => '机组性能台模拟采集', 'tenant_id' => $this->tenant->id,
            'line_id' => $station->line_id, 'protocol' => MachineConnection::PROTOCOL_MQTT,
            'is_active' => true, 'status' => MachineConnection::STATUS_DISCONNECTED]);
        MqttConnection::create(['machine_connection_id' => $device->id, 'broker_host' => 'broker.example.test',
            'broker_port' => 1883, 'client_id' => 'wt-cdu-sim']);
        $topic = \App\Models\MachineTopic::create(['machine_connection_id' => $device->id, 'topic_pattern' => 'wt/cdu/test/good',
            'payload_format' => 'json', 'description' => '合格品计数', 'is_active' => true]);
        $source = \App\Models\TopicMapping::create(['machine_topic_id' => $topic->id, 'field_path' => 'count',
            'action_type' => 'count_step', 'action_params' => [], 'is_active' => true, 'description' => '测试台累计合格数']);
        $counters = app(\App\Services\Machine\MachineCounterService::class);
        $counter = $counters->forSource($source);
        $counters->configure($counter, ['workstation_id' => $this->stations['test']->id, 'mode' => 'cumulative',
            'kind' => 'good', 'note' => '模拟累计计数'], $admin->id);
        $counter->update(['is_simulated' => true]);
        $counters->ingest($counter, 100, now(), 'WT-BASE');
        $reading = $counters->ingest($counter, 102, now()->addSecond(), 'WT-COUNT');
        Execution::require($reading->status === 'unassigned', '计数器未生成待复核读数');
        $this->fixtures['connectivity'] = ['mqttId' => $device->id, 'counterId' => $counter->id];
        ExecutionShiftStaffing::create(['tenant_id' => $this->tenant->id, 'business_date' => today(), 'line_id' => $station->line_id,
            'shift_name' => '白班', 'planned_headcount' => 12, 'actual_headcount' => 11, 'target_output' => 15,
            'notes' => '装配与终检联合排班', 'updated_by' => $this->users['supervisor1']->id]);
    }
}

try {
    (new Walkthrough)->run();
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    foreach ($error->getTrace() as $frame) {
        if (isset($frame['file']) && ! str_contains($frame['file'], '/vendor/')) {
            fwrite(STDERR, basename($frame['file']).':'.$frame['line'].' '.$frame['function']."\n");
        }
    }
    exit(1);
}
