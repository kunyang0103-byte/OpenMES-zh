<?php

namespace Tests\Feature\Web;

use App\Models\User;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EngineeringWorkspaceEntryTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'engineering-workspace-test-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function engineer(string $role = 'Supervisor', array $attributes = []): User
    {
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD), ...$attributes]);
        $user->assignRole($role)->givePermissionTo(Execution::ENGINEER);

        return $user;
    }

    public function test_password_login_opens_native_product_types_for_the_engineer(): void
    {
        $user = $this->engineer();

        $this->post('/login', ['username' => $user->username, 'password' => self::PASSWORD])
            ->assertRedirect(route('admin.product-types.index'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_login_resumes_the_approved_link_instead_of_the_default_home(): void
    {
        $user = $this->engineer();
        $url = route('supervisor.shift-board.index', ['line_id' => 42]);
        $this->get($url)->assertRedirect(route('login'));

        $this->post('/login', ['username' => $user->username, 'password' => self::PASSWORD])
            ->assertRedirect($url);
    }

    public function test_pin_login_uses_the_native_engineering_home(): void
    {
        $pin = '624137';
        DB::table('system_settings')->updateOrInsert(['key' => 'pin_login_enabled'], ['value' => 'true']);
        $user = $this->engineer('Operator', ['pin' => Hash::make($pin)]);

        $this->post(route('login.pin'), ['username' => $user->username, 'pin' => $pin])
            ->assertRedirect(route('admin.product-types.index'));
    }

    #[DataProvider('twoFactorDestinations')]
    public function test_two_factor_login_uses_the_engineering_home_or_the_saved_link(?string $intendedRoute): void
    {
        $code = 'synthetic-recovery-code';
        $user = $this->engineer(attributes: [
            'two_factor_enabled' => true,
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode([Hash::make($code)], JSON_THROW_ON_ERROR)),
        ]);
        if ($intendedRoute) {
            $this->get(route($intendedRoute))->assertRedirect(route('login'));
        }

        $this->post('/login', ['username' => $user->username, 'password' => self::PASSWORD])
            ->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
        $this->post('/2fa/challenge', ['recovery_code' => $code])
            ->assertRedirect(route($intendedRoute ?? 'admin.product-types.index'));
        $this->assertAuthenticatedAs($user);
    }

    public static function twoFactorDestinations(): array
    {
        return [
            'normal entry' => [null],
            'bookmarked shift monitor' => ['supervisor.shift-monitor.index'],
        ];
    }

    public function test_a_required_password_change_resumes_the_engineering_login(): void
    {
        $user = $this->engineer(attributes: ['force_password_change' => true]);
        $this->post('/login', ['username' => $user->username, 'password' => self::PASSWORD])
            ->assertRedirect(route('change-password'));

        $this->post(route('settings.update-password'), [
            'current_password' => self::PASSWORD,
            'password' => 'new-engineering-workspace-test-password',
            'password_confirmation' => 'new-engineering-workspace-test-password',
        ])->assertRedirect(route('admin.product-types.index'));
    }

    public function test_engineering_right_does_not_take_over_an_admin_or_quality_home(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'onboarding_completed'], ['value' => 'true']);
        $admin = $this->engineer('Admin');
        $this->post('/login', ['username' => $admin->username, 'password' => self::PASSWORD])
            ->assertRedirect(route('admin.dashboard'));
        $this->post('/logout')->assertRedirect(route('login'));

        $supervisor = User::factory()->create(['password' => Hash::make(self::PASSWORD)]);
        $supervisor->assignRole('Supervisor');
        $this->post('/login', ['username' => $supervisor->username, 'password' => self::PASSWORD])
            ->assertRedirect(route('supervisor.dashboard'));
        $this->post('/logout')->assertRedirect(route('login'));

        $quality = $this->engineer();
        $quality->givePermissionTo(Execution::QUALITY);
        $this->post('/login', ['username' => $quality->username, 'password' => self::PASSWORD])
            ->assertRedirect(route('operator.execution.index', ['area' => 'quality']));
    }

    public function test_engineer_uses_the_product_types_home_when_returning_to_root(): void
    {
        config(['execution.default_ui' => 'legacy']);
        $installed = storage_path('installed');
        $created = ! is_file($installed);
        if ($created) {
            touch($installed);
        }

        try {
            $user = $this->engineer();
            $this->actingAs($user)->get('/')->assertRedirect(route('admin.product-types.index'));
        } finally {
            if ($created) {
                unlink($installed);
            }
        }
    }

    #[DataProvider('engineeringNavigationActors')]
    public function test_supervisor_navigation_includes_native_setup_destinations_only_with_engineering_grant(bool $engineering, ?array $navigation): void
    {
        $supervisor = $engineering ? $this->engineer() : User::factory()->create()->assignRole('Supervisor');

        $this->actingAs($supervisor)->get(route('supervisor.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('engineeringWorkspace', $navigation));
    }

    public static function engineeringNavigationActors(): array
    {
        return [
            'native supervisor' => [false, null],
            'supervisor with engineering' => [true, [
                'products' => '/admin/product-types',
                'lines' => '/admin/lines',
                'home' => true,
            ]],
        ];
    }
}
