<?php

namespace Tests\Feature\Characterization;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Receiver -> POST /api/whatsapp/webhook -> WhatsAppMessageService::handle (queue is sync in tests).
 * Payload shapes follow receiver/src/messageHandler.js.
 */
class IngestionTest extends CharacterizationTestCase
{
    private const ALICE = '491701111111@s.whatsapp.net';
    private const BOB = '491702222222@s.whatsapp.net';
    private const BOB_LID = '150599471509579@lid';
    private const GROUP = '120363000000000001@g.us';

    private function text(string $from, string $chat, string $id, string $content, array $extra = []): array
    {
        return array_merge([
            'from' => $from,
            'sender' => $from,
            'chat' => $chat,
            'type' => 'text',
            'body' => $content,
            'messageId' => $id,
            'messageTimestamp' => 1764590400,
        ], $extra);
    }

    private function snapshot(string $name): void
    {
        $this->assertMatchesSnapshot('ingestion/' . $name, [
            'db' => $this->dbState(),
            'files' => collect(Storage::disk('public')->allFiles())->sort()->values()->all(),
            'receiver' => $this->receiverRequests(),
        ]);
    }

    public function test_direct_text_from_new_contact_with_profile(): void
    {
        $this->webhook($this->text(self::ALICE, self::ALICE, 'A1', 'Hallo', [
            'senderProfilePictureUrl' => 'https://pps.whatsapp.net/alice.jpg',
            'senderBio' => 'Hey there',
        ]))->assertOk();

        $this->snapshot('direct_text_new_contact');
    }

    public function test_duplicate_message_id_is_skipped_and_second_message_appends(): void
    {
        $this->webhook($this->text(self::ALICE, self::ALICE, 'A1', 'eins'))->assertOk();
        $this->webhook($this->text(self::ALICE, self::ALICE, 'A1', 'eins (doppelt)'))->assertOk();
        $this->webhook($this->text(self::ALICE, self::ALICE, 'A2', 'zwei'))->assertOk();

        $this->snapshot('duplicate_and_second');
    }

    public function test_group_text_from_two_members(): void
    {
        $this->webhook($this->text(self::ALICE, self::GROUP, 'G1', 'Hallo Gruppe', [
            'isGroup' => true, 'senderJid' => self::ALICE,
        ]))->assertOk();
        $this->webhook($this->text(self::BOB, self::GROUP, 'G2', 'Hi', [
            'isGroup' => true, 'senderJid' => self::BOB, 'senderLid' => self::BOB_LID,
        ]))->assertOk();

        $this->snapshot('group_text');
    }

    public function test_lid_sender_before_and_after_phone_is_known(): void
    {
        // First seen only by LID, then by phone with the LID attached.
        $this->webhook($this->text(self::BOB_LID, self::BOB_LID, 'L1', 'von lid', [
            'senderLid' => self::BOB_LID,
        ]))->assertOk();
        $this->webhook($this->text(self::BOB, self::BOB, 'L2', 'von phone', [
            'senderJid' => self::BOB, 'senderLid' => self::BOB_LID,
        ]))->assertOk();
        $this->webhook($this->text(self::BOB_LID, self::BOB_LID, 'L3', 'wieder lid', [
            'senderLid' => self::BOB_LID,
        ]))->assertOk();

        $this->snapshot('lid_sender');
    }

    public function test_media_messages(): void
    {
        $base = ['from' => self::ALICE, 'sender' => self::ALICE, 'chat' => self::ALICE, 'messageTimestamp' => 1764590400];

        $this->webhook($base + ['type' => 'image', 'messageId' => 'M1', 'body' => 'Bild',
            'media' => $this->pngBase64(), 'mimetype' => 'image/png'])->assertOk();
        $this->webhook($base + ['type' => 'audio', 'messageId' => 'M2',
            'media' => base64_encode('OggS-fake'), 'mimetype' => 'audio/ogg; codecs=opus', 'duration' => 7])->assertOk();
        $this->webhook($base + ['type' => 'document', 'messageId' => 'M3', 'body' => 'PDF',
            'media' => base64_encode('%PDF-1.4 fake'), 'mimetype' => 'application/pdf',
            'fileName' => 'Arbeitsblatt.pdf', 'mediaSize' => 13])->assertOk();
        $this->webhook($base + ['type' => 'video', 'messageId' => 'M4', 'body' => 'Video',
            'media' => base64_encode('fake-mp4'), 'mimetype' => 'video/mp4', 'duration' => 3])->assertOk();

        $this->snapshot('media');
    }

