<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WhatsAppMessage;
use App\Models\User;
use App\Models\Chat;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Http\Resources\WhatsAppMessageResource;
use App\Services\ContactResolver;
use App\Services\PollService;
use App\Services\ReceiverClient;
use App\Services\SendMessageService;
use App\Exceptions\SendMessageFailed;
use App\Support\MimeTypes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class WhatsAppMessageController extends Controller
{
    
    // GET /api/messages
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'chat' => 'nullable|string|max:255',
            'sender' => 'nullable|string|max:255',
            'type' => 'nullable|string|in:text,image,video,audio,document,location,contact,unknown,poll',
            'direction' => 'nullable|string|in:incoming,outgoing',
            'status' => 'nullable|string|in:pending,sent,delivered,read,failed',
            'search' => 'nullable|string|max:255',
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
            'sort_by' => 'nullable|string|in:sending_time,created_at,updated_at',
            'sort_order' => 'nullable|string|in:asc,desc',
        ]);

        // Include soft-deleted messages to show deletion placeholders
        $query = WhatsAppMessage::withTrashed();

        // Apply filters
        if ($request->filled('chat')) {
            $query->where('metadata->chat', $validated['chat']);
        }
        
        if ($request->filled('sender')) {
            $query->where('metadata->sender', $validated['sender']);
        }
        
        if ($request->filled('type')) {
            $query->where('type', $validated['type']);
        }
        
        if ($request->filled('direction')) {
            $query->where('direction', $validated['direction']);
        }
        
        if ($request->filled('status')) {
            $query->where('status', $validated['status']);
        }
        
        // Date range filter
        if ($request->filled('from')) {
            $query->where('sending_time', '>=', $validated['from']);
        }
        
        if ($request->filled('to')) {
            $query->where('sending_time', '<=', $validated['to'] . ' 23:59:59');
        }
        
        // Search in content
        if ($request->filled('search')) {
            $searchTerm = '%' . $validated['search'] . '%';
            $query->where(function($q) use ($searchTerm) {
                $q->where('content', 'like', $searchTerm)
                  ->orWhere('sender', 'like', $searchTerm)
                  ->orWhere('chat', 'like', $searchTerm);
            });
        }

        // Sorting
        $sortBy = $validated['sort_by'] ?? 'sending_time';
        $sortOrder = $validated['sort_order'] ?? 'desc';
        
        // Map sending_time to created_at since sending_time is an accessor, not a column
        $databaseColumn = $sortBy === 'sending_time' ? 'created_at' : $sortBy;
        $query->orderBy($databaseColumn, $sortOrder);

        // Pagination
        $perPage = $validated['per_page'] ?? 20;
        $messages = $query->paginate($perPage);

        return WhatsAppMessageResource::collection($messages)->response();
    }

    // GET /api/messages/{id}
    public function show($id): JsonResponse
    {
        $message = WhatsAppMessage::with(['pollVotes'])->findOrFail($id);
        return (new WhatsAppMessageResource($message))->response();
    }

    // DELETE /api/messages/{id}
    public function destroy($id): JsonResponse
    {
        try {
            $message = WhatsAppMessage::findOrFail($id);
            $chatId = $message->chat_id;
            $user = User::getFirstUser();
            
            // Store message info before deletion
            $messageId = $message->id;
            $whatsappMessageId = $message->metadata['message_id'] ?? null;
            
            // Delete the message from database
            $message->delete();
            
            // Send delete request to WhatsApp (delete for everyone)
            if ($whatsappMessageId) {
                try {

                    // Get chat JID from message metadata
                    $chatJid = $message->metadata['chat'] ?? null;

                    $response = app(ReceiverClient::class)->post('delete-message', [
                        'messageId' => $whatsappMessageId,
                        'chatJid' => $chatJid,
                        'forEveryone' => true
                    ]);
                    
                    if (!$response->successful()) {
                        \Log::warning('Failed to delete message on WhatsApp', [
                            'message_id' => $whatsappMessageId,
                            'response' => $response->body()
                        ]);
                    }
                } catch (\Exception $e) {
                    \Log::error('Error sending delete request to WhatsApp', [
                        'error' => $e->getMessage(),
                        'message_id' => $whatsappMessageId
                    ]);
                }
            }
            
            // Broadcast deletion event
            broadcast(new \App\Events\MessageDeleted(
                $messageId,
                $chatId,
                $user,
                true // forEveryone
            ))->toOthers();
            
            return response()->json([
                'status' => 'success',
                'message' => 'Message deleted for everyone'
            ]);
        } catch (\Exception $e) {
            \Log::error('Error deleting message', [
                'error' => $e->getMessage(),
                'message_id' => $id
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to delete message: ' . $e->getMessage()
            ], 500);
        }
    }
    
    // PUT /api/messages/{id}
    public function update(Request $request, $id): JsonResponse
    {
        try {
            $message = WhatsAppMessage::findOrFail($id);
            $user = User::getFirstUser();
            
            $validated = $request->validate([
                'content' => 'required|string|max:4096',
            ]);
            
            // Store original content
            $originalContent = $message->content;
            $whatsappMessageId = $message->metadata['message_id'] ?? null;
            
            // Update message content
            $message->update([
                'content' => $validated['content'],
                'edited_at' => now()
            ]);
            
            // Send edit request to WhatsApp
            if ($whatsappMessageId) {
                try {

                    // Get chat JID from message metadata
                    $chatJid = $message->metadata['chat'] ?? null;

                    $response = app(ReceiverClient::class)->post('edit-message', [
                        'messageId' => $whatsappMessageId,
                        'chatJid' => $chatJid,
                        'newContent' => $validated['content']
                    ]);

                    if (!$response->successful()) {
                        \Log::warning('Failed to edit message on WhatsApp', [
                            'message_id' => $whatsappMessageId,
                            'response' => $response->body()
                        ]);
                    }
                } catch (\Exception $e) {
                    \Log::error('Error sending edit request to WhatsApp', [
                        'error' => $e->getMessage(),
                        'message_id' => $whatsappMessageId
                    ]);
                }
            }
            
            // Broadcast edit event
            broadcast(new \App\Events\MessageEdited(
                $message,
                $user,
                $originalContent
            ));
            
            return response()->json([
                'status' => 'success',
                'message' => 'Message edited successfully',
                'data' => new WhatsAppMessageResource($message)
            ]);
        } catch (\Exception $e) {
            \Log::error('Error editing message', [
                'error' => $e->getMessage(),
                'message_id' => $id
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to edit message: ' . $e->getMessage()
            ], 500);
        }
    }

    // POST /api/messages
    public function store(Request $request, SendMessageService $sender): JsonResponse
    {
        $data = $request->validate([
            'sender' => 'required|string',
            'chat' => 'required|string',
            // what the dashboard sends (MessagesView.vue); reactions and votes have their own routes
            'type' => 'required|string|in:text,image,video,audio,document,poll',
            'content' => 'nullable|string',
            'media' => 'nullable|string',
            'mimetype' => 'nullable|string',
            'sending_time' => 'nullable|date',
            'filename' => 'nullable|string',
            'size' => 'nullable|integer',
            'reply_to_message_id' => 'nullable|integer|exists:whatsapp_messages,id',
            // Quoted message from WhatsApp (incoming)
            'quotedMessage' => 'nullable|array',
            'quotedMessage.quotedMessageId' => 'nullable|string',
            'quotedMessage.quotedContent' => 'nullable|string',
            'quotedMessage.quotedSender' => 'nullable|string',
            // Sender profile info
            'senderProfilePictureUrl' => 'nullable|url',
            'senderBio' => 'nullable|string|max:500',
            // Poll data
            'pollData' => 'nullable|array',
            'pollData.name' => 'nullable|string|max:255',
            'pollData.options' => 'nullable|array|min:2|max:12',
            'pollData.options.*.optionName' => 'nullable|string|max:100',
            'pollData.options.*.name' => 'nullable|string|max:100',
            'pollData.pollType' => 'nullable|string|in:POLL',
            'pollData.pollContentType' => 'nullable|string|in:TEXT',
            'pollData.selectableOptionsCount' => 'nullable|integer|min:0',
        ]);

        try {
            $message = $sender->send($data);
        } catch (SendMessageFailed $e) {
            return response()->json($e->body, $e->status);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Message sent successfully',
            'data' => new WhatsAppMessageResource($message)
        ]);
    }
    
    /**
     * Handle image uploads
     * 
     * @param Request $request
     * @return JsonResponse
     */
    public function upload(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'file' => 'required|file|max:51200', // max 50MB
            ]);

            $uploadedFile = $request->file('file');

            $mimeType = $uploadedFile->getMimeType();
            $originalName = $uploadedFile->getClientOriginalName();
            $size = $uploadedFile->getSize();

            $directory = match (true) {
                str_starts_with((string) $mimeType, 'image/') => 'uploads/images',
                str_starts_with((string) $mimeType, 'video/') => 'uploads/videos',
                str_starts_with((string) $mimeType, 'audio/') => 'uploads/audio',
                default => 'uploads/files',
            };

            $path = $uploadedFile->store($directory, 'public');

            $url = url(Storage::url($path));

            if (strpos($url, 'http') !== 0) {
                $url = url($url);
            }

            return response()->json([
                'status' => 'success',
                'path' => $path,
                'url' => $url,
                'mimetype' => $mimeType,
                'original_name' => $originalName,
                'size' => $size,
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Failed to upload image', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to upload image',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Handle message edit notification from receiver (when another user edits a message)
     */
    public function notifyEdit(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'whatsapp_message_id' => 'required|string',
                'content' => 'required|string',
            ]);
            
            $whatsappMessageId = $validated['whatsapp_message_id'];
            $newContent = $validated['content'];
            
            // Find message by WhatsApp message ID
            $message = WhatsAppMessage::where('metadata->message_id', $whatsappMessageId)->first();
            
            if (!$message) {
                \Log::warning('Message not found for edit notification', [
                    'whatsapp_message_id' => $whatsappMessageId,
                ]);
                
                return response()->json([
                    'status' => 'error',
                    'message' => 'Message not found',
                ], 404);
            }
            
            // Store original content
            $originalContent = $message->content;
            
            // Update message content
            $message->update([
                'content' => $newContent,
                'edited_at' => now(),
            ]);
            
            // Get the user who sent the message (for broadcast)
            $user = User::where('phone', $message->sender_phone)->first() ?? User::getFirstUser();
            
            // Broadcast edit event
            broadcast(new \App\Events\MessageEdited(
                $message,
                $user,
                $originalContent
            ));
            
            \Log::info('Message edit notification processed', [
                'message_id' => $message->id,
                'whatsapp_message_id' => $whatsappMessageId,
            ]);
            
            return response()->json([
                'status' => 'success',
                'message' => 'Message edit notification processed',
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error processing message edit notification', [
                'error' => $e->getMessage(),
                'whatsapp_message_id' => $request->input('whatsapp_message_id'),
                'trace' => $e->getTraceAsString(),
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to process edit notification',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Handle message delete notification from receiver (when another user deletes a message)
     */
    public function notifyDelete(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'whatsapp_message_id' => 'required|string',
            ]);
            
            $whatsappMessageId = $validated['whatsapp_message_id'];
            
            // Find message by WhatsApp message ID
            $message = WhatsAppMessage::where('metadata->message_id', $whatsappMessageId)->first();
            
            if (!$message) {
                \Log::warning('Message not found for delete notification', [
                    'whatsapp_message_id' => $whatsappMessageId,
                ]);
                
                return response()->json([
                    'status' => 'error',
                    'message' => 'Message not found',
                ], 404);
            }
            
            $chatId = $message->chat_id;
            $messageId = $message->id;
            
            // Soft delete the message
            $message->delete();
            
            // Get the user who sent the message (for broadcast)
            $user = User::where('phone', $message->sender_phone)->first() ?? User::getFirstUser();
            
            // Broadcast deletion event
            broadcast(new \App\Events\MessageDeleted(
                $messageId,
                $chatId,
                $user,
                true // forEveryone
            ))->toOthers();
            
            \Log::info('Message delete notification processed', [
                'message_id' => $messageId,
                'whatsapp_message_id' => $whatsappMessageId,
            ]);
            
            return response()->json([
                'status' => 'success',
                'message' => 'Message delete notification processed',
            ]);
            
        } catch (\Exception $e) {
            \Log::error('Error processing message delete notification', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            
            return response()->json([
                'status' => 'error',
                'message' => 'Failed to process delete notification',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Vote on a poll message
     * 
     * POST /api/messages/{message}/vote
     */
    public function vote(Request $request, WhatsAppMessage $message, PollService $polls): JsonResponse
    {
        if ($message->type !== 'poll') {
            return response()->json(['error' => 'This message is not a poll'], 400);
        }

        $validated = $request->validate([
            'option_index' => 'required|integer|min:0',
        ]);

        if ($validated['option_index'] >= count($message->metadata['poll_data']['options'] ?? [])) {
            return response()->json(['error' => 'Invalid option index'], 400);
        }

        $polls->recordDashboardVote($message, $request->user(), $validated['option_index']);

        return response()->json([
            'status' => 'success',
            'message' => 'Vote recorded',
            'data' => (new WhatsAppMessageResource($message))->toArray(request())
        ]);
    }

}