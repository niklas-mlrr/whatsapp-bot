<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regression: routes/web.php used to register its own POST /broadcasting/auth that fell
 * back to the first user, so anyone could get signatures for private chat channels.
 */
class BroadcastingAuthTest extends TestCase
{
    use RefreshDatabase;

    private function authorize(string $channel)
    {
        return $this->postJson('/broadcasting/auth', [
            'socket_id' => '123.456',
            'channel_name' => $channel,
        ]);
    }

    public function test_a_user_can_join_only_chats_they_belong_to(): void
    {
        $user = User::factory()->create();
        $mine = Chat::factory()->create();
        $mine->users()->attach($user);
        $foreign = Chat::factory()->create();
        Sanctum::actingAs($user);

        $this->authorize('private-chat.' . $mine->id)->assertOk()->assertJsonStructure(['auth']);
        $this->authorize('private-chat.' . $foreign->id)->assertForbidden();
    }

    public function test_logged_in_users_can_join_the_global_chats_and_contacts_channels(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->authorize('private-chats')->assertOk()->assertJsonStructure(['auth']);
        $this->authorize('private-contacts')->assertOk()->assertJsonStructure(['auth']);
    }

    public function test_unauthenticated_request_cannot_authorize_the_global_channels(): void
    {
        foreach (['private-chats', 'private-contacts'] as $channel) {
            $response = $this->authorize($channel);
            $this->assertContains($response->status(), [401, 403]);
            $this->assertArrayNotHasKey('auth', $response->json() ?? []);
        }
    }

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
