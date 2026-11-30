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
};
