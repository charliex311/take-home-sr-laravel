<?php

namespace App\Generations;

use App\Billing\EstimateCalculator;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use App\Pixelforge\PricingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Saves a new generation locally (status pending) and queues it for Pixelforge.
 *
 * Saving first means we never lose a request: even if the queue or Pixelforge
 * is down, the row exists and reconcile will send it later.
 */
class CreateGeneration
{
    public function __construct(private PricingService $pricing) {}

    /**
     * @param  list<string>  $references  validated http(s) URLs
     */
    public function handle(User $user, string $prompt, string $size, string $quality, array $references): Generation
    {
        $pricing = $this->pricing->current();

        $estimate = EstimateCalculator::estimate(
            $prompt,
            $size,
            $quality,
            count($references),
            $pricing,
            (int) config('pixelforge.markup_bps'),
        );

        $generation = DB::transaction(fn () => $user->generations()->create([
            'uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => GenerationStatus::Pending,
            'prompt' => $prompt,
            'size' => $size,
            'quality' => $quality,
            'reference_images' => $references,
            'estimate_min_nano' => $estimate->minNano,
            'estimate_max_nano' => $estimate->maxNano,
            'pricing_snapshot' => $pricing->raw,
        ]));

        // Dispatched after the transaction has committed, so the job always finds the row.
        SubmitGenerationJob::dispatch($generation->id);

        return $generation;
    }
}
