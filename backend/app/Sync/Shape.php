<?php

namespace App\Sync;

use App\Models\User;
use App\Support\ModuleRegistry;
use App\Support\SoftDeleteRegistry;
use App\Support\TabRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A named, server-defined synced collection.
 *
 * Clients never pick the table, columns, or WHERE clause — they pick a
 * *collection name* and the server resolves it to this definition with
 * auth/tenancy already baked in. The scope set here is the whole scope: the
 * snapshot endpoint (CollectionController) and the delta broadcast
 * (CollectionChanged) both build their query from it, and neither accepts a
 * client-supplied filter.
 *
 * Who may read it is part of the definition too: allows() gates both the
 * snapshot and the live channel (routes/channels.php), so the two can't drift.
 */
abstract class Shape
{
    private const GLOBAL_TABLES = [
        'companies', 'cost_sources', 'customers', 'line_statuses', 'priority_rules',
        'scrap_reasons', 'view_templates',
    ];

    // In order of ownership. Fall back only when a higher-priority FK is null.
    private const PARENTS = [
        'issues' => [
            'work_order_id' => 'work_orders',
            'production_downtime_id' => 'production_downtimes',
            'batch_step_id' => 'batch_steps',
            'material_id' => 'materials',
            'reported_by_id' => 'users',
            'issue_type_id' => 'issue_types',
        ],
        'issue_actions' => ['issue_id' => 'issues'],
        'batches' => ['work_order_id' => 'work_orders'],
        'batch_steps' => ['batch_id' => 'batches'],
        'product_revisions' => ['product_type_id' => 'product_types'],
        'subassemblies' => ['product_type_id' => 'product_types'],
        'shifts' => ['line_id' => 'lines'],
        'tools' => ['workstation_type_id' => 'workstation_types'],
        'workstation_devices' => ['line_id' => 'lines', 'workstation_id' => 'workstations', 'user_id' => 'users'],
        'quality_control_triggers' => [
            'line_id' => 'lines',
            'workstation_id' => 'workstations',
            'product_type_id' => 'product_types',
            'quality_check_template_id' => 'quality_check_templates',
        ],
        'quality_control_tasks' => [
            'work_order_id' => 'work_orders',
            'batch_id' => 'batches',
            'line_id' => 'lines',
            'workstation_id' => 'workstations',
            'quality_control_trigger_id' => 'quality_control_triggers',
        ],
        'maintenance_events' => [
            'line_id' => 'lines',
            'workstation_id' => 'workstations',
            'schedule_id' => 'maintenance_schedules',
            'assigned_to_id' => 'users',
            'tool_id' => 'tools',
        ],
        'maintenance_schedules' => [
            'line_id' => 'lines',
            'workstation_id' => 'workstations',
            'created_by_id' => 'users',
            'assigned_to_id' => 'users',
            'tool_id' => 'tools',
        ],
        'webhook_deliveries' => ['webhook_id' => 'webhooks'],
    ];

    /** Database table to sync from. */
    abstract public function table(): string;

    /** Whitelisted columns to expose. Never include password hashes, tokens, PII. */
    abstract public function columns(): array;

    /**
     * Server-controlled WHERE clause. Receives the authenticated user so the
     * shape can scope to their tenant, line assignments, etc.
     *
     * Return null for unfiltered (use sparingly — only for truly public data).
     */
    abstract public function where(User $user): ?string;

    final public function hasTenant(): bool
    {
        static $columns = [];
        $table = $this->table();

        return $columns[$table] ??= Schema::hasColumn($table, 'tenant_id');
    }

    public function tenantChannel(User $user): string
    {
        if (isset(self::PARENTS[$this->table()])) {
            return (string) ($user->tenant_id ?? 0);
        }

        return $this->hasTenant() && $user->tenant_id !== null ? (string) $user->tenant_id : 'g';
    }

    final public function constrainTenant(Builder $query, ?int $tenantId): void
    {
        $table = $this->table();
        if (in_array($table, self::GLOBAL_TABLES, true) || $table === 'workstation_types') {
            return;
        }

        if ($this->hasTenant()) {
            $query->where($table.'.tenant_id', $tenantId);

            return;
        }

        if (isset(self::PARENTS[$table])) {
            self::constrainParentTenant($query, $table, $tenantId, includeSharedTools: $table === 'tools');
        } else {
            $query->whereRaw('1 = 0');
        }
    }

