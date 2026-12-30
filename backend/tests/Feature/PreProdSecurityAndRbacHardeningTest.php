<?php

namespace Tests\Feature;

use App\Http\Requests\BatchStepDocument\StoreBatchStepDocumentRequest;
use App\Http\Requests\WebhookRequest;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Line;
use App\Models\LotSequence;
use App\Models\Pallet;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Lot\BatchReleaseService;
use App\Support\LoginPin;
use App\Support\WebhookUrlGuard;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class PreProdSecurityAndRbacHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_numeric_aliases_are_rejected_before_dns_and_canonical_hosts_are_accepted(): void
    {
        $queries = [];
        WebhookUrlGuard::resolveUsing(function ($host) use (&$queries) {
            $queries[] = $host;

            return ['8.8.8.8'];
        });
        try {
            foreach (['01200000001', '012.0.0.1', '167772161', '0x0a000001', '0X0A.0.0.1', '10.1', '10.0.1', '010.1.', '0008.8.8.8'] as $host) {
                $this->assertFalse(WebhookUrlGuard::isSafe("https://{$host}/"), $host);
            }
            $this->assertTrue(WebhookUrlGuard::isSafe('https://8.8.8.8/'));
            $this->assertTrue(WebhookUrlGuard::isSafe('https://[2606:4700:4700::1111]/'));
            $this->assertSame([], $queries);
            $this->assertTrue(WebhookUrlGuard::isSafe('https://hooks.example.org/path'));
            $this->assertSame(['hooks.example.org'], $queries);
        } finally {
            WebhookUrlGuard::resolveUsing(null);
        }
    }

    public function test_webhook_header_transport_overrides_and_injection_fail_closed(): void
    {
        $rules = array_intersect_key((new WebhookRequest)->rules(), array_flip(['headers', 'headers.*']));
        foreach (['HoSt', 'Transfer-Encoding', 'Connection', 'TE', 'Upgrade', 'Trailer', 'Proxy-Authorization',
            'Content-Length', 'Bad Name', "Bad\r\nName", 'X-OpenMES-Signature'] as $key) {
            $this->assertTrue(Validator::make(['headers' => [$key => 'value']], $rules)->fails(), $key);
        }
        foreach (["foo\rbar", "foo\nbar", "foo\r\nbar", "foo\0bar"] as $value) {
            $this->assertTrue(Validator::make(['headers' => ['X-Trace' => $value]], $rules)->fails());
        }
        $this->assertTrue(Validator::make(['headers' => ['X-Trace' => 'valid']], $rules)->passes());
    }

    #[TestWith(['password', 30, '/api/mes/v1/auth/login', '/login'])]
    #[TestWith(['pin', 15, '/api/mes/v1/auth/pin', '/login/pin'])]
    public function test_per_account_limit_survives_ip_rotation_and_is_shared_across_front_doors(string $method, int $limit, string $api, string $web): void
    {
        LoginPin::setEnabled(true);
        $name = Str::lower(Str::random(16));
        $credentials = ['username' => $name, $method => $method === 'pin' ? (string) random_int(100000, 999999) : Str::random(28)];
        for ($i = 1; $i <= $limit; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i])->postJson($api, $credentials)->assertUnauthorized();
        }
        $key = "mes-{$method}-acct:".sha1($name);
        $this->assertSame($limit, RateLimiter::attempts($key));
        $credentials['username'] = strtoupper($name);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.100'])->postJson($web, $credentials)->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.101'])->postJson($api, $credentials)->assertStatus(429);
        $credentials['username'] = Str::random(16);
        $this->postJson($web, $credentials)->assertUnprocessable();
        $this->assertSame(1, RateLimiter::attempts("mes-{$method}-acct:".sha1(strtolower($credentials['username']))));
    }

    #[TestWith(['/login', 422, 'ad_disabled', true])]
    #[TestWith(['/api/mes/v1/auth/login', 401, 'workbench_login_enabled', false])]
    public function test_disabling_after_the_credential_read_prevents_session_and_remember_token(string $path, int $status, string $field, bool $value): void
    {
        $password = Str::random(32);
        $user = User::factory()->create(['password' => Hash::make($password), 'remember_token' => null]);
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $user, $field, $value) {
            if (! $changed && str_contains($query->sql, 'users') && str_contains($query->sql, 'username')
                && in_array($user->username, $query->bindings, true)) {
                $changed = true;
                DB::table('users')->where('id', $user->id)->update([$field => $value]);
            }
        });
        $this->postJson($path, ['username' => $user->username, 'password' => $password, 'remember' => true])->assertStatus($status);
        $this->assertTrue($changed);
        $this->assertGuest();
        $this->assertNull($user->fresh()->remember_token);
        $this->assertNull($user->fresh()->last_login_at);
    }

    public function test_batch_children_recheck_the_parent_and_release_requires_an_independent_grant(): void
    {
        $operator = User::factory()->create()->assignRole('Operator');
        $mine = Batch::factory()->create();
        $other = Batch::factory()->create();
        $operator->lines()->attach($mine->workOrder->line_id);
        $this->actingAs($operator);
        foreach (['confirmations', 'confirmations/status', 'quality-checks', 'quality-checks/status', 'packaging-checklist'] as $path) {
            $this->getJson("/api/v1/batches/{$other->id}/{$path}")->assertForbidden();
        }
        foreach (['confirmations', 'quality-checks', 'packaging-checklist'] as $path) {
            $this->postJson("/api/v1/batches/{$other->id}/{$path}")->assertForbidden();
        }
        $this->actingAs($operator, 'web');
        foreach (['confirm', 'quality-check', 'packaging-checklist', 'release'] as $path) {
            $this->postJson("/operator/batch/{$other->id}/{$path}")->assertForbidden();
        }
        $this->getJson("/api/v1/batches/{$mine->id}/confirmations")->assertOk();
        $this->postJson("/api/v1/batches/{$mine->id}/release", ['release_type' => Batch::RELEASE_FOR_SALE])->assertForbidden();
        $this->actingAs($operator, 'web');
        $this->postJson("/operator/batch/{$mine->id}/release")->assertForbidden();
        $this->assertDatabaseCount('process_confirmations', 0);
    }

    public function test_final_inspection_grant_requires_current_line_access_at_release(): void
    {
        $inspector = User::factory()->create()->assignRole('Operator');
        $inspector->givePermissionTo(Permission::findOrCreate(Execution::FINAL, 'web'));
        $mine = Batch::factory()->done()->create(['lot_number' => Str::random(12)]);
        $other = Batch::factory()->done()->create(['lot_number' => Str::random(12)]);
        $inspector->lines()->attach($mine->workOrder->line_id);
        $this->actingAs($inspector);
        $payload = ['release_type' => Batch::RELEASE_FOR_PRODUCTION];
        $this->postJson("/api/v1/batches/{$other->id}/release", $payload)->assertForbidden();
        $this->actingAs($inspector, 'web');
        $this->postJson("/operator/batch/{$other->id}/release", $payload)->assertForbidden();
        $this->assertNull($other->fresh()->released_at);
        $this->postJson("/api/v1/batches/{$mine->id}/release", $payload)->assertOk();
        $this->assertSame($inspector->id, $mine->fresh()->released_by);

        $pending = Batch::factory()->done()->create(['work_order_id' => $mine->work_order_id, 'lot_number' => Str::random(12)]);
        $this->assertTrue($inspector->can('view', $pending->workOrder));
        $inspector->lines()->detach();
        $this->expectException(AuthorizationException::class);
        app(BatchReleaseService::class)->release($pending, $inspector, Batch::RELEASE_FOR_PRODUCTION);
    }

    public function test_a_tenant_hidden_parent_does_not_turn_into_an_unblocked_batch(): void
    {
        $tenant = Tenant::factory()->create();
        $order = WorkOrder::factory()->create([
            'tenant_id' => $tenant->id,
            'line_id' => Line::factory()->create(['tenant_id' => $tenant->id])->id,
            'product_type_id' => ProductType::factory()->create(['tenant_id' => $tenant->id])->id,
        ]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $admin = User::factory()->create()->assignRole('Admin');
        $this->actingAs($admin)->getJson("/api/v1/batches/{$batch->id}/confirmations")->assertNotFound();
        $this->postJson("/api/v1/batches/{$batch->id}/release", ['release_type' => Batch::RELEASE_FOR_SALE])->assertNotFound();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('批次所属工单不存在或不可访问。');
        app(BatchReleaseService::class)->release($batch, $admin, Batch::RELEASE_FOR_SALE);
    }

    public function test_tenant_admin_cannot_read_or_change_installation_wide_state(): void
    {
        $admin = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->assignRole('Admin');
        $this->actingAs($admin);
        foreach (['/admin/modules', '/admin/modules/install', '/admin/logs/system', '/admin/logs/system/tail',
            '/settings/system', '/settings/export', '/settings/access'] as $path) {
            $this->actingAs($admin, 'web')->getJson($path)->assertForbidden();
        }
        foreach (['/api/v1/system/modules', '/api/v1/system/logs/tail', '/api/v1/system/logs/failed-jobs', '/api/v1/system/logs/deployments'] as $path) {
            $this->actingAs($admin, 'sanctum')->getJson($path)->assertForbidden();
        }
        foreach (['/admin/modules/upload', '/settings/system', '/settings/access', '/settings/import', '/settings/sample-data'] as $path) {
            $this->actingAs($admin, 'web')->postJson($path)->assertForbidden();
        }
        foreach (['/api/v1/system/modules/example/enable', '/api/v1/system/logs/failed-jobs/example/retry'] as $path) {
            $this->actingAs($admin, 'sanctum')->postJson($path)->assertForbidden();
        }
        $this->actingAs($admin, 'web')->putJson('/admin/webhook-allowlist', ['entries' => []])->assertForbidden();
    }

    public function test_sequence_conflict_is_checked_on_create_and_merged_update_in_both_editors(): void
    {
        $admin = User::factory()->create()->assignRole('Admin');
        $product = ProductType::factory()->create();
        $this->actingAs($admin);
        $global = ['name' => '全局', 'prefix' => 'LOT', 'product_type_id' => null];
        $this->postJson('/api/v1/lot-sequences', $global)->assertCreated();
        $this->actingAs($admin, 'web')->postJson('/admin/lot-sequences', $global)->assertUnprocessable()->assertJsonValidationErrors('product_type_id');
        $this->postJson('/api/v1/lot-sequences', $global)->assertUnprocessable()->assertJsonValidationErrors('product_type_id');
        $id = $this->postJson('/api/v1/lot-sequences', ['product_type_id' => $product->id] + $global)->assertCreated()->json('data.id');
        $this->patchJson("/api/v1/lot-sequences/{$id}", ['product_type_id' => null])->assertUnprocessable();
        $this->actingAs($admin, 'web')->putJson("/admin/lot-sequences/{$id}", $global)->assertUnprocessable();
        $this->assertSame($product->id, LotSequence::findOrFail($id)->product_type_id);
        $this->assertSame(1, LotSequence::whereNull('product_type_id')->count());
    }

    public function test_cartons_units_and_shapes_cannot_follow_a_revoked_line_selection(): void
    {
        $operator = User::factory()->create()->assignRole('Operator');
        $order = WorkOrder::factory()->create();
        $operator->lines()->attach($order->line_id);
        $pallet = Pallet::factory()->create(['work_order_id' => $order->id]);
        $carton = UnitCarton::create(['work_order_id' => $order->id, 'pallet_id' => $pallet->id, 'status' => 'open']);
        $unit = SerialUnit::create(['work_order_id' => $order->id, 'serial_no' => Str::random(16)]);
        $this->actingAs($operator)->withSession(['selected_line_id' => $order->line_id]);
        $this->getJson('/api/collections/pallets')->assertOk()->assertJsonCount(1, 'rows');
        $this->actingAs($operator, 'web')->getJson(route('packaging.cartons.show', $carton))->assertOk();
        $operator->lines()->detach();
        $this->getJson('/api/collections/pallets')->assertOk()->assertJsonCount(0, 'rows');
        $this->actingAs($operator, 'web')->getJson(route('packaging.cartons.show', $carton))->assertNotFound();
        $this->postJson(route('packaging.cartons.activate', $carton))->assertNotFound();
        $this->getJson("/api/v1/serial-units/{$unit->id}")->assertNotFound();
        $this->actingAs($operator, 'web')->get(route('operator.unit-labels.station'))->assertRedirect(route('operator.select-line'))->assertSessionMissing('selected_line_id');
        $this->assertNull($carton->fresh()->active_by_id);
    }

    public function test_uploads_must_pass_mime_and_extension_checks(): void
    {
        $rules = (new StoreBatchStepDocumentRequest)->rules();
        foreach ([['wrong.html', 'application/pdf'], ['wrong.pdf', 'text/html']] as [$name, $type]) {
            $this->assertTrue(Validator::make(['name' => '工序', 'file' => UploadedFile::fake()->create($name, 2, $type)], $rules)->fails());
        }
        $this->assertTrue(Validator::make(['name' => '工序', 'file' => UploadedFile::fake()->create('ok.pdf', 2, 'application/pdf')], $rules)->passes());
    }

    public function test_old_headers_and_secrets_are_redacted_in_audit_json_and_csv(): void
    {
        $admin = User::factory()->create()->assignRole('Admin');
        $marker = Str::random(32);
        AuditLog::create(['entity_type' => Webhook::class, 'entity_id' => 1, 'action' => 'updated', 'user_id' => $admin->id,
            'before_state' => ['headers' => ['X-Trace' => $marker]],
            'after_state' => ['name' => 'changed', 'nested' => ['secret' => $marker]]]);
        $this->actingAs($admin);
        foreach (['/api/v1/audit-logs', '/api/v1/audit-logs/entity?entity_type=Webhook&entity_id=1'] as $url) {
            $response = $this->getJson($url)->assertOk()->assertSee('[REDACTED]', false);
            $this->assertStringNotContainsString($marker, $response->getContent());
        }
        foreach (['/api/v1/audit-logs/export' => 'sanctum', '/admin/audit-logs/export' => 'web'] as $url => $guard) {
            $response = $this->actingAs($admin, $guard)->get($url)->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
            $csv = $response->streamedContent();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
            $this->assertStringNotContainsString($marker, $csv);
        }
    }

    public function test_delegated_supervision_keeps_line_filters_on_control_handover_and_device_options(): void
    {
        $operator = User::factory()->create()->assignRole('Operator');
        $operator->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $mine = WorkOrder::factory()->inProgress()->create();
        $other = WorkOrder::factory()->inProgress()->create();
        $operator->lines()->attach($mine->line_id);
        Workstation::factory()->create(['line_id' => $other->line_id]);

        $this->actingAs($operator)->getJson("/api/mes/v1/work-orders/{$mine->id}/control")
            ->assertOk()->assertJsonCount(1, 'data.form_options.lines')->assertJsonPath('data.form_options.lines.0.id', $mine->line_id);
        $this->postJson("/api/mes/v1/work-orders/{$other->id}/stop", ['type' => 'OPERATIONAL', 'reason' => '交班'])->assertNotFound();
        $this->postJson("/api/mes/v1/work-orders/{$mine->id}/change-requests", [
            'title' => '换线', 'reason' => '调整', 'proposed' => ['line_id' => $other->line_id],
        ])->assertUnprocessable()->assertJsonValidationErrors('proposed.line_id');
        $this->getJson("/api/mes/v1/shift-handovers/preview?line_id={$other->line_id}")->assertNotFound();
        $this->getJson('/api/mes/v1/connectivity/options')->assertOk()
            ->assertJsonCount(1, 'data.lines')->assertJsonPath('data.lines.0.id', $mine->line_id)
            ->assertJsonCount(0, 'data.workstations');
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $other->fresh()->status);
    }

    public function test_a_webhook_update_never_persists_headers_or_secrets_in_audit_state(): void
    {
        $admin = User::factory()->create()->assignRole('Admin');
        $this->actingAs($admin);
        $hook = Webhook::create(['name' => '初始', 'url' => 'https://hooks.example.org/', 'events' => [],
            'secret' => Str::random(32), 'headers' => ['X-Trace' => Str::random(24)]]);
        $hook->update(['name' => '修改', 'secret' => Str::random(32), 'headers' => ['X-Trace' => Str::random(24)]]);
        $log = AuditLog::where('entity_type', Webhook::class)->where('entity_id', $hook->id)->where('action', 'updated')->sole();
        $this->assertSame('修改', $log->after_state['name']);
        foreach ([$log->before_state, $log->after_state] as $state) {
            $this->assertArrayNotHasKey('secret', $state);
            $this->assertArrayNotHasKey('headers', $state);
        }
    }

    public function test_a_work_order_attachment_requires_current_parent_rights(): void
    {
        $operator = User::factory()->create()->assignRole('Operator');
        $order = WorkOrder::factory()->create();
        $this->actingAs($operator)->postJson('/api/v1/attachments', [
            'entity_type' => 'work_order', 'entity_id' => $order->id,
            'file' => UploadedFile::fake()->create('test.pdf', 2, 'application/pdf'),
        ])->assertForbidden();
        $this->assertDatabaseCount('attachments', 0);
    }
}
