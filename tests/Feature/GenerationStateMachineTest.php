<?php

namespace Tests\Feature;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Generations\GenerationStateMachine;
use App\Models\Generation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsPixelforgeObjects;
use Tests\TestCase;

class GenerationStateMachineTest extends TestCase
{
    use BuildsPixelforgeObjects;
    use RefreshDatabase;

    private GenerationStateMachine $machine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->machine = app(GenerationStateMachine::class);
    }

    public function test_queued_saves_provider_id_and_rates()
    {
        $generation = Generation::factory()->create();

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'queued'));

        $this->assertSame(GenerationStatus::Queued, $result->status);
        $this->assertSame($this->providerIdFor($generation), $result->provider_id);
        $this->assertSame('12.50', $result->rates['reasoning_tokens'] ?? null);
        $this->assertSame('2026-11-30 10:00:00', $result->provider_created_at?->toDateTimeString());
        $this->assertNull($result->charge_nano);
    }

    public function test_entering_succeeded_records_usage_cost_and_image()
    {
        $generation = Generation::factory()->processing()->create();

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'succeeded'));

        $this->assertSame(GenerationStatus::Succeeded, $result->status);
        $this->assertSame(1100, $result->output_tokens);
        $this->assertSame(1000, $result->reasoning_tokens);
        $this->assertSame(56_550_000, $result->provider_cost_nano);
        $this->assertSame(70_687_500, $result->charge_nano);
        $this->assertStringStartsWith('https://pixelforge.test/images/', (string) $result->image_url);
        $this->assertSame('2026-11-30 10:00:20', $result->completed_at?->toDateTimeString());
    }

    public function test_cost_is_recorded_only_once()
    {
        $generation = Generation::factory()->processing()->create();
        $this->machine->apply($generation, $this->generationObject($generation, 'succeeded'));

        // A second "succeeded" with different numbers must not change anything.
        $again = $this->generationObject($generation, 'succeeded', [
            'usage' => ['input_text_tokens' => 99, 'input_image_tokens' => 0, 'output_tokens' => 9999, 'reasoning_tokens' => 9999],
        ]);
        $result = $this->machine->apply($generation, $again);

        $this->assertSame(70_687_500, $result->charge_nano);
        $this->assertSame(1100, $result->output_tokens);
    }

    public function test_processing_arriving_after_succeeded_is_ignored()
    {
        $generation = Generation::factory()->processing()->create();
        $this->machine->apply($generation, $this->generationObject($generation, 'succeeded'));

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'processing'));

        $this->assertSame(GenerationStatus::Succeeded, $result->status);
        $this->assertSame(70_687_500, $result->charge_nano);
    }

    public function test_a_generation_never_leaves_failed()
    {
        $generation = Generation::factory()->processing()->create();
        $this->machine->apply($generation, $this->generationObject($generation, 'failed'));

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'succeeded'));

        $this->assertSame(GenerationStatus::Failed, $result->status);
        $this->assertSame(0, $result->charge_nano);
    }

    public function test_failed_is_free_and_keeps_the_error()
    {
        $generation = Generation::factory()->processing()->create();

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'failed'));

        $this->assertSame(FailureReason::ProviderFailed, $result->failure_reason);
        $this->assertSame('generation_failed', $result->error_code);
        $this->assertSame(0, $result->provider_cost_nano);
        $this->assertSame(0, $result->charge_nano);
    }

    public function test_pending_can_jump_straight_to_succeeded()
    {
        // An early webhook can arrive before the POST response is processed.
        $generation = Generation::factory()->create();

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'succeeded'));

        $this->assertSame(GenerationStatus::Succeeded, $result->status);
        $this->assertSame($this->providerIdFor($generation), $result->provider_id);
        $this->assertSame(70_687_500, $result->charge_nano);
    }

    public function test_cost_uses_the_generation_rates_not_current_pricing()
    {
        $generation = Generation::factory()->processing()->create();

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'succeeded', [
            'rates' => ['output_tokens' => '80.00'] + self::RATES,
        ]));

        // 50,000 + 1,100 × 80,000 + 12,500,000
        $this->assertSame(100_550_000, $result->provider_cost_nano);
        $this->assertSame('80.00', $result->rates['output_tokens'] ?? null);
    }

    public function test_an_object_for_another_provider_id_is_ignored()
    {
        $generation = Generation::factory()->queued()->create();

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'succeeded', ['id' => 'gen_SOMEONE_ELSE']));

        $this->assertSame(GenerationStatus::Queued, $result->status);
        $this->assertNull($result->charge_nano);
    }

    public function test_moving_forward_clears_the_waiting_note()
    {
        $generation = Generation::factory()->create(['error_code' => 'concurrency_limit_exceeded', 'error_message' => 'Busy']);

        $result = $this->machine->apply($generation, $this->generationObject($generation, 'queued'));

        $this->assertNull($result->error_code);
        $this->assertNull($result->error_message);
    }

    public function test_fail_locally_only_applies_to_pending_generations()
    {
        $pending = Generation::factory()->create();
        $queued = Generation::factory()->queued()->create();

        $failed = $this->machine->failLocally($pending, FailureReason::Rejected, 'content_policy_violation', 'Rejected.');
        $untouched = $this->machine->failLocally($queued, FailureReason::GaveUp, 'x', 'y');

        $this->assertSame(GenerationStatus::Failed, $failed->status);
        $this->assertSame(0, $failed->charge_nano);
        $this->assertSame(GenerationStatus::Queued, $untouched->status);
    }
}
