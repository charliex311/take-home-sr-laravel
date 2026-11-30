import type { Money } from '@/types/generations';

/** Shared on every page for signed-in users (HandleInertiaRequests). */
export type Credits = {
    balance: Money; // rounded down for display
    held: Money; // set aside for generations still running
    empty: boolean; // nothing to spend: show "Buy credits to start"
};

export type CreditTransactionItem = {
    id: number;
    type: 'purchase' | 'hold' | 'hold_release' | 'charge';
    label: string;
    amount: Money; // signed
    balance_after: Money;
    generation: { id: string; prompt: string } | null;
    created_at: string | null;
};
