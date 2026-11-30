<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Generations\CreateGeneration;
use App\Jobs\SubmitGenerationJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CreateGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_saves_a_pending_generation_with_its_estimate_and_queues_it()
    {
        Queue::fake();
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(
            json_decode((string) file_get_contents(__DIR__.'/../Fixtures/pricing.json'), true),
        )]);
        $user = User::factory()->create();

        $generation = app(CreateGeneration::class)->handle($user, [
            'prompt' => str_repeat('a', 400),
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png'],
        ]);

        $this->assertSame(GenerationStatus::Pending, $generation->status);
        $this->assertSame($user->id, $generation->user_id);
        $this->assertSame(467_343_750, $generation->estimate_max_nano); // the documented maximum + 25%
        $this->assertSame(357_781_250, $generation->estimate_min_nano);
        $this->assertSame('40.00', $generation->pricing_snapshot['rates']['output_tokens'] ?? null);
        $this->assertNotSame($generation->uuid, $generation->idempotency_key);

        Queue::assertPushed(SubmitGenerationJob::class, fn (SubmitGenerationJob $job) => $job->generationId === $generation->id);
    }
}
