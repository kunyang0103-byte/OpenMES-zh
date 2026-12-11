<?php

namespace Tests\Unit\Architecture;

use App\Models\Concerns\SoftDeletesWithAudit;
use App\Models\Line;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\WorkOrder;
use App\Support\SoftDeleteRegistry;
use App\Sync\CollectionBroadcaster;
use App\Sync\Shape;
use App\Sync\ShapeRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class CodebaseInvariantsTest extends TestCase
{
    use RefreshDatabase;

    private const INLINE_VALIDATION_MAX_FILES = 98;

    private const INLINE_VALIDATION_MAX_OCCURRENCES = 212;

    public function test_zero_env_calls_exist_in_app_directory(): void
    {
        $offenders = [];
        $appDir = app_path();

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($appDir));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $tokens = token_get_all((string) file_get_contents($file->getPathname()));
            $count = count($tokens);

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];
                if (! is_array($token)) {
                    continue;
                }

                $isBareEnv = $token[0] === T_STRING && strtolower($token[1]) === 'env';
                $isQualifiedEnv = $token[0] === T_NAME_FULLY_QUALIFIED && strtolower($token[1]) === '\env';
                if (! $isBareEnv && ! $isQualifiedEnv) {
                    continue;
                }

                if ($isBareEnv) {
                    $prev = $this->previousSignificantToken($tokens, $i);
                    if (is_array($prev) && in_array($prev[0], [
                        T_OBJECT_OPERATOR,
                        T_NULLSAFE_OBJECT_OPERATOR,
                        T_DOUBLE_COLON,
                        T_NS_SEPARATOR,
                        T_FUNCTION,
                        T_CONST,
                    ], true)) {
                        continue;
                    }
                }

                if ($this->nextSignificantToken($tokens, $i) === '(') {
                    $relativePath = ltrim(str_replace(base_path(), '', $file->getPathname()), '/\\');
                    $offenders[] = $relativePath.':'.$token[2];
                }
            }
        }

        $this->assertSame([], $offenders, 'Direct env() calls are forbidden in app/: '.implode(', ', $offenders));
    }

    public function test_all_soft_deletable_models_use_audit_trait_and_match_registry(): void
    {
        $modelsDir = app_path('Models');
        $bareSoftDeleteModels = [];
        $auditedModels = [];

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($modelsDir));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = ltrim(str_replace($modelsDir, '', $file->getPathname()), '/\\');
            $class = 'App\\Models\\'.str_replace(['/', '\\'], '\\', substr($relative, 0, -4));

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Model::class)) {
                continue;
            }

            $traits = class_uses_recursive($class);
            $hasAudit = isset($traits[SoftDeletesWithAudit::class]);
            $hasBare = isset($traits[SoftDeletes::class]);

            if ($hasBare && ! $hasAudit) {
                $bareSoftDeleteModels[] = $class;
            }

            if ($hasAudit) {
                $auditedModels[] = $class;
            }
        }

        $this->assertSame(
            [],
            $bareSoftDeleteModels,
            'Models must use SoftDeletesWithAudit rather than bare SoftDeletes: '.implode(', ', $bareSoftDeleteModels),
        );

        $registeredModels = array_values(SoftDeleteRegistry::MODELS);
        sort($auditedModels);
        sort($registeredModels);

        $this->assertSame(
            [],
            array_values(array_diff($auditedModels, $registeredModels)),
            'Models using SoftDeletesWithAudit missing from SoftDeleteRegistry::MODELS.',
        );
        $this->assertSame(
            [],
            array_values(array_diff($registeredModels, $auditedModels)),
            'SoftDeleteRegistry::MODELS entries missing SoftDeletesWithAudit trait.',
        );

        foreach (SoftDeleteRegistry::MODELS as $tableKey => $modelClass) {
            $this->assertSame(
                $tableKey,
                (new $modelClass)->getTable(),
                "SoftDeleteRegistry key '{$tableKey}' does not match {$modelClass}::getTable().",
            );
        }
    }

    public function test_shape_registry_schemas_broadcaster_parity_and_tenant_scoping(): void
    {
        /** @var ShapeRegistry $registry */
        $registry = app(ShapeRegistry::class);
        $shapes = $registry->shapes();

        $mapMethod = new ReflectionMethod(CollectionBroadcaster::class, 'map');
        $mapMethod->setAccessible(true);
        /** @var array<string, array{0: class-string, 1: callable|null}> $broadcastMap */
        $broadcastMap = $mapMethod->invoke(null);

        $shapeKeys = array_keys($shapes);
        $broadcastKeys = array_keys($broadcastMap);

        $this->assertSame(
            [],
            array_values(array_diff($shapeKeys, $broadcastKeys)),
            'ShapeRegistry shapes missing from CollectionBroadcaster::map().',
        );
        $this->assertSame(
            [],
            array_values(array_diff($broadcastKeys, $shapeKeys)),
            'CollectionBroadcaster::map() entries missing from ShapeRegistry.',
        );

        foreach ($broadcastMap as $name => [$modelClass, $membership]) {
            $this->assertTrue(
                class_exists($modelClass) && is_subclass_of($modelClass, Model::class),
                "CollectionBroadcaster entry '{$name}' references invalid model {$modelClass}.",
            );
            $this->assertTrue(
                $membership === null || is_callable($membership),
                "CollectionBroadcaster entry '{$name}' membership must be null or callable.",
            );
        }

        $this->assertNotEmpty($shapes);

        foreach ($shapes as $name => $definition) {
            $shape = $registry->find($name);
            $this->assertInstanceOf(Shape::class, $shape, "Shape '{$name}' could not be instantiated.");

            $table = $shape->table();
            $columns = $shape->columns();

            $this->assertTrue(
                Schema::hasTable($table),
                "Shape '{$name}' references missing table '{$table}'.",
            );
            $this->assertNotEmpty($columns, "Shape '{$name}' declares no columns.");
            $this->assertTrue(
                Schema::hasColumns($table, $columns),
                sprintf(
                    "Shape '%s' references missing column(s) on '%s': %s",
                    $name,
                    $table,
                    implode(', ', array_diff($columns, Schema::getColumnListing($table))),
                ),
            );

            foreach ([1, null] as $tenantId) {
                $query = DB::table($table);
                $shape->constrainTenant($query, $tenantId);
                $this->assertStringNotContainsString(
                    '1 = 0',
                    $query->toSql(),
                    sprintf("Shape '%s' (table '%s') unexpectedly hit fallback whereRaw('1 = 0') for tenant %s.", $name, $table, var_export($tenantId, true)),
                );
            }
        }
    }

    public function test_zero_dangerously_set_inner_html_in_production_js(): void
    {
        $jsDir = resource_path('js');
        $this->assertDirectoryExists($jsDir);

        $offenders = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($jsDir));

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $filename = $file->getFilename();
            $extension = strtolower($file->getExtension());
            if (! in_array($extension, ['js', 'jsx', 'ts', 'tsx'], true)) {
                continue;
            }

            if (preg_match('/\.test\.[^.]+$/i', $filename) === 1) {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());
            if (str_contains($contents, 'dangerouslySetInnerHTML')) {
                $offenders[] = ltrim(str_replace(base_path(), '', $file->getPathname()), '/\\');
            }
        }

        $this->assertSame([], $offenders, 'Production JS/JSX files must not use dangerouslySetInnerHTML: '.implode(', ', $offenders));
    }

    public function test_inline_controller_validation_ratchet_ceiling(): void
    {
        $controllersDir = app_path('Http/Controllers');
        $this->assertDirectoryExists($controllersDir);

        $filesWithInlineValidation = 0;
        $totalOccurrences = 0;

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($controllersDir));
        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            $matches = preg_match_all('/\$request->validate\s*\(|Validator::make\s*\(|\$this->validate\s*\(/', $source);
            if ($matches > 0) {
                $filesWithInlineValidation++;
                $totalOccurrences += $matches;
            }
        }

        $this->assertLessThanOrEqual(
            self::INLINE_VALIDATION_MAX_FILES,
            $filesWithInlineValidation,
            "Controllers with inline validation exceeded ratchet ceiling ({$filesWithInlineValidation} > ".self::INLINE_VALIDATION_MAX_FILES.'). Extract FormRequest classes instead.',
        );
        $this->assertLessThanOrEqual(
            self::INLINE_VALIDATION_MAX_OCCURRENCES,
            $totalOccurrences,
            "Inline validation occurrences exceeded ratchet ceiling ({$totalOccurrences} > ".self::INLINE_VALIDATION_MAX_OCCURRENCES.'). Extract FormRequest classes instead.',
        );
    }

    public function test_work_order_factory_does_not_leak_orphan_rows(): void
    {
        $unexpanded = WorkOrder::factory()->withoutParents()->make();
        $this->assertNull($unexpanded->process_snapshot);
        $this->assertSame(0, Line::count());
        $this->assertSame(0, ProductType::count());
        $this->assertSame(0, ProcessTemplate::count());

        $overridden = WorkOrder::factory()->make([
            'line_id' => 1,
            'product_type_id' => 1,
            'process_snapshot' => ['steps' => []],
        ]);
        $this->assertSame(['steps' => []], $overridden->process_snapshot);
        $this->assertSame(0, Line::count());
        $this->assertSame(0, ProductType::count());
        $this->assertSame(0, ProcessTemplate::count());

        $productType = ProductType::factory()->create();
        WorkOrder::factory()->create([
            'product_type_id' => $productType->id,
            'process_snapshot' => [],
        ]);
        $this->assertSame(1, ProductType::count());
        $this->assertSame(0, ProcessTemplate::count());

        $orders = WorkOrder::factory()->count(2)->create([
            'product_type_id' => $productType->id,
        ]);
        $this->assertCount(2, $orders);
        $this->assertSame(1, ProductType::count());
        $this->assertSame(1, ProcessTemplate::count());
        $this->assertSame($productType->id, ProcessTemplate::firstOrFail()->product_type_id);
    }

    /**
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private function previousSignificantToken(array $tokens, int $index): array|string|null
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $tokens[$i];
        }

        return null;
    }

    /**
     * @param  array<int, array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array{0: int, 1: string, 2: int}|string|null
     */
    private function nextSignificantToken(array $tokens, int $index): array|string|null
    {
        $count = count($tokens);
        for ($i = $index + 1; $i < $count; $i++) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $tokens[$i];
        }

        return null;
    }
}
