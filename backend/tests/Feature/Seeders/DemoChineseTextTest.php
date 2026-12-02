<?php

namespace Tests\Feature\Seeders;

use App\Models\Line;
use App\Models\Workstation;
use App\Support\DemoChineseText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoChineseTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_localizes_new_example_rows_without_changing_codes_or_existing_rows(): void
    {
        app()->setLocale('zh-CN');
        $existing = Line::create(['code' => 'EXISTING', 'name' => 'CNC Turning']);

        DemoChineseText::duringSeeding(function () {
            $line = Line::create(['code' => 'QA-TURN', 'name' => 'CNC Turning']);
            Workstation::create(['code' => 'QA-LATHE', 'name' => 'CNC Lathe #1 (Doosan Puma)', 'line_id' => $line->id]);
        });

        $line = Line::where('code', 'QA-TURN')->firstOrFail();
        $this->assertSame('数控车削', $line->name);
        $this->assertSame('CNC Turning', $existing->refresh()->name);
        $this->assertDatabaseHas('workstations', [
            'code' => 'QA-LATHE',
            'line_id' => $line->id,
            'name' => '1 号数控车床（Doosan Puma）',
        ]);
    }
}
