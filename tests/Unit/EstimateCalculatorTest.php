<?php

namespace Tests\Unit;

use App\Billing\EstimateCalculator;
use App\Billing\Pricing;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class EstimateCalculatorTest extends TestCase
{
    private Pricing $pricing;

    protected function setUp(): void
    {
        parent::setUp();

        // A copy of the real GET /v1/pricing response.
        $json = (string) file_get_contents(__DIR__.'/../Fixtures/pricing.json');
        $this->pricing = Pricing::fromArray((array) json_decode($json, true));
    }

    public function test_worked_example_range_tops_out_at_the_documented_maximum()
    {
        $estimate = EstimateCalculator::estimate(str_repeat('a', 400), '1536x1024', 'high', 2, $this->pricing, 2500);

        // Max: 115 text + 1,530 image + 6,450 output + 8,000 reasoning.
        $this->assertSame(373_875_000, $estimate->providerMaxNano);
        $this->assertSame(467_343_750, $estimate->maxNano);

        // Min: 85 text + 1,530 image + 6,450 output + 1,000 reasoning.
        $this->assertSame(425_000 + 15_300_000 + 258_000_000 + 12_500_000, $estimate->providerMinNano);
        $this->assertSame(357_781_250, $estimate->minNano);

        $this->assertSame(['tokens_min' => 85, 'tokens_max' => 115, 'cost_min_nano' => 425_000, 'cost_max_nano' => 575_000], $estimate->lines['input_text_tokens']);
        $this->assertSame(1530, $estimate->lines['input_image_tokens']['tokens_max']);
        $this->assertSame(93_468_750, $estimate->markupMaxNano());
    }

    public function test_text_tokens_count_unicode_characters_not_bytes()
    {
        // 8 characters but 16 bytes: 2 tokens, not 4.
        $this->assertSame([1, 3], EstimateCalculator::textTokenRange(str_repeat('é', 8), $this->pricing));
        // An emoji is one code point.
        $this->assertSame([0, 2], EstimateCalculator::textTokenRange('🎨', $this->pricing));
    }

    public function test_text_token_range_is_rounded_outwards()
    {
        // 28 chars → 7 tokens → 5.95 .. 8.05 → 5 .. 9
        $this->assertSame([5, 9], EstimateCalculator::textTokenRange(str_repeat('x', 28), $this->pricing));
        // 400 chars → 100 tokens → exactly 85 .. 115
        $this->assertSame([85, 115], EstimateCalculator::textTokenRange(str_repeat('x', 400), $this->pricing));
    }

    public function test_variance_float_is_read_as_exact_decimal()
    {
        $this->assertSame('0.15', (string) $this->pricing->textTokenVariance);
    }

    public function test_low_quality_without_references_has_zero_reasoning_minimum()
    {
        $estimate = EstimateCalculator::estimate('a cat', '1024x1024', 'low', 0, $this->pricing, 2500);

        $this->assertSame(0, $estimate->lines['reasoning_tokens']['tokens_min']);
        $this->assertSame(500, $estimate->lines['reasoning_tokens']['tokens_max']);
        $this->assertSame(0, $estimate->lines['input_image_tokens']['tokens_max']);
        $this->assertSame(280, $estimate->lines['output_tokens']['tokens_min']);
        $this->assertLessThan($estimate->maxNano, $estimate->minNano);
    }

    public function test_unknown_quality_is_rejected()
    {
        $this->expectException(InvalidArgumentException::class);

        EstimateCalculator::estimate('a cat', '1024x1024', 'ultra', 0, $this->pricing, 2500);
    }

    public function test_malformed_pricing_is_rejected()
    {
        $this->expectException(InvalidArgumentException::class);

        Pricing::fromArray(['rates' => [], 'tokens' => []]);
    }
}
