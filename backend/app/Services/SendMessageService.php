<?php

namespace App\Services;

use App\Exceptions\SendMessageFailed;
use App\Models\Chat;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Support\MimeTypes;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Dashboard -> WhatsApp: POST /api/messages after validation. Resolves sender and chat, stores
 * inline media, sends via the receiver and records the outgoing message once the receiver
 * accepted it. Failures throw SendMessageFailed with the JSON body and status to return.
 */
class SendMessageService
{
    public function __construct(
        private readonly ContactResolver $contacts,
        private readonly ReceiverClient $receiver,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data  validated by WhatsAppMessageController::store()
     */
    public function send(array $data): WhatsAppMessage
    {
        
        if (empty($data['sending_time'])) {
            $data['sending_time'] = now();
        }
        // Resolve sender and chat to IDs required by whatsapp_messages schema
        // 1) Resolve or create user by phone - safely
        $user = $this->contacts->resolveUser($data['sender']);
        
        // Create or update contact entry with profile info
        $this->contacts->upsertContact($data['sender'], $data['senderProfilePictureUrl'] ?? null, $data['senderBio'] ?? null);
        
        // Also update user profile for backward compatibility
        if (!empty($data['senderProfilePictureUrl']) || !empty($data['senderBio'])) {
            $updateData = [];
            if (!empty($data['senderProfilePictureUrl'])) {
                $updateData['profile_picture_url'] = $data['senderProfilePictureUrl'];
            }
            if (!empty($data['senderBio'])) {
                $updateData['bio'] = $data['senderBio'];
            }
            if (!empty($updateData)) {
                $user->update($updateData);
                Log::info('Updated user profile info', [
                    'user_id' => $user->id,
                    'phone' => $data['sender'],
                    'has_picture' => !empty($data['senderProfilePictureUrl']),
                    'has_bio' => !empty($data['senderBio'])
                ]);
            }
        }

        $chat = $this->resolveChat($data['chat'], $user);

        // Optional: attach user to chat (ignore if exists)
        try {
            if (!$chat->users()->where('chat_user.user_id', $user->id)->exists()) {
                $chat->users()->attach($user->id);
            }
        } catch (\Throwable $e) {
            // non-fatal
        }

        $mediaUrl = $this->storeInlineMedia($data['media'] ?? null, $data['mimetype'] ?? null);

        $metadata = $this->buildMetadata($data, $mediaUrl);

        // Send to receiver
        try {
            $receiverUrl = $this->receiver->url();

            if (empty($receiverUrl)) {
                Log::error('Receiver URL is not configured.');
                throw new SendMessageFailed([
                    'status' => 'error',
                    'message' => 'Receiver URL not configured',
                ], 500);
            }

            Log::info('Sending message to receiver', [
                'receiver_url' => $receiverUrl,
                'data' => $data
            ]);
            
            $sendPayload = $this->buildReceiverPayload($data, $user);

            Log::info('Sending payload to receiver', $this->redactMediaForLog($sendPayload));
            
            $response = $this->receiver->post('send-message', $sendPayload, 30);
            
            if (!$response->successful()) {
                $errorResponse = [
                    'status' => 'error',
                    'message' => 'Failed to send message to WhatsApp',
                    'receiver_status' => $response->status(),
                    'receiver_response' => $response->body(),
                ];
                
                Log::error('Failed to send message to receiver', $errorResponse + [
                    'receiver_url' => $receiverUrl,
                    'payload' => $this->redactMediaForLog($sendPayload),
                ]);
                
                throw new SendMessageFailed($errorResponse, 500);
            }
            
            // Get the WhatsApp message ID from the receiver response
            $receiverData = $response->json();
            $whatsappMessageId = $receiverData['messageId'] ?? null;
            
            // Add the WhatsApp message ID to metadata
            if ($whatsappMessageId) {
                $metadata['message_id'] = $whatsappMessageId;
            }
            
            $replyToMessageId = $this->replyToMessageId($data);

            // If we get here, the message was sent successfully to WhatsApp
            // Set status to 'delivered' since the receiver confirmed it was sent
            $message = WhatsAppMessage::create([
                'sender_id' => $user->id,
                'chat_id' => $chat->id,
                'reply_to_message_id' => $replyToMessageId,
                'type' => $data['type'],
                'status' => 'delivered', // Changed from 'sent' to 'delivered' since receiver confirmed delivery
                'content' => $data['content'] ?? '',
                'media_url' => $mediaUrl,
                'media_type' => $data['mimetype'] ?? null,
                'metadata' => $metadata,
            ]);
            
            // Keep the chat's last-message reference current for outgoing messages too
            try {
                $chat->updateLastMessage($message);
            } catch (\Throwable $e) {
                Log::warning('Failed to update last message for chat', ['chat_id' => $chat->id, 'error' => $e->getMessage()]);
            }

            // Load relationships for proper accessor functionality
            $message->load(['senderUser', 'replyToMessage.senderUser']);
            
            Log::info('Message created successfully', [
                'message_id' => $message->id,
                'metadata' => $message->metadata,
                'has_filename_in_metadata' => isset($message->metadata['filename'])
            ]);
            
            return $message;
        } catch (SendMessageFailed $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error sending message to receiver', [
                'exception' => $e->getMessage(),
                'receiver_url' => $receiverUrl ?? null,
                'payload' => $this->redactMediaForLog($sendPayload ?? null),
            ]);
            throw new SendMessageFailed(['status' => 'error', 'message' => 'Internal Server Error'], 500);
        }
    }

    /**
     * Create a configured HTTP client for the receiver service.
     * Handles timeout, headers, and optional TLS verification.
     */
    /**
     * Group JIDs (@g.us) and LIDs are looked up by metadata.whatsapp_id; phone numbers by their
     * digits, so "4917...", "+4917..." and "4917...@s.whatsapp.net" hit the same chat. Missing
     * chats are created.
     */
    private function resolveChat(string $chatJidRaw, User $user): Chat
    {
        // 2) Resolve or create chat by WhatsApp JID stored in metadata->whatsapp_id
        $chatJid = \App\Helpers\SecurityHelper::sanitizeJid($chatJidRaw) ?? $chatJidRaw;

        if (str_ends_with($chatJid, '@g.us')) {
            // Group chat: find by whatsapp_id
            $chat = Chat::where('is_group', true)
                ->where('metadata->whatsapp_id', $chatJid)
                ->first();

            if (!$chat) {
                // Create a minimal group chat so the message associates correctly
                $chat = Chat::create([
                    'name' => 'WhatsApp Group',
                    'is_group' => true,
                    'created_by' => $user->id,
                    'participants' => [],
                    'metadata' => [
                        'whatsapp_id' => $chatJid,
                        'created_by' => $user->id,
                    ],
                ]);
            }
        } else {
            // Direct chat handling
            $normalizedChatId = $chatJid;
            if (str_ends_with($normalizedChatId, '@lid')) {
                $chat = Chat::where('is_group', false)
                    ->where('metadata->whatsapp_id', $normalizedChatId)
                    ->first();
                
                if (!$chat) {
                    $chat = Chat::create([
                        'name' => $normalizedChatId,
                        'is_group' => false,
                        'created_by' => $user->id,
                        'participants' => [$normalizedChatId, 'me'],
                        'metadata' => [
                            'whatsapp_id' => $normalizedChatId,
                            'created_by' => $user->id,
                        ],
                    ]);
                }
            } else {
                // Direct chat handling: normalize to @s.whatsapp.net when needed
                if (preg_match('/^(\+?\d+)@$/', $normalizedChatId, $matches)) {
                    $normalizedChatId = ltrim($matches[1], '+') . '@s.whatsapp.net';
                } elseif (!str_contains($normalizedChatId, '@')) {
                    $normalizedChatId = ltrim($normalizedChatId, '+') . '@s.whatsapp.net';
                }

                // Extract phone number for flexible searching
                $phoneNumber = preg_replace('/@.*$/', '', $normalizedChatId);

                // Try to find existing chat by phone number (handles format variations)
                $chat = Chat::where('is_group', false)
                    ->get()
                    ->first(function($c) use ($phoneNumber) {
                        $metadata = is_string($c->metadata) ? json_decode($c->metadata, true) : $c->metadata;
                        if (!$metadata || !isset($metadata['whatsapp_id'])) {
                            return false;
                        }
                        $storedPhone = preg_replace('/@.*$/', '', $metadata['whatsapp_id']);
                        return $storedPhone === $phoneNumber;
                    });

                if (!$chat) {
                    // Format the phone number for display (e.g., "+4917646765869")
                    $displayName = '+' . $phoneNumber;

                    $chat = Chat::create([
                        'name' => $displayName,
                        'is_group' => false,
                        'created_by' => $user->id,
                        'participants' => [$normalizedChatId, 'me'],
                        'metadata' => [
                            'whatsapp_id' => $normalizedChatId,
                            'created_by' => $user->id,
                        ],
                    ]);
                }
            }
        }

        return $chat;
    }

    /**
     * The stored path for the message: base64 or data-URI media is written to uploads/;
     * URLs and paths from /api/upload are kept as they are.
     */
    private function storeInlineMedia(?string $media, ?string $mimetype): ?string
    {
        // Map media fields to schema (media_url/media_type)
        $mediaUrl = null;
        if (!empty($media)) {
            // Check if it's base64 data
            if (preg_match('/^[A-Za-z0-9+\/]+=*$/', $media) && strlen($media) > 100) {
                // It's base64 data without data URI prefix - decode and save
                try {
                    $decodedData = base64_decode($media, true);
                    if ($decodedData !== false) {
                        // Generate a unique filename
                        $extension = MimeTypes::extension($mimetype ?? 'application/octet-stream');
                        $filename = 'uploads/' . Str::random(40) . '.' . $extension;
                        
                        // Save to storage
                        Storage::disk('public')->put($filename, $decodedData);
                        $mediaUrl = $filename;
                        
                        Log::info('Saved base64 image to storage', [
                            'filename' => $filename,
                            'size' => strlen($decodedData)
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('Failed to decode and save base64 image', [
                        'error' => $e->getMessage(),
                        'data_length' => strlen($media)
                    ]);
                }
            }
            // Check if it's a data URI
            else if (str_starts_with($media, 'data:')) {
                // Extract base64 data from data URI
                if (preg_match('/^data:([^;]+);base64,(.+)$/', $media, $matches)) {
                    try {
                        $decodedData = base64_decode($matches[2], true);
                        if ($decodedData !== false) {
                            // Generate a unique filename
                            $extension = MimeTypes::extension($mimetype ?? $matches[1]);
                            $filename = 'uploads/' . Str::random(40) . '.' . $extension;
                            
                            // Save to storage
                            Storage::disk('public')->put($filename, $decodedData);
                            $mediaUrl = $filename;
                            
                            Log::info('Saved data URI image to storage', [
                                'filename' => $filename,
                                'size' => strlen($decodedData)
                            ]);
                        }
                    } catch (\Exception $e) {
                        Log::error('Failed to decode and save data URI image', [
                            'error' => $e->getMessage()
                        ]);
                    }
                }
            }
            // If it's already a full URL, keep as-is
            else if (filter_var($media, FILTER_VALIDATE_URL)) {
                $mediaUrl = $media;
            }
            // Otherwise assume it's a path (for messages sent from frontend)
            else {
                $mediaUrl = $media;
            }
        }

        return $mediaUrl;
    }

    private function buildMetadata(array $data, ?string $mediaUrl): array
    {
        $metadata = [
            'sender' => $data['sender'],
            'chat' => $data['chat'],
            'sending_time' => (string) $data['sending_time'],
        ];

        if ($mediaUrl) {
            $metadata['media_path'] = $mediaUrl;
        }

        if (!empty($data['filename'])) {
            $metadata['filename'] = $data['filename'];
        }

        if (!empty($data['size'])) {
            $metadata['file_size'] = $data['size'];
        }
        
        if ($data['type'] === 'poll' && !empty($data['pollData'])) {
            Log::info('Storing poll data', [
                'pollData' => $data['pollData'],
                'selectableOptionsCount' => $data['pollData']['selectableOptionsCount'] ?? 'NOT SET',
                'hasSelectableOptionsCount' => isset($data['pollData']['selectableOptionsCount'])
            ]);
            
            $metadata['poll_data'] = $data['pollData'];
            
            $metadata['poll_vote_counts'] = PollService::initialVoteCounts($data['pollData']);
        }
        
        Log::info('Message metadata prepared', [
            'metadata' => $metadata,
            'has_filename' => !empty($data['filename']),
            'filename_value' => $data['filename'] ?? 'not set'
        ]);

        return $metadata;
    }

    /**
     * Body for the receiver's /send-message: quoted-message data for replies, and local media
     * as a data URI. Throws a 400 SendMessageFailed for media that cannot be read.
     */
    private function buildReceiverPayload(array $data, User $user): array
    {
        $sendPayload = [
            'chat' => $data['chat'],
            'type' => $data['type'],
            'content' => $data['content'] ?? '',
            'media' => null,
            'mimetype' => $data['mimetype'] ?? null,
        ];

        if (!empty($data['filename'])) {
            $sendPayload['filename'] = $data['filename'];
        }

        if (!empty($data['size'])) {
            $sendPayload['size'] = $data['size'];
        }
        
        // Include poll data if this is a poll message
        if ($data['type'] === 'poll' && !empty($data['pollData'])) {
            $sendPayload['pollData'] = $data['pollData'];
        }
        
        // Include reply_to_message_id if this is a reply
        if (!empty($data['reply_to_message_id'])) {
            // Fetch the quoted message to get its WhatsApp message ID
            $quotedMessage = WhatsAppMessage::find($data['reply_to_message_id']);
            if ($quotedMessage && isset($quotedMessage->metadata['message_id'])) {
                $sendPayload['quoted_message_whatsapp_id'] = $quotedMessage->metadata['message_id'];
                $sendPayload['quoted_message_content'] = $quotedMessage->content ?? '';
                // Check if the quoted message was sent by the authenticated user
                $sendPayload['quoted_message_from_me'] = $quotedMessage->sender_id === $user->id;
                
                Log::info('Including quoted message data in payload', [
                    'quoted_db_id' => $data['reply_to_message_id'],
                    'quoted_whatsapp_id' => $quotedMessage->metadata['message_id'],
                    'quoted_from_me' => $sendPayload['quoted_message_from_me']
                ]);
            }
        }

        // If this is an image message, include the full path to the media
        $requiresMediaBase64 = in_array($data['type'], ['image', 'document', 'video', 'audio']);

        if ($requiresMediaBase64 && !empty($data['media'])) {
            Log::info('Processing media for outbound message', [
                'type' => $data['type'],
                'media' => $data['media'],
                'exists' => Storage::disk('public')->exists($data['media'])
            ]);

            if (filter_var($data['media'], FILTER_VALIDATE_URL)) {
                $sendPayload['media'] = $data['media'];
            } elseif (Storage::disk('public')->exists($data['media'])) {
                $filePath = Storage::disk('public')->path($data['media']);

                Log::info('Attempting to read file', [
                    'storage_path' => $filePath,
                    'relative_path' => $data['media']
                ]);

                if (!file_exists($filePath)) {
                    Log::error('File does not exist at path', ['path' => $filePath]);
                    throw new \Exception('File does not exist at path: ' . $filePath);
                }

                $fileContents = file_get_contents($filePath);
                $base64 = base64_encode($fileContents);
                $mimeType = $data['mimetype'] ?? mime_content_type($filePath) ?? 'application/octet-stream';
                $sendPayload['media'] = 'data:' . $mimeType . ';base64,' . $base64;

                Log::info('Converted local file to base64', [
                    'encoded_size' => strlen($base64),
                    'file' => basename($filePath),
                    'mime' => $mimeType,
                ]);
            }

            if (empty($sendPayload['media'])) {
                throw new SendMessageFailed([
                    'status' => 'error',
                    'message' => 'Invalid media file',
                    'media_path' => $data['media'],
                    'storage_exists' => Storage::disk('public')->exists($data['media'])
                ], 400);
            }

            Log::info('Prepared outbound media', ['type' => $data['type']]);
        }

        return $sendPayload;
    }

    /**
     * reply_to_message_id as given, else the message whose WhatsApp id matches quotedMessage.
     */
    private function replyToMessageId(array $data): ?int
    {
        // Handle quoted message from incoming WhatsApp messages
        $replyToMessageId = $data['reply_to_message_id'] ?? null;
        if (!$replyToMessageId && isset($data['quotedMessage']['quotedMessageId'])) {
            // Try to find the quoted message by its WhatsApp message ID
            $quotedWhatsAppId = $data['quotedMessage']['quotedMessageId'];
            $quotedMessage = WhatsAppMessage::where('metadata->message_id', $quotedWhatsAppId)->first();
            
            if ($quotedMessage) {
                $replyToMessageId = $quotedMessage->id;
                Log::info('Linked quoted message from WhatsApp', [
                    'quoted_whatsapp_id' => $quotedWhatsAppId,
                    'quoted_db_id' => $quotedMessage->id
                ]);
            } else {
                Log::warning('Could not find quoted message', [
                    'quoted_whatsapp_id' => $quotedWhatsAppId
                ]);
            }
        }

        return $replyToMessageId;
    }

    /**
     * Replace inline base64 media with a size marker so payloads can be logged
     * without writing whole files into the log.
     */
    private function redactMediaForLog(?array $payload): ?array
    {
        if (!is_array($payload) || !isset($payload['media']) || !is_string($payload['media'])) {
            return $payload;
        }

        if (str_starts_with($payload['media'], 'data:') || strlen($payload['media']) > 1024) {
            $payload['media'] = '[base64 media, ' . strlen($payload['media']) . ' chars]';
        }

        return $payload;
    }
}
