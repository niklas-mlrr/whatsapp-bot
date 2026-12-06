<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regression: routes/web.php used to register its own POST /broadcasting/auth that fell
 * back to the first user, so anyone could get signatures for private chat channels.
 */
class BroadcastingAuthTest extends TestCase
{
    public function test_unauthenticated_request_cannot_authorize_a_private_channel(): void
    {
        $response = $this->postJson('/broadcasting/auth', [
            'socket_id' => '123.456',
            'channel_name' => 'private-chat.1',
        ]);

        $this->assertContains($response->status(), [401, 403]);
        $this->assertArrayNotHasKey('auth', $response->json() ?? []);
    }

    public function test_the_active_post_route_requires_sanctum(): void
    {
        $route = Route::getRoutes()->match(
            \Illuminate\Http\Request::create('/broadcasting/auth', 'POST')
        );

        $this->assertContains('auth:sanctum', $route->gatherMiddleware());
    }
}
