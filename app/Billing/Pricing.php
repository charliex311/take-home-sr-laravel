<?php

namespace App\Billing;

use App\Models\Generation;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Pixelforge's GET /v1/pricing response, validated once and typed.
 * Used only for estimates: actual costs use each generation's own rates.
 */
final readonly class Pricing
{
    /**
     * @param  array<string, string>  $rates  USD per 1M tokens, by token type
     * @param  array<string, array<string, int>>  $outputTokens  [quality][size] => tokens
     * @param  array<string, array{min: int, max: int}>  $reasoningTokens  [quality] => range
     * @param  array<mixed>  $raw  the response as received, kept as the estimate's snapshot
     */
    public function __construct(
        public array $rates,
        public int $charactersPerTextToken,
        public BigDecimal $textTokenVariance,
        public int $tokensPerReferenceImage,
        public array $outputTokens,
        public array $reasoningTokens,
        public array $raw,
    ) {}

    /**
     * @param  array<mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $tokens = $data['tokens'] ?? null;
        $rawRates = $data['rates'] ?? null;

        if (! is_array($tokens) || ! is_array($rawRates)) {
            throw new InvalidArgumentException('Pricing response has no rates or tokens.');
        }

        $rates = [];
        foreach (CostCalculator::TOKEN_TYPES as $type) {
            $rate = $rawRates[$type] ?? null;
            if (! is_string($rate)) {
                throw new InvalidArgumentException("Pricing has no rate for {$type}.");
            }
            $rates[$type] = $rate;
        }

        $outputTokens = [];
        $reasoningTokens = [];
        foreach (Generation::QUALITIES as $quality) {
            foreach (Generation::SIZES as $size) {
                $outputTokens[$quality][$size] = self::int($tokens['output'][$quality][$size] ?? null, "output.{$quality}.{$size}");
            }
            $reasoningTokens[$quality] = [
                'min' => self::int($tokens['reasoning'][$quality]['min'] ?? null, "reasoning.{$quality}.min"),
                'max' => self::int($tokens['reasoning'][$quality]['max'] ?? null, "reasoning.{$quality}.max"),
            ];
        }

        $charactersPerTextToken = self::int($tokens['characters_per_text_token'] ?? null, 'characters_per_text_token');
        if ($charactersPerTextToken === 0) {
            throw new InvalidArgumentException('Pricing field characters_per_text_token must be at least 1.');
        }

        return new self(
            rates: $rates,
            charactersPerTextToken: $charactersPerTextToken,
            textTokenVariance: self::decimal($tokens['text_token_variance'] ?? null),
            tokensPerReferenceImage: self::int($tokens['per_reference_image'] ?? null, 'per_reference_image'),
            outputTokens: $outputTokens,
            reasoningTokens: $reasoningTokens,
            raw: $data,
        );
    }

    private static function int(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("Pricing field {$field} is not a non-negative integer.");
        }

        return $value;
    }

    /**
     * The variance arrives as a JSON number (0.15), so json_decode gives a float.
     * PHP turns it back into its shortest exact string ("0.15") and from there
     * everything is decimal maths.
     */
    private static function decimal(mixed $value): BigDecimal
    {
        if (! is_float($value) && ! is_int($value) && ! is_string($value)) {
            throw new InvalidArgumentException('Pricing field text_token_variance is not a number.');
        }

        return BigDecimal::of((string) $value);
    }
}
