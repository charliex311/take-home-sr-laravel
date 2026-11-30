<?php

namespace App\Http\Controllers;

use App\Generations\GenerationStateMachine;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Pixelforge\SignatureVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * POST /webhooks/pixelforge
 *
 * Delivery is at least once and in any order, so: verify the signature,
 * record the event id (a duplicate is acknowledged and skipped), then hand the
 * generation object to the state machine, which ignores anything stale.
 *
 * We answer 200 only after the change is saved. Any error rolls the whole
 * thing back (including the event row) and returns 500, so Pixelforge retries.
 */
class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request, SignatureVerifier $verifier, GenerationStateMachine $machine): JsonResponse
    {
        $secret = (string) config('pixelforge.webhook_secret');

        if ($secret === '') {
            Log::critical('PIXELFORGE_WEBHOOK_SECRET is not set; webhooks cannot be verified.');

            return response()->json(['error' => 'Webhook secret not configured.'], 500);
        }

        // Verify against the raw body, before any JSON decoding.
        $payload = $request->getContent();

        if (! $verifier->verify($request->header('Pixelforge-Signature'), $payload, $secret)) {
            return response()->json(['error' => 'Invalid signature.'], 400);
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            return response()->json(['error' => 'Malformed event.'], 400);
        }

        if ($event['type'] === 'ping') {
            return response()->json(['received' => true]);
        }

        $object = $event['data']['object'] ?? null;
        $object = is_array($object) ? $object : [];

        DB::transaction(function () use ($request, $event, $object, $machine) {
            // ON CONFLICT DO NOTHING: in Postgres a failed INSERT would abort the
            // whole transaction, so we don't rely on catching the unique violation.
            $inserted = WebhookEvent::query()->insertOrIgnore([
                'event_id' => $event['id'],
                'type' => $event['type'],
                'provider_generation_id' => is_string($object['id'] ?? null) ? $object['id'] : null,
                'delivery_attempt' => (int) $request->header('Pixelforge-Delivery-Attempt') ?: null,
                'payload' => json_encode($event),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 0) {
                return; // duplicate delivery: already handled
            }

            $generation = $this->findGeneration($object);

            if ($generation === null) {
                Log::info('Pixelforge webhook for a generation that is not ours.', ['event' => $event['id']]);

                return;
            }

            $machine->apply($generation, $object);

            WebhookEvent::query()->where('event_id', $event['id'])->update(['processed_at' => now()]);
        });

        return response()->json(['received' => true]);
    }

    /**
     * By Pixelforge's id, or else by our own id in the metadata. The second case
     * is a webhook that arrived before our POST /v1/generations had returned.
     *
     * @param  array<mixed>  $object
     */
    private function findGeneration(array $object): ?Generation
    {
        $providerId = $object['id'] ?? null;

        if (is_string($providerId) && $generation = Generation::query()->where('provider_id', $providerId)->first()) {
            return $generation;
        }

        $uuid = $object['metadata']['app_generation_id'] ?? null;

        // Check the format first: Postgres rejects a malformed value for a uuid column.
        if (is_string($uuid) && Str::isUuid($uuid)) {
            return Generation::query()->where('uuid', $uuid)->whereNull('provider_id')->first();
        }

        return null;
    }
}
