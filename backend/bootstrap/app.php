<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\ApplyPlantTimezone;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\AuthenticateStationBadge;
use App\Http\Middleware\DynamicCors;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsureApiScope;
use App\Http\Middleware\EnsureMesJsonResponse;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LogRequest;
use App\Http\Middleware\RedirectMesBrowserEntry;
use App\Http\Middleware\RejectMachineGatewayToken;
use App\Http\Middleware\RejectMalformedModelKeys;
use App\Http\Middleware\RejectNullBytes;
use App\Http\Middleware\RejectWritesWithReadOnlyToken;
use App\Http\Middleware\RequestIdMiddleware;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\TabAccessMiddleware;
use App\Http\Requests\Api\Mes\Execution\ExecutionCsrf;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Logistics\ShipmentLoadingException;
use App\Services\Telemetry\TelemetryErrorBuffer;
use App\Services\Traceability\BindingException;
use App\Support\UiLocale;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        then: static function (): void {
            // Run independently of the web session and DB-backed API middleware.
            Route::get('/up', static function () {
                $checks = ['database' => false, 'storage' => false];
                try {
                    $checks['database'] = (int) DB::scalar('SELECT 1') === 1;
                } catch (Throwable) {
                    // Never expose connection details through the public probe.
                }
                try {
                    $probe = storage_path('app/.up-'.bin2hex(random_bytes(12)));
                    $checks['storage'] = @file_put_contents($probe, 'ok') === 2 && @unlink($probe);
                } catch (Throwable) {
                    // Failure to write or remove the probe is a readiness failure.
                }
                $ready = $checks['database'] && $checks['storage'];

                return response()->json([
                    'status' => $ready ? 'ready' : 'unavailable',
                    'checks' => $checks,
                ], $ready ? 200 : 503, ['Cache-Control' => 'no-store']);
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trimStrings(except: [
            'bind_password', 'quality_credential', 'quality_challenge', 'badge_code', 'credential', 'default_password', 'users.*.password',
            'employee_code', 'workers.*.employee_code', 'workers.*.badge_code',
            fn (Request $request) => $request->is('station-terminal/badge', 'api/mes/v1/auth/change-password'),
        ]);
        $middleware->replace(TrimStrings::class, RejectNullBytes::class);
        $middleware->preventRequestsDuringMaintenance(except: ['up']);

        // The HTTP kernel may be resolved before .env or the config cache loads.
        app()->booted(static function () use ($middleware): void {
            $value = trim((string) config('app.trusted_proxies'));
            $proxies = match (strtolower($value)) {
                '', 'none' => [],
                '*' => '*',
                default => array_values(array_filter(array_map('trim', explode(',', $value)))),
            };
            // An empty list must not fall back to framework cloud auto-detection.
            config(['trustedproxy.proxies' => $proxies]);
            $middleware->trustProxies(at: $proxies);
        });

        // Sanctum SPA mode: same-origin requests carrying the session cookie are
        // treated as stateful, so api routes guarded by `auth:web,sanctum`
        // authenticate via the browser session — no bearer token needed. Mobile
        // clients still authenticate the same routes with Sanctum tokens.
        $middleware->statefulApi();
        // CheckInstallation is applied per-route on install/* routes only (see routes/web.php)
        // Prepend (not append) so DynamicCors runs before Laravel's built-in
        // HandleCors. HandleCors short-circuits preflight OPTIONS responses
        // when config/cors.allowed_origins is empty and skips later middleware,
        // so DynamicCors never sees them. Running first lets us own preflight.
        $middleware->prepend(DynamicCors::class);
        // Run even for errors that occur before the router or web session.
        $middleware->prepend(EnsureMesJsonResponse::class);
        $middleware->prepend(RequestIdMiddleware::class);
        $middleware->prepend(AddSecurityHeaders::class);
        $middleware->validateCsrfTokens(except: [
            'install/*',
            'broadcasting/auth',
        ]);

        // Append request logging at the end of the web stack so $request->user()
        // is populated by SubstituteBindings/StartSession/Authenticate before us.
        $middleware->web(prepend: [RedirectMesBrowserEntry::class], append: [
            // Plant timezone before anything renders a date: on Octane the
            // provider that applies it boots once per worker, so a zone changed
            // in Settings only reaches this worker via this middleware.
            ApplyPlantTimezone::class,
            // SetLocale first so app()->getLocale() is correct by the time
            // HandleInertiaRequests::share() reads it.
            SetLocale::class,
            LogRequest::class,
            // Ties the session to the password it was created with, so changing
            // a password ends every other session for that account. Without it
            // an administrator can reset a compromised account and the
            // attacker's session survives — the remediation looks done and is
            // not. Runs before the checks below so a session that should be
            // dead never reaches them.
            AuthenticateSession::class,
            // A forced password change has to be checked on every request. As a
            // one-off redirect at login it enforced nothing — the session was
            // already authenticated by then, so any other URL walked past it.
            EnsurePasswordChanged::class,
            EnsureAfterSalesScope::class,
            HandleInertiaRequests::class,
        ]);

        // Also log API requests; the middleware resolves the user from the
        // sanctum guard when the default web guard isn't populated.
        $middleware->api(append: [
            ApplyPlantTimezone::class,
            SetLocale::class,
            LogRequest::class,
            // Same rule as the web group. Without it the block would apply to
            // the browser and not to the mobile app or an integration, which
            // is the half that matters least.
            EnsurePasswordChanged::class,
            EnsureAfterSalesScope::class,
            // Machine-gateway tokens work on the gateway routes only — applied to
            // the whole group so module route files are covered too (fail closed).
            RejectMachineGatewayToken::class,
            // Read-only tokens may only GET/HEAD/OPTIONS — whole group, same reason.
            RejectWritesWithReadOnlyToken::class,
        ]);

        // `/admin/lines/abc` is a 404, not a PostgreSQL type error (500). Listed
        // in both groups, and sorted right before SubstituteBindings so it runs
        // after authentication (a guest still goes to the login page first).
        $middleware->appendToGroup('web', RejectMalformedModelKeys::class);
        $middleware->appendToGroup('api', RejectMalformedModelKeys::class);
        $middleware->prependToPriorityList(
            SubstituteBindings::class,
            RejectMalformedModelKeys::class,
        );

        // Register Spatie Permission middleware
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'tab.access' => TabAccessMiddleware::class,
            // ERP integration API: key auth + per-endpoint scope check.
            'auth.apikey' => AuthenticateApiKey::class,
            'station.badge' => AuthenticateStationBadge::class,
            'scope' => EnsureApiScope::class,
            // Gate a route on an optional feature module (ModuleRegistry) being on.
            'module' => EnsureModuleEnabled::class,
            // Sanctum token abilities (machine-gateway routes).
            'ability' => CheckForAnyAbility::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([
            BindingException::class,
            ShipmentLoadingException::class,
        ]);
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $request->is('api/*')
            || EnsureMesJsonResponse::appliesTo($request) || $request->expectsJson());
        $exceptions->dontFlash([...UnitQualitySignature::PRIVATE_FIELDS, 'pin', 'code', 'recovery_code', 'badge_code', 'credential',
            'bind_password', 'ca_cert_pem', 'default_password', 'users.*.password', 'users', 'default_pin', 'workers.*.pin', 'workers']);
        // Count faults so we can tell whether a release broke somebody's plant
        // without waiting for them to email us. Only the class, file and line
        // are kept — never the message, which in this system routinely names
        // materials, lots and customers.
        //
        // Returns nothing, on purpose. Laravel reads `false` from a report
        // callback as "dealt with" and skips the default logger, so returning
        // it here kept every unhandled error out of laravel.log.
        $exceptions->report(function (Throwable $e): void {
            TelemetryErrorBuffer::record($e);
        });

        $stationExpired = static fn (Request $request) => response()->json([
            'message' => ExecutionCsrf::STATION_EXPIRED,
            ...(EnsureMesJsonResponse::appliesTo($request) ? ['ok' => false, 'code' => 'CSRF_MISMATCH'] : []),
        ], 419);

        $handleCsrfMismatch = static function (Request $request) use ($stationExpired) {
            if ($request->is('station-terminal/*')) {
                return $stationExpired($request);
            }
            if ($request->is('api/*')) {
                return null;
            }
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => '会话已过期，请刷新页面后重试。'], 419);
            }

            return redirect()->route('login')->withErrors(['session' => '会话已过期，请重新登录。']);
        };

        // Laravel wraps CSRF failures before invoking exception render callbacks.
        $exceptions->render(function (HttpException $e, Request $request) use ($handleCsrfMismatch) {
            if ($e->getStatusCode() === 419 || $e->getPrevious() instanceof TokenMismatchException) {
                return $handleCsrfMismatch($request);
            }
        });

        $exceptions->render(function (TokenMismatchException $e, Request $request) use ($handleCsrfMismatch) {
            return $handleCsrfMismatch($request);
        });

        $exceptions->render(function (UnauthorizedException $e, Request $request) {
            if ($request->is('api/*') || EnsureMesJsonResponse::appliesTo($request) || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return response()->json(['message' => '您没有执行此操作的权限。'], 403);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*') || EnsureMesJsonResponse::appliesTo($request) || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return response()->json(['message' => '请求过于频繁，请稍后再试。'], 429, $e->getHeaders());
            }
        });

        // A body over PHP's post_max_size never reaches validation — PHP drops it
        // and ValidatePostSize throws before any Form Request can say "file too
        // large". Turn that into a flash on the page the user submitted from
        // (JSON clients keep the 413) instead of a bare error screen.
        $exceptions->render(function (PostTooLargeException $e, Request $request) {
            $message = __('The uploaded data is too large (limit :limit).', ['limit' => ini_get('post_max_size') ?: '']);

            if ($request->is('api/*') || EnsureMesJsonResponse::appliesTo($request) || $request->expectsJson()) {
                return response()->json(['message' => $message], 413);
            }

            // ValidatePostSize is global middleware: it throws before the `web`
            // group runs, so no session is attached to this request and nothing
            // later will save a flash. Run the two pieces of the web group the
            // flash depends on ourselves — decrypt the cookies so the user's OWN
            // session is resumed (not a fresh one that would log them out), then
            // StartSession, which saves the flash when its inner callback returns.
            $redirect = fn () => back()->with('error', $message);

            if ($request->hasSession() && $request->session()->isStarted()) {
                return $redirect();
            }

            return app(EncryptCookies::class)->handle(
                $request,
                fn ($request) => app(StartSession::class)->handle($request, $redirect),
            );
        });

        // A DELETE for an admin record that's already gone — soft-deleted in
        // another tab, a stale list, a double submit — should not dump a bare 404.
        // The delete's intent is already satisfied, so bounce back to the list with
        // an informational message instead. Covers every admin CRUD resource in one
        // place. Only when the 404 came from route-model binding failing to resolve
        // the record itself (the framework wraps the original ModelNotFoundException
        // as the previous exception) — so deliberate security-scoping abort(404)s
        // inside controllers (foreign/IDOR paths) keep their 404.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            $fromBinding = $e->getPrevious() instanceof ModelNotFoundException;

            if ($fromBinding && ! config('app.debug') && $request->is('api/*')) {
                return response()->json(['message' => '请求的资源不存在。'], 404);
            }

            if ($fromBinding && $request->isMethod('DELETE') && $request->is('admin/*')) {
                return back()->with('info', __('That item was already removed.'));
            }
        });

        // Render a friendly Inertia "Error" page for error statuses in
        // production, so the app chrome (sidebar) stays put and the user can
        // navigate away instead of landing on a bare error screen. API/JSON
        // clients keep their normal JSON error; local/testing keep the debug
        // page and untouched test responses.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if (app()->environment(['local', 'testing'])) {
                return $response;
            }

            if (EnsureMesJsonResponse::appliesTo($request) || $request->is('api/*')
                || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return $response;
            }

            if (in_array($response->getStatusCode(), [500, 503, 404, 403, 429], true)) {
                // Pin the root view (a routing 404 fires before the Inertia
                // middleware sets it) and (re)share auth/nav so the Error page
                // keeps the user's sidebar. The share touches the session, which
                // exists for in-route errors. A bare routing 404 only needs
                // the installation's language and dictionary.
                Inertia::setRootView('inertia');
                if ($request->hasSession() && $request->session()->isStarted()) {
                    Inertia::share(
                        app(HandleInertiaRequests::class)->share($request)
                    );
                } else {
                    $locale = null;
                    try {
                        $raw = DB::table('system_settings')->where('key', 'language')->value('value');
                        $locale = UiLocale::resolve(json_decode((string) $raw, true) ?? $raw);
                    } catch (Throwable) {
                        // Error pages must also work before installation or during a database outage.
                    }
                    $locale ??= UiLocale::resolve(config('app.locale', 'zh-CN')) ?? 'zh-CN';
                    app()->setLocale($locale);
                    Inertia::share([
                        'locale' => $locale,
                        'translations' => app('translation.loader')->load($locale, '*', '*'),
                    ]);
                }

                return Inertia::render('Error', [
                    'status' => $response->getStatusCode(),
                    'homeUrl' => RedirectMesBrowserEntry::mount($request).'/',
                ])
                    ->toResponse($request)
                    ->setStatusCode($response->getStatusCode());
            }

            return $response;
        });
    })->create();

// Honor LARAVEL_STORAGE_PATH also under `php -S` (artisan serve): its request
// workers expose process env only via getenv() — $_ENV/$_SERVER stay empty —
// so the framework's built-in override never fires there. Env::get() reads
// getenv-backed adapters. Used by desktop/unattended installs to keep all
// runtime state (logs, sessions, the `installed` marker) out of the codebase.
if (($storagePath = Env::get('LARAVEL_STORAGE_PATH')) && is_string($storagePath)) {
    $app->useStoragePath($storagePath);
}

return $app;
