<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** The single row that chooses how live updates travel. Secrets are stored encrypted and never sent back to a browser. */
class RealtimeSetting extends Model
{
    public const REVERB = 'reverb';

    public const FIREBASE = 'firebase';

    protected $fillable = [
        'provider', 'reverb_key', 'reverb_secret', 'firebase_api_key', 'firebase_project_id', 'firebase_database_url',
        'firebase_app_id', 'firebase_auth_domain', 'firebase_database_secret', 'updated_by',
    ];

    protected $hidden = ['reverb_secret', 'firebase_database_secret'];

    protected function casts(): array
    {
        return ['reverb_secret' => 'encrypted', 'firebase_database_secret' => 'encrypted'];
    }

    public static function current(): self
    {
        return static::query()->orderBy('id')->first() ?? static::create(['provider' => self::REVERB])->refresh();
    }

    /** Read-only lookup for hot paths and boot: null if the table is not there yet or the database is unreachable. */
    public static function cached(): ?self
    {
        try {
            if (! Schema::hasTable('realtime_settings')) {
                return null;
            }

            return Cache::remember('realtime_settings', 60, fn () => static::query()->orderBy('id')->first() ?? false) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function forget(): void
    {
        Cache::forget('realtime_settings');
    }

    public function usesFirebase(): bool
    {
        return $this->provider === self::FIREBASE && $this->firebaseReady();
    }

    public function firebaseReady(): bool
    {
        return $this->firebase_api_key && $this->firebase_project_id && $this->firebase_database_url && $this->firebase_app_id && $this->firebase_database_secret;
    }
}
