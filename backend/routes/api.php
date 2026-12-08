<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use App\Http\Controllers\Api\WhatsAppMessageController;
use App\Http\Controllers\Api\MessageStatusController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\PresenceController;
use App\Http\Controllers\Api\WhatsAppGroupController;
use App\Http\Controllers\Api\ImageProxyController;
use App\Http\Controllers\Api\ContactController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// Public routes
Route::post('/login', [\App\Http\Controllers\Api\AuthController::class, 'login'])
    ->middleware('throttle:login'); // per IP and global, see AppServiceProvider

// Image proxy for external avatars (bypass CSP/CORS on client)
Route::get('/images/avatar', [ImageProxyController::class, 'avatar'])->middleware('throttle:avatar');

// Webhook endpoint (verify the secret before WhatsAppMessageRequest validation runs)
Route::middleware(['verify.webhook'])->group(function () {
    Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'handle'])->name('whatsapp.webhook');
    Route::post('/whatsapp-webhook', [WhatsAppWebhookController::class, 'handle']);
});

// Webhook routes (called by receiver, verified by webhook secret)
Route::middleware(['verify.webhook', 'throttle:webhook'])->group(function () {
    // Update message status by WhatsApp message ID (called by receiver)
    Route::post('/messages/update-status', [MessageStatusController::class, 'updateStatusByWhatsAppId']);
    
    // Notify of message edit/delete from other users (called by receiver)
    Route::post('/messages/notify-edit', [WhatsAppMessageController::class, 'notifyEdit']);
    Route::post('/messages/notify-delete', [WhatsAppMessageController::class, 'notifyDelete']);
    
    // Create or update group when user is added to a group (called by receiver)
    Route::post('/whatsapp-groups/create', [\App\Http\Controllers\Api\WhatsAppGroupController::class, 'createOrUpdate']);

    // Sync contacts from receiver (called by receiver)
    Route::post('/whatsapp-contacts/sync', [\App\Http\Controllers\Api\WhatsAppContactSyncController::class, 'sync']);

    // Store LID-to-phone mappings (called by receiver)
    Route::post('/lid-mappings', [\App\Http\Controllers\Api\LidMappingController::class, 'store']);
});

// Protected routes (require authentication + rate limiting)
Route::middleware(['auth:sanctum', 'throttle:120,1'])->group(function () {
    // Auth routes
    Route::post('/logout', [\App\Http\Controllers\Api\AuthController::class, 'logout']);
    Route::get('/me', [\App\Http\Controllers\Api\AuthController::class, 'user']);

    // Messages
    Route::apiResource('messages', WhatsAppMessageController::class)
        ->only(['index', 'show', 'destroy', 'store', 'update']);

    // Mark multiple messages as read
    Route::post('/messages/read', [MessageStatusController::class, 'markMultipleAsRead']);

    // Message status
    Route::prefix('messages/{message}')->group(function () {
        Route::post('read', [MessageStatusController::class, 'markAsRead']);
        Route::post('vote', [WhatsAppMessageController::class, 'vote']);
    });

    // Chat management
    Route::get('/chats', [ChatController::class, 'index']);
    Route::post('/upload', [WhatsAppMessageController::class, 'upload']);

    // Message reactions
    Route::post('/messages/{message}/reactions', [MessageStatusController::class, 'addReaction'])
        ->name('messages.reactions.add');

    Route::delete('/messages/{message}/reactions/{userId}', [MessageStatusController::class, 'removeReaction']);

    // Chat management routes
    Route::post('/chats', [ChatController::class, 'store']);
    Route::prefix('chats')->group(function () {
        // Create a new direct chat
        Route::post('/direct', [ChatController::class, 'createDirectChat']);

        // Create a new group chat
        Route::post('/group', [ChatController::class, 'createGroupChat']);

        // Update chat details
        Route::put('/{chat}', [ChatController::class, 'update']);

        // Add participants to a group chat
        Route::post('/{chat}/participants', [ChatController::class, 'addParticipants']);

        // Remove participants from a group chat
        Route::delete('/{chat}/participants', [ChatController::class, 'removeParticipants']);

        // Leave a chat
        Route::post('/{chat}/leave', [ChatController::class, 'leaveChat']);

        // Last read message tracking
        Route::post('/{chat}/last-read', [ChatController::class, 'saveLastRead']);
        Route::get('/{chat}/last-read', [ChatController::class, 'getLastRead']);

        // Mute/unmute chat
        Route::post('/{chat}/mute', [ChatController::class, 'toggleMute']);

        // Mark chat as read
        Route::post('/{chat}/read', [ChatController::class, 'markAsRead']);

        // Approve pending chat
        Route::post('/{chat}/approve', [ChatController::class, 'approve']);

        // Reject pending chat
        Route::post('/{chat}/reject', [ChatController::class, 'reject']);

        // Get chat messages
        Route::get('/{chat}/messages', [ChatController::class, 'messages']);

        // Get latest messages for a chat
        Route::get('/{chat}/messages/latest', [ChatController::class, 'latestMessages']);

        // Get group chat members with contact names
        Route::get('/{chat}/members', [ChatController::class, 'getMembers']);

        // Delete a chat
        Route::delete('/{chat}', [ChatController::class, 'destroy']);
    });

    // User presence
    Route::post('/presence/online', [PresenceController::class, 'setOnline']);
    Route::post('/presence/away', [PresenceController::class, 'setAway']);
    Route::post('/presence/typing/{chat}', [PresenceController::class, 'setTyping']);

    // Contacts management
    Route::apiResource('contacts', ContactController::class);
    Route::post('/contacts/find-by-phone', [ContactController::class, 'findByPhone']);
});
