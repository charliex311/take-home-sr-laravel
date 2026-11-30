<?php

namespace App\Reports;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Admin report: per UTC completion day and per user, what we charged (credit
 * spend), what Pixelforge cost us, and the difference (profit).
 *
 * Only succeeded generations count: failed ones are free and cost nothing.
 * Days are completion days because that is how Pixelforge bills, so the
 * per-day provider cost can be compared with GET /v1/usage line by line.
 * All sums are integer nanodollars; nothing is rounded.
 */
final class ProfitReport
{
    /**
     * @return array{
     *     days: list<array{date: string, users: list<array{user: array{name: string, email: string}|null, totals: Totals}>, subtotal: Totals}>,
     *     total: Totals,
     * }
     */
    public function build(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $rows = Generation::query()
            ->where('status', GenerationStatus::Succeeded)
            ->where('completed_at', '>=', $start->startOfDay())
            ->where('completed_at', '<', $end->addDay()->startOfDay())
            ->selectRaw("to_char(completed_at, 'YYYY-MM-DD') as day")
            ->selectRaw('user_id')
            ->selectRaw('count(*) as generations')
            ->selectRaw('coalesce(sum(charge_nano), 0) as spend')
            ->selectRaw('coalesce(sum(provider_cost_nano), 0) as cost')
            ->groupByRaw("to_char(completed_at, 'YYYY-MM-DD'), user_id")
            ->orderBy('day')
            ->orderBy('user_id')
            ->toBase()
            ->get();

        $users = User::query()
            ->whereIn('id', $rows->pluck('user_id')->filter()->unique()->values())
            ->get(['id', 'name', 'email'])
            ->keyBy('id');

        $days = [];
        $total = Totals::zero();

        foreach ($rows as $row) {
            $day = (string) $row->day;
            $user = $row->user_id === null ? null : $users->get($row->user_id);
            $totals = new Totals((int) $row->generations, (int) $row->spend, (int) $row->cost);

            $days[$day] ??= ['date' => $day, 'users' => [], 'subtotal' => Totals::zero()];
            $days[$day]['users'][] = [
                // A deleted user's generations stay (user_id is set to null).
                'user' => $user === null ? null : ['name' => $user->name, 'email' => $user->email],
                'totals' => $totals,
            ];
            $days[$day]['subtotal'] = $days[$day]['subtotal']->plus($totals);
            $total = $total->plus($totals);
        }

        return ['days' => array_values($days), 'total' => $total];
    }

    /**
     * Provider cost and count per completion day, for every day in the range
     * (zeros included, like GET /v1/usage).
     *
     * @param  array{days: list<array{date: string, subtotal: Totals}>}  $report  from build()
     * @return array<string, Totals>
     */
    public static function perDay(array $report, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $perDay = [];

        for ($day = $start->startOfDay(); $day->lte($end); $day = $day->addDay()) {
            $perDay[$day->toDateString()] = Totals::zero();
        }

        foreach ($report['days'] as $day) {
            $perDay[$day['date']] = $day['subtotal'];
        }

        return $perDay;
    }
}
