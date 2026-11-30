<?php

namespace Tests\Feature;

use App\Pixelforge\PricingService;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PricingServiceTest extends TestCase
{
    /**
     * @return array<mixed>
     */
    private function pricingFixture(): array
    {
        return (array) json_decode((string) file_get_contents(__DIR__.'/../Fixtures/pricing.json'), true);
    }

    public function test_pricing_is_fetched_once_and_cached()
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response($this->pricingFixture())]);

        $service = app(PricingService::class);
        $first = $service->current();
        $second = $service->current();

        Http::assertSentCount(1);
        $this->assertSame('40.00', $first->rates['output_tokens']);
        $this->assertSame(6450, $second->outputTokens['high']['1536x1024']);
    }

    public function test_falls_back_to_last_good_pricing_when_pixelforge_is_down()
    {
        Cache::forever(PricingService::LAST_GOOD_KEY, $this->pricingFixture());
        Http::fake(['pixelforge.test/v1/pricing' => Http::response(['error' => ['code' => 'overloaded']], 503)]);

        $pricing = app(PricingService::class)->current();

        $this->assertSame('12.50', $pricing->rates['reasoning_tokens']);
    }

    public function test_fails_loudly_when_pricing_was_never_fetched()
    {
        Http::fake(['pixelforge.test/v1/pricing' => Http::response([], 503)]);

        $this->expectException(RequestException::class);

        app(PricingService::class)->current();
    }
}
