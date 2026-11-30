<?php

namespace App\Http\Resources;

use App\Billing\Estimate;
use App\Support\Nano;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The price range as the generate page shows it. Lower bounds round down and
 * upper bounds round up to 4 decimals, so the shown range always contains the
 * real price; the exact values go in tooltips.
 *
 * @property Estimate $resource
 */
class EstimateResource extends JsonResource
{
    public static $wrap = null;

    private const LABELS = [
        'input_text_tokens' => 'Prompt text',
        'input_image_tokens' => 'Reference images',
        'output_tokens' => 'Image output',
        'reasoning_tokens' => 'Reasoning',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $estimate = $this->resource;

        $lines = [];
        foreach ($estimate->lines as $type => $line) {
            $lines[] = [
                'key' => $type,
                'label' => self::LABELS[$type] ?? $type,
                'tokens_min' => $line['tokens_min'],
                'tokens_max' => $line['tokens_max'],
                'min' => Nano::present($line['cost_min_nano'], RoundingMode::Floor),
                'max' => Nano::present($line['cost_max_nano'], RoundingMode::Ceiling),
            ];
        }

        return [
            'min' => Nano::present($estimate->minNano, RoundingMode::Floor),
            'max' => Nano::present($estimate->maxNano, RoundingMode::Ceiling),
            'lines' => $lines,
            'markup' => [
                'percent' => self::percent((int) config('pixelforge.markup_bps')),
                'min' => Nano::present($estimate->markupMinNano(), RoundingMode::Floor),
                'max' => Nano::present($estimate->markupMaxNano(), RoundingMode::Ceiling),
            ],
        ];
    }

    /**
     * Basis points as a label without floats: 2500 → "25%", 1250 → "12.5%".
     */
    private static function percent(int $bps): string
    {
        $fraction = rtrim(sprintf('%02d', $bps % 100), '0');

        return intdiv($bps, 100).($fraction === '' ? '' : '.'.$fraction).'%';
    }
}
