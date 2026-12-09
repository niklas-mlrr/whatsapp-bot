<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The dashboard's message lists (ChatController::messages() pages backwards, latestMessages()
 * polls forwards). One column list, one preload of receipts and poll votes, one formatter.
 * Soft-deleted messages are masked as type "deleted" with placeholder content.
 */
class ChatMessageQuery
{
    private const COLUMNS = "
        m.id,
        CASE WHEN m.deleted_at IS NOT NULL THEN '[Gelöschte Nachricht]' ELSE m.content END as content,
        m.sender_id,
        u.name as sender_name,
        u.profile_picture_url as sender_profile_picture_url,
        u.phone as sender_phone,
        m.chat_id,
        m.created_at,
        m.updated_at,
        m.delivered_at,
        m.read_at,
        m.read_by,
        m.deleted_at,
        m.edited_at,
        CASE WHEN m.deleted_at IS NOT NULL THEN 'deleted' ELSE m.type END as type,
        'inbound' as direction,
        m.status,
        m.media_url,
        m.media_type,
        m.metadata,
        m.reactions,
        m.reply_to_message_id
    ";

    public function isMember(?User $user, int|string $chatId): bool
    {
        return $user !== null
            && DB::table('chat_user')->where('chat_id', $chatId)->where('user_id', $user->id)->exists();
    }

