<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * Every route needs Sanctum auth or the webhook secret, except an explicit allowlist.
 * Debug routes and a hand-written /broadcasting/auth once slipped through because no
 * test looked at the route table (2026-12 hardening, phases 0 and 3).
 */
class RouteAuthTest extends TestCase
{
    /** "METHOD uri" => why it may stay public */
    private const PUBLIC_ROUTES = [
        'POST api/login' => 'login itself; throttle:login + fail2ban',
        'GET api/images/avatar' => '<img> cannot send the bearer token; host allowlist + throttle:avatar',
        'GET sanctum/csrf-cookie' => 'Sanctum default, sets a cookie only',
        'GET up' => 'health check',
    ];

    private function isProtected(Route $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            if (str_starts_with($middleware, 'auth:') || $middleware === 'verify.webhook'
                || str_starts_with($middleware, \Illuminate\Auth\Middleware\Authenticate::class)
                || $middleware === \App\Http\Middleware\VerifyWebhookSecret::class) {
                return true;
            }
        }

        return false;
    }

    public function test_every_route_is_authenticated_or_allowlisted(): void
    {
        $unprotected = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if ($this->isProtected($route)) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $key = $method.' '.$route->uri();
                if (! array_key_exists($key, self::PUBLIC_ROUTES)) {
                    $unprotected[] = $key;
                }
            }
        }

        $this->assertSame([], $unprotected, 'Routes without auth:sanctum or verify.webhook');
    }

    public function test_no_debug_routes_are_registered(): void
    {
        $debug = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (preg_match('/(^|\/)(test|debug)[-_\/]|(^|\/)(test|debug)$|websocket-test|check-auth|csrf-token/', $route->uri())) {
                $debug[] = $route->uri();
            }
        }

        $this->assertSame([], $debug);
    }

    public function test_allowlisted_routes_still_exist(): void
    {
        $existing = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            foreach ($route->methods() as $method) {
                $existing[$method.' '.$route->uri()] = true;
            }
        }

        foreach (array_keys(self::PUBLIC_ROUTES) as $key) {
            $this->assertArrayHasKey($key, $existing, "Stale allowlist entry: $key");
        }
    }
}
