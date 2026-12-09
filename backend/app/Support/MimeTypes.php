<?php

namespace App\Support;

/**
 * File extensions for stored media (webhook ingestion and dashboard uploads/sends).
 */
final class MimeTypes
{
    private const EXTENSIONS = [
        // images
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
        'image/bmp' => 'bmp',
        // video
        'video/mp4' => 'mp4',
        'video/mpeg' => 'mpeg',
        'video/quicktime' => 'mov',
        'video/x-msvideo' => 'avi',
        'video/x-matroska' => 'mkv',
        'video/webm' => 'webm',
        'video/3gpp' => '3gp',
        // audio
        'audio/mpeg' => 'mp3',
        'audio/ogg' => 'ogg',
        'audio/opus' => 'opus',
        'audio/wav' => 'wav',
        'audio/webm' => 'webm',
        'audio/aac' => 'aac',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        // documents
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/zip' => 'zip',
        'application/x-rar-compressed' => 'rar',
        'application/x-7z-compressed' => '7z',
        'application/json' => 'json',
        'application/xml' => 'xml',
        'text/xml' => 'xml',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
    ];

    /**
     * "audio/ogg; codecs=opus" -> "ogg". Parameters are ignored (they once ended up in file
     * names). Unknown types use their subtype when it is a short plain token ("image/heic" ->
     * "heic", "application/x-foo" -> "foo"), else the fallback.
     */
    public static function extension(?string $mimeType, string $fallback = 'bin'): string
    {
        $base = strtolower(trim(explode(';', (string) $mimeType)[0]));

        if (isset(self::EXTENSIONS[$base])) {
            return self::EXTENSIONS[$base];
        }

        $subtype = preg_replace('/^x-/', '', substr($base, strpos($base, '/') === false ? strlen($base) : strpos($base, '/') + 1));

        return preg_match('/^[a-z0-9]{1,8}$/', $subtype) ? $subtype : $fallback;
    }
}
