<?php

namespace Tests\Feature;

use App\Billing\CreditLedger;
use App\Billing\InsufficientCredits;
use App\Enums\CreditType;
use App\Enums\FailureReason;
use App\Enums\GenerationStatus;
use App\Generations\CreateGeneration;
use App\Generations\GenerationStateMachine;
use App\Jobs\SubmitGenerationJob;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsPixelforgeObjects;
use Tests\TestCase;

class CreditsTest extends TestCase
{
    use BuildsPixelforgeObjects;
    use RefreshDatabase;

    /** Factory generations: estimate max 86,325,000; success charges 70,687,500. */
    private const MAX = 86_325_000;

    private const CHARGE = 70_687_500;

    private function ledger(): CreditLedger
    {
        return app(CreditLedger::class);
    }

    private function giveNano(User $user, int $nano): void
    {
        CreditTransaction::query()->create([
            'user_id' => $user->id,
            'type' => CreditType::Purchase,
            'amount_nano' => $nano,
            'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    /**
     * A queued generation with its hold in place, as if just submitted.
     */
    private function heldGeneration(User $user): Generation
    {
        $generation = Generation::factory()->queued()->for($user)->create();
        $this->ledger()->hold($user, $generation);

        return $generation;
    }

    /**
     * @return list<array{string, int}>
     */
    private function rows(Generation $generation): array
    {
        return CreditTransaction::query()
            ->where('generation_id', $generation->id)
            ->orderBy('id')
            ->get()
            ->map(fn (CreditTransaction $t) => [$t->type->value, $t->amount_nano])
            ->all();
    }

    private function fakePricing(): void
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(
            json_decode((string) file_get_contents(__DIR__.'/../Fixtures/pricing.json'), true),
        )]);
    }

    // --- Buying -------------------------------------------------------------

