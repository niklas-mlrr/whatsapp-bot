<?php
// Broadcast channel authorization for /broadcasting/auth (BroadcastServiceProvider, auth:sanctum).
// Server-side pushes go out on private channels only; see App\Services\WebSocketService.

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('chat.{chatId}', function ($user, $chatId) {
    // Verify user has access to this chat
    return $user->chats()->where('chats.id', $chatId)->exists();
});

// Global dashboard channels (new chats awaiting approval, contact updates): any logged-in user.
Broadcast::channel('chats', fn ($user) => $user !== null);
Broadcast::channel('contacts', fn ($user) => $user !== null);
