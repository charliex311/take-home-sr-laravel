/** Exact amounts as "$0.046125000" (9 decimals), computed on the server. */
export type ReportTotals = {
    generations: number;
    spend: string;
    cost: string;
    profit: string;
};

export type ReportUserRow = ReportTotals & {
    user: { name: string; email: string } | null;
};

export type ReportDay = {
    date: string;
    users: ReportUserRow[];
    subtotal: ReportTotals;
};

export type ReportRange = {
    start: string;
    end: string;
    days: number;
    today: string;
    maxDays: number;
};

export type ReconciliationDay = {
    date: string;
    ours: { generations: number; cost: string };
    pixelforge: { generations: number; cost: string } | null;
    match: boolean;
    difference: string | null;
};

export type Reconciliation = {
    error: string | null;
    days: ReconciliationDay[];
    matched: number;
    mismatched: number;
};