    public function test_buying_credits_adds_a_purchase()
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('credits.purchase'), ['dollars' => 5, 'idempotency_key' => (string) Str::uuid()])
            ->assertRedirect()
            ->assertInertiaFlash('toast.type', 'success');

        $this->assertSame(5_000_000_000, $this->ledger()->balance($user->id));
        $this->assertSame(CreditType::Purchase, CreditTransaction::query()->sole()->type);
    }

    public function test_a_double_click_buys_once()
    {
        $user = User::factory()->create();
        $key = (string) Str::uuid();

        $this->actingAs($user)->post(route('credits.purchase'), ['dollars' => 20, 'idempotency_key' => $key]);
        $this->actingAs($user)->post(route('credits.purchase'), ['dollars' => 20, 'idempotency_key' => $key])
            ->assertInertiaFlash('toast.message', 'That purchase was already added.');

        $this->assertSame(1, CreditTransaction::count());
        $this->assertSame(20_000_000_000, $this->ledger()->balance($user->id));
    }

    public function test_only_the_offered_amounts_can_be_bought()
    {
        $user = User::factory()->create();

        foreach ([['dollars' => 3, 'idempotency_key' => (string) Str::uuid()], ['dollars' => 1], ['dollars' => 1, 'idempotency_key' => 'nope']] as $payload) {
            $this->actingAs($user)->post(route('credits.purchase'), $payload)->assertSessionHasErrors();
        }

        $this->assertSame(0, CreditTransaction::count());
    }

    public function test_guests_cannot_buy_or_see_credits()
    {
        auth()->logout();
        $this->post(route('credits.purchase'), ['dollars' => 1, 'idempotency_key' => (string) Str::uuid()])->assertRedirect(route('login'));
        $this->get(route('credits.index'))->assertRedirect(route('login'));
        $this->assertSame(0, CreditTransaction::count());
    }

    // --- Blocking on submit --------------------------------------------------

    public function test_zero_balance_blocks_submitting_with_a_clear_message()
    {
        Queue::fake();
        $this->fakePricing();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->from(route('generations.create'))
            ->post(route('generations.store'), ['prompt' => 'a fox', 'size' => '1024x1024', 'quality' => 'low'])
            ->assertRedirect(route('generations.create'))
            ->assertSessionHasErrors(['credits' => 'Not enough credits: this needs up to $0.0219 and your balance is $0.0000.']);

        $this->assertSame(0, Generation::count());
        $this->assertSame(0, CreditTransaction::count());
        Queue::assertNothingPushed();
    }

    public function test_the_balance_must_cover_the_estimates_upper_bound_exactly()
    {
        Queue::fake();
        $this->fakePricing();
        $create = app(CreateGeneration::class);
        $args = [str_repeat('a', 400), '1536x1024', 'high', ['https://example.com/a.png', 'https://example.com/b.png']];

        // The documented maximum + 25% is 467,343,750 nanodollars.
        $short = User::factory()->create();
        $this->giveNano($short, 467_343_749);

        try {
            $create->handle($short, ...$args);
            $this->fail('Expected InsufficientCredits');
        } catch (InsufficientCredits $e) {
            $this->assertSame(467_343_749, $e->balanceNano);
            $this->assertSame(467_343_750, $e->neededNano);
        }

        $exact = User::factory()->create();
        $this->giveNano($exact, 467_343_750);
        $generation = $create->handle($exact, ...$args);

        $this->assertSame([['hold', -467_343_750]], $this->rows($generation));
        $this->assertSame(0, $this->ledger()->balance($exact->id));
        $this->assertSame(467_343_750, $this->ledger()->held($exact->id));
        Queue::assertPushed(SubmitGenerationJob::class, 1);
    }

    public function test_holds_count_against_the_next_submit_so_it_cannot_overspend()
    {
        Queue::fake();
        $this->fakePricing();
        $user = User::factory()->create();
        // Enough for one low-quality generation's upper bound, not two.
        $this->giveNano($user, 30_000_000);
        $create = app(CreateGeneration::class);

        $create->handle($user, 'a fox', '1024x1024', 'low', []);

        $this->expectException(InsufficientCredits::class);
        try {
            $create->handle($user, 'a fox', '1024x1024', 'low', []);
        } finally {
            $this->assertSame(1, Generation::count());
            $this->assertGreaterThanOrEqual(0, $this->ledger()->balance($user->id));
        }
    }

    // --- Settling -------------------------------------------------------------

    public function test_success_releases_the_hold_and_charges_the_exact_amount()
    {
        $user = User::factory()->withCredits(1)->create();
        $generation = $this->heldGeneration($user);

        app(GenerationStateMachine::class)->apply($generation, $this->generationObject($generation, 'succeeded'));

        $this->assertSame([
            ['hold', -self::MAX],
            ['hold_release', self::MAX],
            ['charge', -self::CHARGE],
        ], $this->rows($generation));
        $this->assertSame(1_000_000_000 - self::CHARGE, $this->ledger()->balance($user->id));
        $this->assertSame(0, $this->ledger()->held($user->id));
    }

    public function test_provider_failure_only_releases_the_hold()
    {
        $user = User::factory()->withCredits(1)->create();
        $generation = $this->heldGeneration($user);

        app(GenerationStateMachine::class)->apply($generation, $this->generationObject($generation, 'failed'));

        $this->assertSame([['hold', -self::MAX], ['hold_release', self::MAX]], $this->rows($generation));
        $this->assertSame(1_000_000_000, $this->ledger()->balance($user->id));
    }

    public function test_a_local_failure_only_releases_the_hold()
    {
        $user = User::factory()->withCredits(1)->create();
        $generation = Generation::factory()->for($user)->create(); // pending
        $this->ledger()->hold($user, $generation);

        app(GenerationStateMachine::class)->failLocally($generation, FailureReason::Rejected, 'content_policy_violation', 'Blocked.');

        $this->assertSame([['hold', -self::MAX], ['hold_release', self::MAX]], $this->rows($generation));
        $this->assertSame(1_000_000_000, $this->ledger()->balance($user->id));
    }

    public function test_a_duplicate_webhook_charges_once()
    {
        $user = User::factory()->withCredits(1)->create();
        $generation = $this->heldGeneration($user);
        $event = (string) json_encode([
            'id' => 'evt_credit_dup',
            'object' => 'event',
            'type' => 'generation.succeeded',
            'created_at' => '2026-11-30T10:00:20Z',
            'data' => ['object' => $this->generationObject($generation, 'succeeded')],
        ]);

        foreach ([1, 2] as $attempt) {
            $t = time();
            $this->call('POST', '/webhooks/pixelforge', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_PIXELFORGE_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$event, 'test-webhook-secret'),
                'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => (string) $attempt,
            ], content: $event)->assertOk();
        }

        // And the same news again by polling: still no second charge.
        app(GenerationStateMachine::class)->apply($generation, $this->generationObject($generation, 'succeeded'));

        $this->assertSame(1, CreditTransaction::query()->where('type', CreditType::Charge)->count());
        $this->assertSame(1_000_000_000 - self::CHARGE, $this->ledger()->balance($user->id));
    }

    public function test_a_charge_above_the_hold_is_still_charged_and_logged()
    {
        Log::spy();
        $user = User::factory()->withCredits(1)->create();
        $generation = $this->heldGeneration($user);

        $object = $this->generationObject($generation, 'succeeded');
        $object['usage']['output_tokens'] = 5000; // far beyond the estimate

        $fresh = app(GenerationStateMachine::class)->apply($generation, $object);

        $this->assertGreaterThan(self::MAX, $fresh->charge_nano);
        $this->assertSame([
            ['hold', -self::MAX],
            ['hold_release', self::MAX],
            ['charge', -$fresh->charge_nano],
        ], $this->rows($generation));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'above the amount held'))->once();
    }

    public function test_generations_from_before_credits_get_no_ledger_rows()
    {
        $user = User::factory()->withCredits(1)->create();
        $succeeds = Generation::factory()->queued()->for($user)->create();
        $fails = Generation::factory()->queued()->for($user)->create();
        $givesUp = Generation::factory()->for($user)->create();

        $machine = app(GenerationStateMachine::class);
        $machine->apply($succeeds, $this->generationObject($succeeds, 'succeeded'));
        $machine->apply($fails, $this->generationObject($fails, 'failed'));
        $machine->failLocally($givesUp, FailureReason::GaveUp, 'overloaded', 'Busy.');

        $this->assertSame(GenerationStatus::Succeeded, $succeeds->fresh()?->status);
        $this->assertSame(1, CreditTransaction::count()); // just the purchase
        $this->assertSame(1_000_000_000, $this->ledger()->balance($user->id));
    }

    // --- Pages -------------------------------------------------------------------

    public function test_every_page_shares_the_balance_and_a_zero_balance_says_buy_credits()
    {
        $this->actingAs(User::factory()->create())
            ->get(route('generations.create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('credits.balance.display', '$0.0000')
                ->where('credits.empty', true));

        $user = User::factory()->withCredits(5)->create();
        $this->heldGeneration($user);

        $this->actingAs($user)
            ->get(route('generations.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('credits.balance.exact', '$4.913675000')
                ->where('credits.held.exact', '$0.086325000')
                ->where('credits.empty', false)
                ->where('generations.data.0.held', true));
    }

    public function test_the_estimate_says_whether_the_balance_covers_it()
    {
        $this->fakePricing();
        $payload = ['prompt' => 'a fox', 'size' => '1024x1024', 'quality' => 'low'];

        $this->actingAs(User::factory()->create())
            ->postJson(route('generations.estimate'), $payload)
            ->assertOk()
            ->assertJsonPath('affordable', false)
            ->assertJsonPath('max.display', '$0.0219');

        $this->actingAs(User::factory()->withCredits(1)->create())
            ->postJson(route('generations.estimate'), $payload)
            ->assertJsonPath('affordable', true);
    }

    public function test_the_credits_page_lists_the_ledger_with_a_running_balance()
    {
        $user = User::factory()->withCredits(1)->create();
        $generation = $this->heldGeneration($user);
        app(GenerationStateMachine::class)->apply($generation, $this->generationObject($generation, 'succeeded'));
        User::factory()->withCredits(20)->create(); // someone else's ledger

        $this->actingAs($user)
            ->get(route('credits.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('credits/Index')
                ->where('transactions.total', 4)
                // Newest first.
                ->where('transactions.data.0.type', 'charge')
                ->where('transactions.data.0.amount.exact', '-$0.070687500')
                ->where('transactions.data.0.balance_after.exact', '$0.929312500')
                ->where('transactions.data.0.generation.id', $generation->uuid)
                ->where('transactions.data.1.type', 'hold_release')
                ->where('transactions.data.1.balance_after.exact', '$1.000000000')
                ->where('transactions.data.2.type', 'hold')
                ->where('transactions.data.2.balance_after.exact', '$0.913675000')
                ->where('transactions.data.3.type', 'purchase')
                ->where('transactions.data.3.label', 'Bought credits')
                ->where('transactions.data.3.balance_after.exact', '$1.000000000'));
    }
}
