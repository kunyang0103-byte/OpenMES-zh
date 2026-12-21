<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StandardActions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class RouteStepCollaborationTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering';

    private string $route;

    private string $token;

    private array $design;

    private array $sheet;

    private array $fixture;

    private int $draftId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = $f = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $engineer = $f['users']['engineer'];
        $this->actingAs($engineer);
        $revision = $f['revisions']['A'];
        $this->route = self::API.'/routes/'.$revision->id;
        $start = $this->postJson($this->route.'/draft')->assertCreated()->json('data.token');
        $this->draftId = RouteDesignService::versions($revision->id)->sole()->id;
        $action = fn ($kind, $parameters = []) => app(StandardActions::class)->add($engineer, [
            'code' => $kind, 'name' => $kind, 'kind' => $kind, 'parameters' => $parameters,
        ]);
        $parameters = ['title' => '安装检查', 'sign_policy' => 'none', 'items' => [
            ['id' => 'visual', 'label' => '外观', 'type' => 'boolean', 'required' => true, 'photo_policy' => 'optional'],
        ]];
        $this->sheet = ['id' => 'sheet', 'action_version_id' => $action('inspection_sheet', $parameters), 'parameters' => $parameters];
        $base = ['station_id' => $f['stations'][0]->id, 'responsible' => '装配工'];
        $design = [
            'title' => '试装路线', 'line_id' => $f['line']->id, 'source' => 'trial',
            'bom' => [['id' => $f['material']->id, 'qty' => 1, 'supply_mode' => 'factory_bind', 'step_id' => 'assembly']],
            'steps' => [
                [...$base, 'id' => 'label', 'name' => '贴码', 'number' => 1, 'actions' => [
                    ['id' => 'scan', 'action_version_id' => $action('unit_label_confirm')],
                ]],
                [...$base, 'id' => 'assembly', 'name' => '装配', 'number' => 2, 'actions' => [
                    ['id' => 'bind', 'action_version_id' => $action('material_bind')],
                    ['id' => 'finish', 'action_version_id' => $action('finish_step')],
                ]],
            ],
        ];
        $saved = $this->putJson($this->route.'/draft', ['token' => $start, 'design' => $design])
            ->assertOk()->assertJsonPath('data.inspection.valid', true)->json('data');
        $this->token = $saved['save']['token'];
        $this->design = $saved['draft']['design'];
    }

    private function login(string ...$permissions): User
    {
        $actor = User::factory()->create(['tenant_id' => $this->fixture['users']['engineer']->tenant_id])->givePermissionTo($permissions);
        $this->flushSession();
        $this->actingAs($actor);

        return $actor;
    }

    private function save(array $design, array $extra = [])
    {
        return $this->putJson($this->route.'/draft', $extra + ['token' => $this->token, 'design' => $design]);
    }

    private function logs()
    {
        return AuditLog::where(['entity_type' => 'execution_route_version', 'entity_id' => $this->draftId, 'action' => 'updated']);
    }

    public function test_collaborators_edit_only_their_scopes_and_quality_editor_can_sign_the_exact_fingerprint(): void
    {
        $this->assertSame(['engineer'], $this->logs()->sole()->after_state['scopes']);
        $design = $this->design;
        foreach ([
            [[Execution::ROUTE_EDIT_EHS], ['ehs'], ['safety_notes' => '防夹手', 'ppe' => ['手套']]],
            [[Execution::ROUTE_EDIT_TOOLS], ['tools'], ['tools' => [['name' => '扭矩扳手', 'quantity' => 2]]]],
            [[Execution::ROUTE_EDIT_TOOLS, Execution::ROUTE_EDIT_EHS], ['ehs', 'tools'], ['safety_notes' => '保持通风', 'tools' => []]],
        ] as [$permissions, $scopes, $fields]) {
            $actor = $this->login(...$permissions);
            $this->getJson($this->route)->assertOk();
            $design['steps'][1] = array_replace($design['steps'][1], $fields);
            $this->token = $this->save($design)->assertOk()->assertJsonPath('data.inspection.may_publish', false)->json('data.save.token');
            $log = $this->logs()->where('user_id', $actor->id)->sole();
            $this->assertSame($actor->tenant_id, $log->tenant_id);
            $this->assertSame($scopes, $log->after_state['scopes']);
            $this->assertEquals($fields, $log->after_state['steps'][0]['fields']);
            $this->assertSame('assembly', $log->before_state['steps'][0]['step_id']);
        }
        $quality = $this->login(Execution::ROUTE_EDIT_QUALITY, Execution::QUALITY);
        $design['steps'][1]['ipqc_every'] = 5;
        $design['steps'][1]['ipqc_daily_first'] = true;
        $design['steps'][1]['failure_routing'] = ['mode' => 'direct_recheck'];
        array_splice($design['steps'][1]['actions'], 1, 0, [$this->sheet]);
        $result = $this->save($design)->assertOk()->assertJsonPath('data.inspection.may_approve', true)
            ->assertJsonPath('data.inspection.frozen.steps.1.ipqc_daily_first', true)->json('data');
        $log = $this->logs()->where('user_id', $quality->id)->sole();
        $this->assertSame(['quality'], $log->after_state['scopes']);
        $this->assertSame(['bind', 'finish'], $log->before_state['steps'][0]['action_order']);
        $this->assertSame(['bind', 'sheet', 'finish'], $log->after_state['steps'][0]['action_order']);
        $this->assertSame(['sheet'], array_column($log->after_state['steps'][0]['fields']['actions'], 'id'));
        $this->assertSame(2, $log->after_state['steps'][0]['step_no']);
        $this->token = $result['save']['token'];
        $approval = ['token' => $this->token, 'fingerprint' => $result['inspection']['fingerprint']];
        $this->postJson($this->route.'/approve', $approval)->assertOk()->assertJsonPath('data.inspection.reviewed', true);
        $this->assertDatabaseHas('execution_route_versions', ['id' => $this->draftId, 'edited_by' => $quality->id, 'quality_by' => $quality->id]);
        $design['steps'][1]['actions'][1]['parameters']['items'][0]['photo_policy'] = 'required';
        $this->token = $this->save($design)->assertOk()->assertJsonPath('data.inspection.reviewed', false)
            ->assertJsonPath('data.inspection.frozen.steps.1.actions.1.parameters.items.0.photo_policy', 'required')->json('data.save.token');
        $this->postJson($this->route.'/approve', ['token' => $this->token] + $approval)->assertConflict()->assertJsonPath('code', 'STALE_FINGERPRINT');
        unset($design['steps'][1]['failure_routing']);
        array_splice($design['steps'][1]['actions'], 1, 1);
        $this->save($design)->assertOk()->assertJsonCount(2, 'data.draft.design.steps.1.actions');
    }

    public function test_field_tampering_structure_and_privileged_writes_leave_no_trace(): void
    {
        $before = DB::table('execution_route_versions')->find($this->draftId);
        foreach (Execution::ROUTE_EDIT_GRANTS as $permission) {
            $this->login($permission);
            $this->getJson(self::API.'/routes')->assertOk();
            $this->getJson($this->route.'/options')->assertOk();
            $this->getJson($this->route.'/sop-media')->assertOk();
            $this->postJson($this->route.'/validate', ['design' => $this->design])->assertOk();
            $this->postJson($this->route.'/draft')->assertForbidden();
            $this->deleteJson($this->route.'/draft', ['token' => $this->token])->assertForbidden();
            $this->postJson($this->route.'/publish')->assertForbidden();
            $this->postJson($this->route.'/approve')->assertForbidden();
            $this->postJson($this->route.'/apply-blueprint')->assertForbidden();
            $this->postJson($this->route.'/sop-media')->assertForbidden();
            $this->save($this->design, ['sync_template_bom' => true])->assertForbidden();
            $steps = $this->design['steps'];
            foreach ([[], [$steps[1]], array_reverse($steps), [...$steps, ['id' => 'extra']]] as $tampered) {
                $this->save(['steps' => $tampered] + $this->design)->assertForbidden();
            }
            foreach ([['title' => '篡改'], ['bom' => []], ['layout' => []], ['stages' => []], ['edges' => []], ['graph' => ['version' => 1, 'edges' => []]]] as $top) {
                $this->save($top + $this->design)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            }
            $actions = $steps[1]['actions'];
            $forbidden = match ($permission) {
                Execution::ROUTE_EDIT_QUALITY => [['ppe' => ['手套']], ['tools' => []], ['name' => '改名'], ['other' => 1],
                    ['actions' => [$actions[0]]], ['actions' => array_reverse($actions)],
                    ['actions' => [...$actions, ['id' => 'hidden'] + $actions[0]]],
                    ['actions' => [['parameters' => ['text' => '改动']] + $actions[0], $actions[1]]],
                    ['actions' => [$actions[0], $this->sheet + ['dual_sign' => [['label' => '附加']]], $actions[1]]]],
                Execution::ROUTE_EDIT_EHS => [['ipqc_daily_first' => true], ['actions' => [...$actions, $this->sheet]]],
                default => [['safety_notes' => '越权'], ['ipqc_every' => 1]],
            };
            foreach ($forbidden as $fields) {
                $design = $this->design;
                $design['steps'][1] = $fields + $steps[1];
                $this->save($design)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            }
        }
        $this->assertEquals($before, DB::table('execution_route_versions')->find($this->draftId));
        $this->assertSame(1, $this->logs()->count());
        $this->assertDatabaseCount('mes_route_save_receipts', 1);
    }

    public function test_invalid_frequency_and_ng_target_are_rejected_and_grants_are_tenant_scoped(): void
    {
        $this->login(Execution::ROUTE_EDIT_QUALITY);
        $design = $this->design;
        $design['steps'][1]['ipqc_daily_first'] = 'yes';
        $this->save($design)->assertUnprocessable()->assertJsonValidationErrors('design.steps.1.ipqc_daily_first');
        $design['steps'][1]['ipqc_daily_first'] = true;
        array_splice($design['steps'][1]['actions'], 1, 0, [$this->sheet]);
        foreach (['unknown', 'assembly', 'label'] as $target) {
            $design['steps'][1]['failure_routing'] = ['mode' => 'route_back', 'target_step_id' => $target];
            $this->save($design)->assertUnprocessable();
        }
        $this->login(Execution::QUALITY);
        $this->save($this->design)->assertForbidden();
        $other = Tenant::create(['name' => '隔离租户']);
        $this->flushSession();
        $this->actingAs(User::factory()->create(['tenant_id' => $other->id])->givePermissionTo(Execution::ROUTE_EDIT_TOOLS));
        $this->getJson($this->route)->assertNotFound();
        $this->save($this->design)->assertNotFound();
        $this->assertSame(0, $this->logs()->count());
        $this->flushSession();
        $this->actingAs($this->fixture['users']['engineer'])->getJson($this->route)->assertOk();
        $this->assertSame(1, $this->logs()->count());
    }

    public function test_save_receipt_is_private_replay_and_stale_draft_do_not_duplicate_writes(): void
    {
        $this->login(Execution::ROUTE_EDIT_EHS);
        $design = $this->design;
        $design['steps'][0]['safety_notes'] = '核对气源';
        $token = $this->save($design, ['request_id' => 'shared-save'])->assertOk()->json('data.save.token');
        $receipt = $this->route.'/draft/receipts/shared-save';
        $this->getJson($receipt)->assertOk()->assertJsonPath('data.token', $token)->assertJsonPath('data.previous_token', $this->token);
        $this->save($design, ['token' => $token, 'request_id' => 'shared-save'])->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->login(Execution::ROUTE_EDIT_TOOLS);
        $this->getJson($receipt)->assertNotFound();
        $this->save($this->design)->assertConflict()->assertJsonPath('code', 'STALE_DRAFT');
        $this->assertSame(2, $this->logs()->count());
        $this->flushSession();
        $this->actingAs($this->fixture['users']['engineer'])->deleteJson($this->route.'/draft', compact('token'))->assertOk();
        $this->login(Execution::ROUTE_EDIT_QUALITY);
        $this->save($design, compact('token'))->assertForbidden();
        $this->assertDatabaseMissing('execution_route_versions', ['id' => $this->draftId]);
    }

    public function test_quality_collaborator_cannot_strip_engineer_sheet_controls_by_deleting_or_renaming_and_noop_writes_no_audit(): void
    {
        $guarded = $this->design;
        $guarded['steps'][1]['actions'] = [
            $guarded['steps'][1]['actions'][0],
            $this->sheet + ['dual_sign' => [['label' => '双人确认']]],
            $guarded['steps'][1]['actions'][1],
        ];
        $this->token = $this->save($guarded)->assertOk()->json('data.save.token');
        $this->design = $this->getJson($this->route)->assertOk()->json('data.draft.design');
        $logsBefore = $this->logs()->count();

        $this->login(Execution::ROUTE_EDIT_QUALITY);
        // No-op save should not append an empty AuditLog row.
        $this->save($this->design)->assertOk();
        $this->assertSame($logsBefore, $this->logs()->count());

        // Deleting or renaming an inspection sheet that carries engineer-owned dual_sign must be forbidden.
        $deleted = $this->design;
        $deleted['steps'][1]['actions'] = [$deleted['steps'][1]['actions'][0], $deleted['steps'][1]['actions'][2]];
        $this->save($deleted)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        $renamed = $this->design;
        $renamed['steps'][1]['actions'][1] = ['id' => 'sheet_clone'] + $this->sheet;
        $this->save($renamed)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame($logsBefore, $this->logs()->count());
    }
}
