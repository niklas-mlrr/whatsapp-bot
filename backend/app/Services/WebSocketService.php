<?php

namespace App\Services;

use App\Http\Resources\WhatsAppMessageResource;
use App\Models\Chat;
use App\Models\Contact;
use App\Models\User;
use App\Models\WhatsAppMessage;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Log;

/**
 * Server push to the dashboard via Reverb.
 *
 * Every event is an anonymous broadcast on a private channel, sent synchronously
 * (no queue job) to the Reverb HTTP API configured in broadcasting.connections.reverb
 * (production: 127.0.0.1:8080 over http). The event names must match the listeners in
 * frontend/vue-project/src/services/websocket.ts. A failed push is logged and never
 * thrown: MessageList.vue also polls, so a lost push only delays the update.
 */
class WebSocketService
{
    /**
     * Reverb rejects HTTP API requests above reverb.servers.reverb.max_request_size
     * (10,000 bytes); the payload is JSON-encoded twice inside that request.
     */
    public const MAX_PAYLOAD_BYTES = 8000;

    public function newMessage(WhatsAppMessage $message): void
    {
        $this->push(
            'chat.' . $message->chat_id,
            'message.sent',
            fn () => ['message' => (new WhatsAppMessageResource($message))->resolve()],
            ['message_id' => $message->id],
        );
    }

    /**
     * Delivery/read status of a message ("message.read" on the frontend).
     */
    public function messageStatusUpdated(WhatsAppMessage $message, ?string $participantId = null): void
    {
        $this->push('chat.' . $message->chat_id, 'message.read', function () use ($message, $participantId) {
            $readerUserId = $participantId;

            if ($readerUserId === null) {
                // In a direct chat the reader is the participant who did not send the message.
                $chat = $message->chatRelation;
                if ($chat && !$chat->is_group) {
                    $readerUserId = $chat->users->firstWhere('id', '!=', $message->sender_id)?->id;
                }
            }

            return [
                'message_id' => $message->id,
                'chat_id' => $message->chat_id,
                'status' => $message->status,
                'delivered_at' => $message->delivered_at?->toIso8601String(),
                'read_at' => $message->read_at?->toIso8601String(),
                'is_read' => (bool) $message->read_at,
                'user_id' => $readerUserId,
                'participant_id' => $participantId,
            ];
        }, ['message_id' => $message->id, 'status' => $message->status]);
    }

    /**
     * Poll messages push their votes ("poll.updated"); any other message its new content ("message.edited").
     */
    public function messageUpdated(WhatsAppMessage $message): void
    {
        if ($message->type === 'poll') {
            $this->push('chat.' . $message->chat_id, 'poll.updated', fn () => [
                'message_id' => $message->id,
                'chat_id' => $message->chat_id,
                'poll_votes' => $message->pollVotes->map(fn ($vote) => [
                    'user_id' => $vote->user_id,
                    'option_index' => $vote->option_index,
                    'voted_at' => $vote->voted_at?->toIso8601String(),
                ])->values()->all(),
                'metadata' => $message->metadata,
            ], ['message_id' => $message->id]);

            return;
        }

        $this->push('chat.' . $message->chat_id, 'message.edited', fn () => [
            'message_id' => $message->id,
            'chat_id' => $message->chat_id,
            'content' => $message->content,
            // edited_at has no datetime cast
            'edited_at' => $message->edited_at
                ? Carbon::parse($message->edited_at)->toIso8601String()
                : $message->updated_at?->toIso8601String(),
        ], ['message_id' => $message->id]);
    }

    public function messageReactionUpdated(WhatsAppMessage $message, int $userId, ?string $reaction, ?string $userName = null): void
    {
        $this->push('chat.' . $message->chat_id, 'message.reaction', function () use ($message, $userId, $reaction, $userName) {
            if ($userName === null && ($user = User::find($userId))) {
                if ($user->name && strtolower($user->name) !== 'whatsapp user') {
                    $userName = $user->name;
                } elseif ($user->phone) {
                    $phone = preg_replace('/@.*$/', '', $user->phone);
                    $userName = preg_match('/^\d+$/', $phone) ? '+' . $phone : $phone;
                }
            }

            return [
                'message_id' => $message->id,
                'chat_id' => $message->chat_id,
                'user' => [
                    'id' => (string) $userId,
                    'name' => $userName ?? (string) $userId,
                ],
                'reaction' => $reaction,
                'added' => !empty($reaction),
                'timestamp' => now()->toIso8601String(),
            ];
        }, ['message_id' => $message->id, 'user_id' => $userId]);
    }

    /**
     * No dashboard listener yet; private channel "chats" (any logged-in user, see routes/channels.php).
     */
    public function newChatCreated(Chat $chat): void
    {
        $this->push('chats', 'chat.created', fn () => [
            'chat' => [
                'id' => $chat->id,
                'name' => $chat->name,
                'pending_approval' => $chat->pending_approval,
                'is_group' => $chat->is_group,
                'created_at' => $chat->created_at?->toIso8601String(),
            ],
        ], ['chat_id' => $chat->id]);
    }

    /**
     * No dashboard listener yet; private channel "contacts" (any logged-in user, see routes/channels.php).
     */
    public function contactUpdated(Contact $contact): void
    {
        $this->push('contacts', 'contact.updated', fn () => [
            'contact' => [
                'id' => $contact->id,
                'phone' => $contact->phone,
                'name' => $contact->name,
                'profile_picture_url' => $contact->profile_picture_url,
                'bio' => $contact->bio,
                'updated_at' => $contact->updated_at?->toIso8601String(),
            ],
        ], ['contact_id' => $contact->id]);
    }

    /**
     * Broadcast one event on a private channel now. Never throws.
     *
     * @param  callable(): array<string, mixed>  $payload  built lazily so its errors are caught too
     * @param  array<string, mixed>  $logContext
     */
    protected function push(string $channel, string $event, callable $payload, array $logContext = []): void
    {
        $context = ['channel' => $channel, 'event' => $event] + $logContext;

        try {
            $data = $payload();

            $size = strlen(json_encode($data, JSON_PARTIAL_OUTPUT_ON_ERROR));
            if ($size > self::MAX_PAYLOAD_BYTES) {
                Log::channel('whatsapp')->warning('WebSocket push skipped: payload too large', $context + ['bytes' => $size]);

                return;
            }

            Broadcast::on(new PrivateChannel($channel))
                ->as($event)
                ->with($data)
                ->sendNow();
        } catch (\Throwable $e) {
            Log::channel('whatsapp')->error('WebSocket push failed', $context + [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
