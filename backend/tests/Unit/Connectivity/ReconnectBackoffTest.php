<?php

namespace Tests\Unit\Connectivity;

use App\Services\Connectivity\ReconnectBackoff;
use PHPUnit\Framework\TestCase;

class ReconnectBackoffTest extends TestCase
{
    public function test_a_connection_that_never_failed_is_tried_at_once(): void
    {
        $this->assertTrue((new ReconnectBackoff)->ready(1, 1000.0));
    }

    public function test_each_failure_doubles_the_wait_up_to_the_cap(): void
    {
        $caps = [5.0, 10.0, 20.0, 40.0, 60.0, 60.0];

        $jittered = new ReconnectBackoff(5.0, 60.0);
        foreach ($caps as $cap) {
            $wait = $jittered->failed(1, 0.0);
            $this->assertGreaterThanOrEqual($cap * 0.5, $wait);
            $this->assertLessThanOrEqual($cap, $wait);
        }

        $maxed = new ReconnectBackoff(5.0, 60.0, static fn (): float => 1.0);
        $waits = array_map(fn () => $maxed->failed(1, 0.0), range(1, 6));

        $this->assertSame($caps, $waits);
    }

    public function test_a_failed_broker_is_skipped_until_its_wait_is_over(): void
    {
        $backoff = new ReconnectBackoff(5.0, 60.0);
        $wait = $backoff->failed(1, 100.0);

        $this->assertGreaterThanOrEqual(2.5, $wait);
        $this->assertLessThanOrEqual(5.0, $wait);
        $this->assertFalse($backoff->ready(1, 100.0 + $wait / 2));
        $this->assertTrue($backoff->ready(1, 100.0 + $wait));
        // Other connections are not held back by it.
        $this->assertTrue($backoff->ready(2, 100.0));

        $deterministic = new ReconnectBackoff(5.0, 60.0, static fn (): float => 0.5);
        $this->assertSame(3.75, $deterministic->failed(1, 100.0));
        $this->assertFalse($deterministic->ready(1, 103.7));
        $this->assertTrue($deterministic->ready(1, 103.75));
    }

    public function test_success_resets_the_wait(): void
    {
        $backoff = new ReconnectBackoff(5.0, 60.0);
        $backoff->failed(1, 0.0);
        $backoff->failed(1, 0.0);
        $backoff->failed(1, 0.0);
        $backoff->succeeded(1);

        $this->assertTrue($backoff->ready(1, 0.0));
        $wait = $backoff->failed(1, 0.0);
        $this->assertGreaterThanOrEqual(2.5, $wait);
        $this->assertLessThanOrEqual(5.0, $wait);

        $deterministic = new ReconnectBackoff(5.0, 60.0, static fn (): float => 1.0);
        $deterministic->failed(1, 0.0);
        $deterministic->failed(1, 0.0);
        $deterministic->succeeded(1);

        $this->assertTrue($deterministic->ready(1, 0.0));
        $this->assertSame(5.0, $deterministic->failed(1, 0.0));
    }
}