    /**
     * is_from_me compares against the chat member with phone "me" if there is one, else the viewer.
     */
    public function currentUserId(int|string $chatId, User $viewer): int|string
    {
        $me = DB::selectOne("
            SELECT u.id
            FROM users u
            INNER JOIN chat_user cu ON cu.user_id = u.id
            WHERE cu.chat_id = ? AND u.phone = 'me'
            LIMIT 1
        ", [$chatId]);

        return $me ? $me->id : $viewer->id;
    }

    /**
     * Newest $limit messages, or the $limit before message $beforeId; oldest first.
     * An unknown $beforeId returns the newest page.
     */
    public function page(int|string $chatId, int|string $currentUserId, int $limit, ?int $beforeId = null): array
    {
        $before = $beforeId
            ? DB::selectOne('SELECT created_at FROM whatsapp_messages WHERE id = ? AND chat_id = ? LIMIT 1', [$beforeId, $chatId])
            : null;

        if ($before) {
            $rows = DB::select('SELECT ' . self::COLUMNS . '
                FROM whatsapp_messages m
                LEFT JOIN users u ON m.sender_id = u.id
                WHERE m.chat_id = ?
                  AND (m.created_at < ? OR (m.created_at = ? AND m.id < ?))
                ORDER BY m.created_at DESC, m.id DESC
                LIMIT ?', [$chatId, $before->created_at, $before->created_at, $beforeId, $limit]);
        } else {
            $rows = DB::select('SELECT ' . self::COLUMNS . '
                FROM whatsapp_messages m
                LEFT JOIN users u ON m.sender_id = u.id
                WHERE m.chat_id = ?
                ORDER BY m.created_at DESC, m.id DESC
                LIMIT ?', [$chatId, $limit]);
        }

        return $this->format(array_reverse($rows), $currentUserId);
    }

    /**
     * Up to $limit messages after message $afterId, oldest first; without $afterId the newest
     * $limit. An unknown $afterId returns nothing.
     */
    public function after(int|string $chatId, int|string $currentUserId, int $limit, int|string|null $afterId = null): array
    {
        if (!$afterId) {
            return $this->page($chatId, $currentUserId, $limit);
        }

        $after = DB::selectOne('SELECT created_at FROM whatsapp_messages WHERE id = ? AND chat_id = ? LIMIT 1', [$afterId, $chatId]);
        if (!$after) {
            return [];
        }

        $rows = DB::select('SELECT ' . self::COLUMNS . '
            FROM whatsapp_messages m
            LEFT JOIN users u ON m.sender_id = u.id
            WHERE m.chat_id = ?
              AND (m.created_at > ? OR (m.created_at = ? AND m.id > ?))
            ORDER BY m.created_at ASC, m.id ASC
            LIMIT ?', [$chatId, $after->created_at, $after->created_at, $afterId, $limit]);

        return $this->format($rows, $currentUserId);
    }

    /**
     * {latitude, longitude, name, address} for location messages (MessageItem.vue).
     */
    public static function location(?string $type, array $metadata): ?array
    {
        if ($type !== 'location' || !isset($metadata['latitude'], $metadata['longitude'])) {
            return null;
        }

        return [
            'latitude' => $metadata['latitude'],
            'longitude' => $metadata['longitude'],
            'name' => $metadata['name'] ?? null,
            'address' => $metadata['address'] ?? null,
        ];
    }

    private function format(array $rows, int|string $currentUserId): array
    {
        $messageIds = array_values(array_unique(array_map(fn ($row) => (int) $row->id, $rows)));
        $receiptStatusesByMessageId = [];
        $pollVotesByMessageId = [];

        if ($messageIds) {
            $placeholders = implode(',', array_fill(0, count($messageIds), '?'));

            foreach (DB::select("SELECT message_id, participant_id, delivered_at, read_at FROM message_receipts WHERE message_id IN ($placeholders)", $messageIds) as $r) {
                $receiptStatusesByMessageId[(int) $r->message_id][] = [
                    'participant_id' => (string) $r->participant_id,
                    'delivered_at' => $r->delivered_at,
                    'read_at' => $r->read_at,
                ];
            }

            foreach (DB::select("SELECT message_id, user_id, option_index, voted_at FROM poll_votes WHERE message_id IN ($placeholders)", $messageIds) as $vote) {
                $pollVotesByMessageId[(int) $vote->message_id][] = [
                    'user_id' => $vote->user_id,
                    'option_index' => $vote->option_index,
                    'voted_at' => $vote->voted_at,
                ];
            }
        }

        return array_map(fn ($m) => $this->formatMessage($m, $currentUserId, $pollVotesByMessageId, $receiptStatusesByMessageId), $rows);
    }

    private function formatMessage(object $m, int|string $currentUserId, array $pollVotesByMessageId, array $receiptStatusesByMessageId): array
    {
        // Decode metadata if it's a JSON string
        $metadata = is_string($m->metadata) ? json_decode($m->metadata, true) : [];
        if (!is_array($metadata)) {
            $metadata = [];
        }

        $readBy = [];
        if (isset($m->read_by)) {
            $readBy = is_string($m->read_by) ? json_decode($m->read_by, true) : $m->read_by;
            if (!is_array($readBy)) {
                $readBy = [];
            }
        }

        // Decode reactions if it's a JSON string
        $reactions = null;
        $reactionUsers = null;
        if (isset($m->reactions)) {
            $reactions = is_string($m->reactions) ? json_decode($m->reactions, true) : $m->reactions;
            if (!is_array($reactions)) {
                $reactions = null;
            } else {
                // Build reaction_users mapping: user_id => name or phone
                $reactionUsers = [];
                $userIds = array_keys($reactions);
                if (!empty($userIds)) {
                    // First, get the chat info to determine if it's a group chat
                    $chatInfo = DB::selectOne("SELECT is_group FROM chats WHERE id = ?", [$m->chat_id]);
                    $isGroupChat = $chatInfo && $chatInfo->is_group;

                    if ($isGroupChat) {
                        // For group chats, try to get contact names from chats table first
                        $users = DB::select("
                            SELECT u.id, u.name, u.phone, c.name as contact_name
                            FROM users u
                            LEFT JOIN chats c ON (
                                c.is_group = false 
                                AND c.participants LIKE CONCAT('%\"', u.phone, '\"%')
                            )
                            WHERE u.id IN (" . implode(',', array_map('intval', $userIds)) . ")
                        ");

                        foreach ($users as $user) {
                            $displayName = null;

                            // Prefer contact name from chats table if available and not a phone number
                            if ($user->contact_name && $user->contact_name !== $user->phone) {
                                $isPhoneNumber = preg_match('/^[+\d\s\-_@.]+$/', $user->contact_name);
                                if (!$isPhoneNumber) {
                                    $displayName = $user->contact_name;
                                }
                            }

                            // Fallback to user name if it's not a placeholder
                            if (!$displayName && $user->name && strtolower($user->name) !== 'whatsapp user' && strtolower($user->name) !== 'temporary user') {
                                $displayName = $user->name;
                            }

                            // Last resort: format phone number
                            if (!$displayName && $user->phone) {
                                $phone = preg_replace('/@.*$/', '', $user->phone);
                                $phone = preg_match('/^\d+$/', $phone) ? '+' . $phone : $phone;
                                $displayName = $phone;
                            }

                            $reactionUsers[(string)$user->id] = $displayName ?: 'Unknown';
                        }
                    } else {
                        // For individual chats, use the original logic
                        $users = DB::select("
                            SELECT id, name, phone
                            FROM users
                            WHERE id IN (" . implode(',', array_map('intval', $userIds)) . ")
                        ");
                        foreach ($users as $user) {
                            // Prefer name if it's not a placeholder, otherwise use formatted phone
                            if ($user->name && strtolower($user->name) !== 'whatsapp user' && strtolower($user->name) !== 'temporary user') {
                                $reactionUsers[(string)$user->id] = $user->name;
                            } elseif ($user->phone) {
                                // Format phone number: remove domain and add + prefix
                                $phone = preg_replace('/@.*$/', '', $user->phone);
                                $phone = preg_match('/^\d+$/', $phone) ? '+' . $phone : $phone;
                                $reactionUsers[(string)$user->id] = $phone;
                            } else {
                                $reactionUsers[(string)$user->id] = 'Unknown';
                            }
                        }
                    }
                }
            }
        }

        $pollVotes = $pollVotesByMessageId[(int) $m->id] ?? null;

        // Extract filename and size from metadata
        $filename = $metadata['filename'] ?? $metadata['original_name'] ?? null;
        $fileSize = $metadata['file_size'] ?? $metadata['size'] ?? null;

        // Extract mimetype - fallback to metadata if media_type is null
        $mimetype = $m->media_type ?? $metadata['original_mimetype'] ?? $metadata['mimetype'] ?? null;

        // Load quoted message if this is a reply
        $quotedMessage = null;
        if (!empty($m->reply_to_message_id)) {
            $quoted = DB::selectOne("
                SELECT m.id, m.content, m.type, m.sender_id, m.chat_id,
                    CASE 
                        WHEN u.name = 'WhatsApp User' THEN c.name
                        ELSE u.name
                    END as sender_name,
                    u.phone as sender
                FROM whatsapp_messages m
                LEFT JOIN users u ON m.sender_id = u.id
                LEFT JOIN chats c ON m.chat_id = c.id
                WHERE m.id = ?
                LIMIT 1
            ", [$m->reply_to_message_id]);

            if ($quoted) {
                $quotedSender = $quoted->sender ?? null;
                if (is_string($quotedSender)) {
                    $quotedSenderLower = strtolower($quotedSender);
                    if (str_contains($quotedSenderLower, 'promise') || str_contains($quotedSenderLower, '[object')) {
                        $quotedSender = null;
                    }
                }
                $quotedMessage = [
                    'id' => (string) $quoted->id,
                    'content' => $quoted->content,
                    'type' => $quoted->type,
                    'sender' => $quotedSender ?? 'Unknown',
                    'sender_name' => $quoted->sender_name,
                ];
            }
        }

        // Derive better sender name if placeholder
        $rawSenderName = $m->sender_name ?? null;
        $senderName = $rawSenderName;
        if (!$senderName || strtolower($senderName) === 'whatsapp user') {
            $senderName = $metadata['senderName']
                ?? $metadata['sender_name']
                ?? $metadata['name']
                ?? $metadata['displayName']
                ?? $metadata['pushName']
                ?? $rawSenderName;
        }

        // Derive sender avatar
        $senderAvatarUrl = $m->sender_profile_picture_url
            ?? ($metadata['senderProfilePictureUrl'] ?? ($metadata['sender_profile_picture_url'] ?? ($metadata['sender_avatar_url'] ?? ($metadata['profile_picture_url'] ?? null))));

        $senderPhone = $m->sender_phone ?? null;
        if (is_string($senderPhone)) {
            $senderPhoneLower = strtolower($senderPhone);
            if (str_contains($senderPhoneLower, 'promise') || str_contains($senderPhoneLower, '[object')) {
                $senderPhone = null;
            }
        }

        if (!$senderPhone && (is_string($senderName) && (strtolower($senderName) === 'whatsapp user' || strtolower($senderName) === 'temporary user'))) {
            $senderName = 'Unknown';
        }

        return [
            'id' => (string) $m->id,
            'content' => $m->content,
            'sender_id' => (string) $m->sender_id,
            'sender_name' => $senderName,
            'sender_phone' => $senderPhone,
            'chat_id' => (string) $m->chat_id,
            'created_at' => $m->created_at,
            'updated_at' => $m->updated_at,
            'delivered_at' => $m->delivered_at ?? null,
            'read_at' => $m->read_at ?? null,
            'read_by' => $readBy,
            'type' => $m->type,
            'direction' => $m->direction,
            'status' => $m->status ?? 'sent',
            'is_from_me' => ((string) $m->sender_id === (string) $currentUserId),
            'media' => $m->media_url ?? null,
            'mimetype' => $mimetype,
            'filename' => $filename,
            'size' => $fileSize,
            'metadata' => $metadata,
            'location' => self::location($m->type, $metadata),
            'reactions' => $reactions,
            'reaction_users' => $reactionUsers,
            'reply_to_message_id' => $m->reply_to_message_id ?? null,
            'quoted_message' => $quotedMessage,
            'sender_avatar_url' => $senderAvatarUrl,
            'poll_votes' => $pollVotes,
            'receipt_statuses' => $receiptStatusesByMessageId[(int) $m->id] ?? [],
        ];
    }
}
