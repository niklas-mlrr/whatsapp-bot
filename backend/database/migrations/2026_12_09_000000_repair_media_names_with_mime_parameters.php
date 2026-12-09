<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Incoming voice notes were stored as "<uuid>.ogg; codecs=opus" (extension taken from the full
 * MIME type, parameters included). Such names are served as application/octet-stream and broke
 * WhatsAppMessageResource. Renames each file to "<uuid>.ogg" on the public disk and rewrites
 * media_url, metadata.media_path and metadata.filename. Idempotent; rows whose file is missing
 * or whose clean name is already taken are left alone and logged.
 */
return new class extends Migration
{
    public function up(): void
    {
        $disk = Storage::disk('public');

        DB::table('whatsapp_messages')
            ->where('media_url', 'like', '%;%')
            ->orderBy('id')
            ->get(['id', 'media_url', 'metadata'])
            ->each(function ($row) use ($disk) {
                $old = $row->media_url;
                $new = rtrim(Str::before($old, ';'));

                if ($new === $old || !$disk->exists($old) || $disk->exists($new)) {
                    Log::warning('Media name repair skipped', ['message_id' => $row->id]);

                    return;
                }

                $disk->move($old, $new);

                $metadata = json_decode((string) $row->metadata, true);
                if (is_array($metadata)) {
                    foreach (['media_path' => [$old, $new], 'filename' => [basename($old), basename($new)]] as $key => [$from, $to]) {
                        if (($metadata[$key] ?? null) === $from) {
                            $metadata[$key] = $to;
                        }
                    }
                }

                DB::table('whatsapp_messages')->where('id', $row->id)->update([
                    'media_url' => $new,
                    'metadata' => is_array($metadata) ? json_encode($metadata) : $row->metadata,
                ]);
            });
    }

    public function down(): void
    {
        // Not reversible: the old names were a bug.
    }
};
