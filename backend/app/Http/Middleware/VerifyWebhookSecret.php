<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Log;

class VerifyWebhookSecret
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $webhookSecret = config('app.webhook_secret');

        // If no webhook secret is configured
        if (empty($webhookSecret)) {
            // In production, reject requests without a configured secret
            if (app()->environment('production')) {
                Log::error('SECURITY ERROR: No webhook secret configured in production. Set WEBHOOK_SECRET in .env');
                return response()->json([
                    'status' => 'error',
                    'message' => 'Server configuration error',
                ], 500);
            }

            // In development, log a warning but allow the request
            Log::warning('SECURITY WARNING: No webhook secret configured. Set WEBHOOK_SECRET in .env');
            return $next($request);
        }
        
        // Header only: a secret in the body or query string ends up in access logs and proxies
        $providedSecret = $request->header('X-Webhook-Secret');

        // Verify the secret
        if (!is_string($providedSecret) || !hash_equals($webhookSecret, $providedSecret)) {
            // Path only: the query string may carry data we do not want in the log
            Log::warning('Webhook authentication failed', [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'method' => $request->method(),
                'path' => $request->path(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized: Invalid webhook secret',
            ], 401);
        }
        
        return $next($request);
    }
}
