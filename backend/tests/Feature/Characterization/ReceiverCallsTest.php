<?php

namespace Tests\Feature\Characterization;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * The other dashboard actions that call the receiver: edit, delete, reactions (MessageStatusController)
 * and deleting a group chat (ChatController::destroy -> leave-group).
 */
class ReceiverCallsTest extends CharacterizationTestCase
{
    private const ALICE = '491701111111@s.whatsapp.net';
    private const GROUP = '120363000000000001@g.us';

    protected function setUp(): void
    {
        parent::setUp();

        $n = 0;
        Http::fake([
            self::RECEIVER . '/send-message' => function () use (&$n) {
                $n++;

                return Http::response(['success' => true, 'messageId' => "OUT$n"]);
            },
            self::RECEIVER . '/*' => Http::response(['success' => true]),
        ]);

        $admin = User::factory()->create(['name' => 'Admin', 'phone' => '491709999999']);
        Sanctum::actingAs($admin);
    }

    public function test_edit_delete_and_reactions(): void
    {
        $this->postJson('/api/messages', ['sender' => 'me', 'chat' => self::ALICE, 'type' => 'text', 'content' => 'eins'])->assertOk();
        $this->postJson('/api/messages', ['sender' => 'me', 'chat' => self::ALICE, 'type' => 'text', 'content' => 'zwei'])->assertOk();
        $this->webhook(['from' => self::ALICE, 'sender' => self::ALICE, 'chat' => self::ALICE, 'type' => 'text',
            'messageId' => 'IN1', 'body' => 'von Alice', 'messageTimestamp' => 1764590400])->assertOk();

        $responses = [
            'edit' => $this->putJson('/api/messages/1', ['content' => 'eins (bearbeitet)'])->json(),
            'delete' => $this->deleteJson('/api/messages/2')->json(),
            'react_own' => $this->postJson('/api/messages/1/reactions', ['user_id' => '1', 'reaction' => '👍'])->json(),
            'react_incoming' => $this->postJson('/api/messages/3/reactions', ['user_id' => '1', 'reaction' => '❤️'])->json(),
            'unreact' => $this->deleteJson('/api/messages/3/reactions/1')->json(),
        ];

        $this->assertMatchesSnapshot('receiver_calls/edit_delete_react', [
            'responses' => $responses,
            'receiver' => $this->receiverRequests(),
            'db' => $this->dbState(),
        ]);
    }

    public function test_only_members_can_delete_a_chat(): void
    {
        $this->webhook(['from' => self::ALICE, 'sender' => self::ALICE, 'chat' => self::GROUP, 'type' => 'text',
            'isGroup' => true, 'senderJid' => self::ALICE, 'messageId' => 'G1', 'body' => 'Gruppe',
            'messageTimestamp' => 1764590400])->assertOk();
        // ingestion attached the Admin; an outsider must not be able to delete via the old fallback
        Sanctum::actingAs(User::factory()->create(['name' => 'Outsider', 'phone' => '491708888888']));

        $this->deleteJson('/api/chats/1')->assertForbidden();

        $this->assertDatabaseHas('chats', ['id' => 1]);
        $this->assertSame([], $this->receiverRequests());
    }

    public function test_group_reaction_and_leaving_a_deleted_group(): void
    {
        $this->webhook(['from' => self::ALICE, 'sender' => self::ALICE, 'chat' => self::GROUP, 'type' => 'text',
            'isGroup' => true, 'senderJid' => self::ALICE, 'messageId' => 'G1', 'body' => 'Gruppe',
            'messageTimestamp' => 1764590400])->assertOk();

        $responses = [
            'react_group' => $this->postJson('/api/messages/1/reactions', ['user_id' => '1', 'reaction' => '👍'])->json(),
            'delete_chat' => $this->deleteJson('/api/chats/1')->json(),
        ];

        $this->assertMatchesSnapshot('receiver_calls/group', [
            'responses' => $responses,
            'receiver' => $this->receiverRequests(),
            'db' => $this->dbState(),
        ]);
    }
}
