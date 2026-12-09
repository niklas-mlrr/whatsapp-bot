<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * HTTP client for the Node receiver (Baileys): base URL, JSON headers and the X-API-Key
 * shared secret. TLS verification is skipped only for an https receiver with
 * app.receiver_tls_insecure set (self-signed certificates in development).
 */
class ReceiverClient
{
    public function url(string $path = ''): string
    {
        return rtrim((string) config('app.receiver_url'), '/') . ($path === '' ? '' : '/' . ltrim($path, '/'));
    }

    public function request(int $timeout = 10): PendingRequest
    {
        $http = Http::timeout($timeout)->withHeaders([
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'X-API-Key' => config('app.receiver_api_key', ''),
        ]);

        if (str_starts_with(strtolower($this->url()), 'https://') && config('app.receiver_tls_insecure')) {
            $http = $http->withoutVerifying();
        }

        return $http;
    }

    public function post(string $path, array $payload, int $timeout = 10): Response
    {
        return $this->request($timeout)->post($this->url($path), $payload);
    }
}
