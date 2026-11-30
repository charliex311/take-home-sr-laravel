<?php

namespace App\Generations;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;

/**
 * Short, human sentences for statuses and error codes. Users never see raw codes.
 */
class StatusText
{
    public static function label(GenerationStatus $status): string
    {
        return match ($status) {
            GenerationStatus::Pending => 'Queued · waiting to send',
            GenerationStatus::Queued => 'Queued',
            GenerationStatus::Processing => 'Processing',
            GenerationStatus::Succeeded => 'Done',
            GenerationStatus::Failed => 'Failed',
        };
    }

    /**
     * What a pending generation is waiting for (set while the submit job retries).
     */
    public static function waiting(Generation $generation): ?string
    {
        if ($generation->status !== GenerationStatus::Pending) {
            return null;
        }

        return match ($generation->error_code) {
            null => null,
            'concurrency_limit_exceeded', 'rate_limit_exceeded' => 'Waiting for a free slot at Pixelforge…',
            default => 'Pixelforge is busy, retrying…',
        };
    }

    /**
     * Why a failed generation failed. Every sentence says the user wasn't charged.
     */
    public static function failure(Generation $generation): ?string
    {
        if ($generation->status !== GenerationStatus::Failed) {
            return null;
        }

        $busy = $generation->failure_reason === FailureReason::GaveUp;

        return match (true) {
            $generation->error_code === 'content_policy_violation' => 'Pixelforge rejected this prompt (content policy). You were not charged.',
            $generation->error_code === 'generation_failed' => "Pixelforge couldn't create this image. You were not charged.",
            $generation->error_code === 'internal_error' => 'Something went wrong at Pixelforge. You were not charged; trying again usually works.',
            $generation->error_code === 'daily_limit_exceeded' => "Pixelforge's daily limit is used up. You were not charged; try again after midnight UTC.",
            $busy && in_array($generation->error_code, ['concurrency_limit_exceeded', 'rate_limit_exceeded'], true) => 'Pixelforge was busy for too long. You were not charged; please try again.',
            $busy && $generation->error_code === 'overloaded' => 'Pixelforge stayed overloaded through '.SubmitGenerationJob::MAX_SERVER_ERRORS.' attempts. You were not charged; please try again.',
            $busy && $generation->error_code !== 'submit_failed' => "Pixelforge didn't respond after ".SubmitGenerationJob::MAX_SERVER_ERRORS.' attempts. You were not charged; please try again.',
            default => "This image couldn't be created. You were not charged.",
        };
    }
}
