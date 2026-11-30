<?php

namespace Tests\Unit;

use App\Billing\CostCalculator;
use Brick\Math\Exception\RoundingNecessaryException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class CostCalculatorTest extends TestCase
{
    private const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    public function test_worked_maximum_from_the_docs_is_exactly_373875000_nano()
    {
        // High, 1536x1024, 400-char prompt (+15%), 2 reference images, max reasoning.
        $usage = [
            'input_text_tokens' => 115,
            'input_image_tokens' => 1530,
            'output_tokens' => 6450,
            'reasoning_tokens' => 8000,
        ];

        $this->assertSame(373_875_000, CostCalculator::providerCostNano($usage, self::RATES));
    }

    public function test_matches_the_cost_usd_of_the_docs_usage_example()
    {
        // GET /v1/usage example day: cost_usd "0.169080000".
        $usage = [
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
        ];

        $this->assertSame(169_080_000, CostCalculator::providerCostNano($usage, self::RATES));
    }

    public function test_markup_rounds_up_to_the_next_nanodollar()
    {
        $this->assertSame(467_343_750, CostCalculator::chargeNano(373_875_000, 2500)); // exact
        $this->assertSame(2, CostCalculator::chargeNano(1, 2500));                      // 1.25 → 2
        $this->assertSame(4, CostCalculator::chargeNano(3, 2500));                      // 3.75 → 4
        $this->assertSame(0, CostCalculator::chargeNano(0, 2500));
        $this->assertSame(100, CostCalculator::chargeNano(100, 0));
    }

    public function test_charge_never_undercharges()
    {
        foreach ([1, 7, 99, 123_457, 305_510_000] as $cost) {
            $charge = CostCalculator::chargeNano($cost, 2500);

            // charge × 10000 ≥ cost × 12500, and less than one nano above it.
            $this->assertGreaterThanOrEqual($cost * 12_500, $charge * 10_000);
            $this->assertLessThan($cost * 12_500 + 10_000, $charge * 10_000);
        }
    }

    public function test_succeeded_generation_is_billed_from_its_own_usage()
    {
        // The succeeded generation in the docs.
        $generation = [
            'status' => 'succeeded',
            'usage' => [
                'input_text_tokens' => 12,
                'input_image_tokens' => 765,
                'output_tokens' => 6450,
                'reasoning_tokens' => 3184,
                'total_tokens' => 10411,
            ],
            'rates' => self::RATES,
        ];

        $this->assertSame(
            ['provider_cost_nano' => 305_510_000, 'charge_nano' => 381_887_500],
            CostCalculator::forProviderGeneration($generation, 2500),
        );
    }

    public function test_uses_the_rates_on_the_generation_not_current_pricing()
    {
        // This generation was created when output tokens cost $50/1M.
        $generation = [
            'status' => 'succeeded',
            'usage' => ['input_text_tokens' => 0, 'input_image_tokens' => 0, 'output_tokens' => 1000, 'reasoning_tokens' => 0],
            'rates' => ['output_tokens' => '50.00'] + self::RATES,
        ];

        $this->assertSame(50_000_000, CostCalculator::forProviderGeneration($generation, 2500)['provider_cost_nano']);
    }

    public function test_failed_and_unfinished_generations_cost_nothing()
    {
        foreach (['failed', 'queued', 'processing'] as $status) {
            $this->assertSame(
                ['provider_cost_nano' => 0, 'charge_nano' => 0],
                CostCalculator::forProviderGeneration(['status' => $status, 'usage' => null, 'rates' => self::RATES], 2500),
            );
        }
    }

    public function test_a_cost_that_is_not_a_whole_nanodollar_throws_instead_of_rounding()
    {
        $this->expectException(RoundingNecessaryException::class);

        // 1 token at $0.0001 per 1M tokens = 0.1 nanodollars.
        CostCalculator::providerCostNano(
            ['input_text_tokens' => 1, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0],
            ['input_text_tokens' => '0.0001'] + self::RATES,
        );
    }

    public function test_succeeded_generation_without_usage_is_an_error()
    {
        $this->expectException(InvalidArgumentException::class);

        CostCalculator::forProviderGeneration(['status' => 'succeeded', 'usage' => null, 'rates' => self::RATES], 2500);
    }
}
