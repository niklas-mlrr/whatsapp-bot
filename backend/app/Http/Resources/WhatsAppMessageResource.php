<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class WhatsAppMessageResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mediaPath = $this->media
            ?? $this->media_url
            ?? ($this->metadata['media_path'] ?? null);

        $mediaUrl = self::publicUrl($mediaPath);
        
        // Ensure metadata is an array (it should be cast automatically, but be explicit)
        $metadata = is_array($this->metadata) ? $this->metadata : [];
        
        // Generate thumbnail URL if available
        $thumbnailUrl = self::publicUrl($metadata['thumbnail_path'] ?? null);
        
        // Extract media metadata
        $mediaMetadata = [];
        if (!empty($metadata['media_metadata'])) {
            $mediaMetadata = $metadata['media_metadata'];
        }
        
        // Determine if the message is from the current user
        $isFromCurrentUser = $request->user() && $this->sender_id === $request->user()->id;
        
        // Extract filename from metadata
        $filename = $metadata['filename'] ?? $metadata['original_name'] ?? null;
        $fileSize = $metadata['file_size'] ?? $metadata['size'] ?? $this->media_size ?? null;
        
        // Extract mimetype - fallback to metadata if media_type column is null
        $mimetype = $this->media_type ?? $metadata['original_mimetype'] ?? $metadata['mimetype'] ?? null;
        
        // Log for debugging
        if ($this->type === 'document' || $this->type === 'video' || $this->type === 'audio') {
            \Log::debug('WhatsAppMessageResource: Processing file message', [
                'message_id' => $this->id,
                'type' => $this->type,
                'metadata' => $this->metadata,
                'extracted_filename' => $filename,
                'extracted_size' => $fileSize,
                'media_type_column' => $this->media_type,
                'extracted_mimetype' => $mimetype
            ]);
        }
        
        // Check if message is soft-deleted
        $isDeleted = !is_null($this->deleted_at);

        $sender = $this->sender;
        if (is_string($sender)) {
            $senderLower = strtolower($sender);
            if (str_contains($senderLower, 'promise') || str_contains($senderLower, '[object')) {
                $sender = null;
            }
        }

        $senderName = $this->sender_name;
        if ($sender === null && is_string($senderName)) {
            $sn = strtolower(trim($senderName));
            if ($sn === 'whatsapp user' || $sn === 'temporary user') {
                $senderName = 'Unknown';
            }
        }
        
        return [
            // Core message data
            'id' => $this->id,
            'sender_id' => $this->sender_id,
            'sender' => $sender,
            'sender_name' => $senderName,
            'chat_id' => $this->chat_id,
            'chat' => $this->chat,
            'type' => $isDeleted ? 'deleted' : $this->type,
            'content' => $isDeleted ? '[Gelöschte Nachricht]' : $this->content,
            'mimetype' => $mimetype,
            'location' => \App\Services\ChatMessageQuery::location($this->type, $metadata),
            'sending_time' => $this->sending_time?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            
            // Message status
            'direction' => $this->direction,
            'status' => $this->status,
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
            'read_by' => $this->read_by ?? [],
            'is_read' => (bool) $this->read_at,
            'is_from_me' => $isFromCurrentUser,
            
            // File information (for documents, videos, audio)
            'filename' => $filename,
            'size' => $fileSize,
            
            // Media information
            'media' => $this->when($mediaPath || $mediaUrl || $thumbnailUrl, [
                'path' => $mediaPath,
                'url' => $mediaUrl,
                'thumbnail_url' => $thumbnailUrl,
                'metadata' => $mediaMetadata,
            ]),
            
            // Reactions and metadata
            'reactions' => $this->reactions ?? [],
            'metadata' => $this->metadata ?? [],
            
            // Poll votes (for tracking user votes)
            'poll_votes' => $this->when($this->type === 'poll', function () {
                return $this->pollVotes->map(function ($vote) {
                    return [
                        'user_id' => $vote->user_id,
                        'option_index' => $vote->option_index,
                        'voted_at' => $vote->voted_at?->toIso8601String(),
                    ];
                });
            }),
            
            // Reply/Quote information
            'reply_to_message_id' => $this->reply_to_message_id,
            'quoted_message' => $this->quoted_message,
            
            // Relationships
            'sender_info' => $this->whenLoaded('senderUser', function () {
                $phone = $this->senderUser->phone;
                if (is_string($phone)) {
                    $phoneLower = strtolower($phone);
                    if (str_contains($phoneLower, 'promise') || str_contains($phoneLower, '[object')) {
                        $phone = null;
                    }
                }
                return [
                    'id' => $this->senderUser->id,
                    'name' => $this->senderUser->name,
                    'avatar' => $this->senderUser->avatar_url,
                    'phone' => $phone,
                ];
            }),
        ];
    }

    /**
     * Get any additional data that should be returned with the resource array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function with($request)
    {
        return [
            'meta' => [
                'version' => '1.0.0',
                'api_version' => '1.0',
                'timestamp' => now()->toIso8601String(),
            ],
        ];
    }

    /**
     * URL for a stored media path: absolute URLs pass through (checked by scheme, not
     * FILTER_VALIDATE_URL, which rejects stored names with spaces such as old
     * "x.ogg; codecs=opus" voice notes); relative paths resolve on the public disk.
     * S3 is consulted only when it is the default disk: the S3 Flysystem adapter is
     * not installed, and touching the disk without it throws.
     */
    public static function publicUrl(?string $path): ?string
    {
        if (!$path) {
            return null;
        }

        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        if (Storage::disk('public')->exists($path)) {
            return asset('storage/' . $path);
        }

        if (config('filesystems.default') === 's3' && Storage::disk('s3')->exists($path)) {
            return Storage::disk('s3')->url($path);
        }

        return null;
    }
}
