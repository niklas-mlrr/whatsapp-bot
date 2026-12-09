<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\WebSocketService;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Tests\TestCase;

/**
 * Regression: WebSocketService used Broadcast::event('chat.X', name, data), which only fired a
 * plain string event, so nothing ever reached Reverb. These tests go through the real broadcast
 * dispatch path into a capturing driver and pin the channel and event names the dashboard listens
 * for (frontend/vue-project/src/services/websocket.ts).
 */
class WebSocketServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array{channels: string[], event: string, payload: array}> */
    public static array $sent = [];

    public static bool $fail = false;

    protected WebSocketService $service;

    protected function setUp(): void
    {
        parent::setUp();

        self::$sent = [];
        self::$fail = false;

        Broadcast::extend('capture', fn () => new class extends Broadcaster {
            public function auth($request) {}

            public function validAuthenticationResponse($request, $result) {}

            public function broadcast(array $channels, $event, array $payload = [])
            {
                if (WebSocketServiceTest::$fail) {
                    throw new BroadcastException('Reverb unreachable');
                }

                WebSocketServiceTest::$sent[] = [
                    'channels' => array_map(fn ($c) => (string) $c, $channels),
                    'event' => $event,
                    'payload' => $payload,
                ];
            }
        });

        config([
            'broadcasting.default' => 'capture',
            'broadcasting.connections.capture' => ['driver' => 'capture'],
        ]);

        $this->service = app(WebSocketService::class);
    }

    private function directChat(): array
    {
        $me = User::factory()->create();
        $other = User::factory()->create();
        $chat = Chat::factory()->create(['is_group' => false]);
        $chat->users()->attach([$me->id, $other->id]);

        $message = WhatsAppMessage::factory()->create([
            'chat_id' => $chat->id,
            'sender_id' => $me->id,
            'type' => 'text',
            'status' => 'sent',
            'content' => 'Hallo',
        ]);

        return [$chat, $message, $me, $other];
    }

    private function onlySent(): array
    {
        $this->assertCount(1, self::$sent, 'expected exactly one broadcast');

        return self::$sent[0];
    }

    public function test_new_message_is_pushed_as_message_sent_on_the_private_chat_channel(): void
    {
        [$chat, $message] = $this->directChat();

        $this->service->newMessage($message);

        $sent = $this->onlySent();
        $this->assertSame(['private-chat.' . $chat->id], $sent['channels']);
        $this->assertSame('message.sent', $sent['event']);
        $this->assertSame($message->id, $sent['payload']['message']['id']);
        $this->assertSame('Hallo', $sent['payload']['message']['content']);
    }

    public function test_status_update_is_pushed_as_message_read_with_the_reader(): void
    {
        [$chat, $message, , $other] = $this->directChat();
        $message->update(['status' => 'read', 'read_at' => now()]);

        $this->service->messageStatusUpdated($message->fresh());

        $sent = $this->onlySent();
        $this->assertSame(['private-chat.' . $chat->id], $sent['channels']);
        $this->assertSame('message.read', $sent['event']);
        $this->assertSame($message->id, $sent['payload']['message_id']);
        $this->assertSame('read', $sent['payload']['status']);
        $this->assertTrue($sent['payload']['is_read']);
        $this->assertSame($other->id, $sent['payload']['user_id']);
    }

    public function test_poll_update_is_pushed_as_poll_updated(): void
    {
        [$chat, $message] = $this->directChat();
        $message->update(['type' => 'poll', 'metadata' => ['poll_vote_counts' => ['0' => 1]]]);

        $this->service->messageUpdated($message->fresh());

        $sent = $this->onlySent();
        $this->assertSame('poll.updated', $sent['event']);
        $this->assertSame($message->id, $sent['payload']['message_id']);
        $this->assertSame([], $sent['payload']['poll_votes']);
        $this->assertSame(['poll_vote_counts' => ['0' => 1]], $sent['payload']['metadata']);
    }

    public function test_other_message_update_is_pushed_as_message_edited(): void
    {
        [$chat, $message] = $this->directChat();
        $message->update(['content' => 'Neu', 'edited_at' => now()]);

        $this->service->messageUpdated($message->fresh());

        $sent = $this->onlySent();
        $this->assertSame('message.edited', $sent['event']);
        $this->assertSame('Neu', $sent['payload']['content']);
        $this->assertNotNull($sent['payload']['edited_at']);
    }

    public function test_reaction_is_pushed_as_message_reaction(): void
    {
        [$chat, $message, $me] = $this->directChat();

        $this->service->messageReactionUpdated($message, $me->id, '👍', 'Niklas');

        $sent = $this->onlySent();
        $this->assertSame(['private-chat.' . $chat->id], $sent['channels']);
        $this->assertSame('message.reaction', $sent['event']);
        $this->assertSame(['id' => (string) $me->id, 'name' => 'Niklas'], $sent['payload']['user']);
        $this->assertTrue($sent['payload']['added']);
    }

    public function test_new_chat_and_contact_updates_go_to_private_global_channels(): void
    {
        $chat = Chat::factory()->create();
        $contact = Contact::create(['user_id' => User::factory()->create()->id, 'name' => 'Test', 'phone' => '491701234567']);

        $this->service->newChatCreated($chat);
        $this->service->contactUpdated($contact);

        $this->assertCount(2, self::$sent);
        $this->assertSame(['private-chats'], self::$sent[0]['channels']);
        $this->assertSame('chat.created', self::$sent[0]['event']);
        $this->assertSame(['private-contacts'], self::$sent[1]['channels']);
        $this->assertSame('contact.updated', self::$sent[1]['event']);
    }

    public function test_oversized_payload_is_skipped_instead_of_rejected_by_reverb(): void
    {
        [, $message] = $this->directChat();
        $message->update(['content' => str_repeat('x', WebSocketService::MAX_PAYLOAD_BYTES)]);

        $this->service->newMessage($message->fresh());

        $this->assertSame([], self::$sent);
    }

    public function test_a_failing_broadcaster_does_not_throw(): void
    {
        [, $message] = $this->directChat();
        self::$fail = true;

        $this->service->newMessage($message);
        $this->service->messageStatusUpdated($message);

        $this->assertSame([], self::$sent);
    }
}
