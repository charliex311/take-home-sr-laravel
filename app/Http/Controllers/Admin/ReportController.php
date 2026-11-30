<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Reports\ProfitReport;
use App\Reports\Totals;
use App\Reports\UsageReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /admin/report?start=YYYY-MM-DD&end=YYYY-MM-DD (UTC days, inclusive).
 * Admins only: the route is behind the `view-admin-report` gate.
 */
class ReportController extends Controller
{
    public const DEFAULT_DAYS = 7;

    public const MAX_DAYS = 92;

    public function __invoke(Request $request, ProfitReport $report, UsageReconciliation $reconciliation): Response
    {
        [$start, $end, $errors] = $this->range($request);

        $built = $report->build($start, $end);
        $totals = fn (Totals $t) => $t->toArray();

        return Inertia::render('admin/Report', [
            'range' => [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'days' => (int) $start->diffInDays($end) + 1,
                'today' => CarbonImmutable::now('UTC')->toDateString(),
                'maxDays' => self::MAX_DAYS,
            ],
            'rangeErrors' => $errors,
            'days' => array_map(fn (array $day) => [
                'date' => $day['date'],
                'users' => array_map(fn (array $row) => [
                    'user' => $row['user'],
                    ...$totals($row['totals']),
                ], $day['users']),
                'subtotal' => $totals($day['subtotal']),
            ], $built['days']),
            'total' => $totals($built['total']),
            // Deferred: the page shows our numbers at once and fills this in
            // when Pixelforge answers.
            'reconciliation' => Inertia::defer(fn () => $reconciliation->compare(
                ProfitReport::perDay($built, $start, $end), $start, $end,
            )),
        ]);
    }

    /**
     * The requested UTC date range, or the last 7 days (with the reasons) if
     * it isn't valid. Never a redirect: a bad link still shows a report.
     *
     * @return array{CarbonImmutable, CarbonImmutable, array<string, string>}
     */
    private function range(Request $request): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $default = [$today->subDays(self::DEFAULT_DAYS - 1), $today, []];

        if (! $request->hasAny(['start', 'end'])) {
            return $default;
        }

        $validator = Validator::make($request->only(['start', 'end']), [
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start', 'before_or_equal:'.$today->toDateString()],
        ], [
            'end.after_or_equal' => 'The end date must be on or after the start date.',
            'end.before_or_equal' => 'The end date cannot be in the future (UTC).',
        ]);

        if ($validator->fails()) {
            return [$default[0], $default[1], array_map(fn (array $m) => $m[0], $validator->errors()->toArray())];
        }

        $start = CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->string('start'), 'UTC');
        $end = CarbonImmutable::createFromFormat('!Y-m-d', (string) $request->string('end'), 'UTC');

        if (! $start || ! $end) {
            return $default;
        }

        if ($start->diffInDays($end) + 1 > self::MAX_DAYS) {
            return [$default[0], $default[1], ['start' => 'Pick at most '.self::MAX_DAYS.' days (Pixelforge usage covers 92 at a time).']];
        }

        return [$start, $end, []];
    }
}
