<?php

namespace App\Http\Requests;

use App\Rules\VisibleToCaller;
use App\Support\AccountRights;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Editing an account. Same field set as StoreUserRequest; only uniqueness has to
 * ignore this record, the password becomes optional, and workforce values the
 * record already holds stay acceptable.
 */
class UpdateUserRequest extends StoreUserRequest
{
    /** Setting someone's password or sign-in details is taking over their rights. */
    public function authorize(): bool
    {
        $editor = $this->user();
        $account = $this->currentUser();

        if ($editor === null || $account === null) {
            return false;
        }

        if ($editor->tenant_id !== $account->tenant_id) {
            return false;
        }

        if (! $editor->hasRole('Admin') && ! $editor->can('tab:admin') && ! $editor->can('manage users')) {
            return false;
        }

        return AccountRights::mayManage($editor, $account);
    }

    public function rules(): array
    {
        $rules = parent::rules();
        $rules['role'] = [
            'bail',
            'required_if:account_type,user',
            'nullable',
            'string',
            Rule::exists('roles', 'name')->where('guard_name', 'web'),
            $this->roleEscalationGuard(),
        ];
        $rules['workstation_id'] = [
            'bail',
            'nullable',
            'integer',
            VisibleToCaller::workstation(),
            'required_if:account_type,workstation',
            $this->reachableWorkstationRule(),
        ];
        $rules['roles'] = ['prohibited'];

        return $rules;
    }

    /**
     * Prevent role privilege escalation regardless of account_type or self-edit payload.
     */
    private function roleEscalationGuard(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            $editor = $this->user();
            $account = $this->currentUser();

            if ($editor === null || $editor->hasRole('Admin')) {
                return;
            }

            if ($value === null || $value === '') {
                return;
            }

            if ($value === 'Admin') {
                $fail(__('You cannot give this role: it has rights you do not have, or the account is your own.'));

                return;
            }

            if (! AccountRights::mayAssignRole($editor, (string) $value, $account)) {
                $fail(__('You cannot give this role: it has rights you do not have, or the account is your own.'));
            }
        };
    }

    private function reachableWorkstationRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            $editor = $this->user();
            $account = $this->currentUser();
            if ($editor === null) {
                return;
            }

            $unchanged = $account && $account->account_type === $this->input('account_type')
                && $account->workstation_id === (int) $value;

            if (! $unchanged && ! AccountRights::mayUseWorkstation($editor, (int) $value)) {
                $fail(__('You cannot choose a workstation on a line you are not assigned to.'));
            }
        };
    }

    protected function account(): ?\App\Models\User
    {
        return $this->currentUser();
    }

    protected function moduleFieldContext(): array
    {
        return ['action' => $this->moduleFieldAction(), 'user' => $this->currentUser()];
    }

    protected function usernameUniqueness(): mixed
    {
        return Rule::unique('users', 'username')->ignore($this->currentUser()?->id);
    }

    protected function emailUniqueness(): mixed
    {
        return Rule::unique('users', 'email')->withoutTrashed()->ignore($this->currentUser()?->id);
    }

    protected function workerCodeUniqueness(): mixed
    {
        // Ignores the worker row this account points at, not the account itself.
        return Rule::unique('workers', 'code')->ignore($this->currentUser()?->worker_id);
    }

    /** Re-submitting the worker this account already holds is not a conflict. */
    protected function workerAccountUniqueness(): mixed
    {
        return Rule::unique('users', 'worker_id')->whereNull('deleted_at')->ignore($this->currentUser()?->id);
    }

    /** Left blank, the existing password stands. */
    protected function passwordRules(): array
    {
        return ['nullable', 'confirmed', Password::defaults()];
    }

    protected function currentWorkerValue(string $attribute): ?int
    {
        $value = $this->currentUser()?->worker?->{$attribute};

        return $value === null ? null : (int) $value;
    }

    private function currentUser(): ?\App\Models\User
    {
        $user = $this->route('user');

        return $user instanceof \App\Models\User ? $user : null;
    }
}