    private static function constrainParentTenant(Builder $query, string $table, ?int $tenantId, bool $includeSharedTools = false): void
    {
        $parents = self::PARENTS[$table] ?? null;
        if ($parents === null) {
            $query->where($table.'.'.self::tenantColumn($table), $tenantId);

            return;
        }

        $query->where(function (Builder $owned) use ($table, $parents, $tenantId, $includeSharedTools) {
            $empty = [];
            foreach ($parents as $key => $parent) {
                $lookup = self::parentQuery($parent)->select($parent.'.id')->whereColumn($parent.'.id', $table.'.'.$key);
                if ($includeSharedTools) {
                    $lookup->where(fn (Builder $types) => $types->whereNull('workstation_types.tenant_key')
                        ->orWhere('workstation_types.tenant_key', $tenantId ?? 0));
                } else {
                    self::constrainParentTenant($lookup, $parent, $tenantId);
                }
                $owned->orWhere(fn (Builder $option) => $option->whereNull($empty)->whereExists($lookup));
                $empty[] = $table.'.'.$key;
            }

            // Shifts with no line apply to all lines. Other unassigned rows
            // belong to the standalone installation.
            if ($tenantId === null || $table === 'shifts') {
                $owned->orWhere(fn (Builder $option) => $option->whereNull($empty));
            }
        });
    }

    /** @return list<string> */
    final public function rowChannels(array $row, bool $deleting): array
    {
        $table = $this->table();
        if ($table === 'line_statuses' && ($row['line_id'] ?? null) !== null) {
            return [];
        }

        if (in_array($table, self::GLOBAL_TABLES, true)) {
            return ['g'];
        }

        if ($table === 'shifts' && ($row['line_id'] ?? null) === null) {
            return ['g', ...self::tenantChannels()];
        }

        if ($table === 'tools' && ($row['workstation_type_id'] ?? null) !== null) {
            $type = self::parentQuery('workstation_types', $deleting)->find($row['workstation_type_id']);
            if ($type === null) {
                return [];
            }

            return $type->tenant_key === null ? self::tenantChannels() : [(string) $type->tenant_key];
        }

        if ($table === 'workstation_types' || $this->hasTenant() || isset(self::PARENTS[$table])) {
            $standalone = isset(self::PARENTS[$table]) ? '0' : 'g';
            $channel = self::resolveRowChannel($table, $row, $standalone, $deleting);

            return $channel === null ? [] : [$channel];
        }

        return [];
    }

    /** @return list<string> */
    private static function tenantChannels(): array
    {
        return ['0', ...DB::table('tenants')->pluck('id')->map(fn ($id) => (string) $id)->all()];
    }

    private static function resolveRowChannel(string $table, array $row, string $standalone, bool $deleting): ?string
    {
        if (! isset(self::PARENTS[$table])) {
            return (string) ($row[self::tenantColumn($table)] ?? $standalone);
        }

        foreach (self::PARENTS[$table] as $key => $parent) {
            if (($row[$key] ?? null) !== null) {
                $owner = self::parentQuery($parent, $deleting)->where($parent.'.id', $row[$key])->first();

                return $owner === null ? null : self::resolveRowChannel($parent, (array) $owner, $standalone, $deleting);
            }
        }

        return $standalone;
    }

    private static function tenantColumn(string $table): string
    {
        return $table === 'workstation_types' ? 'tenant_key' : 'tenant_id';
    }

    private static function parentQuery(string $table, bool $includeDeleted = false): Builder
    {
        $query = DB::table($table);
        if (! $includeDeleted && SoftDeleteRegistry::isSoftDeletable($table)) {
            $query->whereNull($table.'.deleted_at');
        }

        return $query;
    }

    /**
     * Admin-panel tabs (TabRegistry keys) whose pages read this collection. A
     * user granted any of them in the access matrix may read it — the same
     * permission that lets them open the page.
     *
     * @return list<string>
     */
    public function tabs(): array
    {
        return [];
    }

    /**
     * Roles that may read this collection outright, for screens gated by role
     * rather than by an admin tab (e.g. a shop-floor terminal).
     *
     * @return list<string>
     */
    public function roles(): array
    {
        return [];
    }

    /**
     * Whether the user may read this collection. Admin and Supervisor read
     * every collection; anyone else needs one of the collection's roles or
     * tabs. A collection that declares neither stays Admin/Supervisor only.
     */
    final public function allows(User $user): bool
    {
        if ($user->hasAnyRole(['Admin', 'Supervisor'])) {
            return true;
        }

        if ($this->roles() !== [] && $user->hasAnyRole($this->roles())) {
            return true;
        }

        foreach ($this->tabs() as $tab) {
            if (ModuleRegistry::isTabEnabled($tab) && $user->can(TabRegistry::permission($tab))) {
                return true;
            }
        }

        return false;
    }
}
