<?php

namespace Tests\Feature;

use App\Services\Execution\Execution;
use App\Services\Execution\RouteBlueprintLibrary;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class RouteCaptureModeTest extends TestCase
{
    use StationExecutionFixture;

    private function routeUrl(): string
    {
        return '/api/mes/v1/engineering/routes/'.$this->fixture['revisions']['A']->id;
    }

    private function design(string $source, string $tracking = 'serial', bool $bind = true): array
    {
        $material = $this->fixture['material'];
        $material->update(['tracking_type' => $tracking]);
        $design = $this->assemblyDesign();
        $design['fqc'] = ['安装方向正确'];
        if (! $bind) {
            array_splice($design['steps'][0]['actions'], 1, 1);
        }
        if ($source === 'erp') {
            $row = ['id' => $material->id, 'code' => $material->code, 'step' => 1, 'qty' => 1, 'revision' => 'A'];
            DB::table('execution_boms')->insert([
                'product_revision_id' => $this->fixture['revisions']['A']->id, 'source_ref' => 'ERP-A',
                'materials' => Execution::json([$row]), 'snapshot_at' => now(),
            ]);
            $design['source'] = 'erp';
            $design['bom'] = [['key' => "m{$material->id}_s1", 'step_id' => 'operation_1']];
        }
        unset($design['bom'][0]['supply_mode']);

        return $design;
    }

    private function startDraft(): string
    {
        return $this->useFixtureRole('engineer')->postJson($this->routeUrl().'/draft')
            ->assertCreated()->json('data.token');
    }

    private function saveDraft(string $token, array $design): array
    {
        return $this->putJson($this->routeUrl().'/draft', compact('token', 'design'))
            ->assertOk()->assertJsonPath('data.save.previous_token', $token)->json('data');
    }

    private function publishDraft(array $saved): array
    {
        $url = $this->routeUrl();
        $token = $saved['save']['token'];
        $this->assertFalse($saved['inspection']['requires_quality']);
        $this->assertTrue($saved['inspection']['may_publish']);

        return $this->useFixtureRole('engineer')->postJson($url.'/publish', ['token' => $token])
            ->assertCreated()->json('data');
    }

    public function test_erp_blueprint_keeps_effective_capture_and_creates_a_binding_action_only_for_serial_capture(): void
    {
        $design = $this->design('erp');
        $design['bom'][0]['step_id'] = 'heat_refill';
        $blueprints = app(RouteBlueprintLibrary::class);
        foreach (['batch' => false, 'serial' => true] as $mode => $bind) {
            $design['bom'][0]['capture_mode'] = $mode;
            $applied = $blueprints->design('cdu_125_full', $this->fixture['revisions']['A'], $this->fixture['users']['engineer'],
                $this->fixture['line']->id, $design);
            $this->assertSame($mode, $applied['bom'][0]['capture_mode']);
            $this->assertArrayNotHasKey('supply_mode', $applied['bom'][0]);
            $step = collect($applied['steps'])->firstWhere('id', 'heat_refill');
            $this->assertSame($bind, in_array('heat_refill_material_bind', array_column($step['actions'], 'id'), true));
        }
    }

    public function test_erp_inspection_resolves_the_tracking_level_of_a_soft_deleted_material(): void
    {
        $design = $this->design('erp');
        $design['bom'][0]['capture_mode'] = 'serial';
        $this->fixture['material']->delete();
        $saved = $this->saveDraft($this->startDraft(), $design);
        $this->assertTrue($saved['inspection']['valid']);
        $this->assertSame('serial', $saved['inspection']['frozen']['bom'][0]['capture_mode']);
    }

    #[TestWith(['trial'])]
    #[TestWith(['erp'])]
    public function test_drafts_round_trip_each_capture_choice_without_changing_master_tracking(string $source): void
    {
        $design = $this->design($source);
        $design['bom'][0]['supply_mode'] = 'factory_bind';
        $token = $this->startDraft();
        foreach ([null, 'none', 'batch', 'serial', ''] as $mode) {
            $design['bom'][0]['capture_mode'] = $mode;
            $saved = $this->saveDraft($token, $design);
            $token = $saved['save']['token'];
            $this->assertTrue($saved['inspection']['valid']);
            $view = $this->getJson($this->routeUrl())->assertOk()->json('data');
            foreach ([$view['design'], $view['draft']['design']] as $definition) {
                $this->assertArrayHasKey('capture_mode', $definition['bom'][0]);
                $this->assertSame($mode === '' ? null : $mode, $definition['bom'][0]['capture_mode']);
            }
            $frozen = $view['inspection']['frozen']['bom'][0];
            $this->assertSame('factory_bind', $frozen['supply_mode']);
            if (filled($mode)) {
                $this->assertSame($mode, $frozen['capture_mode']);
            } else {
                $this->assertArrayNotHasKey('capture_mode', $frozen);
            }
            $material = collect($view['materials'])->firstWhere('id', $this->fixture['material']->id);
            $this->assertSame('serial', $material['tracking_type']);
            if ($source === 'erp') {
                $this->assertSame('serial', $view['erp_rows'][0]['tracking_type']);
                $this->assertArrayNotHasKey('capture_mode', $view['erp_rows'][0]);
            }
        }
    }

    #[TestWith(['trial', 'batch'])]
    #[TestWith(['trial', 'none'])]
    #[TestWith(['erp', 'batch'])]
    #[TestWith(['erp', 'none'])]
    public function test_downgrade_freezes_consumable_supply_and_only_a_new_draft_can_change_it(string $source, string $mode): void
    {
        $url = $this->routeUrl();
        $design = $this->design($source, bind: false);
        $design['bom'][0]['supply_mode'] = '';
        $design['bom'][0]['capture_mode'] = $mode;
        $saved = $this->saveDraft($this->startDraft(), $design);
        $this->assertTrue($saved['inspection']['valid']);
        $published = $this->publishDraft($saved);
        $this->assertSame(1, $published['version']);
        $this->assertSame($mode, $published['frozen']['bom'][0]['capture_mode']);
        $this->assertSame('factory_consumable', $published['frozen']['bom'][0]['supply_mode']);
        $this->assertSame('serial', $this->fixture['material']->fresh()->tracking_type);

        $design['bom'][0]['capture_mode'] = $mode === 'none' ? 'batch' : 'none';
        $this->putJson($url.'/draft', ['token' => $saved['save']['token'], 'design' => $design])
            ->assertConflict()->assertJsonPath('code', 'STALE_DRAFT');
        $token = $this->postJson($url.'/draft', ['version' => 1])->assertCreated()
            ->assertJsonPath('data.design.bom.0.capture_mode', $mode)->json('data.token');
        $this->saveDraft($token, $design);
        $this->getJson($url.'?version=1')->assertOk()
            ->assertJsonPath('data.design.bom.0.capture_mode', $mode)
            ->assertJsonPath('data.published.bom.0.capture_mode', $mode)
            ->assertJsonPath('data.inspection.frozen.bom.0.capture_mode', $mode)
            ->assertJsonPath('data.draft.design.bom.0.capture_mode', $design['bom'][0]['capture_mode']);
    }

    #[TestWith(['trial'])]
    #[TestWith(['erp'])]
    public function test_inheritance_keeps_the_fingerprint_but_an_explicit_choice_changes_it_on_publication(string $source): void
    {
        $design = $this->design($source);
        $baseline = $this->publishDraft($this->saveDraft($this->startDraft(), $design));
        $route = RouteDesignService::latest($this->fixture['revisions']['A']->id);
        $frozen = RouteDesignService::frozen($route);
        $this->assertArrayNotHasKey('capture_mode', $frozen['bom'][0]);
        $this->assertArrayNotHasKey('capture_mode', $frozen['steps'][0]['bom_lines'][0]);
        $this->assertArrayNotHasKey('supply_mode', $frozen['bom'][0]);
        $this->assertSame(RouteCompiler::qualityFingerprint($frozen), $baseline['fingerprint']);

        $design['bom'][0]['capture_mode'] = null;
        $inherited = $this->saveDraft($this->startDraft(), $design);
        $inspection = $inherited['inspection'];
        $this->assertArrayNotHasKey('capture_mode', $inspection['frozen']['bom'][0]);
        $this->assertSame($baseline['fingerprint'], $inspection['fingerprint']);
        $this->assertFalse($inspection['from_previous']);

        // 即使当前主数据相同，显式要求和继承在后续下达时的含义不同。
        $design['bom'][0]['capture_mode'] = 'serial';
        $explicit = $this->saveDraft($inherited['save']['token'], $design);
        $this->assertNotSame($baseline['fingerprint'], $explicit['inspection']['fingerprint']);
        $this->assertFalse($explicit['inspection']['reviewed']);
        $published = $this->publishDraft($explicit);
        $this->assertSame('serial', $published['frozen']['bom'][0]['capture_mode']);
        $this->assertSame($explicit['inspection']['fingerprint'], $published['fingerprint']);
    }

    public function test_invalid_enum_is_rejected_on_save_but_an_incomplete_draft_remains_inspectable(): void
    {
        $design = $this->design('trial');
        $token = $this->startDraft();
        $design['bom'][0]['capture_mode'] = 'unknown';
        $this->putJson($this->routeUrl().'/draft', compact('token', 'design'))->assertUnprocessable()
            ->assertJsonValidationErrors(['design.bom.0.capture_mode' => '追溯采集方式须为不采集、批次或序列号。']);
        $this->getJson($this->routeUrl().'/inspection?token='.$token)->assertOk()->assertJsonPath('data.valid', false);
    }

    #[TestWith(['trial', 'batch', 'serial', '批次', '序列号'])]
    #[TestWith(['trial', 'none', 'serial', '不采集', '序列号'])]
    #[TestWith(['trial', 'none', 'batch', '不采集', '批次'])]
    #[TestWith(['erp', 'batch', 'serial', '批次', '序列号'])]
    #[TestWith(['erp', 'none', 'serial', '不采集', '序列号'])]
    #[TestWith(['erp', 'none', 'batch', '不采集', '批次'])]
    public function test_capture_above_master_is_saved_but_inspection_and_publish_reject_it(
        string $source, string $tracking, string $mode, string $trackingLabel, string $captureLabel,
    ): void {
        $url = $this->routeUrl();
        $design = $this->design($source, $tracking);
        $design['bom'][0]['capture_mode'] = $mode;
        $design['bom'][0]['supply_mode'] = 'factory_bind';
        $saved = $this->saveDraft($this->startDraft(), $design);
        $token = $saved['save']['token'];
        $message = "物料 {$this->fixture['material']->code} 主数据追溯方式为{$trackingLabel}，工艺路线不能要求{$captureLabel}采集；请先到物料主数据修改。";
        $this->assertFalse($saved['inspection']['valid']);
        $this->assertSame([$message], $saved['inspection']['errors']['bom.0.capture_mode']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.design.bom.0.capture_mode', $mode)
            ->assertJsonPath('data.inspection.valid', false);
        $this->getJson($url.'/inspection?token='.$token)->assertUnprocessable()->assertJsonPath('message', $message);
        $this->postJson($url.'/publish', compact('token'))->assertUnprocessable()->assertJsonPath('message', $message);
        $this->assertNull(RouteDesignService::latest($this->fixture['revisions']['A']->id));
    }

    public function test_draft_edit_requires_an_engineer_from_the_revisions_tenant(): void
    {
        $url = $this->routeUrl().'/draft';
        $design = $this->design('trial');
        $design['bom'][0]['capture_mode'] = 'serial';
        $this->getJson($this->routeUrl())->assertUnauthorized();
        $this->putJson($url, ['design' => $design])->assertUnauthorized();
        $token = $this->startDraft();
        $this->useFixtureRole('quality')->putJson($url, compact('token', 'design'))->assertForbidden();
        $this->asForeignUser(Execution::ENGINEER)->putJson($url, compact('token', 'design'))->assertNotFound();
        $this->getJson($this->routeUrl())->assertNotFound();
        $this->useFixtureRole('engineer')->getJson($this->routeUrl())->assertOk()->assertJsonPath('data.draft.token', $token);
    }

    public function test_erp_master_downgrade_after_inspection_blocks_publication_without_editing_the_snapshot(): void
    {
        $url = $this->routeUrl();
        $design = $this->design('erp');
        $design['bom'][0]['capture_mode'] = 'serial';
        $design['bom'][0]['supply_mode'] = 'factory_bind';
        $snapshot = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
        $before = $snapshot->value('materials');
        $saved = $this->saveDraft($this->startDraft(), $design);
        $token = $saved['save']['token'];
        $this->assertTrue($saved['inspection']['valid']);
        $this->assertTrue($saved['inspection']['may_publish']);

        $this->fixture['material']->update(['tracking_type' => 'batch']);
        $this->useFixtureRole('engineer')->getJson($url)->assertOk()
            ->assertJsonPath('data.erp_rows.0.tracking_type', 'batch')
            ->assertJsonPath('data.design.bom.0.capture_mode', 'serial')
            ->assertJsonPath('data.inspection.valid', false);
        $this->postJson($url.'/publish', compact('token'))->assertUnprocessable()
            ->assertJsonValidationErrors('bom.0.capture_mode');
        $this->assertSame($before, $snapshot->value('materials'));
    }

    public function test_capture_edits_rotate_tokens_once_and_stale_replays_cannot_overwrite_them(): void
    {
        $design = $this->design('trial');
        $design['bom'][0]['supply_mode'] = 'factory_bind';
        $saved = $this->saveDraft($this->startDraft(), $design);
        $previous = $saved['save']['token'];
        $design['bom'][0]['capture_mode'] = 'batch';
        $token = $this->saveDraft($previous, $design)['save']['token'];
        $this->assertNotSame($previous, $token);
        $this->assertSame($token, $this->saveDraft($token, $design)['save']['token']);
        $design['bom'][0]['capture_mode'] = 'none';
        $this->putJson($this->routeUrl().'/draft', ['token' => $previous, 'design' => $design])
            ->assertConflict()->assertJsonPath('code', 'STALE_DRAFT')->assertJsonPath('details.current_token', $token);
        $this->getJson($this->routeUrl())->assertOk()->assertJsonPath('data.design.bom.0.capture_mode', 'batch');
    }
}
