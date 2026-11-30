<?php

namespace Tests\Unit;

use App\Pixelforge\Backoff;
use PHPUnit\Framework\TestCase;

class BackoffTest extends TestCase
{
    public function test_doubles_each_attempt_up_to_the_cap_with_at_most_20_percent_jitter()
    {
        foreach ([1 => 2, 2 => 4, 3 => 8, 4 => 16, 5 => 32, 6 => 60, 20 => 60] as $attempt => $expected) {
            for ($i = 0; $i < 20; $i++) {
                $seconds = Backoff::seconds($attempt, 2, 60);
                $this->assertGreaterThanOrEqual($expected, $seconds);
                $this->assertLessThanOrEqual($expected + intdiv($expected, 5), $seconds);
            }
        }
    }

    public function test_never_retries_before_retry_after()
    {
        $this->assertGreaterThanOrEqual(30, Backoff::seconds(1, 2, 60, 30));
    }
}
