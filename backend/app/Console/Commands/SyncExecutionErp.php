<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\PurchaseReceipt;
use App\Models\Tenant;
use App\Services\Execution\ErpSnapshotStatus;
use App\Services\Execution\Execution;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SyncExecutionErp extends Command
{
    protected $signature = 'execution:sync-erp {file? : Local JSON export; omit to GET the configured read-only feed} {--tenant=} {--sha256=}';

    protected $description = 'Read purchase orders, released BOMs, sales lines and posted receipt acknowledgements into MES';

    public function handle(ErpSnapshotStatus $status): int
    {
        $tenantValidated = false;
        try {
            $tenant = $this->option('tenant');
            Execution::require($tenant === null || (ctype_digit($tenant) && Tenant::whereKey($tenant)->exists()), '组织参数无效。');
            $tenant = $tenant === null ? null : (int) $tenant;
            $tenantValidated = true;
            if ($file = $this->argument('file')) {
                Execution::require(is_file($file) && is_readable($file), '快照文件不可读。');
                $raw = file_get_contents($file);
            } else {
                $url = config('execution.erp_snapshot_url');
                $parts = $url ? parse_url($url) : [];
                Execution::require(! empty($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass'])
                    && ($parts['scheme'] === 'https' || ($parts['scheme'] === 'http' && in_array($parts['host'], ['127.0.0.1', 'localhost', '[::1]'], true))),
                    '请配置获准的 ERP 只读地址，或指定本地导出文件。');
                $request = Http::withoutRedirecting()->acceptJson()->connectTimeout(8)->timeout(30);
                if ($token = config('execution.erp_read_token')) {
                    $request = $request->withToken($token);
                }
                $response = $request->get($url);
                Execution::require($response->successful(), 'ERP 只读请求失败，原生效数据已保留。');
                $raw = $response->body();
            }
            $digest = hash('sha256', $raw);
            Execution::require(! $this->option('sha256') || hash_equals(strtolower($this->option('sha256')), $digest), '快照摘要不符。');
            $p = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            $data = Validator::make($p, [
                'snapshot_at' => 'required|date', 'boms' => 'sometimes|array', 'sales' => 'sometimes|array', 'posted_receipts' => 'sometimes|array',
                'boms.*.product' => 'required|string|max:100', 'boms.*.revision' => 'required|string|max:80', 'boms.*.source_ref' => 'required|string|max:120',
                'boms.*.materials' => 'required|array|min:1', 'boms.*.materials.*.code' => 'required|string|max:100',
                'boms.*.materials.*.revision' => 'present|nullable|string|max:80', 'boms.*.materials.*.qty' => 'required|numeric|decimal:0,3|gt:0',
                'boms.*.materials.*.step' => 'required|integer|min:1',
                'sales.*.order_no' => 'required|string|max:80', 'sales.*.line_no' => 'required|string|max:40', 'sales.*.customer_code' => 'required|string|max:80',
                'sales.*.product' => 'required|string|max:100', 'sales.*.revision' => 'required|string|max:80', 'sales.*.quantity' => 'required|integer|min:0',
                'sales.*.active' => 'required|boolean', 'posted_receipts.*.supplier_code' => 'required|string|max:80',
                'posted_receipts.*.delivery_no' => 'required|string|max:80', 'posted_receipts.*.delivery_line_no' => 'required|string|max:40',
                'posted_receipts.*.erp_reference' => 'required|string|max:100', 'posted_receipts.*.quantity' => 'required|numeric|gt:0',
            ])->validate();
            Execution::require(! empty($p['lines']) || ! empty($p['delivery_lines']) || ! empty($data['boms']) || ! empty($data['sales']) || ! empty($data['posted_receipts']), '快照没有业务记录。');
            DB::transaction(function () use ($p, $data, $tenant, $status, $digest) {
                $at = Carbon::parse($data['snapshot_at'])->utc()->startOfSecond();
                $status->recordSuccess($tenant, $at, $digest, $p);
                if (! empty($p['lines']) || ! empty($p['delivery_lines'])) {
                    app(ImportPurchaseReceivingSnapshot::class)->importData($p, $tenant);
                }
                foreach ($data['boms'] ?? [] as $bom) {
                    $product = $this->product($tenant, $bom['product']);
                    $rev = ProductRevision::where('product_type_id', $product->id)->where('revision_code', $bom['revision'])->sole();
                    Execution::require($rev->isReleased(), 'ERP BOM 只能关联已发布的产品版本。');
                    $materials = [];
                    foreach ($bom['materials'] as $m) {
                        $id = Material::where('tenant_id', $tenant)->where('code', $m['code'])->active()->sole()->id;
                        $key = $id.':'.(int) $m['step'];
                        Execution::require(! isset($materials[$key]) || $materials[$key]['revision'] === $m['revision'], '同一物料在同一道工序指定了冲突的版本。');
                        $materials[$key] = ['id' => $id, 'code' => $m['code'], 'revision' => $m['revision'],
                            'qty' => round(($materials[$key]['qty'] ?? 0) + (float) $m['qty'], 3), 'step' => (int) $m['step']];
                    }
                    ksort($materials);
                    $items = array_values($materials);
                    $old = DB::table('execution_boms')->where('product_revision_id', $rev->id)->lockForUpdate()->first();
                    if ($old) {
                        Execution::require($old->source_ref === $bom['source_ref'] && json_decode($old->materials, true) == $items, '已发布 BOM 不能覆盖修改，请导入新版本。');
                    } else {
                        DB::table('execution_boms')->insert(['product_revision_id' => $rev->id, 'source_ref' => $bom['source_ref'], 'snapshot_at' => $at, 'materials' => Execution::json($items)]);
                    }
                }
                $seen = [];
                foreach ($data['sales'] ?? [] as $line) {
                    $key = ['tenant_key' => $tenant ?? 0, 'order_no' => $line['order_no'], 'line_no' => $line['line_no']];
                    $lineKey = Execution::json($key);
                    Execution::require(! isset($seen[$lineKey]), '快照中有重复销售行。');
                    $seen[$lineKey] = true;
                    $product = $this->product($tenant, $line['product']);
                    $values = ['customer_code' => $line['customer_code'], 'product_type_id' => $product->id, 'revision' => $line['revision'],
                        'quantity' => (int) $line['quantity'], 'active' => (bool) $line['active']];
                    $old = DB::table('execution_sales_lines')->where($key)->lockForUpdate()->first();
                    if ($old) {
                        Execution::require(Carbon::parse($old->snapshot_at, 'UTC')->lte($at), '拒绝较早的销售快照。');
                        if (Carbon::parse($old->snapshot_at, 'UTC')->eq($at)) {
                            foreach ($values as $k => $v) {
                                Execution::require($v == $old->$k, '相同时间的销售快照内容冲突。');
                            }
                        }
                        if (DB::table('execution_dispatch_units')->where('sales_line_id', $old->id)->exists()) {
                            Execution::require($old->product_type_id === $product->id && $old->revision === $line['revision'] && $old->customer_code === $line['customer_code'], '已分配销售行的产品、版本或客户不能替换。');
                        }
                    }
                    DB::table('execution_sales_lines')->updateOrInsert($key, [...$values, 'snapshot_at' => $at]);
                }
                foreach ($data['posted_receipts'] ?? [] as $ack) {
                    $receipt = PurchaseReceipt::where('tenant_id', $tenant)->where('supplier_code', $ack['supplier_code'])
                        ->where('delivery_no', $ack['delivery_no'])->where('delivery_line_no', $ack['delivery_line_no'])->lockForUpdate()->sole();
                    $doc = $receipt->stockDocument;
                    Execution::require($doc?->isPosted() && $receipt->clearedQuantity() === (float) $ack['quantity']
                        && (! $doc->erp_reference || $doc->erp_reference === $ack['erp_reference']), 'ERP 回读单据或数量与本地已上架收货行不符。');
                    $identity = ['tenant_key' => $tenant ?? 0, 'source_ref' => $ack['erp_reference']];
                    DB::table('execution_erp_receipt_links')->insertOrIgnore([...$identity, 'stock_document_id' => $doc->id]);
                    Execution::require((int) DB::table('execution_erp_receipt_links')->where($identity)->value('stock_document_id') === $doc->id,
                        '该 ERP 收货凭据行已匹配到其他收货记录。');
                    if (! $doc->erp_synced_at) {
                        $doc->update(['erp_reference' => $ack['erp_reference'], 'erp_synced_at' => $at]);
                    }
                }
            }, 3);
        } catch (\Throwable $e) {
            if ($tenantValidated) {
                $status->recordFailure($tenant);
            }
            $this->error($e instanceof ValidationException ? collect($e->errors())->flatten()->implode(' ') : '快照读取或匹配失败，已回滚本次导入。');

            return self::FAILURE;
        }
        $this->info('已核对并接收 ERP 只读快照，SHA-256 '.$digest);

        return self::SUCCESS;
    }

    private function product(?int $tenant, string $code): ProductType
    {
        return ProductType::where('tenant_id',$tenant)->where('code',$code)->sole();
    }
}
