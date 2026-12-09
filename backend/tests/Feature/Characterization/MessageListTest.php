<?php

namespace Tests\Feature\Characterization;

use App\Models\Chat;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * GET /api/chats/{id}/messages and /messages/latest (ChatController), the dashboard's message lists.
 */
class MessageListTest extends CharacterizationTestCase
{
    private const ALICE = '491701111111@s.whatsapp.net';
    private const BOB = '491702222222@s.whatsapp.net';

    private User $admin;
    private Chat $chat;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            self::RECEIVER . '/get-poll-votes' => Http::response(['votes' => [
                ['voterJid' => self::ALICE, 'selectedOptions' => [1]],
            ]]),
            self::RECEIVER . '/send-message' => Http::sequence()
                ->push(['success' => true, 'messageId' => 'OUT1'])
                ->push(['success' => true, 'messageId' => 'OUT2']),
        ]);

        // The dashboard account, like prod: named "Admin", phone not a JID.
        $this->admin = User::factory()->create(['name' => 'Admin', 'phone' => '491709999999']);

        $base = ['from' => self::ALICE, 'sender' => self::ALICE, 'chat' => self::ALICE];
        $t = 1764590400;
        $this->webhook($base + ['type' => 'text', 'messageId' => 'A1', 'body' => 'Hallo *fett*', 'messageTimestamp' => $t])->assertOk();
        $this->chat = Chat::firstOrFail();
        // ingestion attaches the "first user" (Admin) itself; keep this idempotent
        $this->chat->users()->syncWithoutDetaching([$this->admin->id]);
        $this->travel(1)->minutes();

        $this->webhook($base + ['type' => 'image', 'messageId' => 'A2', 'body' => 'Bild', 'media' => $this->pngBase64(),
            'mimetype' => 'image/png', 'messageTimestamp' => $t + 60])->assertOk();
        $this->travel(1)->minutes();

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/messages', ['sender' => 'me', 'chat' => self::ALICE, 'type' => 'text', 'content' => 'Antwort',
            'reply_to_message_id' => 1])->assertOk();
        $this->travel(1)->minutes();

        $this->webhook(['from' => self::ALICE, 'chat' => self::ALICE, 'type' => 'reaction', 'reactedMessageId' => 'OUT1',
            'emoji' => '👍', 'sender' => self::ALICE, 'senderJid' => self::ALICE, 'messageTimestamp' => $t + 180, 'messageId' => 'A3'])->assertOk();
        $this->webhook($base + ['type' => 'poll', 'messageId' => 'A4', 'body' => 'Wann?', 'messageTimestamp' => $t + 180,
            'pollData' => ['name' => 'Wann?', 'options' => [['optionName' => 'Mo'], ['optionName' => 'Di']], 'selectableOptionsCount' => 1]])->assertOk();
        $this->webhook(['from' => self::ALICE, 'chat' => self::ALICE, 'type' => 'poll_update', 'messageId' => 'A5',
            'pollMessageId' => 'A4', 'selectedOptions' => [1]])->assertOk();
        $this->travel(1)->minutes();

        $this->webhook($base + ['type' => 'text', 'messageId' => 'A6', 'body' => 'wird gelöscht', 'messageTimestamp' => $t + 240])->assertOk();
        DB::table('whatsapp_messages')->where('content', 'wird gelöscht')->update(['deleted_at' => now()]);
        $this->webhook($base + ['type' => 'text', 'messageId' => 'A7', 'body' => 'Zitat', 'messageTimestamp' => $t + 240,
            'quotedMessage' => ['quotedMessageId' => 'A1', 'quotedContent' => 'Hallo *fett*', 'quotedSender' => self::ALICE]])->assertOk();
    }

    public function test_messages_page_and_cursor(): void
    {
        $chatId = $this->chat->id;

        $this->assertMatchesSnapshot('message_list/messages', [
            'all' => $this->getJson("/api/chats/$chatId/messages")->assertOk()->json(),
            'limit_2' => $this->getJson("/api/chats/$chatId/messages?limit=2")->assertOk()->json(),
            'before_4' => $this->getJson("/api/chats/$chatId/messages?before=4&limit=2")->assertOk()->json(),
        ]);
    }

    public function test_latest_messages(): void
    {
        $chatId = $this->chat->id;

        $this->assertMatchesSnapshot('message_list/latest', [
            'no_after' => $this->getJson("/api/chats/$chatId/messages/latest")->assertOk()->json(),
            'after_3' => $this->getJson("/api/chats/$chatId/messages/latest?after=3")->assertOk()->json(),
            'after_last' => $this->getJson("/api/chats/$chatId/messages/latest?after=999")->assertOk()->json(),
        ]);
    }

    public function test_access_by_a_user_who_is_not_a_member(): void
    {
        // Current behaviour: falls back to the "first user", then to any chat member (see ChatController).
        Sanctum::actingAs(User::factory()->create(['name' => 'Outsider', 'phone' => '491708888888']));
        $chatId = $this->chat->id;

        $this->assertMatchesSnapshot('message_list/non_member', [
            'messages_status' => $this->getJson("/api/chats/$chatId/messages?limit=1")->status(),
            'latest_status' => $this->getJson("/api/chats/$chatId/messages/latest?after=6")->status(),
            'latest_body' => $this->getJson("/api/chats/$chatId/messages/latest?after=6")->json(),
        ]);
    }

    public function test_chat_list(): void
    {
        $this->assertMatchesSnapshot('message_list/chats', $this->getJson('/api/chats')->assertOk()->json());
    }
}
