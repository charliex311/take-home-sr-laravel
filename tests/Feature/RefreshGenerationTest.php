<?php

namespace Tests\Feature;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationJob;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsPixelforgeObjects;
use Tests\TestCase;

class RefreshGenerationTest extends TestCase
{
    use BuildsPixelforgeObjects;
    use RefreshDatabase;

    public function test_owner_can_refresh_a_generation_from_pixelforge()
    {
        $generation = Generation::factory()->processing()->create();
        Http::fake(['pixelforge.test/v1/generations/*' => Http::response($this->generationObject($generation, 'failed'))]);

        $this->actingAs($generation->user)
            ->from('/generations')
            ->post(route('generations.refresh', $generation))
            ->assertRedirect('/generations');

        $this->assertSame(GenerationStatus::Failed, $generation->fresh()?->status);
    }

    public function test_refreshing_a_pending_generation_resubmits_it()
    {
        Queue::fake();
        $generation = Generation::factory()->create();

        $this->actingAs($generation->user)->post(route('generations.refresh', $generation))->assertRedirect();

        Queue::assertPushed(SubmitGenerationJob::class);
    }

    public function test_finished_generations_do_not_call_pixelforge()
    {
        Http::fake();
        $generation = Generation::factory()->succeeded()->create();

        $this->actingAs($generation->user)->post(route('generations.refresh', $generation))->assertRedirect();

        Http::assertNothingSent();
    }

    public function test_pixelforge_errors_become_a_friendly_message()
    {
        $generation = Generation::factory()->processing()->create();
        Http::fake(['*' => Http::response($this->errorBody('overloaded'), 503)]);

        $this->actingAs($generation->user)->post(route('generations.refresh', $generation))->assertRedirect();

        $this->assertSame(GenerationStatus::Processing, $generation->fresh()?->status);
    }

    public function test_other_users_get_404()
    {
        Http::fake();
        $generation = Generation::factory()->processing()->create();

        $this->actingAs(User::factory()->create())
            ->post(route('generations.refresh', $generation))
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_malformed_ids_are_404_not_a_database_error()
    {
        $this->actingAs(User::factory()->create())
            ->post('/generations/not-a-uuid/refresh')
            ->assertNotFound();
    }

    public function test_guests_are_sent_to_login()
    {
        $generation = Generation::factory()->processing()->create();

        $this->post(route('generations.refresh', $generation))->assertRedirect(route('login'));
    }
}
