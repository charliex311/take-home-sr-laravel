<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The app is self-hosted: Nginx or Caddy hands requests straight to PHP-FPM,
 * and there is no load balancer in front unless TRUSTED_PROXIES says so.
 */
class HostingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_probe', fn (Request $request) => [
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
        ]);
    }

    /**
     * Re-run the provider's setup after changing config, as a fresh boot would.
     */
    private function reconfigure(array $config): void
    {
        config($config);
        $provider = $this->app->getProvider(AppServiceProvider::class);
        (fn () => $this->configureDefaults())->call($provider);
    }

    private function probe(): TestResponse
    {
        return $this->get('/_probe', ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https']);
    }

    public function test_forwarded_headers_are_ignored_by_default()
    {
        // Nobody can pretend to be another IP (and dodge IP-based throttles).
        $this->probe()->assertExactJson(['ip' => '127.0.0.1', 'secure' => false]);
    }

    public function test_behind_a_load_balancer_its_forwarded_headers_are_trusted()
    {
        $this->reconfigure(['app.trusted_proxies' => '*']);

        $this->probe()->assertExactJson(['ip' => '203.0.113.7', 'secure' => true]);
    }

    public function test_only_listed_proxies_are_trusted()
    {
        $this->reconfigure(['app.trusted_proxies' => '10.0.0.5, 127.0.0.1']);
        $this->probe()->assertJsonPath('ip', '203.0.113.7');
    }

    public function test_an_unlisted_proxy_is_not_trusted()
    {
        $this->reconfigure(['app.trusted_proxies' => '10.0.0.5']);
        $this->probe()->assertJsonPath('ip', '127.0.0.1');
    }

    public function test_generated_urls_follow_the_app_url_scheme()
    {
        $this->reconfigure(['app.url' => 'http://localhost']);
        $this->assertStringStartsWith('http://', route('login'));

        $this->reconfigure(['app.url' => 'https://studio.example.com']);
        $this->assertStringStartsWith('https://', route('login'));
    }

    public function test_the_webhook_never_redirects_even_when_https_is_forced()
    {
        // Pixelforge does not follow redirects: a plain-http request, or one on
        // a site that forces https URLs, must still reach the controller.
        $this->reconfigure(['app.url' => 'https://studio.example.com']);

        $this->post('/webhooks/pixelforge', ['type' => 'ping'])->assertStatus(400);
        $this->postJson('/webhooks/pixelforge', [])->assertStatus(400);
    }
}
