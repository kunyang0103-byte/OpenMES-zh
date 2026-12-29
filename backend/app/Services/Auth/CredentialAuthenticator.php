<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Ad\AdDirectoryService;
use Illuminate\Support\Facades\Hash;

final class CredentialAuthenticator
{
    public function findLoginUser(string $identifier): ?User
    {
        $user = User::where('username', $identifier)->first();
        if ($user) {
            return $user;
        }
        $matches = User::where('employee_no', $identifier)->limit(2)->get();
        if ($matches->isEmpty()) {
            $matches = User::whereRaw('LOWER(employee_no) = LOWER(?)', [$identifier])->limit(2)->get();
        }
        if ($matches->isNotEmpty()) {
            return $matches->count() === 1 ? $matches->first() : null;
        }

        return str_contains($identifier, '@') ? User::where('email', $identifier)->first() : null;
    }

    public function verifyPassword(User $user, #[\SensitiveParameter] string $password): bool
    {
        if ($user->isAdUser()) {
            return $user->canLoginWorkbench() && ! $user->ad_disabled && filled($user->employee_no)
                && app(AdDirectoryService::class)->authenticateByEmployeeNo($user, $password);
        }

        return ($user->auth_source ?? 'local') === 'local' && Hash::check($password, $user->password);
    }

    public function authenticate(string $identifier, #[\SensitiveParameter] string $password): ?User
    {
        $user = $this->findLoginUser($identifier);
        if (! $user?->canLoginWorkbench() || ! $this->verifyPassword($user, $password)) {
            return null;
        }
        if ($user->isAdUser()) {
            $current = $user->fresh();

            return $this->stillValid($user, $current) ? $current : null;
        }

        if (Hash::needsRehash($user->password)) {
            $hash = Hash::make($password);
            if (! User::whereKey($user->id)->where('auth_source', 'local')->where('password', $user->password)->update(['password' => $hash])) {
                return null;
            }
            $user->password = $hash;
            $user->syncOriginalAttribute('password');
        }

        return $user;
    }

    /** Recheck after acquiring the row lock without a second directory round trip. */
    public function stillValid(User $verified, ?User $current): bool
    {
        return $current?->canLoginWorkbench() && ! $current->trashed() && $current->is($verified)
            && $verified->tenant_id === $current->tenant_id && $verified->isAdUser() === $current->isAdUser()
            && $verified->employee_no === $current->employee_no && $verified->ad_account === $current->ad_account
            && hash_equals($verified->password, $current->password);
    }
}
