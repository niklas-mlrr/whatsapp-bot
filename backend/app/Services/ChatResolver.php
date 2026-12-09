<?php

namespace App\Services;

use App\Helpers\SecurityHelper;
use App\Models\Chat;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * The one place that turns a WhatsApp chat JID into a Chat. Used by webhook ingestion
 * (WhatsAppMessageService) and by the dashboard send path (SendMessageService).
 *
 * - groups (@g.us) and LID chats (@lid) match metadata->whatsapp_id exactly
 * - phone chats match by number, whatever the stored domain; "49170..." and "+49170...@" become
 *   "49170...@s.whatsapp.net"
 * - new chats are announced over WebSocket; incoming ones wait for approval in the dashboard
 *
 * Membership stays with the callers (ensureMember / attachDashboardAccount).
 */
class ChatResolver
{
    public function __construct(private readonly WebSocketService $webSocketService)
    {
    }

    public function find(string $jid): ?Chat
    {
        $jid = $this->normalize($jid);

        if (str_ends_with($jid, '@g.us') || str_ends_with($jid, '@lid')) {
            return Chat::where('is_group', str_ends_with($jid, '@g.us'))
                ->where('metadata->whatsapp_id', $jid)
                ->first();
        }

        $phoneNumber = preg_replace('/@.*$/', '', $jid);

        return Chat::where('is_group', false)
            ->get()
            ->first(function ($c) use ($phoneNumber) {
                $metadata = is_string($c->metadata) ? json_decode($c->metadata, true) : $c->metadata;
                if (!$metadata || !isset($metadata['whatsapp_id'])) {
                    return false;
                }

                return preg_replace('/@.*$/', '', $metadata['whatsapp_id']) === $phoneNumber;
            });
    }

    /**
     * @param  bool  $pendingApproval  true for chats started by an incoming message
     */
    public function create(string $jid, int|string $createdBy, bool $pendingApproval): Chat
    {
        $jid = $this->normalize($jid);
        $isGroup = str_ends_with($jid, '@g.us');

        $attributes = [
            'name' => match (true) {
                $isGroup => 'WhatsApp Group',
                str_ends_with($jid, '@lid') => $jid,
                default => '+' . preg_replace('/@.*$/', '', $jid),
            },
            'is_group' => $isGroup,
            'created_by' => $createdBy,
            'participants' => $isGroup ? [] : [$jid, 'me'],
            'metadata' => [
                'whatsapp_id' => $jid,
                'created_by' => $createdBy,
            ],
        ];
        if ($pendingApproval) {
            $attributes['pending_approval'] = true;
        }

        $chat = Chat::create($attributes);

        Log::channel('whatsapp')->info($isGroup ? 'Created new group chat' : 'Created new direct chat', [
            'chat_id' => $chat->id,
            'whatsapp_id' => $jid,
            'pending_approval' => $pendingApproval,
        ]);

        $this->webSocketService->newChatCreated($chat);

        return $chat;
    }

    public function findOrCreate(string $jid, int|string $createdBy, bool $pendingApproval): Chat
    {
        return $this->find($jid) ?? $this->create($jid, $createdBy, $pendingApproval);
    }

    public function ensureMember(Chat $chat, int|string $userId): void
    {
        if (!$chat->users()->where('chat_user.user_id', $userId)->exists()) {
            $chat->users()->attach($userId);
        }
    }

    /**
     * Incoming chats only show up in the dashboard if its account is a member.
     */
    public function attachDashboardAccount(Chat $chat): void
    {
        try {
            $account = User::dashboardAccount();
            if (!$chat->users()->where('chat_user.user_id', $account->id)->exists()) {
                $chat->users()->attach($account->id);
                Log::channel('whatsapp')->info('Attached dashboard account to chat', [
                    'chat_id' => $chat->id,
                    'user_id' => $account->id,
                ]);
            }
        } catch (\Throwable $e) {
            Log::channel('whatsapp')->warning('Failed attaching dashboard account to chat (non-fatal)', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function normalize(string $jid): string
    {
        $jid = SecurityHelper::sanitizeJid($jid) ?? $jid;

        if (str_ends_with($jid, '@g.us') || str_ends_with($jid, '@lid')) {
            return $jid;
        }
        if (preg_match('/^(\+?\d+)@$/', $jid, $matches)) {
            return ltrim($matches[1], '+') . '@s.whatsapp.net';
        }
        if (!str_contains($jid, '@')) {
            return ltrim($jid, '+') . '@s.whatsapp.net';
        }

        return $jid;
    }
}
