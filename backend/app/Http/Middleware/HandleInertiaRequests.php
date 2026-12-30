<?php

namespace App\Http\Middleware;

use App\Extension\Contracts\ScopeProvider;
use App\Extension\FilterRegistry;
use App\Extension\HookRegistry;
use App\Http\Controllers\Web\Admin\AlertController;
use App\Models\Inspection;
use App\Models\WorkOrder;
use App\Services\Execution\EngineeringWorkspace;
use App\Services\Execution\Execution;
use App\Services\Execution\ShiftSupport;
use App\Services\MenuRegistry;
use App\Services\ModuleManager;
use App\Services\Production\OperatorScreens;
use App\Services\Production\OperatorWorkspace;
use App\Support\CurrencyRegistry;
use App\Support\InspectionPermissions;
use App\Support\ModuleRegistry;
use App\Support\TabRegistry;
use App\Support\ViewAs;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'inertia';

    public function handle(Request $request, Closure $next)
    {
        $privateScreen = $request->is('operator/*') || $request->routeIs('admin.product-types.process-templates.show');
        Inertia::encryptHistory($privateScreen);
        $response = parent::handle($request, $next);
        $inertiaPage = $response->headers->has('X-Inertia')
            || str_starts_with($response->headers->get('Content-Type', ''), 'text/html');
        if (($privateScreen && $inertiaPage) || $request->is('login', 'login/pin', '2fa/challenge')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    ...$user->only('id', 'name', 'username', 'email', 'tenant_id'),
                    'roles' => $user->getRoleNames(),
                    'initial' => mb_strtoupper(mb_substr($user->name, 0, 1)),
                    // Admin-panel tabs this user may access — drives nav filtering.
                    // Backend enforcement is in TabAccessMiddleware; this is UX only.
                    'accessibleTabs' => $this->accessibleTabs($user),
                    // Operators get the line-selection workflow; the admin sidebar
                    // lists "Lines" first for them.
                    'isOperator' => $user->hasRole('Operator') || $user->account_type === 'workstation',
                    // Granted admin tabs as {key,label,url} — drives the operator
                    // screen's sidebar (OperatorLayout) so operators can reach the
                    // panel pages they've been given. Empty when none granted.
                    'accessibleTabLinks' => $this->accessibleTabLinks($user, $request),
                    // Ability flags for UI gating (hide buttons the user can't
                    // use). UX only — controllers and Form Requests enforce.
                    'can' => [
                        'createWorkOrders' => $user->can('create', WorkOrder::class),
                        'editWorkOrders' => $user->can('edit work orders'),
                    ],
                ] : null,
            ],
            // The administrator's view switcher (admin | supervisor | operator).
            // Sent only to Admins — null for everyone else, so no other role ever
            // receives the bar. Presentation only; permissions do not change.
            'viewAs' => ViewAs::current($request),
            // Optional feature modules switched on for this installation. The
            // admin nav gets this filtering for free through `accessibleTabs`
            // (TabRegistry consults ModuleRegistry); the supervisor tree is gated
            // by role rather than by tab, so it needs the list directly to hide
            // entries for a module an admin has turned off.
            'enabledModules' => fn () => ModuleRegistry::enabled(),
            // Nav chrome needs the alert badge and a CSRF token for the
            // logout form. Lazy closures so they only run when a page renders.
            'nav' => [
                'alertCount' => fn () => $this->alertCount($user),
            ],
            'productionDeskHome' => fn () => $user?->hasRole('Supervisor') ? app(OperatorWorkspace::class)->deskHomeUrl($request, $user) : null,
            'productionDeskTabs' => fn () => $user ? app(OperatorWorkspace::class)->staffTabs($user) : [],
            'engineeringWorkspace' => fn () => $user && EngineeringWorkspace::canConfigure($user) ? [
                'products' => route(EngineeringWorkspace::HOME, absolute: false),
                'lines' => route('admin.lines.index', absolute: false),
                'home' => EngineeringWorkspace::homeRoute($user) !== null,
            ] : null,
            // Menu items registered by enabled modules via MenuRegistry. The old
            // Blade sidebar read the registry directly; the React sidebar can't,
            // so bridge it here. Only enabled modules populate the registry
            // (AppServiceProvider boots their providers), so this is self-gating.
            //   items:  { <builtin-group>: [{label,url,order}] } injected into
            //           existing dropdowns (orders|production|structure|hr|
            //           maintenance|admin).
            //   groups: [{id,label,order,items:[{label,url,order}]}] custom
            //           top-level dropdowns a module declares on its own.
            'moduleNav' => [
                'items' => fn () => app(MenuRegistry::class)->getAllItems(),
                'groups' => fn () => app(MenuRegistry::class)->getGroups(),
                //   operator: [{label,url,order,prefix}] extra tabs on the operator
                //           panel's top bar (OperatorLayout), Inertia links.
                'operator' => fn () => app(MenuRegistry::class)->getOperatorItems(),
                //   supervisor: {orders|production|reports: [{label,url,order,icon}]}
                //           entries in the supervisor sidebar's groups.
                'supervisor' => fn () => app(MenuRegistry::class)->getSupervisorItems(),
            ],
            // Compiled frontends of modules installed after this app was built.
            // Their pages are not in the bundle — nothing rebuilds it on a
            // running system — so the browser fetches each module's own file and
            // the module registers its pages before the first render.
            // Plain closure, not Inertia::lazy: app.jsx reads this off the initial
            // payload on a cold load, which a lazy prop would omit.
            'moduleAssets' => fn () => app(ModuleManager::class)->frontendAssets(),
            // Operator chrome (OperatorLayout). Each is a seam a module can bend
            // without core knowing which module, or why:
            //   operatorTabs:      the top bar's own tabs, through filter `operator.tabs`
            //   operatorCanLogout: whether the logout button shows, filter `operator.can_logout`
            //                      (UX only — a module that forbids logout refuses the POST itself)
            //   operatorHooks:     display hook `display.operator.layout`, rendered at the
            //                      top of every operator screen
            // With no module listening these are the defaults, `true` and `{}`.
            'operatorTabs' => fn () => $this->operatorTabs($user, $request),
            'operatorCanLogout' => fn () => (bool) app(FilterRegistry::class)
                ->filter('operator.can_logout', true, ['user' => $user]),
            'operatorHooks' => fn () => app(HookRegistry::class)
                ->renderMany(['display.operator.layout'], ['user' => $user]),
            // The same seam for the admin chrome (AppLayout): display hook
            // `display.admin.layout`, rendered above the page on every screen
            // that uses it. For something an administrator has to see wherever
            // they are -- a licence about to lapse, a maintenance window -- and
            // `{}` with no module listening.
            'adminHooks' => fn () => app(HookRegistry::class)
                ->renderMany(['display.admin.layout'], ['user' => $user]),
            // With a single line, select-line opens it directly, so a "switch
            // line" button would only land back where the operator already is.
            'operatorCanSwitchLine' => fn () => $user !== null && $request->routeIs('operator.*')
                && app(ShiftSupport::class)->visibleLines($user)->count() > 1,
            'operatorCanManageShiftSupport' => fn () => $user && app(ShiftSupport::class)->mayManage($user),
            'operatorShiftSupportExpiry' => function () use ($user, $request) {
                if (! $user || ! $request->routeIs('operator.*')) {
                    return null;
                }
                $order = $request->route('workOrder');
                $lineId = $order instanceof WorkOrder ? $order->line_id : $request->session()->get('selected_shift_support_line_id');
                $support = app(ShiftSupport::class);
                $grant = $lineId ? $support->active($user)->where('line_id', $lineId)->first() : null;

                return $grant ? $support->expiresAt($grant)->toIso8601String() : null;
            },
            // Which part of the installation the user is looking at, when a
            // module divides it into scopes (plants, …) — the header switcher.
            // Null without such a module, and then the header shows nothing.
            'scopeSwitcher' => fn () => $user
                ? app(ScopeProvider::class)->switcher($user)
                : null,
            'csrf_token' => fn () => csrf_token(),
            'appVersion' => fn () => config('version.current'),
            // i18n: the active locale + the switcher's options. The frontend
            // loads the matching lang/<locale>.json chunk itself (see lib/i18n).
            'locale' => fn () => app()->getLocale(),
            'locales' => fn () => config('app.available_locales'),
            // Plant timezone — the frontend formats all dates/times in this zone
            // (config/app.php → APP_TIMEZONE) instead of the viewer's browser zone.
            'timezone' => fn () => config('app.timezone'),
            // Installation currency (ISO 4217) — lib/money.js formats every
            // pay and cost amount with it.
            'currency' => fn () => CurrencyRegistry::current(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                'info' => fn () => $request->session()->get('info'),
            ],
        ];
    }

    /**
     * Tab keys the user can access (from TabRegistry), for nav filtering.
     *
     * @return array<int, string>
     */
    private function accessibleTabs($user): array
    {
        return $this->accessibleTabs ??= TabRegistry::accessibleFor($user);
    }

    /** Memoised per request; this middleware instance does not outlive one. */
    private ?array $accessibleTabs = null;

    /**
     * Accessible tabs as {key, label, url}, in registry order — for the operator
     * screen's sidebar. Labels are English keys; the frontend translates them.
     *
     * @return array<int, array{key: string, label: string, url: string|null}>
     */
    private function accessibleTabLinks($user, Request $request): array
    {
        $labels = TabRegistry::labels();

        // An administrator previewing the operator view sees the tabs the
        // Operator role grants, not their own — otherwise the operator screen
        // would list every admin tab, which no operator ever sees.
        $keys = ViewAs::current($request) === ViewAs::OPERATOR
            ? TabRegistry::accessibleForRole('Operator')
            : $this->accessibleTabs($user);

        return array_map(
            fn (string $key) => [
                'key' => $key,
                'label' => $labels[$key] ?? $key,
                'url' => TabRegistry::url($key),
            ],
            // Resolved once per request — the tab set is not cheap to compute
            // and both this and the `accessibleTabs` prop need it.
            $keys,
        );
    }

    /**
     * The operator top bar's core tabs, as data a module may filter. Labels are
     * English keys; the frontend translates them. A tab is active while the path
     * starts with any of its `prefixes`.
     *
     * @return list<array{key: string, label: string, url: string, prefixes: list<string>}>
     */
    private function operatorTabs($user, Request $request): array
    {
        if ($profile = app(OperatorWorkspace::class)->profile($request, $user)) {
            return array_values(app(FilterRegistry::class)->filter('operator.tabs', $profile['tabs'], ['user' => $user]));
        }
        $tabs = [
            ['key' => 'queue', 'label' => 'Queue', 'url' => '/operator/queue', 'prefixes' => ['/operator/queue', '/operator/work-order']],
            ['key' => 'workstation', 'label' => 'Workstation', 'url' => '/operator/workstation', 'prefixes' => ['/operator/workstation']],
            ['key' => 'unit_labels', 'label' => 'SN labels', 'url' => '/operator/unit-labels/station', 'prefixes' => ['/operator/unit-labels']],
            ['key' => 'packing', 'label' => 'Packing', 'url' => '/operator/packaging', 'prefixes' => ['/operator/packaging']],
        ];
        // Only the screens this bench's step needs (a packing bench sees Packing
        // only); staff and the whole-line view keep every tab. Worked out on the
        // operator shell only - other pages skip the queries.
        if ($user && $request->routeIs('operator.*')) {
            $screens = app(OperatorScreens::class)->forRequest($request);
            $tabs = array_values(array_filter($tabs, fn ($tab) => in_array($tab['key'], $screens, true)));
        }
        // Inbound inspections follow the person, not the bench: whoever holds
        // an inspection permission (InspectionPolicy) sees the tab everywhere.
        if ($user?->can('viewAny', Inspection::class)) {
            $tabs[] = ['key' => 'inspections', 'label' => 'Inspections', 'url' => '/operator/inspections', 'prefixes' => ['/operator/inspections']];
        }

        if ($user && ! $user->isWorkstationAccount()
            && ($user->checkPermissionTo(InspectionPermissions::RECEIVE)
                || $user->checkPermissionTo(InspectionPermissions::CLOSE_RECEIVING))) {
            $tabs[] = ['key' => 'receiving', 'label' => 'Scan receiving', 'url' => '/operator/receiving', 'prefixes' => ['/operator/receiving']];
        }

        if ($user && ! $user->isWorkstationAccount() && collect([...Execution::GRANTS,
            InspectionPermissions::RECEIVE, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::DISPOSITION, 'create work orders'])
            ->contains(fn ($right) => $user->checkPermissionTo($right))) {
            $tabs[] = ['key' => 'execution', 'label' => '逐台生产', 'url' => '/operator/execution', 'prefixes' => ['/operator/execution']];
        }

        return array_values(app(FilterRegistry::class)->filter('operator.tabs', $tabs, ['user' => $user]));
    }

    private function alertCount($user): int
    {
        if (! $user || ! $user->hasAnyRole(['Admin', 'Supervisor'])) {
            return 0;
        }

        try {
            return AlertController::totalCount();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
