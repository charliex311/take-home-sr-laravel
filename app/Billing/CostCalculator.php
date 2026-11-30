<?php

namespace App\Billing;

use App\Support\Nano;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Pure money maths. No database, no HTTP, no config: everything comes in as arguments.
 */
final class CostCalculator
{
    /** The token types Pixelforge bills, keyed the same in `usage` and `rates`. */
    public const TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    /**
     * Provider cost of a generation: Σ tokens × rate per 1M tokens / 1,000,000.
     *
     * Must be given the generation's own `rates` (fixed when it was created),
     * never today's pricing. With the default Unnecessary rounding a cost that
     * isn't a whole number of nanodollars throws rather than being rounded.
     *
     * @param  array<mixed>  $tokens  token counts, e.g. the generation's `usage`
     * @param  array<mixed>  $rates  USD per 1M tokens as decimal strings, e.g. "12.50"
     */
    public static function providerCostNano(array $tokens, array $rates, RoundingMode $rounding = RoundingMode::Unnecessary): int
    {
        $sum = BigInteger::zero();

        foreach (self::TOKEN_TYPES as $type) {
            $count = $tokens[$type] ?? null;
            $rate = $rates[$type] ?? null;

            if (! is_int($count) || $count < 0 || ! is_string($rate)) {
                throw new InvalidArgumentException("Missing or invalid {$type} in usage or rates.");
            }

            // Rate in nanodollars per 1M tokens is exact for up to 9 decimals.
            $sum = $sum->plus(BigInteger::of($count)->multipliedBy(Nano::fromUsd($rate)));
        }

        return $sum->dividedBy(1_000_000, $rounding)->toInt();
    }

    /**
     * Cost of one token type, for the estimate's breakdown lines.
     */
    public static function tokenCostNano(int $tokens, string $ratePerMillion, RoundingMode $rounding): int
    {
        return BigInteger::of($tokens)
            ->multipliedBy(Nano::fromUsd($ratePerMillion))
            ->dividedBy(1_000_000, $rounding)
            ->toInt();
    }

    /**
     * What the user pays: provider cost plus markup, rounded UP to the next
     * nanodollar so we never undercharge (by at most 1 nano).
     */
    public static function chargeNano(int $providerCostNano, int $markupBps): int
    {
        if ($providerCostNano < 0 || $markupBps < 0) {
            throw new InvalidArgumentException('Cost and markup must not be negative.');
        }

        return BigInteger::of($providerCostNano)
            ->multipliedBy(10_000 + $markupBps)
            ->dividedBy(10_000, RoundingMode::Ceiling)
            ->toInt();
    }

    /**
     * Cost and charge for a Pixelforge generation object. Only succeeded
     * generations are billed; anything else costs nothing.
     *
     * @param  array<string, mixed>  $generation  Pixelforge generation object
     * @return array{provider_cost_nano: int, charge_nano: int}
     */
    public static function forProviderGeneration(array $generation, int $markupBps): array
    {
        if (($generation['status'] ?? null) !== 'succeeded') {
            return ['provider_cost_nano' => 0, 'charge_nano' => 0];
        }

        $usage = $generation['usage'] ?? null;
        $rates = $generation['rates'] ?? null;

        if (! is_array($usage) || ! is_array($rates)) {
            throw new InvalidArgumentException('A succeeded generation must include usage and rates.');
        }

        $cost = self::providerCostNano($usage, $rates);

        return ['provider_cost_nano' => $cost, 'charge_nano' => self::chargeNano($cost, $markupBps)];
    }
}
