<?php

namespace App\Pixelforge;

use App\Billing\Pricing;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Pixelforge's public price list, for estimates only.
 *
 * Cached for 10 minutes so typing in the generate form never hits Pixelforge.
 * A copy of the last good response is kept without expiry: if Pixelforge is
 * unreachable, estimates keep working on the latest prices we saw.
 */
class PricingService
{
    public const CACHE_KEY = 'pixelforge.pricing';

    public const LAST_GOOD_KEY = 'pixelforge.pricing.last_good';

    public const TTL_SECONDS = 600;

    public function current(): Pricing
    {
        return Pricing::fromArray(
            Cache::remember(self::CACHE_KEY, self::TTL_SECONDS, fn () => $this->fetch())
        );
    }

    /**
     * @return array<mixed>
     */
    private function fetch(): array
    {
        try {
            $data = Http::baseUrl((string) config('pixelforge.base_url'))
                ->acceptJson()
                ->timeout(10)
                ->get('/pricing')
                ->throw()
                ->json();

            if (! is_array($data)) {
                throw new InvalidArgumentException('Pricing response is not a JSON object.');
            }

            // Validate before caching, so a malformed response is never served for 10 minutes.
            Pricing::fromArray($data);
            Cache::forever(self::LAST_GOOD_KEY, $data);

            return $data;
        } catch (ConnectionException|RequestException $e) {
            $lastGood = Cache::get(self::LAST_GOOD_KEY);

            if (is_array($lastGood)) {
                return $lastGood;
            }

            throw $e;
        }
    }
}
