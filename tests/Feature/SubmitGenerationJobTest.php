<?php

namespace Tests\Feature;

use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Concerns\BuildsPixelforgeObjects;
use Tests\TestCase;

class SubmitGenerationJobTest extends TestCase
{
    use BuildsPixelforgeObjects;
    use RefreshDatabase;

    private const URL = 'pixelforge.test/v1/generations';

    private function runJob(Generation $generation): SubmitGenerationJob
    {
        $job = (new SubmitGenerationJob($generation->id))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    }

    private function releaseDelay(SubmitGenerationJob $job): int
    {
        $this->assertNotNull($job->job);

        return (int) $job->job->releaseDelay;
    }

    public function test_accepted_generation_is_saved_as_queued()
    {
        $generation = Generation::factory()->create(['reference_images' => ['https://example.com/a.png']]);
        Http::fake([self::URL => Http::response($this->generationObject($generation, 'queued'), 202)]);

        $job = $this->runJob($generation);

        $job->assertNotReleased();
        $fresh = $generation->fresh();
        $this->assertSame(GenerationStatus::Queued, $fresh?->status);
        $this->assertSame($this->providerIdFor($generation), $fresh->provider_id);
        $this->assertSame(1, $fresh->submit_attempts);
        $this->assertNotNull($fresh->submitted_at);

        Http::assertSent(function (Request $request) use ($generation) {
            return $request->method() === 'POST'
                && $request->header('Idempotency-Key') === [$generation->idempotency_key]
                && str_ends_with($request->header('Authorization')[0] ?? '', 'test-api-key')
                && $request['prompt'] === $generation->prompt
                && $request['reference_images'] === ['https://example.com/a.png']
                && $request['metadata'] === ['app_generation_id' => $generation->uuid, 'user_id' => (string) $generation->user_id];
        });
    }

    public function test_reference_images_are_omitted_when_there_are_none()
    {
        $generation = Generation::factory()->create();
        Http::fake([self::URL => Http::response($this->generationObject($generation, 'queued'), 202)]);

        $this->runJob($generation);

        Http::assertSent(fn (Request $request) => ! array_key_exists('reference_images', $request->data()));
    }

    public function test_idempotent_replay_of_a_finished_generation_charges_once_and_creates_nothing()
    {
        $generation = Generation::factory()->create();
        Http::fake([self::URL => Http::response(
            $this->generationObject($generation, 'succeeded'),
            202,
            ['Idempotent-Replayed' => 'true'],
        )]);

        $this->runJob($generation);
        $this->runJob($generation); // not pending any more: does nothing

        Http::assertSentCount(1);
        $this->assertSame(1, Generation::count());
        $this->assertSame(GenerationStatus::Succeeded, $generation->fresh()?->status);
        $this->assertSame(70_687_500, $generation->fresh()?->charge_nano);
    }

    public function test_503_is_retried_with_the_same_key_and_body_then_succeeds()
    {
        $generation = Generation::factory()->create();
        Http::fake([self::URL => Http::sequence()
            ->push($this->errorBody('overloaded', 'Pixelforge is temporarily overloaded.'), 503, ['Retry-After' => '2'])
            ->push($this->generationObject($generation, 'queued'), 202),
        ]);

        $first = $this->runJob($generation);
        $first->assertReleased();
        $this->assertGreaterThanOrEqual(2, $this->releaseDelay($first));
        $this->assertSame(GenerationStatus::Pending, $generation->fresh()?->status);
        $this->assertSame('overloaded', $generation->fresh()?->error_code);
        $this->assertSame(1, $generation->fresh()?->server_error_attempts);

        $second = $this->runJob($generation);
        $second->assertNotReleased();
        $this->assertSame(GenerationStatus::Queued, $generation->fresh()?->status);
        $this->assertNull($generation->fresh()?->error_code);

        $sent = Http::recorded();
        $this->assertCount(2, $sent);
        $this->assertSame($sent[0][0]->header('Idempotency-Key'), $sent[1][0]->header('Idempotency-Key'));
        $this->assertSame($sent[0][0]->body(), $sent[1][0]->body());
    }

    public function test_server_errors_give_up_after_the_retry_cap_and_cost_nothing()
    {
        $generation = Generation::factory()->create();
        Http::fake([self::URL => Http::response($this->errorBody('overloaded'), 503, ['Retry-After' => '2'])]);

        for ($i = 1; $i <= SubmitGenerationJob::MAX_SERVER_ERRORS; $i++) {
            $job = $this->runJob($generation);
        }

        $job->assertNotReleased();
        $fresh = $generation->fresh();
        $this->assertSame(GenerationStatus::Failed, $fresh?->status);
        $this->assertSame(FailureReason::GaveUp, $fresh->failure_reason);
        $this->assertSame(0, $fresh->charge_nano);
        Http::assertSentCount(SubmitGenerationJob::MAX_SERVER_ERRORS);
    }

