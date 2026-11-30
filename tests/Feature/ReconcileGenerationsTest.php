<?php

namespace Tests\Feature;

use App\Console\Commands\ReconcileGenerations;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsPixelforgeObjects;
use Tests\TestCase;

class ReconcileGenerationsTest extends TestCase
{
    use BuildsPixelforgeObjects;
    use RefreshDatabase;

    private function stale(): array
    {
        return ['updated_at' => now()->subMinutes(ReconcileGenerations::STALE_MINUTES + 1)];
    }

    public function test_a_stuck_processing_generation_is_polled_and_updated()
    {
        $generation = Generation::factory()->processing()->create($this->stale());
        Http::fake(["pixelforge.test/v1/generations/{$generation->provider_id}" => Http::response($this->generationObject($generation, 'succeeded'))]);

        $this->artisan('pixelforge:reconcile')->assertSuccessful();

        $fresh = $generation->fresh();
        $this->assertSame(GenerationStatus::Succeeded, $fresh?->status);
        $this->assertSame(70_687_500, $fresh->charge_nano);
    }

    public function test_recently_updated_and_finished_generations_are_left_alone()
    {
        Http::fake();
        Generation::factory()->processing()->create();                 // updated just now
        Generation::factory()->succeeded()->create($this->stale());     // terminal
        Generation::factory()->failed()->create($this->stale());        // terminal

        $this->artisan('pixelforge:reconcile')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_a_stuck_pending_generation_is_submitted_again()
    {
        Queue::fake();
        $generation = Generation::factory()->create($this->stale());

        $this->artisan('pixelforge:reconcile')->assertSuccessful();

        Queue::assertPushed(SubmitGenerationJob::class, fn (SubmitGenerationJob $job) => $job->generationId === $generation->id);
    }

    public function test_a_run_makes_at_most_20_calls_oldest_first()
    {
        Generation::factory()->count(ReconcileGenerations::MAX_CALLS_PER_RUN + 5)->queued()->create($this->stale());
        Http::fake(fn ($request) => Http::response(['id' => basename($request->url()), 'status' => 'queued']));

        $this->artisan('pixelforge:reconcile')->assertSuccessful();

        Http::assertSentCount(ReconcileGenerations::MAX_CALLS_PER_RUN);
        // Polled rows were touched, so the next run starts with the 5 that were skipped.
        $this->assertSame(5, Generation::query()->where('updated_at', '<', now()->subMinute())->count());
    }

    public function test_a_rate_limit_stops_the_run()
    {
        Generation::factory()->count(3)->queued()->create($this->stale());
        Http::fake(['*' => Http::response($this->errorBody('rate_limit_exceeded'), 429, ['Retry-After' => '30'])]);

        $this->artisan('pixelforge:reconcile')->assertSuccessful();

        Http::assertSentCount(1);
    }

    public function test_reconcile_is_scheduled_every_minute()
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn (Event $event) => str_contains((string) $event->command, 'pixelforge:reconcile'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()?->expression);
    }
}
