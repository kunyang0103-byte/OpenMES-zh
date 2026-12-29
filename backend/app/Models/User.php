<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, HasRoles, HasTenant, Notifiable;
    use SoftDeletesWithAudit;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
        'pin',
        'account_type',
        'auth_source',
        'employee_no',
        'ad_account',
        'ad_dn',
        'ad_ou_guid',
        'ad_dept_path',
        'ad_company',
        'ad_title',
        'ad_manager_name',
        'ad_disabled',
        'ad_login_override',
        'ad_login_override_reason',
        'ad_rights_customized',
        'ad_matched_rule',
        'last_ad_sync_at',
        'workbench_login_enabled',
        'workstation_id',
        'worker_id',
        'force_password_change',
        'last_login_at',
        'tenant_id',
        'two_factor_secret',
        'two_factor_enabled',
        'two_factor_confirmed_at',
        'two_factor_recovery_codes',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'pin',
        'remember_token',
        'ad_login_override_reason',
        'ad_dn',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'force_password_change' => 'boolean',
            'workbench_login_enabled' => 'boolean',
            'last_login_at' => 'datetime',
            'last_ad_sync_at' => 'datetime',
            'ad_disabled' => 'boolean',
            'ad_rights_customized' => 'boolean',
            'password' => 'hashed',
            'two_factor_enabled' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    /**
     * Get the tenant this user belongs to.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Get the lines assigned to this user.
     */
    public function lines(): BelongsToMany
    {
        return $this->belongsToMany(Line::class, 'line_user')->using(LineUser::class);
    }

    /**
     * Get the workstation for workstation-type accounts.
     */
    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }

    /**
     * Get the worker profile linked to this user account.
     */
    public function worker(): BelongsTo
    {
        return $this->belongsTo(Worker::class);
    }

    public function stationBadge(): HasOne
    {
        return $this->hasOne(StationBadge::class);
    }

    public function isAdUser(): bool
    {
        return $this->auth_source === 'ad';
    }

    public function assertAdAccountChanges(array $changes): void
    {
        if (! $this->isAdUser()) {
            return;
        }
        $errors = [];
        if (isset($changes['password'])) {
            $errors['password'] = '集团 AD 账号密码由集团域控管理，无法在 MES 内重置。';
        }
        if ($changes['force_password_change'] ?? false) {
            $errors['force_password_change'] = '集团 AD 账号不能要求下次登录时更新密码。';
        }
        if (($changes['account_type'] ?? null) === 'workstation') {
            $errors['account_type'] = '集团 AD 账号不能变更为工位账号。';
        }
        if ($this->ad_disabled && ($changes['workbench_login_enabled'] ?? false)) {
            $errors['workbench_login_enabled'] = '该集团 AD 账号已停用，无法开启工作台登录。';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Also protect the legacy mass-assignment password reset endpoint. */
    public function fill(array $attributes)
    {
        if ($this->exists) {
            $this->assertAdAccountChanges($attributes);
        }

        return parent::fill($attributes);
    }

    public function canLoginWorkbench(): bool
    {
        return ! $this->ad_disabled && ($this->workbench_login_enabled ?? true) === true;
    }

    /**
     * Check if this is a workstation account.
     */
    public function isWorkstationAccount(): bool
    {
        return $this->account_type === 'workstation';
    }

    /**
     * Check if this is a user account.
     */
    public function isUserAccount(): bool
    {
        return $this->account_type === 'user';
    }
}
