<?php

namespace App\Services;

use App\Models\RealtimeSetting;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Firebase Realtime Database as the live-update transport, using the database secret (no service-account key needed).
 * Laravel writes short-lived events under rt/..., and open screens listen. An event is deleted right after it is written:
 * connected screens have already received it, and a screen that was offline catches up through the API like it does
 * without live updates.
 *
 * Browsers do not sign in, so the rules cannot tell people apart. Instead every path ends in an unguessable key
 * (HMAC of the id with this app's APP_KEY): rt/n/{key} notifications, rt/c/{key} chat list changes, rt/g/{key} one
 * group's messages. The API hands a person only their own keys and those of the groups they may read, and the rules
 * (see deploy/firebase-realtime.md) allow reading a single key but never listing a parent.
 */
class FirebaseRealtime
{
    public function __construct(private readonly RealtimeSetting $cfg) {}

    /** The unguessable path segment for one thing: kind 'n' or 'c' with a public id, 'g' with a group id. */
    public static function key(string $kind, string|int $id): string
    {
        return substr(hash_hmac('sha256', $kind.':'.$id, (string) config('app.key')), 0, 32);
    }

    /** Writes one event to several paths ("n/<key>" => payload) in a single request. */
    public function publish(array $targets): void
    {
        $ts = (int) (microtime(true) * 1000);
        $writes = [];
        $clears = [];
        foreach ($targets as $path => $payload) {
            $key = $ts.'-'.bin2hex(random_bytes(3));
            $writes["rt/{$path}/{$key}"] = $payload + ['ts' => $ts];
            $clears["rt/{$path}/{$key}"] = null;
        }
        $this->patch($writes);
        // Remove after the response is sent so a request never waits for the clean-up.
        dispatch(fn () => $this->patch($clears))->afterResponse();
    }

    /** Throws with a readable reason if the keys do not work; used by the Test button. */
    public function check(): void
    {
        $this->patch(['rt/ping' => ['ts' => time()]]);
        $this->patch(['rt/ping' => null]);
    }

    private function patch(array $data): void
    {
        $url = rtrim((string) $this->cfg->firebase_database_url, '/').'/.json';
        $res = Http::timeout(8)->withQueryParameters(['auth' => $this->cfg->firebase_database_secret])->patch($url, $data);
        if ($res->failed()) {
            throw new RuntimeException('Firebase write failed ('.$res->status().'): '.mb_substr($res->body(), 0, 200));
        }
    }
}
