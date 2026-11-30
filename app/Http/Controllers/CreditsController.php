<?php

namespace App\Http\Controllers;

use App\Billing\CreditLedger;
use App\Enums\CreditType;
use App\Models\CreditTransaction;
use App\Models\User;
use App\Support\Nano;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The credits page (balance, fake purchases, the ledger) and the purchase action.
 */
class CreditsController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $transactions = CreditTransaction::query()
            ->where('user_id', $user->id)
            // Running balance after each row, computed before pagination cuts the list.
            ->select('*')
            ->selectRaw('sum(amount_nano) over (order by id) as balance_after')
            ->with('generation:id,uuid,prompt')
            ->latest('id')
            ->paginate(20)
            ->through(fn (CreditTransaction $t) => [
                'id' => $t->id,
                'type' => $t->type->value,
                'label' => match ($t->type) {
                    CreditType::Purchase => 'Bought credits',
                    CreditType::Hold => 'Held while generating',
                    CreditType::HoldRelease => 'Hold released',
                    CreditType::Charge => 'Charged',
                },
                'amount' => Nano::present($t->amount_nano),
                'balance_after' => Nano::present((int) $t->getAttribute('balance_after')),
                'generation' => $t->generation === null ? null : [
                    'id' => $t->generation->uuid,
                    'prompt' => $t->generation->prompt,
                ],
                'created_at' => $t->created_at?->toIso8601ZuluString(),
            ]);

        return Inertia::render('credits/Index', [
            'transactions' => $transactions,
        ]);
    }

    public function store(Request $request, CreditLedger $ledger): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        $validated = $request->validate([
            'dollars' => ['required', 'integer', Rule::in(CreditLedger::PURCHASE_DOLLARS)],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $added = $ledger->purchase($user, (int) $validated['dollars'], (string) $validated['idempotency_key']);

        Inertia::flash('toast', $added
            ? ['type' => 'success', 'message' => "Added \${$validated['dollars']}.00 in credits (a fake purchase: nothing was paid)."]
            : ['type' => 'info', 'message' => 'That purchase was already added.']);

        return back();
    }
}
