<?php

namespace Tests\Unit;

use App\Enums\GenerationStatus;
use PHPUnit\Framework\TestCase;

class GenerationStatusTest extends TestCase
{
    public function test_statuses_are_ranked_in_lifecycle_order()
    {
        $this->assertLessThan(GenerationStatus::Queued->rank(), GenerationStatus::Pending->rank());
        $this->assertLessThan(GenerationStatus::Processing->rank(), GenerationStatus::Queued->rank());
        $this->assertLessThan(GenerationStatus::Succeeded->rank(), GenerationStatus::Processing->rank());
        $this->assertSame(GenerationStatus::Succeeded->rank(), GenerationStatus::Failed->rank());
    }

    public function test_only_succeeded_and_failed_are_terminal()
    {
        $terminal = array_filter(GenerationStatus::cases(), fn (GenerationStatus $s) => $s->isTerminal());

        $this->assertEqualsCanonicalizing(
            [GenerationStatus::Succeeded, GenerationStatus::Failed],
            array_values($terminal),
        );
        $this->assertSame(
            [GenerationStatus::Pending, GenerationStatus::Queued, GenerationStatus::Processing],
            GenerationStatus::inFlight(),
        );
    }
}
