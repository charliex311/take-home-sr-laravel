<?php

namespace Database\Factories;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Generation>
 */
class GenerationFactory extends Factory
{
    public const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    /**
     * A pending medium 1024x1024 generation with a 40-character prompt.
     * Estimates: 8–12 text tokens, 1,100 output, 200–2,000 reasoning, +25%.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'user_id' => User::factory(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => GenerationStatus::Pending,
            'prompt' => 'A lighthouse on a cliff at dawn [succeed]',
            'size' => '1024x1024',
            'quality' => 'medium',
            'reference_images' => [],
            'estimate_min_nano' => 58_175_000,
            'estimate_max_nano' => 86_325_000,
            'pricing_snapshot' => ['rates' => self::RATES],
        ];
    }

    public function queued(): static
    {
        return $this->state(fn () => [
            'status' => GenerationStatus::Queued,
            'provider_id' => 'gen_'.Str::upper(Str::random(26)),
            'rates' => self::RATES,
            'submit_attempts' => 1,
            'submitted_at' => now(),
            'provider_created_at' => now(),
        ]);
    }

    public function processing(): static
    {
        return $this->queued()->state(fn () => [
            'status' => GenerationStatus::Processing,
            'started_at' => now(),
        ]);
    }

    /**
     * Usage 10 text + 1,100 output + 1,000 reasoning tokens at the default rates:
     * 50,000 + 44,000,000 + 12,500,000 = 56,550,000 nano; ×1.25 = 70,687,500.
     */
    public function succeeded(): static
    {
        return $this->processing()->state(fn () => [
            'status' => GenerationStatus::Succeeded,
            'input_text_tokens' => 10,
            'input_image_tokens' => 0,
            'output_tokens' => 1100,
            'reasoning_tokens' => 1000,
            'provider_cost_nano' => 56_550_000,
            'charge_nano' => 70_687_500,
            'image_url' => 'https://pixelforge.test/images/example.png',
            'image_url_expires_at' => now()->addDay(),
            'completed_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->processing()->state(fn () => [
            'status' => GenerationStatus::Failed,
            'failure_reason' => FailureReason::ProviderFailed,
            'error_code' => 'generation_failed',
            'error_message' => 'The model could not produce an image for this prompt.',
            'completed_at' => now(),
        ]);
    }
}
