<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Services\Execution\ShiftSupport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ShiftSupportController extends Controller
{
    public function index(Request $request, ShiftSupport $support): Response
    {
        $actor = $request->user();
        abort_unless($support->mayManage($actor), 403);
        $lines = $support->manageableLines($actor);
        $grants = DB::table('execution_shift_support as g')
            ->join('users as u', 'u.id', '=', 'g.user_id')
            ->join('lines as l', 'l.id', '=', 'g.line_id')
            ->where('u.tenant_id', $actor->tenant_id)
            ->whereIn('g.line_id', (clone $lines)->select('id'))
            ->latest('g.id')->limit(100)
            ->get(['g.id', 'l.name as line', 'u.name as member', 'g.reason', 'g.expires_at', 'g.revoked_at'])
            ->map(function ($grant) use ($support) {
                $expiresAt = $support->expiresAt($grant);

                return [...(array) $grant, 'expires_at' => $expiresAt->toIso8601String(),
                    'status' => $grant->revoked_at ? 'revoked' : ($expiresAt->isFuture() ? 'active' : 'expired')];
            });

        return Inertia::render('operator/ShiftSupport', [
            'lines' => $lines->orderBy('name')->get(['id', 'name']),
            'members' => $support->eligibleMembers($actor)->orderBy('name')->get(['id', 'name', 'username'])
                ->filter(fn ($member) => $member->checkPermissionTo(\App\Services\Execution\Execution::OPERATE))->values(),
            'grants' => $grants,
        ]);
    }

    public function store(Request $request, ShiftSupport $support): RedirectResponse
    {
        abort_unless($support->mayManage($request->user()), 403);
        $data = $request->validate(['line_id' => 'required|integer|min:1', 'user_id' => 'required|integer|min:1',
            'reason' => 'required|string|max:250']);
        $support->grant($request->user(), $data['line_id'], $data['user_id'], $data['reason']);

        return back()->with('success', '本班支援已登记。');
    }

    public function destroy(Request $request, int $grant, ShiftSupport $support): RedirectResponse
    {
        $support->revoke($request->user(), $grant);

        return back()->with('success', '支援授权已撤销。');
    }
}
