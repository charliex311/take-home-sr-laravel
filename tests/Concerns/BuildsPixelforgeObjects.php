<?php

namespace Tests\Concerns;

use App\Models\Generation;

/**
 * Pixelforge generation objects shaped like the API docs, for faking responses and webhooks.
 */
trait BuildsPixelforgeObjects
{
    protected const RATES = [
        'input_text_tokens' => '5.00',
        'input_image_tokens' => '10.00',
        'output_tokens' => '40.00',
        'reasoning_tokens' => '12.50',
    ];

    protected function providerIdFor(Generation $generation): string
    {
        return $generation->provider_id ?? 'gen_TEST'.strtoupper(str_replace('-', '', $generation->uuid));
    }

    /**
     * Succeeded objects carry usage 10 text + 1,100 output + 1,000 reasoning tokens:
     * 56,550,000 nano provider cost, 70,687,500 nano charge at 25% markup.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function generationObject(Generation $generation, string $status, array $overrides = []): array
    {
        $object = [
            'id' => $this->providerIdFor($generation),
            'object' => 'generation',
            'status' => $status,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_images' => $generation->reference_images,
            'metadata' => ['app_generation_id' => $generation->uuid, 'user_id' => (string) $generation->user_id],
            'image_url' => null,
            'image_url_expires_at' => null,
            'usage' => null,
            'rates' => self::RATES,
            'error' => null,
            'created_at' => '2026-11-30T10:00:00Z',
            'started_at' => in_array($status, ['processing', 'succeeded', 'failed'], true) ? '2026-11-30T10:00:02Z' : null,
            'completed_at' => null,
        ];

        if ($status === 'succeeded') {
            $object['usage'] = [
                'input_text_tokens' => 10,
                'input_image_tokens' => 0,
                'output_tokens' => 1100,
                'reasoning_tokens' => 1000,
                'total_tokens' => 2110,
            ];
            $object['image_url'] = 'https://pixelforge.test/images/'.$object['id'].'.png?signature=abc';
            $object['image_url_expires_at'] = '2026-12-01T10:00:20Z';
            $object['completed_at'] = '2026-11-30T10:00:20Z';
        }

        if ($status === 'failed') {
            $object['error'] = ['code' => 'generation_failed', 'message' => 'The model could not produce an image for this prompt.'];
            $object['completed_at'] = '2026-11-30T10:00:20Z';
        }

        return array_merge($object, $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    protected function errorBody(string $code, string $message = 'Error.'): array
    {
        return ['error' => ['type' => 'test_error', 'code' => $code, 'message' => $message]];
    }
}
