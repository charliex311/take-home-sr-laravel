<?php

namespace App\Generations;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeException;
use Illuminate\Http\Client\ConnectionException;

/**
 * Brings one generation up to date without waiting for a webhook.
 * Used by the reconcile command and by the "Refresh status" button.
 */
class RefreshGeneration
{
    public function __construct(
        private PixelforgeClient $client,
        private GenerationStateMachine $machine,
    ) {}

    /**
     * @return bool whether a Pixelforge API call was made
     *
     * @throws PixelforgeException|ConnectionException
     */
    public function handle(Generation $generation): bool
    {
        if ($generation->isTerminal()) {
            return false;
        }

        // Not accepted yet: send it again. Safe, because the job reuses the same
        // Idempotency-Key, and it is unique, so this can't start a second chain.
        if ($generation->status === GenerationStatus::Pending || $generation->provider_id === null) {
            SubmitGenerationJob::dispatch($generation->id);

            return true;
        }

        try {
            $this->machine->apply($generation, $this->client->getGeneration($generation->provider_id));
        } finally {
            // Remember we checked, so the next reconcile run polls other generations first.
            Generation::query()->whereKey($generation->id)->update(['updated_at' => now()]);
        }

        return true;
    }
}
