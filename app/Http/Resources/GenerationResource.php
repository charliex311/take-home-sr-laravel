<?php

namespace App\Http\Resources;

use App\Enums\GenerationStatus;
use App\Generations\StatusText;
use App\Models\Generation;
use App\Support\Nano;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One card on the history page. Money is pre-formatted; no internal ids,
 * idempotency keys or provider ids leave the server.
 *
 * @property Generation $resource
 */
class GenerationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $generation = $this->resource;
        $succeeded = $generation->status === GenerationStatus::Succeeded;

        return [
            'id' => $generation->uuid,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_count' => count($generation->reference_images),
            'status' => $generation->status->value,
            'status_label' => StatusText::label($generation->status),
            'in_flight' => ! $generation->isTerminal(),
            'waiting' => StatusText::waiting($generation),
            'failure' => StatusText::failure($generation),
            'estimate' => [
                'min' => Nano::present($generation->estimate_min_nano, RoundingMode::Floor),
                'max' => Nano::present($generation->estimate_max_nano, RoundingMode::Ceiling),
            ],
            // Credits set aside while it runs (none for generations made before credits).
            'held' => ! $generation->isTerminal() && (bool) $generation->getAttribute('has_hold'),
            'cost' => $succeeded && $generation->charge_nano !== null ? Nano::present($generation->charge_nano) : null,
            'image' => [
                // Pixelforge's signed URL stops working 24 h after completion.
                'url' => $generation->imageIsAvailable() ? $generation->image_url : null,
                'expired' => $succeeded && ! $generation->imageIsAvailable(),
                'expires_at' => $generation->image_url_expires_at?->toIso8601ZuluString(),
            ],
            'created_at' => $generation->created_at?->toIso8601ZuluString(),
            'completed_at' => $generation->completed_at?->toIso8601ZuluString(),
        ];
    }
}
