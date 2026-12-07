<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ImageProxyController;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * /api/images/avatar is public: it must not become an open proxy or redirect-SSRF gadget.
 */
class ImageProxyTest extends TestCase
{
    private const AVATAR = 'https://pps.whatsapp.net/v/t61/abc.jpg?oh=1&oe=2';

    private function get_(string $url)
    {
        return $this->get('/api/images/avatar?url=' . rawurlencode($url));
    }

    public function test_serves_a_whatsapp_jpeg_with_safe_headers(): void
    {
        Http::fake(['*' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg'])]);

        $response = $this->get_(self::AVATAR);

        $response->assertOk();
        $this->assertSame('JPEGDATA', $response->getContent());
        $response->assertHeader('Content-Type', 'image/jpeg');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
    }

    public function test_rejects_urls_outside_the_allowlist_without_fetching(): void
    {
        Http::fake();

        foreach ([
            'http://pps.whatsapp.net/a.jpg',                // not https
            'https://evil.example/a.jpg',                   // other host
            'https://whatsapp.net.evil.example/a.jpg',      // suffix trick
            'https://evilwhatsapp.net/a.jpg',               // no dot boundary
            'https://pps.whatsapp.net:8443/a.jpg',          // other port
            'https://user:pw@pps.whatsapp.net/a.jpg',       // userinfo
            'file:///etc/passwd',
            'gopher://pps.whatsapp.net/',
        ] as $url) {
            $this->get_($url)->assertStatus(400);
        }

        Http::assertNothingSent();
    }

    public function test_redirect_to_a_foreign_host_is_not_followed(): void
    {
        Http::fake([
            'pps.whatsapp.net/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
            '*' => Http::response('SECRET', 200, ['Content-Type' => 'image/png']),
        ]);

        $this->get_(self::AVATAR)->assertStatus(502);

        Http::assertSentCount(1);
        Http::assertNotSent(fn (ClientRequest $r) => str_contains($r->url(), '169.254'));
    }

    public function test_redirect_within_whatsapp_net_is_followed_and_rechecked(): void
    {
        Http::fake([
            'pps.whatsapp.net/*' => Http::response('', 301, ['Location' => 'https://mmg.whatsapp.net/b.webp']),
            'mmg.whatsapp.net/*' => Http::response('WEBP', 200, ['Content-Type' => 'image/webp']),
        ]);

        $response = $this->get_(self::AVATAR);

        $response->assertOk();
        $this->assertSame('WEBP', $response->getContent());
        Http::assertSentCount(2);
    }

    public function test_redirect_loop_is_capped(): void
    {
        Http::fake(['*' => Http::response('', 302, ['Location' => 'https://pps.whatsapp.net/loop.jpg'])]);

        $this->get_(self::AVATAR)->assertStatus(502);

        Http::assertSentCount(ImageProxyController::MAX_REDIRECTS + 1);
    }

    public function test_rejects_svg_html_and_oversized_bodies(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push('<svg onload="alert(1)"/>', 200, ['Content-Type' => 'image/svg+xml'])
            ->push('<html>', 200, ['Content-Type' => 'text/html'])
            ->push(str_repeat('a', ImageProxyController::MAX_BYTES + 1), 200, ['Content-Type' => 'image/jpeg'])
            ->push('x', 200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) (ImageProxyController::MAX_BYTES + 1)]),
        ]);

        $this->get_(self::AVATAR)->assertStatus(502);
        $this->get_(self::AVATAR)->assertStatus(502);
        $this->get_(self::AVATAR)->assertStatus(502);
        $this->get_(self::AVATAR)->assertStatus(502);
    }

    public function test_route_is_throttled(): void
    {
        $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/api/images/avatar', 'GET'));

        $this->assertContains('throttle:avatar', $route->gatherMiddleware());
        $this->assertNotNull(RateLimiter::limiter('avatar'));
    }
}