    public function test_location_as_the_receiver_sends_it(): void
    {
        // receiver/src/messageHandler.js handleLocationMessage(): body is the place name, coordinates
        // are separate fields (not validated by WhatsAppMessageRequest, so they never reach the service).
        $this->webhook([
            'from' => self::ALICE, 'chat' => self::ALICE, 'sender' => self::ALICE, 'type' => 'location',
            'body' => 'Shared Location', 'latitude' => 52.52, 'longitude' => 13.40, 'name' => 'Shared Location',
            'address' => '', 'url' => '', 'messageTimestamp' => 1764590400, 'messageId' => 'O1',
        ])->assertOk();

        $this->snapshot('location');
    }

    public function test_unsupported_type_is_skipped_without_retries(): void
    {
        $started = microtime(true);
        $this->webhook(['from' => self::ALICE, 'sender' => self::ALICE, 'chat' => self::ALICE, 'type' => 'sticker',
            'messageId' => 'U1', 'body' => '', 'messageTimestamp' => 1764590400])->assertOk();

        // Used to fail on the type enum and sleep through three retries (1+2+4 s).
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->snapshot('unsupported_type');
    }

    public function test_reply_links_quoted_message(): void
    {
        $this->webhook($this->text(self::ALICE, self::ALICE, 'R1', 'Frage?'))->assertOk();
        $this->webhook($this->text(self::ALICE, self::ALICE, 'R2', 'Antwort', [
            'quotedMessage' => ['quotedMessageId' => 'R1', 'quotedContent' => 'Frage?', 'quotedSender' => self::ALICE],
        ]))->assertOk();
        $this->webhook($this->text(self::ALICE, self::ALICE, 'R3', 'Antwort auf Unbekanntes', [
            'quotedMessage' => ['quotedMessageId' => 'NOPE', 'quotedContent' => '?', 'quotedSender' => self::ALICE],
        ]))->assertOk();

        $this->snapshot('reply');
    }

    public function test_reaction_added_changed_and_removed(): void
    {
        $this->webhook($this->text(self::ALICE, self::ALICE, 'X1', 'Reagier mal'))->assertOk();
        $reaction = fn (string $id, string $emoji) => [
            'from' => self::ALICE, 'chat' => self::ALICE, 'type' => 'reaction', 'reactedMessageId' => 'X1',
            'emoji' => $emoji, 'sender' => self::ALICE, 'senderJid' => self::ALICE,
            'messageTimestamp' => 1764590400, 'messageId' => $id,
        ];
        $this->webhook($reaction('X2', '👍'))->assertOk();
        $this->webhook($reaction('X3', '❤️'))->assertOk();
        $this->webhook($reaction('X4', ''))->assertOk();
        // array_merge, not +: the target must really be unknown
        $this->webhook(array_merge($reaction('X5', '😂'), ['reactedMessageId' => 'UNKNOWN']))->assertOk();

        $this->snapshot('reaction');
    }

    public function test_poll_and_vote_update(): void
    {
        Http::fake([
            self::RECEIVER . '/get-poll-votes' => Http::response(['votes' => [
                ['voterJid' => self::ALICE, 'selectedOptions' => [1]],
                ['voterJid' => self::BOB, 'selectedOptions' => [0, 1]],
            ]]),
        ]);

        $this->webhook([
            'from' => self::ALICE, 'sender' => self::ALICE, 'chat' => self::ALICE, 'type' => 'poll',
            'messageId' => 'P1', 'body' => 'Wann?', 'messageTimestamp' => 1764590400,
            'pollData' => ['name' => 'Wann?', 'options' => [['optionName' => 'Mo'], ['optionName' => 'Di']],
                'selectableOptionsCount' => 0],
        ])->assertOk();
        $this->webhook([
            'from' => self::ALICE, 'chat' => self::ALICE, 'type' => 'poll_update', 'messageId' => 'P2',
            'pollMessageId' => 'P1', 'selectedOptionIndex' => 1, 'selectedOptions' => [1],
        ])->assertOk();

        $this->snapshot('poll');
    }
}
