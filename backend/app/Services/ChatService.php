<?php

namespace App\Services;

use App\Models\Chat;
use App\Models\User;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\DB;

class ChatService
{
    /**
     * Get all chats for a user with formatted data.
     */
    public function getChatsForUser(?User $user): array
    {
        if (!$user) {
            $user = User::getFirstUser();
        }

        $chats = $this->fetchChatsForUserId($user->id);

        // If no chats found, try fallback user
        if (count($chats) === 0) {
            $fallback = DB::select("SELECT user_id FROM chat_user GROUP BY user_id ORDER BY MIN(created_at) ASC LIMIT 1");
            if (!empty($fallback)) {
                $fallbackUserId = $fallback[0]->user_id;
                $user = User::find($fallbackUserId) ?: $user;
                $chats = $this->fetchChatsForUserId($fallbackUserId);
            }
        }

        return $this->formatChats($chats, $user);
    }

    /**
     * Fetch chats for a specific user ID.
     */
    private function fetchChatsForUserId(int $userId): array
    {
        $likePattern = '%"' . $userId . '"%';

        return DB::select("
            SELECT
                c.id,
                c.name,
                c.is_group,
                c.updated_at,
                c.created_at,
                c.is_archived,
                c.is_muted,
                c.pending_approval,
                c.metadata,
                c.type,
                c.unread_count,
                c.participants,
                c.created_by,
                (
                    SELECT MAX(m.created_at)
                    FROM whatsapp_messages m
                    WHERE m.chat_id = c.id AND m.deleted_at IS NULL
                ) AS last_message_created_at
            FROM chats c
            LEFT JOIN chat_user cu ON c.id = cu.chat_id AND cu.user_id = ?
            WHERE (
                cu.user_id = ?
                OR c.created_by = ?
                OR (c.participants IS NOT NULL AND c.participants LIKE ?)
            )
            AND (c.is_archived = 0 OR c.is_archived IS NULL)
            ORDER BY COALESCE(last_message_created_at, c.created_at) DESC, c.id DESC
        ", [$userId, $userId, $userId, $likePattern]);
    }

    /**
     * Format chats for API response.
     */
    private function formatChats(array $chats, User $user): array
    {
        $formatted = [];

        // Preload contacts for all direct chats to avoid N+1 queries
        $phoneNumbers = [];
        foreach ($chats as $chat) {
            $participants = json_decode($chat->participants, true) ?? [];
            if (!$chat->is_group && !empty($participants[0])) {
                $phoneNumbers[] = $participants[0];
            }
        }

        $contactsByPhone = $this->loadContactsByPhone($user->id, $phoneNumbers);

        foreach ($chats as $chat) {
            $metadata = json_decode($chat->metadata, true) ?? [];
            $participants = json_decode($chat->participants, true) ?? [];

            $displayName = $this->formatDisplayName($chat->name, $metadata);
            $formattedParticipants = $this->formatParticipants($participants);
            $lastMessagePreview = $this->getLastMessagePreview($chat);

            // Compute avatar and contact info without model accessor queries
            $avatarUrl = $this->getAvatarUrl($chat, $metadata, $participants);
            $contactInfo = $this->getContactInfo($chat, $metadata, $participants, $contactsByPhone);

            $formatted[] = [
                'id' => $chat->id,
                'name' => $displayName,
                'original_name' => $metadata['whatsapp_id'] ?? $chat->name,
                'is_group' => $chat->is_group,
                'participants' => $formattedParticipants,
                'metadata' => $metadata,
                'avatar_url' => $avatarUrl,
                'contact_info' => $contactInfo,
                'contact_info_updated_at' => $contactInfo['updated_at'] ?? null,
                'updated_at' => $chat->updated_at,
                'created_at' => $chat->created_at,
                // Time of the newest message; the chat list is sorted by it
                'last_message_at' => $this->toIso8601($chat->last_message_created_at),
                'description' => null,
                'is_archived' => $chat->is_archived,
                'is_muted' => $chat->is_muted,
                'pending_approval' => (bool)($chat->pending_approval ?? false),
                'unread_count' => $chat->unread_count,
                'users' => [],
                'last_message' => null,
                'last_message_preview' => $lastMessagePreview,
            ];
        }

        return $formatted;
    }

    /**
     * Convert a raw DB datetime (app timezone) to ISO 8601 for reliable client-side parsing.
     */
    private function toIso8601(?string $value): ?string
    {
        if (!$value) {
            return null;
        }

        return \Illuminate\Support\Carbon::parse($value, config('app.timezone'))->toIso8601String();
    }

    /**
     * Load contacts by phone numbers to avoid N+1 queries.
     */
    private function loadContactsByPhone(int $userId, array $phoneNumbers): array
    {
        if (empty($phoneNumbers)) {
            return [];
        }

        $contacts = \App\Models\Contact::where('user_id', $userId)
            ->whereIn('phone', $phoneNumbers)
            ->get();

        $byPhone = [];
        foreach ($contacts as $contact) {
            $byPhone[$contact->phone] = $contact;
        }

        return $byPhone;
    }

    /**
     * Get avatar URL for a chat without triggering model accessors.
     */
    private function getAvatarUrl($chat, array $metadata, array $participants): ?string
    {
        if ($chat->is_group) {
            return $metadata['avatar_url'] ?? null;
        }

        // For direct chats, avatar comes from contact
        $phoneNumber = $participants[0] ?? null;
        if (!$phoneNumber) {
            return null;
        }

        // Avatar will be set from contact_info
        return null;
    }

    /**
     * Get contact info without triggering model accessors.
     */
    private function getContactInfo($chat, array $metadata, array $participants, array $contactsByPhone): array
    {
        if ($chat->is_group) {
            return [
                'profile_picture_url' => $metadata['profile_picture_url'] ?? null,
                'description' => $metadata['description'] ?? null,
                'type' => 'group',
            ];
        }

        $phoneNumber = $participants[0] ?? $metadata['whatsapp_id'] ?? null;
        if (!$phoneNumber) {
            return [
                'profile_picture_url' => null,
                'description' => null,
                'type' => 'unknown',
            ];
        }

        $contact = $contactsByPhone[$phoneNumber] ?? null;
        if ($contact) {
            return [
                'profile_picture_url' => $contact->profile_picture_url,
                'description' => $contact->bio,
                'type' => 'contact',
                'updated_at' => $contact->updated_at?->toIso8601String(),
            ];
        }

        return [
            'profile_picture_url' => null,
            'description' => null,
            'type' => 'unknown',
        ];
    }

    /**
     * Format display name for a chat.
     */
    private function formatDisplayName(string $name, array $metadata): string
    {
        if (isset($metadata['whatsapp_id']) && $name === $metadata['whatsapp_id']) {
            return $this->formatPhoneNumberForDisplay($name);
        }
        return $name;
    }

    /**
     * Format WhatsApp JID to display phone number.
     */
    private function formatPhoneNumberForDisplay(string $jid): string
    {
        if (!str_contains($jid, '@') || str_ends_with($jid, '@s.whatsapp.net')) {
            $phoneNumber = preg_replace('/@.*$/', '', $jid);
            if (preg_match('/^\d+$/', $phoneNumber)) {
                return '+' . $phoneNumber;
            }
        }
        return $jid;
    }

    /**
     * Format and clean participants list.
     */
    private function formatParticipants(array $participants): array
    {
        $clean = [];
        foreach ($participants as $participant) {
            if (!is_string($participant)) {
                continue;
            }

            $participantLower = strtolower($participant);
            if (str_contains($participantLower, 'promise') || str_contains($participantLower, '[object')) {
                continue;
            }

            if ($participant === 'me') {
                $clean[] = 'me';
            } else {
                $clean[] = preg_replace('/@.*$/', '', $participant);
            }
        }
        return $clean;
    }

    /**
     * Get last message preview for pending chats.
     */
    private function getLastMessagePreview($chat): ?string
    {
        if (!$chat->pending_approval) {
            return null;
        }

        $lastMsg = DB::selectOne("
            SELECT content, type, created_at
            FROM whatsapp_messages
            WHERE chat_id = ?
            ORDER BY created_at DESC
            LIMIT 1
        ", [$chat->id]);

        if (!$lastMsg) {
            return null;
        }

        $preview = $lastMsg->content;
        if ($lastMsg->type !== 'text') {
            $preview = ucfirst($lastMsg->type);
        }

        return strlen($preview) > 50 ? substr($preview, 0, 50) . '...' : $preview;
    }
}
