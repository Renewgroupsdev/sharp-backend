<?php

namespace App\Models;

use App\Support\AvatarStore;
use Illuminate\Database\Eloquent\Model;

/** The single row with the system logo and favicon. A null path means the app's built-in image. */
class BrandingSetting extends Model
{
    protected $fillable = ['logo_path', 'favicon_path', 'updated_by'];

    public static function current(): self
    {
        return static::query()->orderBy('id')->first() ?? static::create([])->refresh();
    }

    /** What a browser needs: the two links (null = built-in) and a version, so a replaced image is never served from cache. */
    public function present(): array
    {
        return [
            'logo_url' => AvatarStore::url($this->logo_path),
            'favicon_url' => AvatarStore::url($this->favicon_path),
            'version' => $this->updated_at?->timestamp,
        ];
    }
}
