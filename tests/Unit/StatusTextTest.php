<?php

namespace Tests\Unit;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Generations\StatusText;
use App\Models\Generation;
use PHPUnit\Framework\TestCase;

class StatusTextTest extends TestCase
{
    private function failed(string $code, FailureReason $reason): Generation
    {
        $generation = new Generation;
        $generation->status = GenerationStatus::Failed;
        $generation->error_code = $code;
        $generation->failure_reason = $reason;

        return $generation;
    }

    public function test_every_failure_says_the_user_was_not_charged()
    {
        $cases = [
            ['content_policy_violation', FailureReason::Rejected, 'content policy'],
            ['generation_failed', FailureReason::ProviderFailed, "couldn't create"],
            ['internal_error', FailureReason::ProviderFailed, 'trying again usually works'],
            ['daily_limit_exceeded', FailureReason::Rejected, 'daily limit'],
            ['concurrency_limit_exceeded', FailureReason::GaveUp, 'busy for too long'],
            ['overloaded', FailureReason::GaveUp, 'stayed overloaded through 6 attempts'],
            ['connection_error', FailureReason::GaveUp, "didn't respond after 6 attempts"],
            ['invalid_api_key', FailureReason::Rejected, "couldn't be created"],
        ];

        foreach ($cases as [$code, $reason, $expected]) {
            $message = (string) StatusText::failure($this->failed($code, $reason));

            $this->assertStringContainsString($expected, $message, $code);
            $this->assertStringContainsString('not charged', $message, $code);
        }
    }

    public function test_pending_notes_explain_the_wait()
    {
        $generation = new Generation;
        $generation->status = GenerationStatus::Pending;

        $this->assertNull(StatusText::waiting($generation));

        $generation->error_code = 'rate_limit_exceeded';
        $this->assertSame('Waiting for a free slot at Pixelforge…', StatusText::waiting($generation));

        $generation->error_code = 'overloaded';
        $this->assertSame('Pixelforge is busy, retrying…', StatusText::waiting($generation));
    }
}
