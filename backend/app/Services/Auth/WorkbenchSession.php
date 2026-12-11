<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WorkbenchSession
{
    public static function invalidateIfLoginDisabled(Request $request, User $user): bool
    {
        if ($user->canLoginWorkbench()) {
            return false;
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return true;
    }
}
