<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\User;
use App\Services\ChatResolver;
use App\Services\WebSocketService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Characterization\CharacterizationTestCase;

/**
 * ChatResolver: one chat lookup for webhook ingestion and dashboard send.
 * The receiver is faked; nothing is sent to WhatsApp.
 */
class ChatResolverTest extends CharacterizationTestCase
{
    private const ALICE = '491701111111@s.whatsapp.net';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['name' => 'Admin', 'phone' => '491709999999']);
        Http::fake([self::RECEIVER . '/*' => Http::response(['success' => true, 'messageId' => 'OUT1'])]);
    }

    public function test_phone_chats_match_by_number_whatever_the_format(): void
    {
        $resolver = app(ChatResolver::class);
        $chat = $resolver->create(self::ALICE, $this->admin->id, pendingApproval: false);

        foreach (['491701111111', '+491701111111', '491701111111@', '491701111111@c.us', self::ALICE] as $jid) {
            $this->assertSame($chat->id, $resolver->find($jid)?->id, $jid);
        }
        $this->assertNull($resolver->find('491702222222'));
    }

    public function test_group_and_lid_chats_match_exactly(): void
    {
        $resolver = app(ChatResolver::class);
        $group = $resolver->create('120363000000000001@g.us', $this->admin->id, pendingApproval: false);
        $lid = $resolver->create('150599471509579@lid', $this->admin->id, pendingApproval: false);

        $this->assertSame($group->id, $resolver->find('120363000000000001@g.us')?->id);
        $this->assertSame($lid->id, $resolver->find('150599471509579@lid')?->id);
        $this->assertNull($resolver->find('120363000000000002@g.us'));
        $this->assertSame(['name' => 'WhatsApp Group', 'participants' => []], $group->only('name', 'participants'));
        $this->assertSame(['150599471509579@lid', 'me'], $lid->participants);
    }

    public function test_send_to_a_chat_the_account_is_not_a_member_of_is_rejected(): void
    {
        $other = User::factory()->create(['name' => 'Other', 'phone' => '491708888888']);
        $chat = app(ChatResolver::class)->create(self::ALICE, $other->id, pendingApproval: false);
        $chat->users()->attach($other->id);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/messages', ['sender' => 'me', 'chat' => '+491701111111', 'type' => 'text', 'content' => 'x'])
            ->assertStatus(403);

        Http::assertNothingSent();
        $this->assertFalse($chat->users()->where('users.id', $this->admin->id)->exists());
        $this->assertSame(0, DB::table('whatsapp_messages')->count());
    }

    public function test_send_to_a_new_number_creates_an_approved_chat_and_announces_it(): void
    {
        $ws = $this->spy(WebSocketService::class);

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/messages', ['sender' => 'me', 'chat' => self::ALICE, 'type' => 'text', 'content' => 'Hallo'])
            ->assertSuccessful();

        $chat = Chat::sole();
        $this->assertFalse((bool) $chat->pending_approval);
        $this->assertSame([$this->admin->id], $chat->users()->pluck('users.id')->all());
        $ws->shouldHaveReceived('newChatCreated')->once();
    }

    public function test_incoming_message_creates_a_pending_chat_with_sender_and_dashboard_account(): void
    {
        $ws = $this->spy(WebSocketService::class);

        $this->webhook([
            'from' => self::ALICE, 'sender' => self::ALICE, 'chat' => self::ALICE, 'type' => 'text',
            'body' => 'Hallo', 'messageId' => 'A1', 'messageTimestamp' => 1764590400,
        ])->assertOk();

        $chat = Chat::sole();
        $this->assertTrue((bool) $chat->pending_approval);
        $alice = User::whereKeyNot($this->admin->id)->sole()->id;
        $rows = DB::table('chat_user')->where('chat_id', $chat->id)->orderBy('user_id')->get(['user_id', 'whatsapp_id']);
        $this->assertEqualsCanonicalizing([$this->admin->id, $alice], $rows->pluck('user_id')->all());
        // whatsapp_id was never stored by ingestion; kept that way (lid_mappings does the LID mapping)
        $this->assertSame([null, null], $rows->pluck('whatsapp_id')->all());
        $ws->shouldHaveReceived('newChatCreated')->once();
    }
}
