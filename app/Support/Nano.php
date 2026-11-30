<?php

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Integer nanodollars (1 USD = 1,000,000,000 nano). Every amount in the app
 * is stored and computed in this unit; this class converts at the edges.
 */
final class Nano
{
    public const PER_USD = 1_000_000_000;

    /**
     * Pixelforge's exact decimal string ("0.046125000", "12.50") to nanodollars.
     * Throws RoundingNecessaryException instead of rounding a value that has
     * more than 9 decimals.
     */
    public static function fromUsd(string $usd): int
    {
        return BigDecimal::of($usd)
            ->withPointMovedRight(9)
            ->toScale(0, RoundingMode::Unnecessary)
            ->toInt();
    }

    /**
     * Exact USD string with 9 decimals, same format as Pixelforge's cost_usd.
     */
    public static function toUsd(int $nano): string
    {
        return BigDecimal::ofUnscaledValue($nano, 9)->toString();
    }

    /**
     * Dollars for people: "$0.0461". The rounding mode is the caller's choice
     * (an estimate's lower bound rounds down, its upper bound rounds up).
     */
    public static function display(int $nano, RoundingMode $rounding = RoundingMode::HalfUp): string
    {
        $dollars = BigDecimal::ofUnscaledValue(abs($nano), 9)->toScale(4, $rounding)->toString();

        return ($nano < 0 ? '-$' : '$').$dollars;
    }

    /**
     * What the frontend gets for any amount: the 4-decimal label and the exact
     * 9-decimal value for its tooltip. The browser never does money maths.
     *
     * @return array{display: string, exact: string}
     */
    public static function present(int $nano, RoundingMode $rounding = RoundingMode::HalfUp): array
    {
        return [
            'display' => self::display($nano, $rounding),
            'exact' => ($nano < 0 ? '-$' : '$').self::toUsd(abs($nano)),
        ];
    }
}
