// Money arrives from the server already formatted: the browser never does money maths.
export type Money = {
    display: string; // "$0.0461" (4 decimals)
    exact: string; // "$0.046125000" (9 decimals, for tooltips)
};

export type Option = {
    value: string;
    label: string;
    hint: string;
};

export type EstimateLine = {
    key: string;
    label: string;
    tokens_min: number;
    tokens_max: number;
    min: Money;
    max: Money;
};

export type Estimate = {
    min: Money;
    max: Money;
    lines: EstimateLine[];
    markup: { percent: string; min: Money; max: Money };
    /** The balance covers the upper bound, which is what submitting holds. */
    affordable: boolean;
};

export type GenerationItem = {
    id: string;
    prompt: string;
    size: string;
    quality: string;
    reference_count: number;
    status: 'pending' | 'queued' | 'processing' | 'succeeded' | 'failed';
    status_label: string;
    in_flight: boolean;
    waiting: string | null; // why a pending generation is waiting
    failure: string | null; // plain-language reason, always says "not charged"
    estimate: { min: Money; max: Money };
    held: boolean; // up to estimate.max is on hold while it runs
    cost: Money | null; // only once succeeded
    image: { url: string | null; expired: boolean; expires_at: string | null };
    created_at: string | null;
    completed_at: string | null;
};

// Laravel's LengthAwarePaginator, as Inertia receives it.
export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
