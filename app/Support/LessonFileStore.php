<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Lesson uploads live on the private disk. A lesson keeps a stable, unsigned link (`.../lesson-files/{name}`);
 * whenever a lesson is sent to a client, `sign()` swaps it for a short-lived signed link, and `normalize()`
 * strips the signature again before a lesson is saved.
 */
class LessonFileStore
{
    public const DIR = 'lessons';

    private const ROUTE = 'web.lesson-file';

    private const TTL_HOURS = 6;

    /** Stores the upload and returns its stable link. */
    public static function save(UploadedFile $file): string
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $name = bin2hex(random_bytes(20)).'.'.$ext;
        $file->storeAs(self::DIR, $name, 'local');

        return self::stableUrl($name);
    }

    public static function stableUrl(string $name): string
    {
        return route(self::ROUTE, ['name' => $name]);
    }

    /** Disk and path of a stored file; files uploaded before this change may still sit on the public disk. */
    public static function locate(string $name): ?array
    {
        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists(self::DIR.'/'.$name)) {
                return [$disk, self::DIR.'/'.$name];
            }
        }

        return null;
    }

    /** Name of the file a lesson link points at (stable link or the legacy `/storage/lessons/..` link), or null for any other link. */
    public static function nameOf(?string $url): ?string
    {
        $path = $url ? (string) parse_url($url, PHP_URL_PATH) : '';

        return preg_match('#/(?:lesson-files|storage/'.self::DIR.')/([A-Za-z0-9]+\.[A-Za-z0-9]+)$#', $path, $m) ? $m[1] : null;
    }

    /** Link for a client: our own files get a signed, expiring link; external links pass through. */
    public static function sign(?string $url): ?string
    {
        $name = self::nameOf($url);

        return $name
            ? URL::temporarySignedRoute(self::ROUTE, now()->addHours(self::TTL_HOURS), ['name' => $name])
            : $url;
    }

    /** Link for the database: our own files back to the stable link (no signature, no legacy public path). */
    public static function normalize(?string $url): ?string
    {
        $name = self::nameOf($url);

        return $name ? self::stableUrl($name) : $url;
    }
}
