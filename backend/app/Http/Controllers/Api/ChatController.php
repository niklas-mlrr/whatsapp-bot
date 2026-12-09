<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Chat;
use App\Models\LidMapping;
use App\Models\User;
use App\Services\ChatMessageQuery;
use App\Services\ChatService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ChatController extends Controller
{
    protected ChatService $chatService;

    public function __construct(ChatService $chatService)
    {
        $this->chatService = $chatService;
    }

    /**
     * Get all chats for the authenticated user.
     */
    public function index(Request $request)
    {
        try {
            $user = $request->user() ?: User::getFirstUser();
            $chats = $this->chatService->getChatsForUser($user);

            \Log::info('Chats fetched for user', [
                'user_id' => $user->id,
                'chats_count' => count($chats),
            ]);

            return response()->json([
                'data' => $chats,
                'total' => count($chats),
                'per_page' => count($chats),
                'current_page' => 1,
                'last_page' => 1
            ]);
        } catch (\Exception $e) {
            \Log::error('Error fetching chats: ' . $e->getMessage(), [
                'user_id' => $request->user()->id ?? 'unknown',
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'error' => 'Failed to fetch chats',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create or update a chat (for contacts)
     */
    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'name' => 'required|string|max:255',
                'participants' => 'required|array',
                'participants.*' => 'string',
                'is_group' => 'sometimes|boolean',
            ]);
            
            $isGroup = $validated['is_group'] ?? false;
            $participants = $validated['participants'];
            
            // For direct chats, find or create based on participants
            if (!$isGroup && count($participants) === 1) {
                // Get the WhatsApp JID (the participant that's not 'me')
                $whatsappJid = $participants[0];
                
                // Extract the phone number part (before @) to handle different formats
                $phoneNumber = preg_replace('/@.*$/', '', $whatsappJid);
                
                // Add 'me' as the second participant
                $participants[] = 'me';
                sort($participants);
                
                // Find existing chat by whatsapp_id in metadata
                // We need to check for different format variations
                $chat = Chat::where('is_group', false)
                    ->get()
                    ->first(function($c) use ($phoneNumber) {
                        $metadata = is_string($c->metadata) ? json_decode($c->metadata, true) : $c->metadata;
                        if (!$metadata || !isset($metadata['whatsapp_id'])) {
                            return false;
                        }
                        // Extract phone number from stored whatsapp_id
                        $storedPhone = preg_replace('/@.*$/', '', $metadata['whatsapp_id']);
                        return $storedPhone === $phoneNumber;
                    });
                
                if ($chat) {
                    // Update existing chat name, participants, and normalize metadata
                    $metadata = $chat->metadata ? (is_array($chat->metadata) ? $chat->metadata : json_decode($chat->metadata, true)) : [];
                    $metadata['whatsapp_id'] = $whatsappJid; // Normalize to the new format
                    
                    $chat->update([
                        'name' => $validated['name'],
                        'participants' => $participants,
                        'metadata' => $metadata
                    ]);
                } else {
                    // Create new chat
                    $user = User::getFirstUser();
                    
                    // If the name looks like a WhatsApp JID, format it as a phone number
                    $displayName = $validated['name'];
                    if (preg_match('/^(\d+)@s\.whatsapp\.net$/', $displayName, $matches)) {
                        // It's a WhatsApp JID, format as +number
                        $displayName = '+' . $matches[1];
                    }
                    
                    $chat = Chat::create([
                        'name' => $displayName,
                        'is_group' => false,
                        'participants' => $participants,
                        'created_by' => $user->id,
                        'metadata' => [
                            'whatsapp_id' => $whatsappJid,
                            'created_by' => $user->id
                        ]
                    ]);
                    
                    // Attach the app user to the chat
                    $chat->users()->attach($user->id);
                }
            } else {
                // Group chat creation
                $chat = Chat::create([
                    'name' => $validated['name'],
                    'is_group' => true,
                    'participants' => $participants,
                ]);
                
                $user = User::getFirstUser();
                $chat->users()->attach($user->id);
            }
            
            return response()->json([
                'status' => 'success',
                'message' => 'Chat created/updated successfully',
                'data' => $chat
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to create chat: ' . $e->getMessage()
            ], 500);
        }
    }

    public function update(Request $request, Chat $chat)
    {
        try {
            $validated = $request->validate([
                'name' => 'sometimes|string|max:255',
                'is_archived' => 'sometimes|boolean',
                'is_muted' => 'sometimes|boolean',
                'metadata' => 'sometimes|array',
            ]);
            
            $chat->update($validated);
            
            // Reload the model to get fresh data
            $chat->refresh();
            
            return response()->json([
                'status' => 'success',
                'message' => 'Chat updated successfully',
                'data' => [
                    'id' => $chat->id,
                    'name' => $chat->name,
                    'is_group' => $chat->is_group,
                    'participants' => $chat->participants,
                    'updated_at' => $chat->updated_at,
                ]
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Chat update failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'chat_id' => $chat->id ?? null
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to update chat: ' . $e->getMessage(),
                'trace' => config('app.debug') ? $e->getTraceAsString() : null
            ], 500);
        }
    }

    public function markAsRead($chatId)
    {
        try {
            $chat = Chat::findOrFail($chatId);
            
            // Reset the unread count
            $chat->markAsRead();
            
            return response()->json([
                'status' => 'success',
                'message' => 'Chat marked as read',
                'data' => [
                    'id' => $chat->id,
                    'unread_count' => $chat->unread_count
                ]
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Chat not found'
            ], 404);
        } catch (\Exception $e) {
            \Log::error('Error marking chat as read: ' . $e->getMessage(), [
                'chat_id' => $chatId,
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to mark chat as read: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Approve a pending chat
     */
    public function approve(Request $request, $chatId)
    {
        try {
            \Log::info('Approve chat request received', [
                'chat_id' => $chatId,
                'user_id' => $request->user()->id ?? 'none',
                'request_data' => $request->all()
            ]);
            
            $chat = Chat::findOrFail($chatId);
            
            \Log::info('Chat found, updating', [
                'chat_id' => $chat->id,
                'current_pending_approval' => $chat->pending_approval
            ]);
            
            $chat->update(['pending_approval' => false]);
            
            \Log::info('Chat updated successfully', [
                'chat_id' => $chat->id,
                'new_pending_approval' => $chat->pending_approval
            ]);
            
            return response()->json([
                'status' => 'success',
                'message' => 'Chat approved successfully',
                'data' => [
                    'id' => $chat->id,
                    'name' => $chat->name,
                    'pending_approval' => $chat->pending_approval,
                    'is_group' => $chat->is_group,
                    'updated_at' => $chat->updated_at
                ]
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            \Log::error('Chat not found: ' . $e->getMessage(), [
                'chat_id' => $chatId
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Chat not found'
            ], 404);
        } catch (\Exception $e) {
            \Log::error('Error approving chat: ' . $e->getMessage(), [
                'chat_id' => $chatId,
                'error_class' => get_class($e),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to approve chat: ' . $e->getMessage(),
                'error_type' => get_class($e)
            ], 500);
        }
    }

    /**
     * Reject a pending chat (delete it and its messages)
     */
    public function reject(Request $request, $chatId)
    {
        try {
            DB::beginTransaction();
            
            try {
                // Get message IDs for this chat to delete message_reads
                $messageIds = DB::select("SELECT id FROM whatsapp_messages WHERE chat_id = ?", [$chatId]);
                $messageIdArray = array_column($messageIds, 'id');
                
                // Delete message_reads for messages in this chat
                if (!empty($messageIdArray)) {
                    $placeholders = implode(',', array_fill(0, count($messageIdArray), '?'));
                    DB::delete("DELETE FROM message_reads WHERE message_id IN ($placeholders)", $messageIdArray);
                }
                
                // Delete messages associated with this chat
                DB::delete("DELETE FROM whatsapp_messages WHERE chat_id = ?", [$chatId]);

                // Get users associated with this chat before deleting relationships
                $chatUsers = DB::select("SELECT user_id FROM chat_user WHERE chat_id = ?", [$chatId]);
                $chatUserIds = array_column($chatUsers, 'user_id');
                
                // Delete chat_user relationships
                DB::delete("DELETE FROM chat_user WHERE chat_id = ?", [$chatId]);
                
                // Delete the chat itself
                DB::delete("DELETE FROM chats WHERE id = ?", [$chatId]);
                
                // Clean up orphaned users (users with no remaining chats)
                // CRITICAL: Only delete WhatsApp-only users, NEVER admin/app users
                $mainUser = \App\Models\User::getFirstUser();
                $deletedUsers = 0;
                foreach ($chatUserIds as $userId) {
                    // SAFEGUARD 1: Skip the main app user
                    if ($mainUser && $userId == $mainUser->id) {
                        continue;
                    }
                    
                    // SAFEGUARD 2: Get user details to check if they're an admin/app user
                    $userToDelete = DB::selectOne(
                        "SELECT id, password, name FROM users WHERE id = ?", 
                        [$userId]
                    );
                    
                    if (!$userToDelete) {
                        continue; // User doesn't exist
                    }
                    
                    // SAFEGUARD 3: NEVER delete users named "Admin"
                    if ($userToDelete->name === 'Admin') {
                        \Log::warning('Prevented deletion of Admin user', [
                            'user_id' => $userId,
                            'name' => $userToDelete->name
                        ]);
                        continue;
                    }
                    
                    // SAFEGUARD 4: NEVER delete users with non-WhatsApp names
                    // Only auto-generated WhatsApp users have the name "WhatsApp User"
                    if ($userToDelete->name !== 'WhatsApp User') {
                        \Log::warning('Prevented deletion of non-WhatsApp user', [
                            'user_id' => $userId,
                            'name' => $userToDelete->name
                        ]);
                        continue;
                    }
                    
                    // Check if this user has any other chats
                    $hasOtherChats = DB::selectOne(
                        "SELECT COUNT(*) as count FROM chat_user WHERE user_id = ?", 
                        [$userId]
                    );
                    
                    // If user has no other chats, delete them (only WhatsApp-only users reach here)
                    if ($hasOtherChats && $hasOtherChats->count == 0) {
                        DB::delete("DELETE FROM users WHERE id = ?", [$userId]);
                        $deletedUsers++;
                        \Log::info('Deleted orphaned WhatsApp user', [
                            'user_id' => $userId,
                            'name' => $userToDelete->name
                        ]);
                    }
                }
                
                DB::commit();
                
                \Log::info('Pending chat rejected and deleted', [
                    'chat_id' => $chatId,
                    'deleted_messages' => count($messageIdArray),
                    'deleted_users' => $deletedUsers
                ]);
                
                return response()->json([
                    'status' => 'success',
                    'message' => 'Chat rejected and deleted successfully'
                ]);
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (\Exception $e) {
            \Log::error('Error rejecting chat: ' . $e->getMessage(), [
                'chat_id' => $chatId,
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to reject chat: ' . $e->getMessage()
            ], 500);
        }
    }

    public function destroy(Request $request, $chatId)
    {
        try {
            // Access check - ensure user has access to this chat
            $user = $request->user();
            $hasAccess = false;
            
            if ($user) {
                $chatAccess = DB::select("SELECT 1 FROM chat_user WHERE chat_id = ? AND user_id = ?", [$chatId, $user->id]);
                $hasAccess = !empty($chatAccess);
            }

            if (!$hasAccess) {
                $fallbackUser = \App\Models\User::getFirstUser();
                if ($fallbackUser) {
                    $chatAccess = DB::select("SELECT 1 FROM chat_user WHERE chat_id = ? AND user_id = ?", [$chatId, $fallbackUser->id]);
                    if (!empty($chatAccess)) {
                        $user = $fallbackUser;
                        $hasAccess = true;
                    }
                }
            }

            if (!$hasAccess) {
                return response()->json(['error' => 'Access denied'], 403);
            }

            // If this is a WhatsApp group, ask the receiver to leave it before deletion
            try {
                $chatRow = DB::selectOne("SELECT metadata FROM chats WHERE id = ?", [$chatId]);
                if ($chatRow && $chatRow->metadata) {
                    $metadata = json_decode($chatRow->metadata, true) ?: [];
                    $whatsappId = $metadata['whatsapp_id'] ?? null;
                    if (is_string($whatsappId) && str_ends_with($whatsappId, '@g.us')) {
                        // Fire and forget - don't block deletion on failures
                        try {
                            $resp = app(\App\Services\ReceiverClient::class)->post('leave-group', ['groupJid' => $whatsappId]);
                            if (!$resp->successful()) {
                                \Log::warning('Receiver failed to leave WhatsApp group', [
                                    'chat_id' => $chatId,
                                    'whatsapp_id' => $whatsappId,
                                    'status' => $resp->status(),
                                    'body' => $resp->body(),
                                ]);
                            }
                        } catch (\Throwable $e) {
                            \Log::warning('Error requesting group leave from receiver', [
                                'chat_id' => $chatId,
                                'whatsapp_id' => $whatsappId,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Non-fatal: proceed with deletion regardless
                \Log::debug('Skip group leave pre-step', ['chat_id' => $chatId, 'error' => $e->getMessage()]);
            }

            // Delete the chat and related data
            DB::beginTransaction();
            
            try {
                // Get message IDs for this chat to delete message_reads
                $messageIds = DB::select("SELECT id FROM whatsapp_messages WHERE chat_id = ?", [$chatId]);
                $messageIdArray = array_column($messageIds, 'id');
                
                // Delete message_reads for messages in this chat
                if (!empty($messageIdArray)) {
                    $placeholders = implode(',', array_fill(0, count($messageIdArray), '?'));
                    DB::delete("DELETE FROM message_reads WHERE message_id IN ($placeholders)", $messageIdArray);
                }
                
                // Delete messages associated with this chat
                DB::delete("DELETE FROM whatsapp_messages WHERE chat_id = ?", [$chatId]);

                // Get users associated with this chat before deleting relationships
                $chatUsers = DB::select("SELECT user_id FROM chat_user WHERE chat_id = ?", [$chatId]);
                $chatUserIds = array_column($chatUsers, 'user_id');
                
                // Delete chat_user relationships
                DB::delete("DELETE FROM chat_user WHERE chat_id = ?", [$chatId]);
                
                // Delete the chat itself
                DB::delete("DELETE FROM chats WHERE id = ?", [$chatId]);
                
                // Clean up orphaned users (users with no remaining chats)
                // CRITICAL: Only delete WhatsApp-only users, NEVER admin/app users
                $mainUser = \App\Models\User::getFirstUser();
                $deletedUsers = 0;
                foreach ($chatUserIds as $userId) {
                    // SAFEGUARD 1: Skip the main app user
                    if ($mainUser && $userId == $mainUser->id) {
                        continue;
                    }
                    
                    // SAFEGUARD 2: Get user details to check if they're an admin/app user
                    $userToDelete = DB::selectOne(
                        "SELECT id, password, name FROM users WHERE id = ?", 
                        [$userId]
                    );
                    
                    if (!$userToDelete) {
                        continue; // User doesn't exist
                    }
                    
                    // SAFEGUARD 3: NEVER delete users named "Admin"
                    if ($userToDelete->name === 'Admin') {
                        \Log::warning('Prevented deletion of Admin user', [
                            'user_id' => $userId,
                            'name' => $userToDelete->name
                        ]);
                        continue;
                    }
                    
                    // SAFEGUARD 4: NEVER delete users with non-WhatsApp names
                    // Only auto-generated WhatsApp users have the name "WhatsApp User"
                    if ($userToDelete->name !== 'WhatsApp User') {
                        \Log::warning('Prevented deletion of non-WhatsApp user', [
                            'user_id' => $userId,
                            'name' => $userToDelete->name
                        ]);
                        continue;
                    }
                    
                    // Check if this user has any other chats
                    $hasOtherChats = DB::selectOne(
                        "SELECT COUNT(*) as count FROM chat_user WHERE user_id = ?", 
                        [$userId]
                    );
                    
                    // If user has no other chats, delete them (only WhatsApp-only users reach here)
                    if ($hasOtherChats && $hasOtherChats->count == 0) {
                        DB::delete("DELETE FROM users WHERE id = ?", [$userId]);
                        $deletedUsers++;
                        \Log::info('Deleted orphaned WhatsApp user', [
                            'user_id' => $userId,
                            'name' => $userToDelete->name
                        ]);
                    }
                }
                
                DB::commit();
                
                \Log::info('Chat deleted successfully', [
                    'chat_id' => $chatId,
                    'user_id' => $user->id ?? 'unknown',
                    'deleted_messages' => count($messageIdArray),
                    'deleted_users' => $deletedUsers
                ]);
                
                return response()->json([
                    'success' => true,
                    'message' => 'Chat deleted successfully'
                ]);
            } catch (\Exception $e) {
                DB::rollBack();
                throw $e;
            }
        } catch (\Exception $e) {
            \Log::error('Error deleting chat: ' . $e->getMessage(), [
                'chat_id' => $chatId,
                'user_id' => $request->user()->id ?? 'unknown',
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'error' => 'Failed to delete chat',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * GET /api/chats/{id}/messages?limit=20&before=<id>: a page of messages, oldest first.
     * Members of the chat only.
     */
    public function messages($chatId, Request $request, ChatMessageQuery $query)
    {
        $user = $request->user();
        if (!$query->isMember($user, $chatId)) {
            return response()->json(['error' => 'Access denied'], 403);
        }

        $validated = $request->validate([
            'before' => 'nullable|integer|min:1',
            'limit' => 'nullable|integer|min:1|max:100',
        ]);

        try {
            $messages = $query->page($chatId, $query->currentUserId($chatId, $user), $validated['limit'] ?? 20, $validated['before'] ?? null);

            return response()->json(['data' => $messages, 'total' => count($messages)]);
        } catch (\Exception $e) {
            \Log::error('Error fetching paginated messages: ' . $e->getMessage(), ['chat_id' => $chatId]);

            return response()->json(['error' => 'Failed to fetch messages', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /api/chats/{id}/messages/latest?after=<id>&limit=50: what the dashboard polls for.
     * Members of the chat only.
     */
    public function latestMessages($chatId, Request $request, ChatMessageQuery $query)
    {
        $user = $request->user();
        if (!$query->isMember($user, $chatId)) {
            return response()->json(['error' => 'Access denied'], 403);
        }

        $limit = (int) $request->input('limit', 50);
        if ($limit <= 0 || $limit > 100) {
            $limit = 50;
        }

        try {
            $messages = $query->after($chatId, $query->currentUserId($chatId, $user), $limit, $request->input('after'));

            return response()->json(['data' => $messages, 'total' => count($messages)]);
        } catch (\Exception $e) {
            \Log::error('Error fetching latest messages: ' . $e->getMessage(), ['chat_id' => $chatId]);

            return response()->json(['error' => 'Failed to fetch messages', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Save the last read message for a chat
     */
    public function saveLastRead(Request $request, $chatId)
    {
        try {
            $request->validate([
                'message_id' => 'required|string'
            ]);

            $user = $request->user() ?: User::getFirstUser();

            DB::table('chat_read_status')->updateOrInsert(
                [
                    'user_id' => $user->id,
                    'chat_id' => $chatId
                ],
                [
                    'last_read_message_id' => $request->message_id,
                    'updated_at' => now()
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Last read message saved'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to save last read message',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get the last read message for a chat
     */
    public function getLastRead(Request $request, $chatId)
    {
        try {
            $user = $request->user() ?: User::getFirstUser();

            $readStatus = DB::table('chat_read_status')
                ->where('user_id', $user->id)
                ->where('chat_id', $chatId)
                ->first();

            return response()->json([
                'success' => true,
                'last_read_message_id' => $readStatus->last_read_message_id ?? null
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to get last read message',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get members for a group chat with resolved names
     */
    public function getMembers(Request $request, $chatId)
    {
        try {
            $user = $request->user() ?: User::getFirstUser();

            // Get the chat
            $chat = Chat::findOrFail($chatId);

            if (!$chat->is_group) {
                return response()->json([
                    'error' => 'This endpoint is only for group chats'
                ], 400);
            }

            // Prefer rich participants metadata (includes community @lid participants)
            $metadataParticipants = is_array($chat->metadata) ? ($chat->metadata['participants'] ?? null) : null;
            $participants = (is_array($metadataParticipants) && count($metadataParticipants) > 0)
                ? $metadataParticipants
                : ($chat->participants ?? []);

            $members = [];

            foreach ($participants as $participant) {
                $participantJid = null;
                $isAdmin = false;

                if (is_string($participant)) {
                    $participantJid = $participant;
                } elseif (is_array($participant)) {
                    $participantJid = $participant['jid'] ?? null;
                    $isAdmin = (bool)($participant['isAdmin'] ?? false) || (bool)($participant['isSuperAdmin'] ?? false);
                }

                if (!is_string($participantJid) || trim($participantJid) === '') {
                    continue;
                }

                $participantLower = strtolower($participantJid);
                if (str_contains($participantLower, 'promise') || str_contains($participantLower, '[object')) {
                    continue;
                }

                // Skip 'me' participant
                if ($participantJid === 'me') {
                    $members[] = [
                        'id' => $user?->id,
                        'name' => 'You',
                        'phone' => 'me',
                        'avatar_url' => null,
                        'is_admin' => false,
                    ];
                    continue;
                }

                $isLid = str_ends_with($participantLower, '@lid');
                $isPhoneJid = str_ends_with($participantLower, '@s.whatsapp.net');

                if (!$isLid && !$isPhoneJid) {
                    continue;
                }

                $resolvedJid = $isPhoneJid ? $participantJid : null;
                if ($isLid) {
                    try {
                        // First, check lid_mappings table (primary source for LID-to-phone mappings)
                        $lidMapping = LidMapping::where('lid_jid', $participantJid)->first();
                        if ($lidMapping && $lidMapping->phone_jid) {
                            $resolvedJid = $lidMapping->phone_jid;
                        }
                        // Fallback: check chat_user table (legacy)
                        else {
                            $mapping = DB::table('chat_user')
                                ->where('whatsapp_id', $participantJid)
                                ->first();
                            if ($mapping && isset($mapping->user_id)) {
                                $mappedUser = User::find($mapping->user_id);
                                if ($mappedUser && is_string($mappedUser->phone) && trim($mappedUser->phone) !== '') {
                                    $mappedPhone = trim($mappedUser->phone);
                                    $resolvedJid = str_contains($mappedPhone, '@') ? $mappedPhone : ($mappedPhone . '@s.whatsapp.net');
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        // Non-fatal: if mapping lookup fails we keep phone hidden
                        $resolvedJid = null;
                    }
                }

                $lookupJid = $resolvedJid ?: $participantJid;

                // Normalize phone number - handle different formats
                $phoneNumber = preg_replace('/@.*$/', '', $lookupJid);
                $phoneNumber = preg_replace('/[^\d]/', '', $phoneNumber);

                // Look up contact from contacts table first - this is the primary source
                $appUser = User::getFirstUser();
                $contact = null;
                $avatarUrl = null;

                if ($appUser) {
                    $contact = \App\Models\Contact::where('user_id', $appUser->id)
                        ->where(function($query) use ($lookupJid, $phoneNumber) {
                            $query->where('phone', $lookupJid)
                                  ->orWhere('phone', $phoneNumber . '@s.whatsapp.net')
                                  ->orWhere('phone', '+' . $phoneNumber);
                        })
                        ->first();
                }

                $contactName = null;
                if ($contact) {
                    $contactName = $contact->name;
                    $avatarUrl = $contact->profile_picture_url;
                }

                // Fallback to chats table for name
                if (!$contactName) {
                    $contactChat = Chat::where('is_group', false)
                        ->where(function($query) use ($lookupJid, $phoneNumber) {
                            $query->whereJsonContains('participants', $lookupJid)
                                  ->orWhereJsonContains('participants', $phoneNumber)
                                  ->orWhereJsonContains('participants', '+' . $phoneNumber);
                        })
                        ->first();

                    if ($contactChat && $contactChat->name && $contactChat->name !== $participantJid) {
                        // Check if the name is not just a phone number
                        $isPhoneNumberOnly = preg_match('/^[+\d\s\-_@.]+$/', $contactChat->name);
                        if (!$isPhoneNumberOnly) {
                            $contactName = $contactChat->name;
                        }
                    }
                }

                // Only fallback to user table if we have NO contact name
                // AND the user has a real name (not "WhatsApp User")
                if (!$contactName) {
                    $userRecord = User::where('phone', $phoneNumber)
                        ->orWhere('phone', $lookupJid)
                        ->orWhere('phone', '+' . $phoneNumber)
                        ->first();

                    // Only use user name if it's not the default "WhatsApp User"
                    if ($userRecord && $userRecord->name && $userRecord->name !== 'WhatsApp User') {
                        $contactName = $userRecord->name;
                    }
                }

                // Format display name
                $displayName = $contactName;
                if (!$displayName) {
                    if ($resolvedJid && strlen($phoneNumber) >= 7) {
                        $displayName = $this->formatPhoneNumberForDisplay($resolvedJid);
                    } else {
                        $displayName = 'Unknown User';
                    }
                }

                $members[] = [
                    'id' => $participantJid,
                    'name' => $displayName,
                    'phone' => $resolvedJid,
                    'resolved_jid' => $resolvedJid,
                    'avatar_url' => $avatarUrl,
                    'is_admin' => $isAdmin,
                ];
            }

            return response()->json([
                'success' => true,
                'data' => $members
            ]);

        } catch (\Exception $e) {
            \Log::error('Error fetching group chat members: ' . $e->getMessage(), [
                'chat_id' => $chatId,
                'user_id' => $request->user()->id ?? 'unknown',
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'error' => 'Failed to fetch group chat members',
                'message' => $e->getMessage()
            ], 500);
        }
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
}
