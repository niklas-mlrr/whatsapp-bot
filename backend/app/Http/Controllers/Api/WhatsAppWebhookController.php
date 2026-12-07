<?php

namespace App\Http\Controllers\Api;

use App\DataTransferObjects\WhatsAppMessageData;
use App\Http\Controllers\Controller;
use App\Http\Requests\WhatsAppMessageRequest;
use App\Jobs\ProcessWhatsAppMessage;
use App\Services\WhatsAppMessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookController extends Controller
{
    public function __construct(private readonly WhatsAppMessageService $messageService)
    {
    }

    public function handle(WhatsAppMessageRequest $request): JsonResponse
    {
        // The webhook secret is checked by the verify.webhook middleware on the route
        try {
            $messageData = WhatsAppMessageData::fromRequest($request);
            
            Log::channel('whatsapp')->info('Webhook received message', [
                'type' => $messageData->type,
                'sender' => $messageData->sender,
                'chat' => $messageData->chat
            ]);
            
            // Check if queue is enabled
            $queueConnection = config('queue.default');
            
            if ($queueConnection === 'sync') {
                // Process synchronously if queue is disabled (development mode)
                Log::channel('whatsapp')->debug('Processing message synchronously (queue disabled)');
                $this->messageService->handle($messageData);
            } else {
                // Dispatch to queue for asynchronous processing
                Log::channel('whatsapp')->debug('Dispatching message to queue', [
                    'queue_connection' => $queueConnection,
                    'message_type' => $messageData->type,
                ]);
                
                ProcessWhatsAppMessage::dispatch($messageData);
            }

            return response()->json([
                'status' => 'ok',
                'message' => 'Daten erfolgreich empfangen',
            ]);
        } catch (\Exception $e) {
            Log::channel('whatsapp')->critical('Ein unerwarteter Fehler im Webhook ist aufgetreten.', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Ein interner Serverfehler ist aufgetreten.',
            ], 500);
        }
    }
}
