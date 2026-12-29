<?php

namespace Tests\Feature\Api;

use App\Jobs\ProcessCsvImport;
use App\Models\CsvImport;
use App\Models\Line;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\CsvImport\CsvParserService;
use App\Services\CsvImport\WorkOrderImportService;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CsvImportTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Line $line;

    protected ProductType $productType;

    protected ProcessTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->user = User::factory()->admin()->create();

        $this->line = Line::factory()->create(['code' => 'LINE-A']);

        $this->productType = ProductType::factory()->create(['code' => 'PROD-001']);

        $this->template = ProcessTemplate::factory()->create([
            'product_type_id' => $this->productType->id,
            'is_active' => true,
        ]);

        TemplateStep::factory()->create([
            'process_template_id' => $this->template->id,
            'step_number' => 1,
            'name' => 'Cut',
        ]);

        TemplateStep::factory()->create([
            'process_template_id' => $this->template->id,
            'step_number' => 2,
            'name' => 'Assemble',
        ]);
    }

    public function test_job_claims_once_scopes_the_import_and_clears_the_context(): void
    {
        $tenant = Tenant::factory()->create();
        $line = Line::factory()->create(['tenant_id' => $tenant->id]);
        $run = CsvImport::factory()->create(['tenant_id' => $tenant->id]);
        $parser = $this->mock(CsvParserService::class);
        $importer = $this->mock(WorkOrderImportService::class);
        $parser->shouldReceive('parseWithMapping')->once()->andReturnUsing(function () use ($run, $line) {
            $this->assertSame(CsvImport::STATUS_PROCESSING, $run->fresh()->status);
            $this->assertSame([$line->id], Line::pluck('id')->all());

            return [];
        });
        $parser->shouldReceive('cleanupTemporary')->once();
        $importer->shouldReceive('import')->once()->andReturn([
            'successful' => 0, 'skipped' => 0, 'failed' => 0, 'error_log' => [],
        ]);
        $job = new ProcessCsvImport($run->id, 'sample.csv', ['columns' => [], 'import_strategy' => 'skip_existing']);
        $job->handle($parser, $importer);
        $job->handle($parser, $importer);
        $this->assertFalse(app(TenantContext::class)->isEstablished());
        $this->assertSame(CsvImport::STATUS_COMPLETED, $run->fresh()->status);
        $this->assertGreaterThan(1800, config('queue.connections.database.retry_after'));
    }

    public function test_failed_job_never_stores_exception_details_or_leaks_context(): void
    {
        $run = CsvImport::factory()->create(['tenant_id' => Tenant::factory()]);
        $parser = $this->mock(CsvParserService::class);
        $parser->shouldReceive('parseWithMapping')->once()->andThrow(new \RuntimeException('parser-internal-detail'));
        $parser->shouldReceive('cleanupTemporary')->once();
        $importer = $this->mock(WorkOrderImportService::class);
        $importer->shouldNotReceive('import');
        $job = new ProcessCsvImport($run->id, 'fixture.csv', ['columns' => []]);
        try {
            $job->handle($parser, $importer);
            $this->fail('Expected the parser exception to reach the queue.');
        } catch (\RuntimeException $e) {
            $this->assertSame('parser-internal-detail', $e->getMessage());
        }
        $job->handle($parser, $importer);
        $this->assertFalse(app(TenantContext::class)->isEstablished());
        $this->assertSame(CsvImport::STATUS_FAILED, $run->refresh()->status);
        $this->assertArrayNotHasKey('trace', $run->error_log[0]);
        $this->assertStringNotContainsString('parser-internal-detail', json_encode($run->error_log));
    }

    public function test_it_can_upload_csv_file()
    {
        $csv = "Order Number,Line,Product,Quantity\nWO-001,LINE-A,PROD-001,100";
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csv);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/upload', ['file' => $file]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'upload_id',
                    'filename',
                    'headers',
                    'preview',
                    'total_rows',
                ],
            ]);

        $this->assertCount(4, $response->json('data.headers'));
        $this->assertEquals('orders.csv', $response->json('data.filename'));
        $this->assertEquals(1, $response->json('data.total_rows'));
    }

    public function test_it_validates_csv_file_format()
    {
        $file = UploadedFile::fake()->create('document.pdf', 100);

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/upload', ['file' => $file]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_it_can_execute_import_with_update_or_create_strategy()
    {
        Queue::fake();

        // Create CSV
        $csv = "Order Number,Line,Product,Quantity\nWO-001,LINE-A,PROD-001,100";
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csv);

        // Upload
        $uploadResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/upload', ['file' => $file]);

        $uploadId = $uploadResponse->json('data.upload_id');

        // Execute import
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/execute', [
                'upload_id' => $uploadId,
                'mapping' => [
                    'import_strategy' => 'update_or_create',
                    'columns' => [
                        'order_no' => ['csv_column' => 'Order Number'],
                        'line_code' => ['csv_column' => 'Line'],
                        'product_type_code' => ['csv_column' => 'Product'],
                        'planned_qty' => ['csv_column' => 'Quantity'],
                    ],
                ],
            ]);

        $response->assertStatus(202)
            ->assertJsonStructure([
                'data' => [
                    'import_id',
                    'status',
                    'total_rows',
                ],
            ]);

        $this->assertDatabaseHas('csv_imports', [
            'id' => $response->json('data.import_id'),
            'status' => 'PENDING',
        ]);

        $this->postJson('/api/v1/csv-imports/execute', [
            'upload_id' => $uploadId,
            'mapping' => [
                'import_strategy' => 'update_or_create',
                'columns' => [
                    'order_no' => ['csv_column' => 'Order Number'],
                    'line_code' => ['csv_column' => 'Line'],
                    'product_type_code' => ['csv_column' => 'Product'],
                    'planned_qty' => ['csv_column' => 'Quantity'],
                ],
            ],
        ])->assertConflict();
        Queue::assertPushed(ProcessCsvImport::class, 1);
    }

    public function test_it_validates_required_column_mapping()
    {
        $csv = "Order Number,Line,Product,Quantity\nWO-001,LINE-A,PROD-001,100";
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csv);

        $uploadResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/upload', ['file' => $file]);

        $uploadId = $uploadResponse->json('data.upload_id');

        // Missing required field 'order_no'
        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/execute', [
                'upload_id' => $uploadId,
                'mapping' => [
                    'import_strategy' => 'update_or_create',
                    'columns' => [
                        'line_code' => ['csv_column' => 'Line'],
                        'product_type_code' => ['csv_column' => 'Product'],
                        'planned_qty' => ['csv_column' => 'Quantity'],
                    ],
                ],
            ]);

        $response->assertStatus(422);
    }

    public function test_it_can_save_mapping_template()
    {
        $csv = "Order Number,Line,Product,Quantity\nWO-001,LINE-A,PROD-001,100";
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csv);

        $uploadResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/upload', ['file' => $file]);

        $uploadId = $uploadResponse->json('data.upload_id');

        Queue::fake();

        $response = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/execute', [
                'upload_id' => $uploadId,
                'mapping' => [
                    'import_strategy' => 'update_or_create',
                    'columns' => [
                        'order_no' => ['csv_column' => 'Order Number'],
                        'line_code' => ['csv_column' => 'Line'],
                        'product_type_code' => ['csv_column' => 'Product'],
                        'planned_qty' => ['csv_column' => 'Quantity'],
                    ],
                ],
                'save_mapping_template' => true,
                'mapping_template_name' => 'Standard Import',
            ]);

        $response->assertStatus(202);

        $this->assertDatabaseHas('csv_import_mappings', [
            'name' => 'Standard Import',
            'user_id' => $this->user->id,
        ]);
    }

    public function test_import_with_update_or_create_updates_existing_work_order()
    {
        // Create existing work order
        $existing = WorkOrder::factory()->create([
            'order_no' => 'WO-001',
            'line_id' => $this->line->id,
            'product_type_id' => $this->productType->id,
            'planned_qty' => 100,
            'status' => 'PENDING',
        ]);

        // Import CSV with updated quantity
        $csv = "Order Number,Line,Product,Quantity\nWO-001,LINE-A,PROD-001,200";
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csv);

        $uploadResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/upload', ['file' => $file]);

        $uploadId = $uploadResponse->json('data.upload_id');

        // Fake the queue so the job is NOT dispatched automatically
        Queue::fake();

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/execute', [
                'upload_id' => $uploadId,
                'mapping' => [
                    'import_strategy' => 'update_or_create',
                    'columns' => [
                        'order_no' => ['csv_column' => 'Order Number'],
                        'line_code' => ['csv_column' => 'Line'],
                        'product_type_code' => ['csv_column' => 'Product'],
                        'planned_qty' => ['csv_column' => 'Quantity'],
                    ],
                ],
            ]);

        // Process the job synchronously for testing
        $import = CsvImport::latest()->first();
        $uploadData = cache()->get("csv_upload_{$uploadId}");

        $job = new ProcessCsvImport(
            $import->id,
            $uploadData['file_path'],
            [
                'import_strategy' => 'update_or_create',
                'columns' => [
                    'order_no' => ['csv_column' => 'Order Number'],
                    'line_code' => ['csv_column' => 'Line'],
                    'product_type_code' => ['csv_column' => 'Product'],
                    'planned_qty' => ['csv_column' => 'Quantity'],
                ],
            ]
        );

        $job->handle(
            app(CsvParserService::class),
            app(WorkOrderImportService::class)
        );

        // Check that work order was updated, not duplicated
        $this->assertEquals(1, WorkOrder::where('order_no', 'WO-001')->count());

        $updated = WorkOrder::where('order_no', 'WO-001')->first();
        $this->assertEquals(200, $updated->planned_qty);
        $this->assertEquals($existing->id, $updated->id);

        // The run's own counters: importRow() has always reported whether a row
        // was created or updated, but the loop discarded it, so a re-import of
        // existing orders showed up in the history as N creations.
        $run = $import->fresh();
        $this->assertSame(0, $run->created_rows, 'nothing was created');
        $this->assertSame(1, $run->updated_rows, 'the existing order was updated');
    }

    public function test_import_with_skip_existing_does_not_update()
    {
        // Create existing work order
        WorkOrder::factory()->create([
            'order_no' => 'WO-001',
            'line_id' => $this->line->id,
            'product_type_id' => $this->productType->id,
            'planned_qty' => 100,
        ]);

        $csv = "Order Number,Line,Product,Quantity\nWO-001,LINE-A,PROD-001,200";
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csv);

        $uploadResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/upload', ['file' => $file]);

        $uploadId = $uploadResponse->json('data.upload_id');

        // Fake the queue so the job is NOT dispatched automatically
        Queue::fake();

        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/execute', [
                'upload_id' => $uploadId,
                'mapping' => [
                    'import_strategy' => 'skip_existing',
                    'columns' => [
                        'order_no' => ['csv_column' => 'Order Number'],
                        'line_code' => ['csv_column' => 'Line'],
                        'product_type_code' => ['csv_column' => 'Product'],
                        'planned_qty' => ['csv_column' => 'Quantity'],
                    ],
                ],
            ]);

        $import = CsvImport::latest()->first();
        $uploadData = cache()->get("csv_upload_{$uploadId}");

        $job = new ProcessCsvImport(
            $import->id,
            $uploadData['file_path'],
            [
                'import_strategy' => 'skip_existing',
                'columns' => [
                    'order_no' => ['csv_column' => 'Order Number'],
                    'line_code' => ['csv_column' => 'Line'],
                    'product_type_code' => ['csv_column' => 'Product'],
                    'planned_qty' => ['csv_column' => 'Quantity'],
                ],
            ]
        );

        $job->handle(
            app(CsvParserService::class),
            app(WorkOrderImportService::class)
        );

        // Check that work order was NOT updated
        $workOrder = WorkOrder::where('order_no', 'WO-001')->first();
        $this->assertEquals(100, $workOrder->planned_qty);
    }

    public function test_target_line_id_overrides_per_row_line_code()
    {
        // The CSV references a line code that does not exist; the import would
        // normally fail. With target_line_id set, every row is assigned to that
        // line instead (mirrors the web "Assign all rows to line" override).
        $targetLine = Line::factory()->create(['code' => 'OVERRIDE-LINE']);

        // No "Line" column at all — line_code can't be mapped, but the target
        // override supplies the line, so validation must still pass.
        $csv = "Order Number,Product,Quantity\nWO-OVR,PROD-001,50";
        $file = UploadedFile::fake()->createWithContent('orders.csv', $csv);

        $uploadResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/upload', ['file' => $file]);
        $uploadId = $uploadResponse->json('data.upload_id');
        $uploadData = cache()->get("csv_upload_{$uploadId}");

        $mapping = [
            'import_strategy' => 'update_or_create',
            'target_line_id' => $targetLine->id,
            'columns' => [
                'order_no' => ['csv_column' => 'Order Number'],
                'product_type_code' => ['csv_column' => 'Product'],
                'planned_qty' => ['csv_column' => 'Quantity'],
            ],
        ];

        // The execute endpoint must accept target_line_id (422 otherwise).
        Queue::fake();
        $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/csv-imports/execute', ['upload_id' => $uploadId, 'mapping' => $mapping])
            ->assertStatus(202);

        $import = CsvImport::latest()->first();
        (new ProcessCsvImport($import->id, $uploadData['file_path'], $mapping))->handle(
            app(CsvParserService::class),
            app(WorkOrderImportService::class)
        );

        $wo = WorkOrder::where('order_no', 'WO-OVR')->first();
        $this->assertNotNull($wo, 'Work order should import onto the override line despite an unknown line_code');
        $this->assertEquals($targetLine->id, $wo->line_id);
    }
}
