<?php

namespace App\Reports;

use App\Support\Nano;

/**
 * Succeeded generations, credit spend and provider cost, in nanodollars.
 */
final readonly class Totals
{
    public function __construct(
        public int $generations,
        public int $spend,
        public int $cost,
    ) {}

    public static function zero(): self
    {
        return new self(0, 0, 0);
    }

    public function plus(self $other): self
    {
        return new self(
            $this->generations + $other->generations,
            $this->spend + $other->spend,
            $this->cost + $other->cost,
        );
    }

    public function profit(): int
    {
        return $this->spend - $this->cost;
    }

    /**
     * Exact 9-decimal amounts: an admin report is for checking sums.
     *
     * @return array{generations: int, spend: string, cost: string, profit: string}
     */
    public function toArray(): array
    {
        return [
            'generations' => $this->generations,
            'spend' => Nano::present($this->spend)['exact'],
            'cost' => Nano::present($this->cost)['exact'],
            'profit' => Nano::present($this->profit())['exact'],
        ];
    }
}
