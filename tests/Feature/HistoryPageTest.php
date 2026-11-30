<?php

namespace Tests\Feature;

use App\Enums\FailureReason;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HistoryPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_only_my_generations_newest_first()
    {
        $user = User::factory()->create();
        $old = Generation::factory()->succeeded()->for($user)->create(['created_at' => now()->subHour()]);
        $new = Generation::factory()->for($user)->create();
        Generation::factory()->create(); // someone else's

        $this->actingAs($user)
            ->get(route('generations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('generations/Index')
                ->where('generations.total', 2)
                ->where('generations.data.0.id', $new->uuid)
                ->where('generations.data.1.id', $old->uuid)
                ->where('hasInFlight', true));
    }

    public function test_is_paginated_twelve_per_page()
    {
        $user = User::factory()->create();
        Generation::factory()->count(13)->succeeded()->for($user)->create();

        $this->actingAs($user)
            ->get(route('generations.index', ['page' => 2]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('generations.data', 1)
                ->where('generations.last_page', 2)
                ->where('hasInFlight', false));
    }

    public function test_succeeded_shows_the_charge_with_its_exact_value()
    {
        $generation = Generation::factory()->succeeded()->create();

        $this->actingAs($generation->user)
            ->get(route('generations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('generations.data.0.status_label', 'Done')
                // 70,687,500 nano = $0.0706875
                ->where('generations.data.0.cost.display', '$0.0707')
                ->where('generations.data.0.cost.exact', '$0.070687500')
                ->where('generations.data.0.estimate.min.display', '$0.0581')
                ->where('generations.data.0.estimate.max.display', '$0.0864')
                ->where('generations.data.0.image.url', 'https://pixelforge.test/images/example.png')
                ->where('generations.data.0.image.expired', false)
                ->missing('generations.data.0.idempotency_key')
                ->missing('generations.data.0.provider_id'));
    }

    public function test_failed_is_free_with_a_plain_language_reason()
    {
        $generation = Generation::factory()->failed()->create([
            'failure_reason' => FailureReason::Rejected,
            'error_code' => 'content_policy_violation',
        ]);

        $this->actingAs($generation->user)
            ->get(route('generations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('generations.data.0.cost', null)
                ->where('generations.data.0.failure', 'Pixelforge rejected this prompt (content policy). You were not charged.'));
    }

    public function test_a_pending_generation_says_what_it_is_waiting_for()
    {
        $generation = Generation::factory()->create(['error_code' => 'concurrency_limit_exceeded']);

        $this->actingAs($generation->user)
            ->get(route('generations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('generations.data.0.status_label', 'Queued · waiting to send')
                ->where('generations.data.0.waiting', 'Waiting for a free slot at Pixelforge…')
                ->where('generations.data.0.in_flight', true));
    }

    public function test_an_expired_image_is_not_sent_to_the_browser()
    {
        $generation = Generation::factory()->succeeded()->create(['image_url_expires_at' => now()->subMinute()]);

        $this->actingAs($generation->user)
            ->get(route('generations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('generations.data.0.image.url', null)
                ->where('generations.data.0.image.expired', true));
    }

    public function test_empty_history()
    {
        $this->actingAs(User::factory()->create())
            ->get(route('generations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('generations.data', 0)
                ->where('hasInFlight', false));
    }

    public function test_guests_must_log_in()
    {
        $this->get(route('generations.index'))->assertRedirect(route('login'));
    }
}
