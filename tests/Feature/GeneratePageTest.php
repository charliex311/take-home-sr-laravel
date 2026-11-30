<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GeneratePageTest extends TestCase
{
    use RefreshDatabase;

    private function fakePricing(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(
            json_decode((string) file_get_contents(__DIR__.'/../Fixtures/pricing.json'), true),
        )]);
    }

    public function test_the_generate_page_renders_with_its_options()
    {
        $this->actingAs(User::factory()->create())
            ->get(route('generations.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('generations/Create')
                ->has('sizes', 3)
                ->has('qualities', 3)
                ->where('maxPromptChars', 4000)
                ->where('maxReferenceImages', 4));
    }

    public function test_guests_must_log_in()
    {
        $this->get(route('generations.create'))->assertRedirect(route('login'));
        $this->postJson(route('generations.estimate'), [])->assertUnauthorized();
    }

    public function test_estimate_returns_the_marked_up_range_with_a_breakdown()
    {
        $this->fakePricing();
        $response = $this->actingAs(User::factory()->create())->postJson(route('generations.estimate'), [
            'prompt' => str_repeat('a', 400),
            'size' => '1536x1024',
            'quality' => 'high',
            'reference_images' => ['https://example.com/a.png', 'https://example.com/b.png', ''],
        ]);

        // 357,781,250 → 467,343,750 nano: lower bound rounds down, upper bound rounds up.
        $response->assertOk()
            ->assertJsonPath('min.display', '$0.3577')
            ->assertJsonPath('min.exact', '$0.357781250')
            ->assertJsonPath('max.display', '$0.4674')
            ->assertJsonPath('max.exact', '$0.467343750')
            ->assertJsonPath('lines.0.label', 'Prompt text')
            ->assertJsonPath('lines.0.tokens_min', 85)
            ->assertJsonPath('lines.0.tokens_max', 115)
            ->assertJsonPath('lines.1.tokens_max', 1530) // the blank third reference doesn't count
            ->assertJsonPath('markup.percent', '25%');
    }

    public function test_an_empty_prompt_can_still_be_priced()
    {
        $this->fakePricing();
        $this->actingAs(User::factory()->create())
            ->postJson(route('generations.estimate'), ['prompt' => '', 'size' => '1024x1024', 'quality' => 'low'])
            ->assertOk()
            ->assertJsonPath('lines.0.tokens_max', 0);
    }

    public function test_estimate_rejects_unknown_options()
    {
        $this->fakePricing();
        $this->actingAs(User::factory()->create())
            ->postJson(route('generations.estimate'), ['prompt' => 'x', 'size' => '999x999', 'quality' => 'ultra'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['size', 'quality']);
    }

    public function test_estimate_says_when_prices_are_unavailable()
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response([], 503)]);

        $this->actingAs(User::factory()->create())
            ->postJson(route('generations.estimate'), ['prompt' => 'x', 'size' => '1024x1024', 'quality' => 'low'])
            ->assertStatus(503);
    }

    public function test_submitting_saves_a_pending_generation_and_queues_it()
    {
        $this->fakePricing();
        Queue::fake();
        $user = User::factory()->withCredits()->create();

        $this->actingAs($user)->post(route('generations.store'), [
            'prompt' => 'A lighthouse at dawn [succeed]',
            'size' => '1024x1536',
            'quality' => 'high',
            'reference_images' => ['', 'https://example.com/style.png'],
        ])->assertRedirect(route('generations.index'));

        $generation = Generation::query()->sole();
        $this->assertSame($user->id, $generation->user_id);
        $this->assertSame(GenerationStatus::Pending, $generation->status);
        $this->assertSame(['https://example.com/style.png'], $generation->reference_images);
        $this->assertGreaterThan($generation->estimate_min_nano, $generation->estimate_max_nano);
        Queue::assertPushed(SubmitGenerationJob::class);
    }

    public function test_submission_rules_match_pixelforge()
    {
        $this->fakePricing();
        Queue::fake();
        $user = User::factory()->withCredits()->create();
        $valid = ['prompt' => 'A cat', 'size' => '1024x1024', 'quality' => 'medium'];

        $cases = [
            'prompt' => ['prompt' => ''],
            'size' => ['size' => '512x512'],
            'quality' => ['quality' => 'ultra'],
            'reference_images' => ['reference_images' => array_fill(0, 5, 'https://example.com/a.png')],
            'reference_images.0' => ['reference_images' => ['ftp://example.com/a.png']],
        ];

        foreach ($cases as $field => $override) {
            $this->actingAs($user)
                ->post(route('generations.store'), array_merge($valid, $override))
                ->assertSessionHasErrors($field);
        }

        $this->actingAs($user)
            ->post(route('generations.store'), array_merge($valid, ['prompt' => str_repeat('x', 4001)]))
            ->assertSessionHasErrors(['prompt' => 'Prompts can be at most 4000 characters.']);

        $this->assertSame(0, Generation::count());
        Queue::assertNothingPushed();
    }

    public function test_the_prompt_limit_counts_characters_not_bytes()
    {
        $this->fakePricing();
        Queue::fake();

        // 4,000 emoji are 16,000 bytes but exactly 4,000 characters: allowed.
        $this->actingAs(User::factory()->withCredits()->create())
            ->post(route('generations.store'), ['prompt' => str_repeat('🎨', 4000), 'size' => '1024x1024', 'quality' => 'low'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Generation::count());
    }
}
