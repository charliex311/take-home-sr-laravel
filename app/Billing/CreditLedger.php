<?php

namespace App\Billing;

use App\Enums\CreditType;
use App\Models\CreditTransaction;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * The credit ledger: append-only rows whose sum is the balance.
 *
 * Every method that spends or settles runs inside a transaction its caller
 * already holds a lock in:
 *  - hold(): the caller has locked the user row, so two submits from the same
 *    user run one after the other and can't both spend the same credits;
 *  - settle()/release(): the caller (the state machine) has locked the
 *    generation row, and the unique (generation_id, type) index makes a second
 *    release or charge impossible.
 */
final class CreditLedger
{
    /** The fake purchase amounts offered, in whole dollars. */
    public const PURCHASE_DOLLARS = [1, 5, 20];

    public function balance(int $userId): int
    {
        return (int) CreditTransaction::query()->where('user_id', $userId)->sum('amount_nano');
    }

    /**
     * Credits currently set aside for generations still in flight.
     */
    public function held(int $userId): int
    {
        return -(int) CreditTransaction::query()
            ->where('user_id', $userId)
            ->whereIn('type', [CreditType::Hold, CreditType::HoldRelease])
            ->sum('amount_nano');
    }

    /**
     * A fake purchase. The idempotency key comes from the browser: a double
     * click or a retried request sends the same key and buys only once.
     *
     * @return bool false if this key was already used (nothing added)
     */
    public function purchase(User $user, int $dollars, string $idempotencyKey): bool
    {
        if (! in_array($dollars, self::PURCHASE_DOLLARS, true)) {
            throw new LogicException("Unsupported purchase amount: {$dollars}");
        }

        return DB::table('credit_transactions')->insertOrIgnore([
            'user_id' => $user->id,
            'type' => CreditType::Purchase->value,
            'amount_nano' => $dollars * 1_000_000_000,
            'idempotency_key' => $idempotencyKey,
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    /**
     * Set aside the estimate's upper bound. Call inside the transaction that
     * locked the user row and created the generation.
     *
     * @throws InsufficientCredits
     */
    public function hold(User $lockedUser, Generation $generation): void
    {
        $balance = $this->balance($lockedUser->id);

        if ($balance < $generation->estimate_max_nano) {
            throw new InsufficientCredits($balance, $generation->estimate_max_nano);
        }

        $this->append($generation, CreditType::Hold, -$generation->estimate_max_nano);
    }

    /**
     * Success: give the hold back and take the exact charge, in the same
     * transaction that records the cost. Generations created before credits
     * existed have no hold and get no ledger rows at all.
     */
    public function settle(Generation $generation, int $chargeNano): void
    {
        $hold = $this->holdFor($generation);

        if ($hold === null) {
            return;
        }

        if ($chargeNano > -$hold->amount_nano) {
            // Can't happen if the estimate is right. Charge the real amount anyway
            // (it's what Pixelforge billed us); the balance can dip below zero.
            Log::warning('Charge is above the amount held for this generation.', [
                'generation' => $generation->uuid,
                'held_nano' => -$hold->amount_nano,
                'charge_nano' => $chargeNano,
            ]);
        }

        $this->append($generation, CreditType::HoldRelease, -$hold->amount_nano);
        $this->append($generation, CreditType::Charge, -$chargeNano);
    }

    /**
     * Any failure: give the hold back. Nothing is charged.
     */
    public function release(Generation $generation): void
    {
        $hold = $this->holdFor($generation);

        if ($hold !== null) {
            $this->append($generation, CreditType::HoldRelease, -$hold->amount_nano);
        }
    }

    private function holdFor(Generation $generation): ?CreditTransaction
    {
        return CreditTransaction::query()
            ->where('generation_id', $generation->id)
            ->where('type', CreditType::Hold)
            ->first();
    }

    private function append(Generation $generation, CreditType $type, int $amountNano): void
    {
        if ($generation->user_id === null) {
            return; // the user was deleted, and their ledger with them
        }

        // The unique (generation_id, type) index turns a repeat into a no-op.
        DB::table('credit_transactions')->insertOrIgnore([
            'user_id' => $generation->user_id,
            'generation_id' => $generation->id,
            'type' => $type->value,
            'amount_nano' => $amountNano,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
