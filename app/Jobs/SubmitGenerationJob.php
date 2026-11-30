<?php

namespace App\Jobs;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Generations\GenerationStateMachine;
use App\Models\Generation;
use App\Pixelforge\Backoff;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a pending generation to Pixelforge (POST /v1/generations).
 *
 * Retrying is always safe: every attempt sends the generation's own
 * Idempotency-Key, so Pixelforge replays the generation it already created
 * instead of making (and billing) a second one.
 *
 * Retry policy lives here, not in the HTTP client:
 *  - 429 busy (concurrency, rate limit): wait and retry, for up to 15 minutes.
 *  - 5xx, timeouts, connection errors: retry up to 6 times with backoff.
 *  - Anything else is final.
 */
class SubmitGenerationJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const MAX_SERVER_ERRORS = 6;

    public const MAX_BUSY_MINUTES = 15;

    /** No attempt limit from the queue: the caps above decide when to stop. */
    public int $tries = 0;

    /** Unexpected exceptions (bugs, DB outages) still stop after 3. */
    public int $maxExceptions = 3;

    public int $timeout = 30;

    /**
     * One submit job per generation at a time; reconcile can re-dispatch
     * without creating a second chain. The lock survives release(), and
     * expires after 25 minutes so a crashed worker can't hold it forever.
     */
    public int $uniqueFor = 1500;

    public function __construct(public int $generationId) {}

    public function uniqueId(): string
    {
        return (string) $this->generationId;
    }

    public function handle(PixelforgeClient $client, GenerationStateMachine $machine): void
    {
        $generation = Generation::find($this->generationId);

        if ($generation === null || $generation->status !== GenerationStatus::Pending) {
            return; // already accepted (maybe by an earlier attempt or an early webhook)
        }

        $generation->increment('submit_attempts');
        $generation->submitted_at ??= now();
        $generation->save();

        try {
            $object = $client->createGeneration($this->payload($generation), $generation->idempotency_key);
        } catch (ConnectionException $e) {
            // A timeout may hide a request Pixelforge did accept; the same key makes the retry replay it.
            $this->retryAfterServerError($generation, $machine, 'connection_error', 'Could not reach Pixelforge.', null);

            return;
        } catch (PixelforgeException $e) {
            $this->handleError($generation, $machine, $e);

            return;
        }

        $machine->apply($generation, $object);
    }

    /**
     * Unexpected exceptions exhausted: stop, and say so.
     */
    public function failed(?Throwable $exception): void
    {
        $generation = Generation::find($this->generationId);

        if ($generation !== null) {
            app(GenerationStateMachine::class)->failLocally(
                $generation,
                FailureReason::GaveUp,
                'submit_failed',
                'Something went wrong while sending this to Pixelforge.',
            );
        }
    }

    /**
     * Params are built only from stored columns, so every retry sends exactly
     * the same body (a different body with the same key would be a 409).
     *
     * @return array<string, mixed>
     */
    private function payload(Generation $generation): array
    {
        $params = [
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'metadata' => [
                'app_generation_id' => $generation->uuid,
                'user_id' => (string) $generation->user_id,
            ],
        ];

        if ($generation->reference_images !== []) {
            $params['reference_images'] = $generation->reference_images;
        }

        return $params;
    }

    private function handleError(Generation $generation, GenerationStateMachine $machine, PixelforgeException $e): void
    {
        match (true) {
            $e->errorCode === 'concurrency_limit_exceeded',
            $e->errorCode === 'rate_limit_exceeded' => $this->waitForFreeSlot($generation, $machine, $e),

            $e->isServerError() => $this->retryAfterServerError($generation, $machine, $e->errorCode, $e->getMessage(), $e->retryAfter),

            default => $this->reject($generation, $machine, $e),
        };
    }

    private function waitForFreeSlot(Generation $generation, GenerationStateMachine $machine, PixelforgeException $e): void
    {
        if ($generation->created_at?->diffInMinutes(now()) >= self::MAX_BUSY_MINUTES) {
            $machine->failLocally($generation, FailureReason::GaveUp, $e->errorCode, 'Pixelforge was busy for too long.');

            return;
        }

        $busyAttempts = $generation->submit_attempts - $generation->server_error_attempts;
        $this->noteAndRelease($generation, $e->errorCode, $e->getMessage(), Backoff::seconds($busyAttempts, 5, 60, $e->retryAfter));
    }

    private function retryAfterServerError(Generation $generation, GenerationStateMachine $machine, string $code, string $message, ?int $retryAfter): void
    {
        $generation->increment('server_error_attempts');

        if ($generation->server_error_attempts >= self::MAX_SERVER_ERRORS) {
            $machine->failLocally($generation, FailureReason::GaveUp, $code, $message);

            return;
        }

        $this->noteAndRelease($generation, $code, $message, Backoff::seconds($generation->server_error_attempts, 2, 60, $retryAfter));
    }

    private function reject(Generation $generation, GenerationStateMachine $machine, PixelforgeException $e): void
    {
        $context = ['generation' => $generation->uuid, 'status' => $e->status, 'code' => $e->errorCode, 'message' => $e->getMessage()];

        match (true) {
            // Our own validation mirrors Pixelforge's, so this is a bug on our side.
            $e->status === 422 => Log::error('Pixelforge rejected a generation our validation accepted.', $context),
            // Wrong key, or an Idempotency-Key reused with different params: configuration bugs.
            in_array($e->status, [401, 404, 409], true) => Log::critical('Pixelforge request failed: check configuration.', $context),
            default => null,
        };

        $machine->failLocally($generation, FailureReason::Rejected, $e->errorCode, $e->getMessage());
    }

    /**
     * Stay pending, remember why (the UI shows "waiting for a free slot"), and try again later.
     */
    private function noteAndRelease(Generation $generation, string $code, string $message, int $delaySeconds): void
    {
        // Conditional update: never overwrite a status that moved on meanwhile.
        Generation::query()
            ->whereKey($generation->id)
            ->where('status', GenerationStatus::Pending)
            ->update(['error_code' => $code, 'error_message' => $message]);

        $this->release($delaySeconds);
    }
}
