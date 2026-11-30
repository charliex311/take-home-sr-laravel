<?php

namespace App\Generations;

use App\Billing\CreditLedger;
use App\Billing\EstimateCalculator;
use App\Billing\InsufficientCredits;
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
 *
 * Credits: in one transaction the user row is locked, the balance checked
 * against the estimate's upper bound and that amount held. Two submits at
 * the same moment queue on the lock, so they can never overspend.
 */
class CreateGeneration
{
    public function __construct(
        private PricingService $pricing,
        private CreditLedger $credits,
    ) {}

    /**
     * @param  list<string>  $references  validated http(s) URLs
     *
     * @throws InsufficientCredits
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

        $generation = DB::transaction(function () use ($user, $prompt, $size, $quality, $references, $estimate, $pricing) {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);

            $generation = $lockedUser->generations()->create([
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
            ]);

            // Throws InsufficientCredits, which rolls the new row back too.
            $this->credits->hold($lockedUser, $generation);

            return $generation;
        });

        // Dispatched after the transaction has committed, so the job always finds the row.
        SubmitGenerationJob::dispatch($generation->id);

        return $generation;
    }
}
