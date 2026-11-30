<?php

namespace Tests\Feature;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsPixelforgeObjects;
use Tests\TestCase;

class PixelforgeWebhookTest extends TestCase
{
    use BuildsPixelforgeObjects;
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $event
     */
    private function deliver(array $event, ?string $secret = null, ?int $timestamp = null, int $attempt = 1): TestResponse
    {
        $body = (string) json_encode($event);
        $t = $timestamp ?? time();
        $signature = hash_hmac('sha256', $t.'.'.$body, $secret ?? 'test-webhook-secret');

        return $this->call('POST', '/webhooks/pixelforge', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$t},v1={$signature}",
            'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => (string) $attempt,
        ], content: $body);
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private function event(string $id, string $type, array $object): array
    {
        return [
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'created_at' => '2026-11-30T10:00:20Z',
            'data' => ['object' => $object],
        ];
    }

    public function test_succeeded_event_completes_and_charges_the_generation()
    {
        $generation = Generation::factory()->queued()->create();

        $this->deliver($this->event('evt_1', 'generation.succeeded', $this->generationObject($generation, 'succeeded')), attempt: 2)
            ->assertOk();

        $fresh = $generation->fresh();
        $this->assertSame(GenerationStatus::Succeeded, $fresh?->status);
        $this->assertSame(70_687_500, $fresh->charge_nano);

        $event = WebhookEvent::query()->sole();
        $this->assertSame('evt_1', $event->event_id);
        $this->assertSame(2, $event->delivery_attempt);
        $this->assertSame($generation->provider_id, $event->provider_generation_id);
        $this->assertNotNull($event->processed_at);
    }

    public function test_duplicate_event_is_processed_once_and_charged_once()
    {
        $generation = Generation::factory()->processing()->create();
        $event = $this->event('evt_dup', 'generation.succeeded', $this->generationObject($generation, 'succeeded'));

        $this->deliver($event)->assertOk();

        // Same event id again, even with different numbers inside: acknowledged, ignored.
        $event['data']['object']['usage']['output_tokens'] = 9999;
        $this->deliver($event)->assertOk();

        $this->assertSame(1, WebhookEvent::count());
        $this->assertSame(70_687_500, $generation->fresh()?->charge_nano);
        $this->assertSame(1100, $generation->fresh()?->output_tokens);
    }

    public function test_processing_after_succeeded_keeps_succeeded()
    {
        $generation = Generation::factory()->queued()->create();

        $this->deliver($this->event('evt_2', 'generation.succeeded', $this->generationObject($generation, 'succeeded')))->assertOk();
        $this->deliver($this->event('evt_1', 'generation.processing', $this->generationObject($generation, 'processing')))->assertOk();

        $this->assertSame(GenerationStatus::Succeeded, $generation->fresh()?->status);
        $this->assertSame(2, WebhookEvent::count());
    }

    public function test_succeeded_before_our_post_returned_is_matched_by_metadata()
    {
        // Still pending: we don't know Pixelforge's id yet.
        $generation = Generation::factory()->create();
        $object = $this->generationObject($generation, 'succeeded', ['id' => 'gen_EARLY']);

        $this->deliver($this->event('evt_early', 'generation.succeeded', $object))->assertOk();

        $fresh = $generation->fresh();
        $this->assertSame('gen_EARLY', $fresh?->provider_id);
        $this->assertSame(GenerationStatus::Succeeded, $fresh->status);
        $this->assertSame(70_687_500, $fresh->charge_nano);
    }

    public function test_failed_event_costs_nothing()
    {
        $generation = Generation::factory()->processing()->create();

        $this->deliver($this->event('evt_f', 'generation.failed', $this->generationObject($generation, 'failed')))->assertOk();

        $fresh = $generation->fresh();
        $this->assertSame(GenerationStatus::Failed, $fresh?->status);
        $this->assertSame(FailureReason::ProviderFailed, $fresh->failure_reason);
        $this->assertSame(0, $fresh->charge_nano);
    }

    public function test_invalid_signature_is_rejected_and_nothing_is_stored()
    {
        $generation = Generation::factory()->queued()->create();

        $this->deliver($this->event('evt_bad', 'generation.succeeded', $this->generationObject($generation, 'succeeded')), secret: 'wrong')
            ->assertStatus(400);

        $this->assertSame(0, WebhookEvent::count());
        $this->assertSame(GenerationStatus::Queued, $generation->fresh()?->status);
    }

    public function test_stale_timestamp_is_rejected()
    {
        $this->deliver(['id' => 'evt_old', 'type' => 'ping'], timestamp: time() - 301)->assertStatus(400);
    }

    public function test_missing_signature_header_is_rejected()
    {
        $this->postJson('/webhooks/pixelforge', ['id' => 'evt_x', 'type' => 'ping'])->assertStatus(400);
    }

    public function test_ping_is_acknowledged()
    {
        $this->deliver(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'data' => []])->assertOk();

        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_events_for_unknown_generations_are_acknowledged_and_kept()
    {
        $object = ['id' => 'gen_NOT_OURS', 'status' => 'succeeded', 'metadata' => ['app_generation_id' => 'not-a-uuid']];

        $this->deliver($this->event('evt_other', 'generation.succeeded', $object))->assertOk();

        $this->assertNull(WebhookEvent::query()->sole()->processed_at);
    }

    public function test_a_processing_error_rolls_back_the_event_so_the_retry_is_not_skipped()
    {
        $generation = Generation::factory()->processing()->create();
        // A rate with sub-nanodollar precision makes the cost inexact: the calculator throws.
        $bad = $this->generationObject($generation, 'succeeded', ['rates' => ['input_text_tokens' => '0.000000001'] + self::RATES]);

        $this->deliver($this->event('evt_retry', 'generation.succeeded', $bad))->assertStatus(500);

        $this->assertSame(0, WebhookEvent::count());
        $this->assertSame(GenerationStatus::Processing, $generation->fresh()?->status);

        // Pixelforge retries the same event id; once processing works it goes through.
        $this->deliver($this->event('evt_retry', 'generation.succeeded', $this->generationObject($generation, 'succeeded')))->assertOk();
        $this->assertSame(70_687_500, $generation->fresh()?->charge_nano);
    }

    public function test_missing_secret_returns_500_so_pixelforge_retries_later()
    {
        config(['pixelforge.webhook_secret' => '']);

        $this->deliver(['id' => 'evt_ping', 'type' => 'ping'])->assertStatus(500);
    }
}
