<?php

namespace Tests\Unit;

use App\Support\Nano;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use PHPUnit\Framework\TestCase;

class NanoTest extends TestCase
{
    public function test_converts_pixelforge_decimal_strings_exactly()
    {
        $this->assertSame(46_125_000, Nano::fromUsd('0.046125000'));
        $this->assertSame(12_500_000_000, Nano::fromUsd('12.50'));
        $this->assertSame(1, Nano::fromUsd('0.000000001'));
        $this->assertSame(0, Nano::fromUsd('0.000000000'));
    }

    public function test_refuses_to_round_sub_nanodollar_values()
    {
        $this->expectException(RoundingNecessaryException::class);

        Nano::fromUsd('0.0000000001');
    }

    public function test_formats_exact_usd_with_nine_decimals_like_cost_usd()
    {
        $this->assertSame('0.373875000', Nano::toUsd(373_875_000));
        $this->assertSame('0.000000000', Nano::toUsd(0));
        $this->assertSame('12.500000000', Nano::toUsd(12_500_000_000));
    }

    public function test_display_rounds_to_four_decimals_in_the_requested_direction()
    {
        // $0.04500001 — floor and ceiling differ, half-up rounds to nearest.
        $this->assertSame('$0.0450', Nano::display(45_000_010, RoundingMode::Floor));
        $this->assertSame('$0.0451', Nano::display(45_000_010, RoundingMode::Ceiling));
        $this->assertSame('$0.0450', Nano::display(45_000_010));
        $this->assertSame('$0.4673', Nano::display(467_343_750));
        $this->assertSame('-$5.0000', Nano::display(-5_000_000_000));
    }
}
