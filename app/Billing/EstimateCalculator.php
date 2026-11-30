<?php

namespace App\Billing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Price range for a generation before it runs. Pure: everything comes in as arguments.
 *
 * Only two token counts are uncertain up front: text tokens (estimated from the
 * prompt, real count within ±variance) and reasoning tokens (a range per quality).
 * Bounds are rounded outwards, so the true price is always inside the range.
 */
final class EstimateCalculator
{
    public static function estimate(
        string $prompt,
        string $size,
        string $quality,
        int $referenceImageCount,
        Pricing $pricing,
        int $markupBps,
    ): Estimate {
        $output = $pricing->outputTokens[$quality][$size] ?? null;
        $reasoning = $pricing->reasoningTokens[$quality] ?? null;

        if ($output === null || $reasoning === null) {
            throw new InvalidArgumentException("No pricing for {$quality} {$size}.");
        }

        [$textMin, $textMax] = self::textTokenRange($prompt, $pricing);
        $imageTokens = $referenceImageCount * $pricing->tokensPerReferenceImage;

        $min = [
            'input_text_tokens' => $textMin,
            'input_image_tokens' => $imageTokens,
            'output_tokens' => $output,
            'reasoning_tokens' => $reasoning['min'],
        ];
        $max = [
            'input_text_tokens' => $textMax,
            'input_image_tokens' => $imageTokens,
            'output_tokens' => $output,
            'reasoning_tokens' => $reasoning['max'],
        ];

        $lines = [];
        foreach (CostCalculator::TOKEN_TYPES as $type) {
            $rate = $pricing->rates[$type];
            $lines[$type] = [
                'tokens_min' => $min[$type],
                'tokens_max' => $max[$type],
                'cost_min_nano' => CostCalculator::tokenCostNano($min[$type], $rate, RoundingMode::Floor),
                'cost_max_nano' => CostCalculator::tokenCostNano($max[$type], $rate, RoundingMode::Ceiling),
            ];
        }

        $providerMin = CostCalculator::providerCostNano($min, $pricing->rates, RoundingMode::Floor);
        $providerMax = CostCalculator::providerCostNano($max, $pricing->rates, RoundingMode::Ceiling);

        return new Estimate(
            minNano: CostCalculator::chargeNano($providerMin, $markupBps),
            maxNano: CostCalculator::chargeNano($providerMax, $markupBps),
            providerMinNano: $providerMin,
            providerMaxNano: $providerMax,
            lines: $lines,
        );
    }

    /**
     * ceil(unicode characters / chars per token), then ± variance, rounded outwards.
     * mb_strlen counts code points, not bytes: "é" is one character.
     *
     * @return array{0: int, 1: int}
     */
    public static function textTokenRange(string $prompt, Pricing $pricing): array
    {
        $perToken = $pricing->charactersPerTextToken;
        $estimate = intdiv(mb_strlen($prompt) + $perToken - 1, $perToken);

        $one = BigDecimal::one();
        $min = BigDecimal::of($estimate)->multipliedBy($one->minus($pricing->textTokenVariance));
        $max = BigDecimal::of($estimate)->multipliedBy($one->plus($pricing->textTokenVariance));

        return [
            $min->toScale(0, RoundingMode::Floor)->toInt(),
            $max->toScale(0, RoundingMode::Ceiling)->toInt(),
        ];
    }
}
