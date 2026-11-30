<?php

namespace App\Http\Middleware;

use App\Billing\CreditLedger;
use App\Models\User;
use App\Support\Nano;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
                'isAdmin' => (bool) $request->user()?->can('view-admin-report'),
            ],
            // A closure, so partial reloads that don't ask for it skip the query.
            'credits' => fn () => $this->credits($request),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * The balance in the header and on the generate page. Rounded down, so it
     * never looks like more than the user has.
     *
     * @return array{balance: array{display: string, exact: string}, held: array{display: string, exact: string}, empty: bool}|null
     */
    private function credits(Request $request): ?array
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return null;
        }

        $ledger = app(CreditLedger::class);
        $balance = $ledger->balance($user->id);
        $held = $ledger->held($user->id);

        return [
            'balance' => Nano::present($balance, RoundingMode::Floor),
            'held' => Nano::present($held, RoundingMode::Ceiling),
            'empty' => $balance <= 0,
        ];
    }
}
