<?php

namespace App\Billing;

/**
 * A price range shown before submitting. Charges include the markup;
 * provider amounts are what Pixelforge would bill us.
 */
final readonly class Estimate
{
    /**
     * @param  array<string, array{tokens_min: int, tokens_max: int, cost_min_nano: int, cost_max_nano: int}>  $lines
     */
    public function __construct(
        public int $minNano,
        public int $maxNano,
        public int $providerMinNano,
        public int $providerMaxNano,
        public array $lines,
    ) {}

    public function markupMinNano(): int
    {
        return $this->minNano - $this->providerMinNano;
    }

    public function markupMaxNano(): int
    {
        return $this->maxNano - $this->providerMaxNano;
    }
}
