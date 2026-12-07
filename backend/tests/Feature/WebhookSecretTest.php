<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyWebhookSecret;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The webhook secret is accepted from the X-Webhook-Secret header only, and a failed
 * attempt is logged without the URL (the query string could carry a secret or data).
 */
class WebhookSecretTest extends TestCase
{
    private const SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.webhook_secret' => self::SECRET]);
    }

    private function run_(Request $request): int
    {
        return (new VerifyWebhookSecret())
            ->handle($request, fn () => response('passed', 200))
            ->getStatusCode();
    }

    public function test_header_secret_passes(): void
    {
        $request = Request::create('/api/messages/update-status', 'POST');
        $request->headers->set('X-Webhook-Secret', self::SECRET);

        $this->assertSame(200, $this->run_($request));
    }

    public function test_secret_in_body_or_query_or_api_key_header_is_rejected(): void
    {
        $this->assertSame(401, $this->run_(
            Request::create('/api/messages/update-status', 'POST', ['webhook_secret' => self::SECRET])
        ));
        $this->assertSame(401, $this->run_(
            Request::create('/api/messages/update-status?webhook_secret=' . self::SECRET, 'POST')
        ));

        $request = Request::create('/api/messages/update-status', 'POST');
        $request->headers->set('X-API-Key', self::SECRET);
        $this->assertSame(401, $this->run_($request));
    }

    public function test_wrong_secret_is_rejected(): void
    {
        $request = Request::create('/api/messages/update-status', 'POST');
        $request->headers->set('X-Webhook-Secret', 'wrong');

        $this->assertSame(401, $this->run_($request));
    }

    public function test_failure_log_has_no_url_or_query(): void
    {
        Log::spy();

        $this->run_(Request::create('/api/whatsapp/webhook?token=leaky', 'POST'));

        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) {
            $this->assertArrayNotHasKey('url', $context);
            $this->assertStringNotContainsString('leaky', json_encode($context));
            $this->assertSame('api/whatsapp/webhook', $context['path']);

            return $message === 'Webhook authentication failed';
        });
    }
}
