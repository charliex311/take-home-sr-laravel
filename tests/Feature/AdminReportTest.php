<?php

namespace Tests\Feature;

use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-30 12:00:00');
    }

    private function admin(): User
    {
        // ADMIN_EMAILS=admin@example.com in phpunit.xml; matching ignores case.
        return User::factory()->create(['email' => 'Admin@Example.com']);
    }

    private function succeeded(User $user, string $completedAt, int $cost = 56_550_000, int $charge = 70_687_500, ?string $createdAt = null): Generation
    {
        return Generation::factory()->succeeded()->for($user)->create([
            'provider_cost_nano' => $cost,
            'charge_nano' => $charge,
            'completed_at' => $completedAt,
            'created_at' => $createdAt ?? $completedAt,
        ]);
    }

    /**
     * @param  array<int, array{0: string, 1: int, 2: string}>  $days  [date, generations, cost_usd]
     */
    private function fakeUsage(array $days): void
    {
        Http::fake(['pixelforge.test/v1/usage*' => Http::response([
            'object' => 'usage',
            'data' => array_map(fn (array $d) => [
                'date' => $d[0],
                'generations' => $d[1],
                'input_text_tokens' => 0,
                'input_image_tokens' => 0,
                'output_tokens' => 0,
                'reasoning_tokens' => 0,
                'cost_usd' => $d[2],
            ], $days),
        ])]);
    }

    public function test_guests_must_log_in()
    {
        $this->get(route('admin.report'))->assertRedirect(route('login'));
    }

    public function test_users_not_in_admin_emails_are_forbidden()
    {
        $user = User::factory()->create(['email' => 'someone@example.com']);

        $this->actingAs($user)->get(route('admin.report'))->assertForbidden();
        $this->actingAs($user)->get(route('generations.index'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.isAdmin', false));
    }

    public function test_defaults_to_the_last_seven_utc_days()
    {
        $this->actingAs($this->admin())
            ->get(route('admin.report'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Report')
                ->where('auth.isAdmin', true)
                ->where('range.start', '2026-11-24')
                ->where('range.end', '2026-11-30')
                ->where('range.days', 7)
                ->where('rangeErrors', [])
                ->where('days', [])
                ->where('total.generations', 0)
                ->where('total.spend', '$0.000000000')
                ->missing('reconciliation')); // deferred
    }

    public function test_sums_per_completion_day_and_user_with_subtotals_and_total()
    {
        $alice = User::factory()->create(['name' => 'Alice', 'email' => 'alice@example.com']);
        $bob = User::factory()->create(['name' => 'Bob', 'email' => 'bob@example.com']);

        // 29 Nov: Alice ×2 (one created the day before: completion day counts), Bob ×1.
        $this->succeeded($alice, '2026-11-29 08:00:00');
        $this->succeeded($alice, '2026-11-29 00:00:00', createdAt: '2026-11-28 23:59:30');
        $this->succeeded($bob, '2026-11-29 12:00:00', cost: 1, charge: 2);
        // 30 Nov: Bob, in the last second of the day.
        $this->succeeded($bob, '2026-11-30 23:59:59');

        // Not counted: failed (free), outside the range on both sides.
        Generation::factory()->failed()->for($alice)->create(['completed_at' => '2026-11-29 09:00:00']);
        $this->succeeded($alice, '2026-11-28 23:59:59');
        $this->succeeded($alice, '2026-12-01 00:00:00');

        $this->actingAs($this->admin())
            ->get(route('admin.report', ['start' => '2026-11-29', 'end' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('range.days', 2)
                ->has('days', 2)
                ->where('days.0.date', '2026-11-29')
                ->where('days.0.users.0.user', ['name' => 'Alice', 'email' => 'alice@example.com'])
                ->where('days.0.users.0.generations', 2)
                ->where('days.0.users.0.spend', '$0.141375000')
                ->where('days.0.users.0.cost', '$0.113100000')
                ->where('days.0.users.0.profit', '$0.028275000')
                ->where('days.0.users.1.user.name', 'Bob')
                ->where('days.0.users.1.spend', '$0.000000002')
                ->where('days.0.users.1.cost', '$0.000000001')
                ->where('days.0.users.1.profit', '$0.000000001')
                ->where('days.0.subtotal', [
                    'generations' => 3,
                    'spend' => '$0.141375002',
                    'cost' => '$0.113100001',
                    'profit' => '$0.028275001',
                ])
                ->where('days.1.date', '2026-11-30')
                ->where('days.1.subtotal.generations', 1)
                ->where('total', [
                    'generations' => 4,
                    'spend' => '$0.212062502',
                    'cost' => '$0.169650001',
                    'profit' => '$0.042412501',
                ]));
    }

    public function test_a_deleted_users_generations_still_count()
    {
        $gone = User::factory()->create();
        $this->succeeded($gone, '2026-11-30 10:00:00');
        $gone->delete();

        $this->actingAs($this->admin())
            ->get(route('admin.report'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('days.0.users.0.user', null)
                ->where('total.generations', 1));
    }

    public function test_invalid_ranges_fall_back_to_the_last_seven_days_with_a_reason()
    {
        $admin = $this->admin();

        $cases = [
            [['start' => '2026-11-30', 'end' => '2026-11-01'], 'end', 'on or after the start'],
            [['start' => '2026-01-01', 'end' => '2026-11-30'], 'start', 'at most 92 days'],
            [['start' => '2026-11-30', 'end' => '2026-12-01'], 'end', 'future'],
            [['start' => '30/11/2026', 'end' => '2026-11-30'], 'start', 'format'],
            [['start' => '2026-11-01'], 'end', 'required'],
        ];

        foreach ($cases as [$query, $field, $message]) {
            $this->actingAs($admin)
                ->get(route('admin.report', $query))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('range.start', '2026-11-24')
                    ->where('range.end', '2026-11-30')
                    ->where("rangeErrors.{$field}", fn (string $m) => str_contains($m, $message)));
        }
    }

    public function test_exactly_92_days_is_allowed()
    {
        $this->actingAs($this->admin())
            ->get(route('admin.report', ['start' => '2026-08-31', 'end' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('range.days', 92)
                ->where('rangeErrors', []));
    }

    public function test_reconciliation_marks_each_day_equal_to_the_nanodollar_or_shows_the_difference()
    {
        $user = User::factory()->create();
        $this->succeeded($user, '2026-11-29 08:00:00', cost: 56_550_000);
        $this->succeeded($user, '2026-11-30 08:00:00', cost: 56_550_000);

        $this->fakeUsage([
            ['2026-11-29', 1, '0.056550000'],
            ['2026-11-30', 1, '0.056550001'], // Pixelforge billed one nanodollar more
        ]);

        $this->actingAs($this->admin())
            ->get(route('admin.report', ['start' => '2026-11-29', 'end' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where('reconciliation.error', null)
                    ->where('reconciliation.matched', 1)
                    ->where('reconciliation.mismatched', 1)
                    ->where('reconciliation.days.0', [
                        'date' => '2026-11-29',
                        'ours' => ['generations' => 1, 'cost' => '$0.056550000'],
                        'pixelforge' => ['generations' => 1, 'cost' => '$0.056550000'],
                        'match' => true,
                        'difference' => null,
                    ])
                    ->where('reconciliation.days.1.match', false)
                    ->where('reconciliation.days.1.pixelforge.cost', '$0.056550001')
                    ->where('reconciliation.days.1.difference', '-$0.000000001')));

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && str_starts_with($request->url(), 'https://pixelforge.test/v1/usage?')
            && $request['start_date'] === '2026-11-29'
            && $request['end_date'] === '2026-11-30'
            && str_ends_with($request->header('Authorization')[0] ?? '', 'test-api-key'));
    }

    public function test_reconciliation_covers_days_without_usage_on_either_side()
    {
        $user = User::factory()->create();
        $this->succeeded($user, '2026-11-30 08:00:00', cost: 10);

        // Pixelforge lists zero days; it has nothing for the 30th (e.g. a
        // generation we recorded that it never billed).
        $this->fakeUsage([['2026-11-29', 0, '0.000000000']]);

        $this->actingAs($this->admin())
            ->get(route('admin.report', ['start' => '2026-11-29', 'end' => '2026-11-30']))
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->has('reconciliation.days', 2)
                    ->where('reconciliation.days.0.match', true)
                    ->where('reconciliation.days.1.match', false)
                    ->where('reconciliation.days.1.difference', '$0.000000010')));
    }

    public function test_a_pixelforge_error_still_shows_our_numbers()
    {
        $user = User::factory()->create();
        $this->succeeded($user, '2026-11-30 08:00:00');

        Http::fake(['pixelforge.test/v1/usage*' => Http::response(
            ['error' => ['code' => 'internal_error', 'message' => 'Something went wrong.']], 500,
        )]);

        $this->actingAs($this->admin())
            ->get(route('admin.report'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('total.generations', 1)
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where('reconciliation.error', fn (string $e) => str_contains($e, 'Pixelforge answered 500'))
                    ->where('reconciliation.days.6.ours.generations', 1)
                    ->where('reconciliation.days.6.pixelforge', null)));
    }

    public function test_an_unexpected_usage_body_is_reported_not_crashed()
    {
        Http::fake(['pixelforge.test/v1/usage*' => Http::response(['data' => [['date' => '2026-11-30', 'generations' => 1, 'cost_usd' => '0.0000000001']]])]);

        $this->actingAs($this->admin())
            ->get(route('admin.report'))
            ->assertInertia(fn (Assert $page) => $page
                ->loadDeferredProps(fn (Assert $reload) => $reload
                    ->where('reconciliation.error', fn (string $e) => str_contains($e, 'format'))));
    }
}
