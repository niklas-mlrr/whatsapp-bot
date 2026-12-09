<?php

namespace Tests\Feature\Characterization;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * Dashboard -> POST /api/messages (WhatsAppMessageController::store) -> receiver /send-message,
 * plus /api/upload, /api/messages/{id}/vote and the store() reaction / poll_update branches.
 * Payloads follow frontend/vue-project/src/views/MessagesView.vue (sender is always "me").
 */
class SendTest extends CharacterizationTestCase
{
    private const ALICE = '491701111111@s.whatsapp.net';
    private const GROUP = '120363000000000001@g.us';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['name' => 'Admin', 'phone' => '491709999999']);
        Sanctum::actingAs($this->admin);
    }

    private function fakeReceiver(int $status = 200): void
    {
        $n = 0;
        Http::fake([
            self::RECEIVER . '/send-message' => function () use (&$n, $status) {
                $n++;

                return Http::response($status === 200 ? ['success' => true, 'messageId' => "OUT$n"] : ['error' => 'not connected'], $status);
            },
            self::RECEIVER . '/*' => Http::response(['success' => true]),
        ]);
    }

    private function send(array $payload)
    {
        return $this->postJson('/api/messages', ['sender' => 'me'] + $payload);
    }

    private function snapshot(string $name, array $responses): void
    {
        $this->assertMatchesSnapshot('send/' . $name, [
            'responses' => $responses,
            'receiver' => $this->receiverRequests(),
            'db' => $this->dbState(),
        ]);
    }

    public function test_text_to_new_number_existing_chat_and_group(): void
    {
        $this->fakeReceiver();

        $responses = [
            'new_number' => $this->send(['chat' => self::ALICE, 'type' => 'text', 'content' => 'Hallo'])->json(),
            'same_number_without_suffix' => $this->send(['chat' => '491701111111', 'type' => 'text', 'content' => 'nochmal'])->json(),
            'group' => $this->send(['chat' => self::GROUP, 'type' => 'text', 'content' => 'Gruppe'])->json(),
            'lid_chat' => $this->send(['chat' => '150599471509579@lid', 'type' => 'text', 'content' => 'lid'])->json(),
        ];

        $this->snapshot('text', $responses);
    }

    public function test_reply_poll_and_validation(): void
    {
        $this->fakeReceiver();

        $first = $this->send(['chat' => self::ALICE, 'type' => 'text', 'content' => 'Frage'])->json();
        $responses = [
            'first' => $first,
            'reply' => $this->send(['chat' => self::ALICE, 'type' => 'text', 'content' => 'Antwort', 'reply_to_message_id' => 1])->json(),
            'poll' => $this->send(['chat' => self::ALICE, 'type' => 'poll', 'content' => 'Wann?',
                'pollData' => ['name' => 'Wann?', 'options' => [['optionName' => 'Mo'], ['optionName' => 'Di']], 'selectableOptionsCount' => 1]])->json(),
            'missing_chat' => $this->send(['type' => 'text', 'content' => 'x'])->status(),
            'reply_to_unknown' => $this->send(['chat' => self::ALICE, 'type' => 'text', 'content' => 'x', 'reply_to_message_id' => 999])->status(),
        ];

        $this->snapshot('reply_poll_validation', $responses);
    }

    public function test_upload_then_send_image_and_document(): void
    {
        $this->fakeReceiver();

        $png = UploadedFile::fake()->createWithContent('foto.png', base64_decode($this->pngBase64()));
        $upload = $this->post('/api/upload', ['file' => $png], ['Accept' => 'application/json'])->json();
        $pdf = UploadedFile::fake()->createWithContent('blatt.pdf', '%PDF-1.4 fake');
        $uploadPdf = $this->post('/api/upload', ['file' => $pdf], ['Accept' => 'application/json'])->json();

        $responses = [
            'upload_png' => $upload,
            'upload_pdf' => $uploadPdf,
            'image' => $this->send(['chat' => self::ALICE, 'type' => 'image', 'content' => 'Bild',
                'media' => $upload['path'] ?? null, 'mimetype' => $upload['mimetype'] ?? null,
                'filename' => 'foto.png', 'size' => $upload['size'] ?? null])->json(),
            'document' => $this->send(['chat' => self::ALICE, 'type' => 'document', 'content' => '',
                'media' => $uploadPdf['path'] ?? null, 'mimetype' => 'application/pdf',
                'filename' => 'blatt.pdf', 'size' => 13])->json(),
            'image_missing_file' => $this->send(['chat' => self::ALICE, 'type' => 'image', 'content' => '',
                'media' => 'uploads/images/nope.png', 'mimetype' => 'image/png'])->json(),
        ];

        $this->snapshot('media', $responses);
    }

    public function test_receiver_failure(): void
    {
        $this->fakeReceiver(503);

        $response = $this->send(['chat' => self::ALICE, 'type' => 'text', 'content' => 'geht nicht']);

        $this->snapshot('receiver_failure', ['status' => $response->status(), 'body' => $response->json()]);
    }

    public function test_vote_on_poll(): void
    {
        $this->fakeReceiver();
        $this->send(['chat' => self::ALICE, 'type' => 'poll', 'content' => 'Wann?',
            'pollData' => ['name' => 'Wann?', 'options' => [['optionName' => 'Mo'], ['optionName' => 'Di']], 'selectableOptionsCount' => 1]])->assertOk();

        $responses = [
            'vote_1' => $this->postJson('/api/messages/1/vote', ['option_index' => 1])->json(),
            'vote_0' => $this->postJson('/api/messages/1/vote', ['option_index' => 0])->json(),
            'invalid' => $this->postJson('/api/messages/1/vote', ['option_index' => 5])->status(),
        ];

        $this->snapshot('vote', $responses);
    }

    public function test_store_reaction_and_poll_update_branches(): void
    {
        $this->fakeReceiver();
        $this->send(['chat' => self::ALICE, 'type' => 'text', 'content' => 'Hallo'])->assertOk();

        $responses = [
            'reaction' => $this->postJson('/api/messages', ['sender' => self::ALICE, 'chat' => self::ALICE, 'type' => 'reaction',
                'reactedMessageId' => 'OUT1', 'emoji' => '👍', 'senderJid' => self::ALICE])->json(),
            'reaction_unknown_message' => $this->postJson('/api/messages', ['sender' => self::ALICE, 'chat' => self::ALICE,
                'type' => 'reaction', 'reactedMessageId' => 'NOPE', 'emoji' => '👍'])->json(),
            'poll_update' => $this->postJson('/api/messages', ['sender' => self::ALICE, 'chat' => self::ALICE,
                'type' => 'poll_update', 'content' => ''])->json(),
        ];

        $this->snapshot('store_branches', $responses);
    }
}
