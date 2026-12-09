<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Regression: the receiver sends coordinates as separate fields, which the webhook dropped, so
 * every location message was discarded and the dashboard's message.location was never filled.
 */
class LocationMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_location_from_the_receiver_reaches_the_dashboard_list(): void
    {
        config(['app.webhook_secret' => 's', 'broadcasting.default' => 'null']);
        $admin = User::factory()->create(['name' => 'Admin', 'phone' => '491709999999']);

        $this->withHeaders(['X-Webhook-Secret' => 's'])->postJson('/api/whatsapp/webhook', [
            'from' => '491701111111@s.whatsapp.net', 'chat' => '491701111111@s.whatsapp.net',
            'sender' => '491701111111@s.whatsapp.net', 'type' => 'location', 'body' => 'Brandenburger Tor',
            'latitude' => 52.5163, 'longitude' => 13.3777, 'name' => 'Brandenburger Tor',
            'address' => 'Pariser Platz', 'url' => '', 'messageTimestamp' => 1764590400, 'messageId' => 'LOC1',
        ])->assertOk();

        $chat = Chat::firstOrFail();
        $chat->users()->syncWithoutDetaching([$admin->id]);
        Sanctum::actingAs($admin);

        $message = $this->getJson("/api/chats/{$chat->id}/messages")->assertOk()->json('data.0');
        $this->assertSame('location', $message['type']);
        $this->assertSame('Brandenburger Tor', $message['content']);
        $this->assertEquals(
            ['latitude' => 52.5163, 'longitude' => 13.3777, 'name' => 'Brandenburger Tor', 'address' => 'Pariser Platz'],
            $message['location']
        );
    }

    public function test_location_without_coordinates_is_skipped(): void
    {
        config(['app.webhook_secret' => 's', 'broadcasting.default' => 'null']);
        User::factory()->create(['name' => 'Admin']);

        $this->withHeaders(['X-Webhook-Secret' => 's'])->postJson('/api/whatsapp/webhook', [
            'from' => '491701111111@s.whatsapp.net', 'chat' => '491701111111@s.whatsapp.net',
            'type' => 'location', 'body' => 'irgendwo', 'messageId' => 'LOC2',
        ])->assertOk();

        $this->assertDatabaseCount('whatsapp_messages', 0);
    }
}
