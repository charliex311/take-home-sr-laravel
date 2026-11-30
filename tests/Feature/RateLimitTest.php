<?php

namespace Tests\Feature;

use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Found in the end-to-end run: every `throttle:N,1` route shared one counter
 * per user, so the estimate calls made while typing a prompt used up the 10
 * allowed submits, and the 429 that followed showed nothing on the page.
 */
class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const FORM = ['prompt' => '[succeed] a fox', 'size' => '1024x1024', 'quality' => 'low'];

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(
            json_decode((string) file_get_contents(__DIR__.'/../Fixtures/pricing.json'), true),
        )]);
    }

    private function submit(User $user): TestResponse
    {
        return $this->actingAs($user)
            ->from(route('generations.create'))
            ->withHeader('X-Inertia', 'true')
            ->post(route('generations.store'), self::FORM);
    }

    public function test_typing_a_prompt_does_not_use_up_submits()
    {
        $user = User::factory()->withCredits()->create();

        for ($i = 0; $i < 40; $i++) {
            $this->actingAs($user)->postJson(route('generations.estimate'), self::FORM)->assertOk();
        }

        $this->submit($user)->assertRedirect(route('generations.index'));
        $this->assertSame(1, Generation::count());
    }

    public function test_the_eleventh_submit_in_a_minute_goes_back_with_a_toast()
    {
        // Frozen, so Retry-After is exactly 60 rather than 59 or 60 depending on
        // where the second boundary falls during the loop.
        $this->freezeTime();
        $user = User::factory()->withCredits()->create();

        for ($i = 0; $i < 10; $i++) {
            $this->submit($user)->assertRedirect(route('generations.index'));
        }

        $this->submit($user)
            ->assertRedirect(route('generations.create'))
            ->assertInertiaFlash('toast.type', 'error')
            ->assertInertiaFlash('toast.message', 'Too many requests. Please wait 60 seconds and try again.');

        $this->assertSame(10, Generation::count());
    }

    public function test_each_action_counts_separately()
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 30; $i++) {
            $this->actingAs($user)->postJson(route('generations.estimate'), self::FORM)->assertOk();
        }

        $this->actingAs($user)
            ->withHeader('X-Inertia', 'true')
            ->post(route('credits.purchase'), ['dollars' => 1, 'idempotency_key' => (string) Str::uuid()])
            ->assertInertiaFlash('toast.type', 'success');

        $this->assertSame(1, CreditTransaction::count());
    }

    public function test_limits_are_per_user()
    {
        [$busy, $other] = User::factory()->withCredits()->count(2)->create();

        for ($i = 0; $i < 10; $i++) {
            $this->submit($busy);
        }

        $this->submit($other)->assertRedirect(route('generations.index'));
    }

    public function test_the_live_estimate_still_gets_a_plain_json_429()
    {
        $user = User::factory()->create();

        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($user)->postJson(route('generations.estimate'), self::FORM)->assertOk();
        }

        $this->actingAs($user)->postJson(route('generations.estimate'), self::FORM)
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_a_throttled_page_load_is_left_as_a_429()
    {
        $admin = User::factory()->create(['email' => 'admin@example.com']);

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($admin)->get(route('admin.report'))->assertOk();
        }

        $this->actingAs($admin)->withHeader('X-Inertia', 'true')->get(route('admin.report'))->assertStatus(429);
    }

    public function test_an_expired_session_goes_back_with_a_toast()
    {
        Route::post('/_expired-form', fn () => throw new TokenMismatchException)->middleware('web');

        $this->actingAs(User::factory()->create())
            ->from(route('generations.create'))
            ->withHeader('X-Inertia', 'true')
            ->post('/_expired-form')
            ->assertRedirect(route('generations.create'))
            ->assertInertiaFlash('toast.message', 'This page expired. Please try again.');
    }

    public function test_non_inertia_requests_keep_the_normal_error_response()
    {
        Route::post('/_expired-plain', fn () => throw new TokenMismatchException)->middleware('web');

        $this->actingAs(User::factory()->create())->post('/_expired-plain')->assertStatus(419);
    }
}
