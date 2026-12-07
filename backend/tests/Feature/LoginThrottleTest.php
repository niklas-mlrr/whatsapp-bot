<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * One shared password: the login route needs a per-IP and a global limit.
 */
class LoginThrottleTest extends TestCase
{
    public function test_login_route_uses_the_named_limiter(): void
    {
        $route = Route::getRoutes()->match(Request::create('/api/login', 'POST'));

        $this->assertContains('throttle:login', $route->gatherMiddleware());
    }

    public function test_login_limiter_has_per_ip_and_global_keys(): void
    {
        $request = Request::create('/api/login', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7']);
        $limits = (RateLimiter::limiter('login'))($request);

        $keys = array_map(fn ($l) => $l->key, $limits);
        $this->assertContains('login:ip:203.0.113.7', $keys);
        $this->assertContains('login:global', $keys);
    }

    public function test_global_limit_stops_a_distributed_guess(): void
    {
        // 21 attempts from 21 IPs: the per-IP limit never triggers, the global one must
        $statuses = [];
        for ($i = 1; $i <= 21; $i++) {
            $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.$i"])
                ->postJson('/api/login', [])->status();
        }

        $this->assertSame(422, $statuses[0]); // validation error, no DB needed
        $this->assertSame(429, end($statuses));
    }
}
