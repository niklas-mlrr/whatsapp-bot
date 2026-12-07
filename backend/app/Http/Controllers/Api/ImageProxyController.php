<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Same-origin proxy for WhatsApp profile pictures (pps.whatsapp.net etc.), so <img> tags do
 * not need third-party hosts in the CSP. Public by design (<img> cannot send the bearer
 * token), therefore strict: https on port 443 to *.whatsapp.net only, every redirect hop
 * re-checked, raster images only, size cap, rate limited on the route.
 */
class ImageProxyController extends Controller
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_REDIRECTS = 3;

    private const ALLOWED_HOST_SUFFIX = 'whatsapp.net';

    // No SVG: it would be served from our own origin and can carry script
    private const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function avatar(Request $request)
    {
        $url = $request->query('url');
        if (!is_string($url) || $url === '' || strlen($url) > 2048) {
            return response()->json(['error' => 'Missing url'], 400);
        }

        $url = trim($url, " \t\n\r\0\x0B\"'");
        // Accept an extra level of percent-encoding (older frontend builds double-encoded)
        if (preg_match('/^https%3A/i', $url)) {
            $url = rawurldecode($url);
        }

        if (!self::isAllowedUrl($url)) {
            return response()->json(['error' => 'Url not allowed'], 400);
        }

        try {
            for ($hop = 0; ; $hop++) {
                $response = Http::withOptions([
                        'allow_redirects' => false,
                        'stream' => true,
                        'curl' => [
                            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                        ],
                    ])
                    ->withHeaders([
                        'User-Agent' => 'Mozilla/5.0',
                        'Accept' => 'image/avif,image/webp,image/apng,image/*;q=0.8',
                    ])
                    ->connectTimeout(5)
                    ->timeout(10)
                    ->get($url);

                if (!$response->redirect()) {
                    break;
                }
                $location = $response->header('Location');
                if ($hop >= self::MAX_REDIRECTS || $location === '') {
                    return response()->json(['error' => 'Too many redirects'], 502);
                }
                $next = (string) UriResolver::resolve(Utils::uriFor($url), Utils::uriFor($location));
                if (!self::isAllowedUrl($next)) {
                    Log::warning('Avatar proxy: redirect target rejected', ['host' => parse_url($next, PHP_URL_HOST)]);
                    return response()->json(['error' => 'Redirect not allowed'], 502);
                }
                $url = $next;
            }
        } catch (Throwable $e) {
            return response()->json(['error' => 'Upstream fetch failed'], 502);
        }

        if (!$response->successful()) {
            return response()->json(['error' => 'Upstream error', 'status' => $response->status()], 502);
        }

        $contentType = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
        if (!in_array($contentType, self::ALLOWED_TYPES, true)) {
            return response()->json(['error' => 'Invalid content type'], 502);
        }

        $declared = $response->header('Content-Length');
        if ($declared !== '' && (int) $declared > self::MAX_BYTES) {
            return response()->json(['error' => 'Image too large'], 502);
        }

        // Read at most MAX_BYTES + 1 so a missing or lying Content-Length cannot exhaust memory
        $stream = $response->toPsrResponse()->getBody();
        $body = '';
        while (!$stream->eof() && strlen($body) <= self::MAX_BYTES) {
            $body .= $stream->read(65536);
        }
        $stream->close();
        if (strlen($body) > self::MAX_BYTES) {
            return response()->json(['error' => 'Image too large'], 502);
        }

        return response($body, 200)
            ->header('Content-Type', $contentType)
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Content-Security-Policy', "default-src 'none'; sandbox")
            ->header('Cache-Control', 'public, max-age=86400');
    }

    public static function isAllowedUrl(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        if (strtolower($parts['scheme']) !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return false;
        }

        $host = strtolower(rtrim($parts['host'], '.'));

        return $host === self::ALLOWED_HOST_SUFFIX
            || str_ends_with($host, '.' . self::ALLOWED_HOST_SUFFIX);
    }
}
