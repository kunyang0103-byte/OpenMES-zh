<?php

namespace Tests\Unit;

use App\Enums\WorkOrderStatus;
use App\Models\WorkOrder;
use PHPUnit\Framework\TestCase;

class ExampleTest extends TestCase
{
    public function test_work_order_status_enum_and_model_constants_are_aligned(): void
    {
        $this->assertSame(WorkOrder::STATUSES, WorkOrderStatus::values());

        $terminalValues = array_values(array_map(
            fn (WorkOrderStatus $status) => $status->value,
            array_filter(WorkOrderStatus::cases(), fn (WorkOrderStatus $status) => $status->isTerminal()),
        ));

        $this->assertSame(WorkOrder::TERMINAL_STATUSES, $terminalValues);
    }
}
