<?php

namespace App\Providers;

use App\Console\Commands\ResetPackagingShiftCommand;
use App\Events\Machine\WorkstationStateChanged;
use App\Events\Resource\ResourceChanged;
use App\Events\WorkOrder\WorkOrderCompleted;
use App\Extension\Contracts\Null\NullScopeProvider;
use App\Extension\Contracts\Null\NullWorkforceProvider;
use App\Extension\Contracts\ScopeProvider;
use App\Extension\Contracts\WorkforceCapacityProvider;
use App\Extension\Contracts\WorkforceProvider;
use App\Extension\FilterRegistry;
use App\Extension\HookRegistry;
use App\Http\Middleware\SetLocale;
use App\Import\ImportRegistry;
use App\Listeners\GenerateWorkOrderStockDocuments;
use App\Listeners\MarkOperatorPanelInactive;
use App\Listeners\RecordStepMachineTime;
use App\Models\ApiKey;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Issue;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderPlacement;
use App\Observers\BatchStepEventObserver;
use App\Observers\BatchWebhookObserver;
use App\Observers\IssueWebhookObserver;
use App\Observers\ScheduledOperationInvalidationObserver;
use App\Observers\ShipmentWebhookObserver;
use App\Observers\StockDocumentWebhookObserver;
use App\Observers\StopTimeOnCancelObserver;
use App\Observers\WorkOrderEventObserver;
use App\Observers\WorkOrderOutputObserver;
use App\Observers\WorkOrderPlacementEventObserver;
use App\Observers\WorkOrderWebhookObserver;
use App\Services\Ad\LdapTransportInterface;
use App\Services\Ad\NativeLdapTransport;
use App\Services\MenuRegistry;
use App\Services\ModuleManager;
use App\Services\Production\OperatorScreens;
use App\Services\Schedule\Finite\AssignedStaffCapacityProvider;
use App\Services\WidgetRegistry;
use App\Support\SoftDeleteRegistry;
use App\Support\TenantContext;
use App\Support\TimezoneRegistry;
use App\Support\UiLocale;
use App\Support\UnitSerialisation;
use App\Sync\CollectionBroadcaster;
use App\Sync\OperatorLineBroadcaster;
use App\Sync\ShiftMonitorBroadcaster;
use App\Validation\SoftDeleteAwarePresenceVerifier;
use Dedoc\Scramble\Scramble;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\RequestReceived;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Scramble::ignoreDefaultRoutes();

        $this->app->bind(LdapTransportInterface::class, NativeLdapTransport::class);

        $this->app->singleton(ModuleManager::class, fn () => new ModuleManager);
        // Request-scoped: reads its settings once per request, so Octane sees a fresh copy each time.
        $this->app->scoped(UnitSerialisation::class);
        // Request-scoped too: its per-bench cache is shared by the shared prop and the controllers.
        $this->app->scoped(OperatorScreens::class);
        $this->app->singleton(MenuRegistry::class, fn () => new MenuRegistry);
        $this->app->singleton(WidgetRegistry::class, fn () => new WidgetRegistry);
        // Singletons, like the two registries above, and for the same Octane
        // reason read the other way round: a module registers its listeners once
        // in its provider's boot(), which under Octane runs once per worker and
        // not once per request. A scoped binding would be flushed into a fresh
        // empty registry on the second request and the module's contributions
        // would silently vanish. Listeners are closures registered at boot, so
        // nothing request-specific accumulates in here.
        $this->app->singleton(HookRegistry::class, fn () => new HookRegistry);
        $this->app->singleton(FilterRegistry::class, fn () => new FilterRegistry);

        // Questions about people — absence, breaks, pay basis — go through a
        // contract so scheduling and costing do not query workforce tables
        // directly. Bound to the implementation that reads them; an installation
        // that records none of this can bind the null one instead, and every
        // caller keeps working because "nothing recorded" and "empty table" give
        // the same answers. bind(), not singleton(): a module rebinding this in
        // its own provider must win, and nothing here holds state.
        $this->app->bind(
            WorkforceProvider::class,
            NullWorkforceProvider::class,
        );
        // Operator and qualified-operator counts for finite-capacity scheduling.
        // Its own contract so existing WorkforceProvider implementations keep
        // loading. Core counts the workers assigned to each line (less absences
        // the WorkforceProvider reports); a line nobody is assigned to stays
        // machine-constrained only. A workforce module may bind its own.
        $this->app->bind(
            WorkforceCapacityProvider::class,
            AssignedStaffCapacityProvider::class,
        );
        // How the installation divides into scopes (plants, …) for the header
        // switcher and live sync. Core has one scope; a module rebinds this.
        // bind(), not singleton(): the module's binding must win and is
        // typically per-request.
        $this->app->bind(
            ScopeProvider::class,
            NullScopeProvider::class,
        );
        // Headless tenant context, reset between request and job lifecycles.
        $this->app->scoped(TenantContext::class, fn () => new TenantContext);
        $this->app->singleton(ImportRegistry::class, fn () => new ImportRegistry);

        // Make SetLocale stateless-safe when attached to the `api` group
        // without modifying the unowned SetLocale middleware directly.
        $this->app->bind(SetLocale::class, function () {
            return new class extends SetLocale
            {
                public function handle(Request $request, \Closure $next): Response
                {
                    if ($request->hasSession()) {
                        return parent::handle($request, $next);
                    }

                    $headerLocale = UiLocale::resolve($request->header('X-Locale'));
                    if ($headerLocale !== null) {
                        app()->setLocale($headerLocale);

                        return $next($request);
                    }

                    // Respect an explicit in-process App::setLocale() call (e.g. tests)
                    // rather than overwriting it with system_settings.language; when the
                    // request still carries the boot/synced locale, refresh from DB.
                    $syncedLocale = app()->bound('locale.boot_synced')
                        ? app('locale.boot_synced')
                        : null;
                    $currentLocale = UiLocale::resolve(app()->getLocale()) ?? app()->getLocale();

                    if ($syncedLocale === null || $currentLocale === $syncedLocale) {
                        $locale = null;
                        try {
                            $raw = DB::table('system_settings')->where('key', 'language')->value('value');
                            if ($raw !== null) {
                                $decoded = json_decode((string) $raw, true);
                                $value = json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
                                $locale = UiLocale::resolve($value);
                            }
                        } catch (\Throwable) {
                            // DB may not be migrated yet.
                        }

                        if ($locale !== null) {
                            config(['app.locale' => $locale]);
                            app()->setLocale($locale);
                            app()->instance('locale.boot_synced', $locale);
                        }
                    }

                    return $next($request);
                }
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Auth::viaRequest('station-badge', fn (Request $request) => $request->attributes->get('stationBadgeUser'));

        // Until the installer has run (no storage/installed flag yet) there is
        // no configured database. The shipped .env defaults to database-backed
        // sessions (correct for the Docker stack, whose entrypoint sets the
        // flag before serving), but on a bare PHP host that makes every
        // request — including the install wizard itself — query a database that
        // does not exist yet, so the wizard can never render (HTTP 500). Force
        // file-based session/cache drivers while uninstalled so the wizard
        // boots without a DB; once installed, the configured drivers and the
        // migrated `sessions` table take over.
        if (! $this->app->runningUnitTests() && ! file_exists(storage_path('installed'))) {
            config([
                'session.driver' => 'file',
                'cache.default' => 'file',
            ]);
        }

        // Plant timezone chosen in the installer. Applied here rather than left to
        // APP_TIMEZONE because docker-compose sets that variable on every service,
        // and a real environment variable overrides the .env file — so on a Docker
        // install the env route cannot be changed without editing compose files.
        // Absent setting = keep whatever APP_TIMEZONE resolved to.
        TimezoneRegistry::apply();

        // A queue worker is long-lived too, so the boot-time apply() above would
        // pin it to the zone that was configured when it started. Re-read before
        // each job; web requests get the same treatment in ApplyPlantTimezone.
        Queue::looping(fn () => TimezoneRegistry::refresh());

        // Reverb sync: register model → collection broadcast listeners.
        CollectionBroadcaster::boot();

        // Reverb push for the live shift monitor: machine state, counters and
        // stops nudge their workstation's channel so the page re-fetches.
        ShiftMonitorBroadcaster::boot();
        OperatorLineBroadcaster::boot();

        // unique:/exists: validation ignores soft-deleted rows on tables in
        // SoftDeleteRegistry (one hook instead of per-rule whereNull clauses).
        $this->app['validator']->setPresenceVerifier(
            new SoftDeleteAwarePresenceVerifier($this->app['db']),
        );

        // ERP integration API rate limits, keyed per API key (falling back to
        // client IP before a key is resolved). Import is heavier and DB-mutating
        // so it is throttled tighter than the read/export endpoints.
        RateLimiter::for('erp-import', function ($request) {
            $key = $request->attributes->get('api_key');
            $id = $key?->id ?? $request->ip();

            return Limit::perMinute(30)->by('erp-import:'.$id);
        });
        RateLimiter::for('erp-read', function ($request) {
            $key = $request->attributes->get('api_key');
            $id = $key?->id ?? $request->ip();

            return Limit::perMinute(120)->by('erp-read:'.$id);
        });

        RateLimiter::for('station-badge-ingress', fn (Request $request) => Limit::perMinute(180)->by($request->ip()));
        RateLimiter::for('mes-auth-flood', fn (Request $request) => Limit::perMinute(120)->by('mes-auth-flood:'.$request->ip()));

        // Scramble API docs — only logged-in users can view /docs/api and /docs/api.json.
        Gate::define('viewApiDocs', fn ($user) => $user !== null);

        // Admins always pass tab:* access checks — a safety net so they can
        // never lock themselves out of the admin panel via the access matrix,
        // even if a new tab's permission hasn't been granted yet.
        Gate::before(function ($user, string $ability) {
            if (str_starts_with($ability, 'tab:') && $user->hasRole('Admin')) {
                return true;
            }

            return null;
        });

        // Octane keeps the Spatie PermissionRegistrar singleton (and its
        // in-memory permission collection) alive across requests in a worker, so
        // a runtime permission change — e.g. the Settings → Access matrix — isn't
        // seen by other workers until they recycle, causing inconsistent 403s.
        // Drop the singleton at the start of each Octane request so it reloads
        // from the shared cache (no cache thrashing, just a per-request re-read).
        if (class_exists(RequestReceived::class)) {
            Event::listen(RequestReceived::class, function ($event) {
                $event->sandbox->forgetInstance(PermissionRegistrar::class);
            });
        }

        // Logging out of the operator panel marks its roster row inactive.
        Event::listen(
            Logout::class,
            MarkOperatorPanelInactive::class,
        );

        // Warehousing (#212): a concluded work order owes the warehouse a
        // material release and a product receipt. The listener creates them as
        // drafts and no-ops when the module is off or no warehouse exists.
        Event::listen(
            WorkOrderCompleted::class,
            GenerateWorkOrderStockDocuments::class,
        );

        // Operator and machine time (#400): a workstation's RUNNING state
        // records machine time on the step in progress there.
        Event::listen(
            WorkstationStateChanged::class,
            RecordStepMachineTime::class,
        );
        // Calling off a batch or an order ends the time still running on it,
        // whichever screen, API call or machine message did it.
        Batch::observe(StopTimeOnCancelObserver::class);
        WorkOrder::observe(StopTimeOnCancelObserver::class);

        // Outgoing webhooks (#20): observe the source models so a status change /
        // creation fans out to subscribed endpoints. The dispatcher is
        // best-effort and never breaks the underlying write.
        WorkOrder::observe(WorkOrderWebhookObserver::class);
        Issue::observe(IssueWebhookObserver::class);
        Batch::observe(BatchWebhookObserver::class);
        StockDocument::observe(StockDocumentWebhookObserver::class);
        Shipment::observe(ShipmentWebhookObserver::class);

        // Module hook system: dispatch the domain events modules listen to.
        // Typed lifecycle events (previously defined but never fired) — these make
        // WorkOrderCreated/Updated/Completed and StepStarted/Completed real on every
        // save path; BatchCreated is fired via Batch::$dispatchesEvents.
        WorkOrder::observe(WorkOrderEventObserver::class);
        // A hand-moved order's committed operation plan no longer describes it.
        WorkOrder::observe(ScheduledOperationInvalidationObserver::class);
        // Time-stamped ledger of produced_qty changes — the source of output per hour.
        WorkOrder::observe(WorkOrderOutputObserver::class);
        BatchStep::observe(BatchStepEventObserver::class);
        // Extra segments live in their own table, so a segment-only planner edit
        // changes no work_orders column — watch them for the schedule hook too.
        WorkOrderPlacement::observe(WorkOrderPlacementEventObserver::class);

        // Generic CRUD hook: one wildcard Eloquent listener re-dispatches
        // ResourceChanged for every curated resource (SoftDeleteRegistry::MODELS)
        // so a module can hook any create/update/delete without per-model wiring.
        // Sensitive models are excluded — ResourceChanged carries the full model
        // to third-party listeners, so we never hand out User (password hash) or
        // ApiKey (secret hash) rows.
        //
        // Resolved lazily rather than here: modules are loaded further down this
        // same boot(), so a list built now would miss anything a module adds to
        // the registry. By the time an Eloquent event fires every provider has
        // booted. Memoised in the closure because this runs on every write.
        $hookedModels = function (): array {
            static $models = null;

            return $models ??= array_diff_key(
                array_flip(array_values(SoftDeleteRegistry::all())),
                array_flip([User::class, ApiKey::class]),
            );
        };
        foreach (['created', 'updated', 'deleted'] as $verb) {
            Event::listen("eloquent.{$verb}: *", function (string $eventName, array $data) use ($hookedModels, $verb) {
                $model = $data[0] ?? null;
                $hooked = $hookedModels();
                if ($model instanceof Model && isset($hooked[$model::class])) {
                    // Once committed, like webhooks and live broadcasts: a write
                    // that is rolled back (a refused save, a failed transaction)
                    // must not reach a module that may already have told an
                    // outside system about it. Outside a transaction it runs at once.
                    // A copy taken now, not the live model: a later save in the same
                    // transaction would otherwise show the listener its changes and
                    // originals instead of this write's (getOriginal, wasChanged).
                    $model = clone $model;
                    DB::afterCommit(function () use ($model, $verb) {
                        // A throwing module listener must never break the core write
                        // that triggered it (mirrors the best-effort webhook observers).
                        try {
                            event(new ResourceChanged($model, $verb));
                        } catch (\Throwable $e) {
                            Log::warning('ResourceChanged hook failed', ['error' => $e->getMessage()]);
                        }
                    });
                }
            });
        }

        $escapeLike = static fn (string $term): string => '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        Builder::macro('whereContains', function (string $column, mixed $term, string $boolean = 'and') use ($escapeLike) {
            /** @var Builder $this */
            $driver = $this->getConnection()->getDriverName();
            $wrapped = $this->getGrammar()->wrap($column);
            $pattern = $escapeLike((string) $term);

            if ($driver === 'pgsql') {
                return $this->whereRaw("{$wrapped} ILIKE ? ESCAPE '!'", [$pattern], $boolean);
            }

            return $this->whereRaw("LOWER({$wrapped}) LIKE ? ESCAPE '!'", [mb_strtolower($pattern, 'UTF-8')], $boolean);
        });

        Builder::macro('orWhereContains', function (string $column, mixed $term) {
            /** @var Builder $this */
            return $this->whereContains($column, $term, 'or');
        });

        Builder::macro('whereJsonTextContains', function (string $column, mixed $term, string $boolean = 'and') use ($escapeLike) {
            /** @var Builder $this */
            $driver = $this->getConnection()->getDriverName();
            $wrapped = $this->getGrammar()->wrap($column);
            $rawTerm = (string) $term;
            $pattern = $escapeLike($rawTerm);

            $jsonEncoded = json_encode($rawTerm);
            $escapedUnicode = is_string($jsonEncoded) ? substr($jsonEncoded, 1, -1) : $rawTerm;
            $hasEscapedUnicode = $escapedUnicode !== $rawTerm;

            if ($driver === 'pgsql') {
                if ($hasEscapedUnicode) {
                    $unicodePattern = $escapeLike($escapedUnicode);

                    return $this->where(function (Builder $query) use ($wrapped, $pattern, $unicodePattern) {
                        $query->whereRaw("CAST({$wrapped} AS TEXT) ILIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereRaw("CAST({$wrapped} AS TEXT) ILIKE ? ESCAPE '!'", [$unicodePattern]);
                    }, null, null, $boolean);
                }

                return $this->whereRaw("CAST({$wrapped} AS TEXT) ILIKE ? ESCAPE '!'", [$pattern], $boolean);
            }

            $castType = in_array($driver, ['mysql', 'mariadb'], true) ? 'CHAR' : 'TEXT';
            $lowerPattern = mb_strtolower($pattern, 'UTF-8');

            if ($hasEscapedUnicode) {
                $unicodePattern = mb_strtolower($escapeLike($escapedUnicode), 'UTF-8');

                return $this->where(function (Builder $query) use ($wrapped, $castType, $lowerPattern, $unicodePattern) {
                    $query->whereRaw("LOWER(CAST({$wrapped} AS {$castType})) LIKE ? ESCAPE '!'", [$lowerPattern])
                        ->orWhereRaw("LOWER(CAST({$wrapped} AS {$castType})) LIKE ? ESCAPE '!'", [$unicodePattern]);
                }, null, null, $boolean);
            }

            return $this->whereRaw("LOWER(CAST({$wrapped} AS {$castType})) LIKE ? ESCAPE '!'", [$lowerPattern], $boolean);
        });

        Builder::macro('orWhereJsonTextContains', function (string $column, mixed $term) {
            /** @var Builder $this */
            return $this->whereJsonTextContains($column, $term, 'or');
        });

        // Live-edit (dev/staging only): under Octane the Vite manifest is cached
        // in a static property in worker memory, so a `vite build --watch` rebuild
        // wouldn't appear until workers recycle. When OCTANE_LIVE_RELOAD is set
        // (the dev overlay), clear that static cache before each Octane request so
        // rebuilt .jsx assets show on a plain refresh. No effect in production.
        if (config('app.octane_live_reload') && class_exists(RequestReceived::class)) {
            Event::listen(RequestReceived::class, function () {
                $manifests = new \ReflectionProperty(Vite::class, 'manifests');
                $manifests->setAccessible(true);
                $manifests->setValue(null, []);
            });
        }

        // Module extension registries are bridged to the React/Inertia frontend,
        // not consumed from Blade (the Blade layouts were deleted in the React
        // migration): MenuRegistry → the `moduleNav` prop (HandleInertiaRequests)
        // drives the sidebar; WidgetRegistry → the `moduleWidgets` prop
        // (DashboardController) drives the dashboard cards. The MenuRegistry share
        // stays for any remaining standalone Blade (module pages, PDFs).
        View::share('menuRegistry', $this->app->make(MenuRegistry::class));

        if ($locale = UiLocale::resolve(config('app.locale'))) {
            App::setLocale($locale);
        }
        if ($locale = UiLocale::resolve(config('app.fallback_locale'))) {
            App::setFallbackLocale($locale);
        }

        $this->app->instance('locale.configured', UiLocale::resolve(config('app.locale')) ?? (string) config('app.locale'));

        // Set application locale from system_settings. Also override
        // config('app.locale') so that under Octane, where FlushLocaleState
        // resets the locale to the config default on every request, the
        // system-wide language still applies (SetLocale then layers any
        // per-session override on top).
        try {
            $row = DB::table('system_settings')->where('key', 'language')->first();
            $locale = null;
            if ($row && $row->value !== null) {
                $decoded = json_decode((string) $row->value, true);
                $value = json_last_error() === JSON_ERROR_NONE ? $decoded : $row->value;
                $locale = UiLocale::resolve($value);
            }
            if ($locale !== null) {
                config(['app.locale' => $locale]);
                App::setLocale($locale);
            }
        } catch (\Throwable) {
            // DB not available during install
        }

        $this->app->instance('locale.boot_synced', UiLocale::resolve(App::getLocale()) ?? App::getLocale());

        // Share locale variables per-request via View::composer so Octane
        // workers never freeze boot-time locale state across requests.
        View::composer('*', function (\Illuminate\View\View $view) {
            $locales = config('app.available_locales', []);
            $current = App::getLocale();
            $view->with('availableLocales', $locales);
            $view->with('currentLocale', $current);
            $view->with('currentLocaleName', $locales[$current] ?? ($locales[config('app.fallback_locale')] ?? '简体中文'));
        });

        // (Packaging menu items were registered into MenuRegistry to feed the
        // deleted Blade sidebar; the React sidebar nav is defined in
        // resources/js/layouts/adminNav.js, so that registration was removed.)

        // Register Packaging console commands
        if ($this->app->runningInConsole()) {
            $this->commands([ResetPackagingShiftCommand::class]);
        }

        // Load enabled modules — wrapped in try/catch so a bad module
        // never prevents the application from booting.
        try {
            /** @var ModuleManager $manager */
            $manager = $this->app->make(ModuleManager::class);
            $manager->loadEnabled($this->app);
        } catch (\Throwable) {
            // Silent — database may not be available during fresh install
        }
    }
}
