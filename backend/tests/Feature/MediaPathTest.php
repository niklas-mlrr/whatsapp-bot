<?php

namespace Tests\Feature;

use App\Http\Resources\WhatsAppMessageResource;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Regression: voice notes were stored as "<uuid>.ogg; codecs=opus"; WhatsAppMessageResource then
 * fell through to Storage::disk('s3'), whose adapter is not installed, and threw.
 */
class MediaPathTest extends TestCase
{
    use RefreshDatabase;

    public function test_extension_drops_mime_parameters(): void
    {
        $this->assertSame('ogg', WhatsAppMessageService::extensionFromMimeSubtype('audio/ogg; codecs=opus', 'mp3'));
        $this->assertSame('jpeg', WhatsAppMessageService::extensionFromMimeSubtype('image/jpeg', 'jpg'));
        $this->assertSame('mp4', WhatsAppMessageService::extensionFromMimeSubtype('video/MP4', 'bin'));
        $this->assertSame('mp3', WhatsAppMessageService::extensionFromMimeSubtype('audio/', 'mp3'));
        $this->assertSame('mp3', WhatsAppMessageService::extensionFromMimeSubtype('audio/x y', 'mp3'));
    }

    public function test_public_url_never_touches_s3_when_it_is_not_the_default_disk(): void
    {
        // The S3 adapter is not installed here either: touching the s3 disk would throw.
        Storage::fake('public');
        config(['filesystems.default' => 'local']);

        $this->assertNull(WhatsAppMessageResource::publicUrl('uploads/audio/missing.ogg'));
        $this->assertSame(
            'https://example.org/storage/uploads/audio/a.ogg; codecs=opus',
            WhatsAppMessageResource::publicUrl('https://example.org/storage/uploads/audio/a.ogg; codecs=opus')
        );
        $this->assertNull(WhatsAppMessageResource::publicUrl(null));
    }

    public function test_resource_with_missing_media_file_resolves(): void
    {
        Storage::fake('public');
        $message = WhatsAppMessage::factory()->create([
            'type' => 'audio',
            'media_url' => 'uploads/audio/2026/01/01/gone.ogg; codecs=opus',
            'metadata' => ['thumbnail_path' => 'uploads/thumbs/gone.jpg'],
        ]);

        $data = (new WhatsAppMessageResource($message->fresh()))->resolve();

        $this->assertSame($message->id, $data['id']);
    }

    public function test_repair_migration_renames_voice_notes_and_is_idempotent(): void
    {
        Storage::fake('public');
        $old = 'uploads/audio/2026/11/17/abc.ogg; codecs=opus';
        Storage::disk('public')->put($old, 'OggS');
        $message = WhatsAppMessage::factory()->create([
            'type' => 'audio',
            'media_url' => $old,
            'metadata' => ['media_path' => $old, 'filename' => 'abc.ogg; codecs=opus', 'original_mimetype' => 'audio/ogg; codecs=opus'],
        ]);
        $untouched = WhatsAppMessage::factory()->create(['type' => 'audio', 'media_url' => 'uploads/audio/x;y.ogg']);

        $migration = require database_path('migrations/2026_12_09_000000_repair_media_names_with_mime_parameters.php');
        $migration->up();
        $migration->up();

        Storage::disk('public')->assertMissing($old);
        Storage::disk('public')->assertExists('uploads/audio/2026/11/17/abc.ogg');

        $row = DB::table('whatsapp_messages')->find($message->id);
        $this->assertSame('uploads/audio/2026/11/17/abc.ogg', $row->media_url);
        $metadata = json_decode($row->metadata, true);
        $this->assertSame('uploads/audio/2026/11/17/abc.ogg', $metadata['media_path']);
        $this->assertSame('abc.ogg', $metadata['filename']);
        $this->assertSame('audio/ogg; codecs=opus', $metadata['original_mimetype']);

        // file missing -> left alone
        $this->assertSame('uploads/audio/x;y.ogg', DB::table('whatsapp_messages')->find($untouched->id)->media_url);
    }
}
