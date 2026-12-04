<?php

namespace Tests\Feature\Web;

use App\Models\Line;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class NativeEngineeringWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public static function engineeringPersonas(): array
    {
        return [
            'Supervisor with a direct engineering grant' => ['Supervisor', false],
            'Dedicated role with an inherited engineering grant' => ['Process Engineer', true],
        ];
    }

    #[DataProvider('engineeringPersonas')]
    public function test_engineer_can_follow_native_production_pages_and_start_a_route_draft(string $roleName, bool $inherited): void
    {
        $tenant = Tenant::create(['name' => 'Process engineering company']);
        $engineer = User::factory()->create(['tenant_id' => $tenant->id]);
        $role = Role::findOrCreate($roleName, 'web');
        if ($inherited) {
            $role->givePermissionTo(Execution::ENGINEER);
        } else {
            $engineer->givePermissionTo(Execution::ENGINEER);
        }
        $engineer->assignRole($role);

        [$product, $template, $revision] = $this->routeContext($tenant);
        $line = Line::factory()->create(['tenant_id' => $tenant->id]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $inactiveLine = Line::factory()->inactive()->create(['tenant_id' => $tenant->id]);
        $other = Tenant::create(['name' => 'Separate company']);
        ProductType::factory()->create(['tenant_id' => $other->id]);
        Line::factory()->create(['tenant_id' => $other->id]);
        $templateUrl = route('admin.product-types.process-templates.show', [$product, $template, 'revision' => $revision->id]);
        $draftUrl = route('admin.product-types.process-templates.show', [$product, $template, 'revision' => $revision->id, 'version' => 0]);
        $mutation = route('admin.product-types.process-templates.show', [$product, $template])."/routing/{$revision->id}/draft";

        $landing = route('admin.product-types.index');
        $this->post('/login', ['username' => $engineer->username, 'password' => 'password'])->assertRedirect($landing);
        $this->get($landing)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/product-types/Index')
            ->where('auth.user.id', $engineer->id));
        $this->get(route('admin.product-types.show', $product))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/product-types/Show')
            ->where('productType.process_templates.0.id', $template->id)
            ->where('routing.0.id', $revision->id)
            ->where('canManageProducts', false)
            ->where('canViewEngineeringDocuments', ! $inherited));
        $this->get(route('admin.lines.workstations.edit', [$line, $station]))->assertOk();
        $this->get($templateUrl)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/process-templates/Show')
            ->where('processTemplate.id', $template->id));
        $this->from($templateUrl)->post($mutation)->assertRedirect($draftUrl)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $revision->id, 'version' => 0]);
        $this->get($draftUrl)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/process-templates/Show')
            ->where('routeDesign.product.id', $revision->id)
            ->where('routeDesign.selectedVersion', 0)
            ->where('routeDesign.draft.design.line_id', $line->id)
            ->has('routeDesign.draft'));

        $this->get(route('admin.users.index'))->assertForbidden();
        if ($inherited) {
            $this->getJson('/api/collections/product_types')->assertForbidden();
            $this->getJson('/api/collections/lines_all')->assertForbidden();
        } else {
            $this->getJson('/api/collections/product_types')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.id', $product->id);
            $this->getJson('/api/collections/lines_all')->assertOk()->assertJsonCount(2, 'rows')
                ->assertJsonFragment(['id' => $line->id])->assertJsonFragment(['id' => $inactiveLine->id]);
        }
        $this->post(route('admin.lines.assign-operator', $line), ['user_id' => $engineer->id])->assertForbidden();
        $this->delete(route('admin.lines.workstations.destroy', [$line, $station]))->assertForbidden();
        $this->assertNotSoftDeleted($station);
        $this->assertSame([$roleName], $engineer->fresh()->getRoleNames()->all());
    }

    public function test_native_bom_work_keeps_its_section_and_leaves_a_choice_between_active_lines(): void
    {
        [$product, $template, $revision] = $this->routeContext();
        Line::factory()->count(2)->create();
        $engineer = User::factory()->supervisor()->create()->givePermissionTo(Execution::ENGINEER);
        $templateUrl = route('admin.product-types.process-templates.show', [$product, $template]);
        $bomUrl = route('admin.product-types.process-templates.show', [
            $product, $template, 'revision' => $revision->id, 'version' => 0, 'section' => 'bom',
        ]);
        $mutation = "{$templateUrl}/routing/{$revision->id}/draft";

        $this->actingAs($engineer)->post($mutation, ['section' => 'bom'])->assertRedirect($bomUrl)->assertSessionHasNoErrors();
        $draft = $this->get($bomUrl)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('routeDesign.lines', 2)->where('routeDesign.draft.design.line_id', null))
            ->inertiaProps('routeDesign.draft');
        $this->from($bomUrl)->put($mutation, $draft)->assertRedirect($bomUrl)->assertSessionHasNoErrors();
    }

    public function test_a_delayed_redirect_reports_its_own_save_even_after_another_engineer_saves(): void
    {
        [$product, $template, $revision] = $this->routeContext();
        $first = User::factory()->supervisor()->create()->givePermissionTo(Execution::ENGINEER);
        $second = User::factory()->supervisor()->create()->givePermissionTo(Execution::ENGINEER);
        $url = route('admin.product-types.process-templates.show', [$product, $template]);
        $draftUrl = route('admin.product-types.process-templates.show', [
            $product, $template, 'revision' => $revision->id, 'version' => 0,
        ]);
        $mutation = "{$url}/routing/{$revision->id}/draft";

        $this->actingAs($first)->post($mutation)->assertRedirect($draftUrl);
        $initial = $this->get($draftUrl)->inertiaProps('routeDesign.draft');
        $firstDesign = [...$initial['design'], 'title' => 'First engineer save'];
        $this->from($draftUrl)->put($mutation, ['token' => $initial['token'], 'design' => $firstDesign, 'request_id' => 'save_first'])
            ->assertRedirect($draftUrl)->assertSessionHasNoErrors()->assertSessionHas('route_draft_save');
        $firstReceipt = session('route_draft_save');
        $firstToken = $firstReceipt['save']['token'];
        $this->assertNotSame($initial['token'], $firstToken);

        $afterFirst = $this->actingAs($second)->get($draftUrl)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('routeDesign.saveReceipt', null)->where('routeDesign.draft.token', $firstToken))
            ->inertiaProps('routeDesign.draft');
        $secondDesign = [...$afterFirst['design'], 'title' => 'Second engineer save'];
        $this->from($draftUrl)->put($mutation, ['token' => $firstToken, 'design' => $secondDesign, 'request_id' => 'save_second'])
            ->assertRedirect($draftUrl)->assertSessionHasNoErrors()->assertSessionHas('route_draft_save');
        $secondToken = session('route_draft_save.save.token');
        $this->assertNotSame($firstToken, $secondToken);

        $this->actingAs($first)->withSession(['route_draft_save' => $firstReceipt])->get($draftUrl)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('routeDesign.saveReceipt', ['request_id' => 'save_first', 'previous_token' => $initial['token'], 'token' => $firstToken])
                ->where('routeDesign.draft.token', $secondToken)
                ->where('routeDesign.draft.design.title', 'Second engineer save'));

        $this->from($draftUrl)->put($mutation, ['token' => $firstToken, 'design' => $secondDesign, 'request_id' => 'save_stale_same_design'])
            ->assertRedirect($draftUrl)->assertSessionHasErrors('execution');
        $this->from($draftUrl)->put($mutation, ['token' => $secondToken, 'design' => $secondDesign, 'request_id' => 'save_unchanged'])
            ->assertRedirect($draftUrl)->assertSessionHasNoErrors()
            ->assertSessionHas('route_draft_save.save', ['request_id' => 'save_unchanged', 'previous_token' => $secondToken, 'token' => $secondToken]);
    }

    public function test_operator_and_quality_cannot_start_a_native_draft_and_admin_can_still_open_the_template(): void
    {
        [$product, $template, $revision] = $this->routeContext();
        $url = route('admin.product-types.process-templates.show', [$product, $template]);
        $ordinaryOperator = User::factory()->operator()->create()->givePermissionTo(Execution::OPERATE);
        $quality = User::factory()->supervisor()->create()->givePermissionTo(Execution::QUALITY);
        $admin = User::factory()->admin()->create();

        $this->actingAs($ordinaryOperator)->get(route('admin.product-types.index'))->assertForbidden();
        $this->post("{$url}/routing/{$revision->id}/draft")->assertForbidden();
        $this->actingAs($quality)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('routeDesign.engineer', false));
        $this->post("{$url}/routing/{$revision->id}/draft")->assertForbidden();
        $this->assertDatabaseMissing('execution_route_versions', ['product_revision_id' => $revision->id, 'version' => 0]);
        $this->actingAs($admin)->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/process-templates/Show')
            ->where('processTemplate.id', $template->id));
        $this->get(route('admin.product-types.process-templates.edit', [$product, $template]))->assertOk();
    }

    public function test_an_engineer_in_standalone_scope_cannot_open_a_tenants_native_product_or_template(): void
    {
        $tenant = Tenant::create(['name' => 'Separate company']);
        [$foreignProduct, $foreignTemplate, $foreignRevision] = $this->routeContext($tenant);
        [$ownProduct] = $this->routeContext();
        $engineer = User::factory()->supervisor()->create()->givePermissionTo(Execution::ENGINEER);
        $foreignUrl = route('admin.product-types.process-templates.show', [$foreignProduct, $foreignTemplate]);

        $this->actingAs($engineer)->get(route('admin.product-types.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->count('readOnlyProducts', 1)
                ->where('readOnlyProducts.0.id', $ownProduct->id));
        $this->get(route('admin.product-types.show', $ownProduct))->assertOk();
        $this->get(route('admin.product-types.show', $foreignProduct))->assertNotFound();
        $this->get($foreignUrl)->assertNotFound();
        $this->post("{$foreignUrl}/routing/{$foreignRevision->id}/draft")->assertNotFound();
        $this->assertDatabaseMissing('execution_route_versions', ['product_revision_id' => $foreignRevision->id]);
    }

    private function routeContext(?Tenant $tenant = null): array
    {
        $product = ProductType::factory()->create(['tenant_id' => $tenant?->id]);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'tenant_id' => $tenant?->id]);
        $revision = ProductRevision::factory()->released()->create([
            'product_type_id' => $product->id,
            'process_template_id' => $template->id,
        ]);

        return [$product, $template, $revision];
    }
}
