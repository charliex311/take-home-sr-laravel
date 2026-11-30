<?php

namespace Tests\Feature;

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PixelforgeConfigTest extends TestCase
{
    public function test_tests_use_placeholder_pixelforge_settings()
    {
        $this->assertSame('https://pixelforge.test/v1', config('pixelforge.base_url'));
        $this->assertSame('test-api-key', config('pixelforge.api_key'));
        $this->assertSame(2500, config('pixelforge.markup_bps'));
        $this->assertSame(['admin@example.com'], config('pixelforge.admin_emails'));
    }

    public function test_unfaked_http_requests_are_blocked()
    {
        $this->expectException(StrayRequestException::class);

        Http::get('https://pixelforge.promptedit.dev/v1/pricing');
    }
}
