<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The system logo and favicon, sent as data URLs and kept on the public disk under a random name. PNG, JPEG and WebP only
 * (an SVG can carry script); the favicon may also be an .ico. Each kind has its own size limit.
 */
class BrandStore
{
    /** Per kind: max bytes and the accepted types (mime => extension). */
    private const KINDS = [
        'logo' => ['max' => 500 * 1024, 'types' => ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp']],
        'favicon' => ['max' => 100 * 1024, 'types' => ['image/png' => 'png', 'image/x-icon' => 'ico', 'image/vnd.microsoft.icon' => 'ico', 'image/webp' => 'webp']],
    ];

    /** Stores the image and returns its path; the caller deletes the old file once the row is saved. */
    public static function save(string $kind, string $dataUrl): string
    {
        $rule = self::KINDS[$kind];
        $label = ucfirst($kind);
        if (! preg_match('#^data:(image/[a-z0-9.+-]+);base64,([A-Za-z0-9+/=\s]+)$#i', $dataUrl, $m) || ! isset($rule['types'][strtolower($m[1])])) {
            throw ValidationException::withMessages([$kind => $label.' must be a '.self::allowed($rule['types']).' image.']);
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > $rule['max']) {
            throw ValidationException::withMessages([$kind => $label.' must be under '.intdiv($rule['max'], 1024).' KB.']);
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! isset($rule['types'][$info['mime']])) {
            throw ValidationException::withMessages([$kind => 'That file is not a valid '.$kind.' image.']);
        }

        $path = 'branding/'.$kind.'-'.Str::random(32).'.'.$rule['types'][$info['mime']];
        Storage::disk('public')->put($path, $bytes);

        return $path;
    }

    /**
     * Keeps a permanent copy of the current system logo for a certificate that is being issued, so replacing the logo later never
     * changes it. Named by the file's hash, so every certificate issued with the same logo shares one copy. Returns the path, or
     * null when no logo was uploaded (the built-in logo never changes, so there is nothing to keep).
     */
    public static function freezeLogo(): ?string
    {
        $source = \App\Models\BrandingSetting::current()->logo_path;
        $disk = Storage::disk('public');
        if (! $source || ! $disk->exists($source)) {
            return null;
        }
        $path = 'branding/frozen/'.sha1_file($disk->path($source)).'.'.pathinfo($source, PATHINFO_EXTENSION);
        if (! $disk->exists($path)) {
            $disk->copy($source, $path);
        }

        return $path;
    }

    /** A certificate design for a browser: the frozen logo path becomes a link (`logo_url`); the path itself is not sent. */
    public static function withLogoUrl(?array $design): ?array
    {
        if ($design === null) {
            return null;
        }
        if (! empty($design['logo_ref'])) {
            $design['logo_url'] = AvatarStore::url($design['logo_ref']);
        }
        unset($design['logo_ref']);

        return $design;
    }

    public static function delete(?string $path): void
    {
        if ($path) {
            Storage::disk('public')->delete($path);
        }
    }

    /** @param array<string, string> $types */
    private static function allowed(array $types): string
    {
        return strtoupper(implode(', ', array_unique(array_values($types))));
    }
}