    public function test_connection_errors_are_retried()
    {
        $generation = Generation::factory()->create();
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $job = $this->runJob($generation);

        $job->assertReleased();
        $this->assertSame(GenerationStatus::Pending, $generation->fresh()?->status);
        $this->assertSame('connection_error', $generation->fresh()?->error_code);
    }

    public function test_concurrency_limit_waits_for_a_free_slot_and_stays_pending()
    {
        $generation = Generation::factory()->create();
        Http::fake([self::URL => Http::response($this->errorBody('concurrency_limit_exceeded'), 429, ['Retry-After' => '5'])]);

        $job = $this->runJob($generation);

        $job->assertReleased();
        $this->assertGreaterThanOrEqual(5, $this->releaseDelay($job));
        $this->assertLessThanOrEqual(72, $this->releaseDelay($job));
        $fresh = $generation->fresh();
        $this->assertSame(GenerationStatus::Pending, $fresh?->status);
        $this->assertSame('concurrency_limit_exceeded', $fresh->error_code);
        $this->assertSame(0, $fresh->server_error_attempts);
    }

    public function test_busy_for_too_long_gives_up_and_is_free()
    {
        $generation = Generation::factory()->create(['created_at' => now()->subMinutes(SubmitGenerationJob::MAX_BUSY_MINUTES + 1)]);
        Http::fake([self::URL => Http::response($this->errorBody('rate_limit_exceeded'), 429, ['Retry-After' => '10'])]);

        $job = $this->runJob($generation);

        $job->assertNotReleased();
        $this->assertSame(FailureReason::GaveUp, $generation->fresh()?->failure_reason);
        $this->assertSame(0, $generation->fresh()?->charge_nano);
    }

    public function test_content_policy_rejection_fails_for_free()
    {
        $generation = Generation::factory()->create(['prompt' => 'something [blocked]']);
        Http::fake([self::URL => Http::response($this->errorBody('content_policy_violation', 'The prompt was rejected.'), 400)]);

        $job = $this->runJob($generation);

        $job->assertNotReleased();
        $fresh = $generation->fresh();
        $this->assertSame(GenerationStatus::Failed, $fresh?->status);
        $this->assertSame(FailureReason::Rejected, $fresh->failure_reason);
        $this->assertSame('content_policy_violation', $fresh->error_code);
        $this->assertSame(0, $fresh->charge_nano);
    }

    public function test_daily_limit_fails_without_retrying()
    {
        $generation = Generation::factory()->create();
        Http::fake([self::URL => Http::response($this->errorBody('daily_limit_exceeded'), 429)]);

        $job = $this->runJob($generation);

        $job->assertNotReleased();
        $this->assertSame('daily_limit_exceeded', $generation->fresh()?->error_code);
        $this->assertSame(GenerationStatus::Failed, $generation->fresh()?->status);
    }

    public function test_validation_errors_fail_and_are_logged()
    {
        Log::spy();
        $generation = Generation::factory()->create();
        Http::fake([self::URL => Http::response($this->errorBody('validation_failed'), 422)]);

        $this->runJob($generation);

        $this->assertSame(FailureReason::Rejected, $generation->fresh()?->failure_reason);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_configuration_errors_fail_and_are_logged_as_critical()
    {
        Log::spy();
        $generation = Generation::factory()->create();
        Http::fake([self::URL => Http::response($this->errorBody('invalid_api_key'), 401)]);

        $this->runJob($generation);

        $this->assertSame(GenerationStatus::Failed, $generation->fresh()?->status);
        Log::shouldHaveReceived('critical')->once();
    }

    public function test_job_gives_up_cleanly_when_it_fails_unexpectedly()
    {
        $generation = Generation::factory()->create();

        (new SubmitGenerationJob($generation->id))->failed(new \RuntimeException('boom'));

        $this->assertSame(FailureReason::GaveUp, $generation->fresh()?->failure_reason);
    }

    public function test_job_is_unique_per_generation_for_25_minutes()
    {
        $job = new SubmitGenerationJob(42);

        $this->assertSame('42', $job->uniqueId());
        $this->assertSame(1500, $job->uniqueFor);
        $this->assertSame(0, $job->tries);
    }
}
