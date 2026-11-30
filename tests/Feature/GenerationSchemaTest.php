<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GenerationSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_states_cast_money_and_status()
    {
        $generation = Generation::factory()->succeeded()->create()->fresh();

        $this->assertNotNull($generation);
        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(56_550_000, $generation->provider_cost_nano);
        $this->assertSame(70_687_500, $generation->charge_nano);
        $this->assertSame('12.50', $generation->rates['reasoning_tokens'] ?? null);
        $this->assertTrue($generation->imageIsAvailable());
    }

    public function test_idempotency_key_is_unique()
    {
        $first = Generation::factory()->create();

        $this->expectException(UniqueConstraintViolationException::class);
        Generation::factory()->create(['idempotency_key' => $first->idempotency_key]);
    }

    public function test_provider_id_is_unique()
    {
        $first = Generation::factory()->queued()->create();

        $this->expectException(UniqueConstraintViolationException::class);
        Generation::factory()->queued()->create(['provider_id' => $first->provider_id]);
    }

    public function test_webhook_event_id_is_unique()
    {
        $event = ['event_id' => 'evt_1', 'type' => 'generation.succeeded', 'payload' => []];
        WebhookEvent::create($event);

        $this->expectException(UniqueConstraintViolationException::class);
        WebhookEvent::create($event);
    }

    public function test_generations_are_routed_by_uuid()
    {
        $generation = Generation::factory()->create();

        $this->assertSame($generation->uuid, $generation->getRouteKey());
    }

    public function test_deleting_a_user_keeps_their_generations_for_the_books()
    {
        $generation = Generation::factory()->succeeded()->create();
        $user = $generation->user;
        $this->assertInstanceOf(User::class, $user);

        $user->delete();

        $this->assertNull($generation->fresh()?->user_id);
        $this->assertSame(70_687_500, $generation->fresh()?->charge_nano);
    }

    public function test_expired_image_is_not_available()
    {
        $generation = Generation::factory()->succeeded()->make(['image_url_expires_at' => now()->subMinute()]);

        $this->assertFalse($generation->imageIsAvailable());
    }
}
