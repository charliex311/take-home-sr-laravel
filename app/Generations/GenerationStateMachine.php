<?php

namespace App\Generations;

use App\Billing\CostCalculator;
use App\Billing\CreditLedger;
use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The only code that changes a generation's status.
 *
 * Every source of news (the POST response, webhooks, polling, the refresh
 * button) calls apply() with Pixelforge's generation object. Rules:
 *  - Move forward only (pending < queued < processing < succeeded/failed).
 *  - Never leave succeeded or failed.
 *  - Stale or repeated updates are ignored, so duplicates and out-of-order
 *    events are harmless.
 *  - The cost is recorded once, on the transition into succeeded, while the
 *    row is locked: two webhooks racing each other cannot both record it.
 *  - Credits settle in that same transaction: success releases the hold and
 *    charges the exact amount; any failure only releases the hold.
 */
class GenerationStateMachine
{
    public function __construct(private readonly CreditLedger $credits) {}

    /**
     * @param  array<mixed>  $object  Pixelforge generation object
     */
    public function apply(Generation $generation, array $object): Generation
    {
        return DB::transaction(function () use ($generation, $object) {
            $locked = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            $providerId = is_string($object['id'] ?? null) ? $object['id'] : null;
            $next = GenerationStatus::tryFrom(is_string($object['status'] ?? null) ? $object['status'] : '');

            if ($providerId === null || $next === null || $next === GenerationStatus::Pending) {
                Log::warning('Ignoring malformed Pixelforge generation object.', ['generation' => $locked->uuid]);

                return $locked;
            }

            if ($locked->provider_id !== null && $locked->provider_id !== $providerId) {
                Log::error('Pixelforge object does not match this generation.', [
                    'generation' => $locked->uuid,
                    'expected' => $locked->provider_id,
                    'got' => $providerId,
                ]);

                return $locked;
            }

            // An early webhook can tell us the provider id before our own POST returns.
            $locked->provider_id = $providerId;

            if ($next->rank() <= $locked->status->rank()) {
                if ($locked->failure_reason === FailureReason::GaveUp && $next === GenerationStatus::Succeeded) {
                    // Only possible if a timed-out POST had in fact been accepted. The user was
                    // told they weren't charged, so they aren't; the admin report will show it.
                    Log::warning('Pixelforge finished a generation we had given up on.', ['generation' => $locked->uuid]);
                }

                $locked->save();

                return $locked; // stale, duplicate, or already terminal
            }

            $locked->status = $next;
            $locked->rates = $this->stringMap($object['rates'] ?? null) ?? $locked->rates;
            $locked->provider_created_at ??= $this->time($object['created_at'] ?? null);
            $locked->started_at ??= $this->time($object['started_at'] ?? null);
            // Notes from earlier attempts ("waiting for a free slot") no longer apply.
            $locked->error_code = null;
            $locked->error_message = null;

            match ($next) {
                GenerationStatus::Succeeded => $this->recordSuccess($locked, $object),
                GenerationStatus::Failed => $this->recordProviderFailure($locked, $object),
                default => null,
            };

            $locked->save();

            match ($next) {
                GenerationStatus::Succeeded => $this->credits->settle($locked, (int) $locked->charge_nano),
                GenerationStatus::Failed => $this->credits->release($locked),
                default => null,
            };

            return $locked;
        });
    }

    /**
     * Fail a generation that Pixelforge never accepted (rejected, or we gave up).
     * Only a pending generation can fail this way: once Pixelforge has it,
     * only Pixelforge decides how it ends.
     */
    public function failLocally(Generation $generation, FailureReason $reason, string $code, string $message): Generation
    {
        return DB::transaction(function () use ($generation, $reason, $code, $message) {
            $locked = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if ($locked->status !== GenerationStatus::Pending) {
                return $locked;
            }

            $locked->forceFill([
                'status' => GenerationStatus::Failed,
                'failure_reason' => $reason,
                'error_code' => $code,
                'error_message' => $message,
                'provider_cost_nano' => 0,
                'charge_nano' => 0,
                'completed_at' => now(),
            ])->save();

            $this->credits->release($locked);

            return $locked;
        });
    }

    /**
     * @param  array<mixed>  $object
     */
    private function recordSuccess(Generation $generation, array $object): void
    {
        $usage = is_array($object['usage'] ?? null) ? $object['usage'] : [];

        // Throws (and rolls back) rather than recording a wrong amount.
        $money = CostCalculator::forProviderGeneration($object, (int) config('pixelforge.markup_bps'));

        $generation->forceFill([
            'input_text_tokens' => $usage['input_text_tokens'] ?? null,
            'input_image_tokens' => $usage['input_image_tokens'] ?? null,
            'output_tokens' => $usage['output_tokens'] ?? null,
            'reasoning_tokens' => $usage['reasoning_tokens'] ?? null,
            'provider_cost_nano' => $money['provider_cost_nano'],
            'charge_nano' => $money['charge_nano'],
            'image_url' => is_string($object['image_url'] ?? null) ? $object['image_url'] : null,
            'image_url_expires_at' => $this->time($object['image_url_expires_at'] ?? null),
            'completed_at' => $this->time($object['completed_at'] ?? null) ?? now(),
        ]);
    }

    /**
     * @param  array<mixed>  $object
     */
    private function recordProviderFailure(Generation $generation, array $object): void
    {
        $error = is_array($object['error'] ?? null) ? $object['error'] : [];

        $generation->forceFill([
            'failure_reason' => FailureReason::ProviderFailed,
            'error_code' => is_string($error['code'] ?? null) ? $error['code'] : 'generation_failed',
            'error_message' => is_string($error['message'] ?? null) ? $error['message'] : null,
            // Failed generations are never billed.
            'provider_cost_nano' => 0,
            'charge_nano' => 0,
            'completed_at' => $this->time($object['completed_at'] ?? null) ?? now(),
        ]);
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        return is_string($value) ? CarbonImmutable::parse($value)->utc() : null;
    }

    /**
     * @return array<string, string>|null
     */
    private function stringMap(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $map = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && is_string($item)) {
                $map[$key] = $item;
            }
        }

        return $map;
    }
}
