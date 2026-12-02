<?php

namespace App\Providers;

use App\Models\RealtimeSetting;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        // Reverb key and secret saved in Settings win over .env, for publishing and for the Reverb server itself.
        if ($cfg = RealtimeSetting::cached()) {
            if ($cfg->reverb_key && $cfg->reverb_secret) {
                config(['broadcasting.connections.reverb.key' => $cfg->reverb_key, 'broadcasting.connections.reverb.secret' => $cfg->reverb_secret, 'reverb.apps.apps.0.key' => $cfg->reverb_key, 'reverb.apps.apps.0.secret' => $cfg->reverb_secret]);
            }
        }

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
            Limit::perMinute(5)->by(strtolower((string) $request->input('username')).'|'.$request->ip()),
        ]);
    }
}
