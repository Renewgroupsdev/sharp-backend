<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Files the app uploads first (POST /{role}/uploads) and then attaches to something (a chat message...).
 * They sit on the private disk under the uploader's folder; `id` is a random hex name, `url` is a signed, expiring link.
 */
final class MobileUploadStore
{
    public const TYPES = [
        'image' => ['ext' => 'jpg,jpeg,png,webp,gif', 'max_kb' => 5120],
        'video' => ['ext' => 'mp4,webm,mov', 'max_kb' => 25600],
        'document' => ['ext' => 'pdf,doc,docx,xls,xlsx,ppt,pptx,txt,zip', 'max_kb' => 10240],
    ];

    private const DIR = 'mobile-uploads';

    private const TTL_HOURS = 6;

    /** @return array{id: string, url: string, thumb_url: ?string, mime: string, size: int, name: string} */
    public static function save(User $user, UploadedFile $file, string $type): array
    {
        $id = bin2hex(random_bytes(16));
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $mime = (string) $file->getMimeType();
        $size = (int) $file->getSize();
        $name = $file->getClientOriginalName();
        $file->storeAs(self::DIR.'/'.$user->id, $id.'.'.$ext, 'local');

        return ['id' => $id, 'url' => self::url($user->id, $id.'.'.$ext), 'thumb_url' => $type === 'image' ? self::url($user->id, $id.'.'.$ext) : null, 'mime' => $mime, 'size' => $size, 'name' => $name];
    }

    public static function url(int $userId, string $file): string
    {
        return URL::temporarySignedRoute('mobile_app.file', now()->addHours(self::TTL_HOURS), ['owner' => $userId, 'name' => $file]);
    }

    /** Path on the private disk of an upload made by this user, or null. */
    public static function find(User $user, string $id): ?string
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $id)) {
            return null;
        }
        $hit = collect(Storage::disk('local')->files(self::DIR.'/'.$user->id))->first(fn (string $p) => str_starts_with(basename($p), $id.'.'));

        return $hit ?: null;
    }

    public static function path(int $owner, string $name): ?string
    {
        $path = self::DIR.'/'.$owner.'/'.$name;

        return preg_match('/^[a-f0-9]{32}\.[a-z0-9]+$/', $name) && Storage::disk('local')->exists($path) ? $path : null;
    }
}
