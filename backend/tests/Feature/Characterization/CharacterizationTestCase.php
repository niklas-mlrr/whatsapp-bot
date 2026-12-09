<?php

namespace Tests\Feature\Characterization;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Golden-master tests for the god-file split (WhatsAppMessageService, WhatsAppMessageController,
 * ChatController). Each scenario drives a real HTTP entry point and compares the resulting DB
 * rows, API responses and receiver requests with a committed snapshot in __snapshots__/.
 *
 * A refactor must not change a snapshot. If a change is intended, regenerate with
 *   UPDATE_SNAPSHOTS=1 php artisan test tests/Feature/Characterization
 * and review the diff. A missing snapshot fails the test (so CI never records one silently).
 */
abstract class CharacterizationTestCase extends TestCase
{
    use RefreshDatabase;

    protected const WEBHOOK_SECRET = 'characterization-secret';

    protected const RECEIVER = 'http://receiver.test';

    /** Tables the snapshots cover, with columns that are never stable. */
    private const TABLES = [
        'users' => ['password', 'remember_token'],
        'chats' => [],
        'chat_user' => ['joined_at'], // DB default CURRENT_TIMESTAMP, not the frozen clock
        'contacts' => [],
        'whatsapp_messages' => [],
        'poll_votes' => [],
        'lid_mappings' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'Europe/Berlin'));
        Storage::fake('public');
        config([
            'app.webhook_secret' => self::WEBHOOK_SECRET,
            'app.receiver_url' => self::RECEIVER,
            'app.receiver_api_key' => 'receiver-key',
            'broadcasting.default' => 'null',
        ]);
        Http::preventStrayRequests();
        // asset()/url() would otherwise follow APP_URL from the local env file (differs in CI)
        URL::forceRootUrl('http://app.test');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function webhook(array $payload)
    {
        return $this->withHeaders(['X-Webhook-Secret' => self::WEBHOOK_SECRET])
            ->postJson('/api/whatsapp/webhook', $payload);
    }

    /** Every row of the covered tables, ordered by primary key, JSON columns decoded. */
    protected function dbState(): array
    {
        $state = [];
        foreach (self::TABLES as $table => $unstable) {
            $orderBy = $table === 'chat_user' ? ['chat_id', 'user_id'] : ['id'];
            $query = DB::table($table);
            foreach ($orderBy as $column) {
                $query->orderBy($column);
            }
            $state[$table] = $query->get()->map(function ($row) use ($unstable) {
                $row = (array) $row;
                foreach ($unstable as $column) {
                    if (array_key_exists($column, $row)) {
                        $row[$column] = $row[$column] === null ? null : '<unstable>';
                    }
                }

                return $row;
            })->all();
        }

        return $state;
    }

    /** Requests sent to the receiver, as [method, path, body]. */
    protected function receiverRequests(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => [
            'method' => $pair[0]->method(),
            'url' => str_replace(self::RECEIVER, '<receiver>', $pair[0]->url()),
            'body' => $pair[0]->data(),
            'api_key' => $pair[0]->header('X-API-Key')[0] ?? null,
        ])->values()->all();
    }

    protected function assertMatchesSnapshot(string $name, mixed $actual): void
    {
        $file = __DIR__ . '/__snapshots__/' . $name . '.json';
        $json = json_encode(self::normalize($actual), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

        if (getenv('UPDATE_SNAPSHOTS')) {
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, $json);
            $this->addToAssertionCount(1);

            return;
        }

        $this->assertFileExists($file, "Snapshot $name missing: run with UPDATE_SNAPSHOTS=1 and review it.");
        $this->assertSame(file_get_contents($file), $json, "Snapshot $name changed.");
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map([self::class, 'normalize'], $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        $trimmed = ltrim($value);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return ['<json>' => self::normalize($decoded)];
            }
        }
        $value = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '<uuid>', $value);
        $value = preg_replace('#(uploads/(?:[a-z_]+/)?)[A-Za-z0-9]{40}#', '$1<random40>', $value);
        // upload folders use date('Y/m/d'), i.e. the real clock
        $value = preg_replace('#(uploads/[a-z_]+/)\d{4}/\d{2}/\d{2}/#', '$1<date>/', $value);

        return $value;
    }

    /** A 1x1 PNG, base64. */
    protected function pngBase64(): string
    {
        return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    }
}
