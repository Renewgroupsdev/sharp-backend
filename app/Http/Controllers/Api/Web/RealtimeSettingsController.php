<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\ApiController;
use App\Models\RealtimeSetting;
use App\Services\AuditLogger;
use App\Services\CommunityAccess;
use App\Services\FirebaseRealtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * How live updates travel. Everyone signed in reads `config` (what their browser needs to connect); only the Super Admin
 * reads or changes the settings, and secrets are never sent back.
 */
class RealtimeSettingsController extends ApiController
{
    public function __construct(private readonly AuditLogger $audit, private readonly CommunityAccess $access) {}

    /** What this browser needs to connect. Firebase also gets the unguessable path keys of this person's own channels. */
    public function config(Request $request): JsonResponse
    {
        $cfg = RealtimeSetting::cached();
        if ($cfg && $cfg->usesFirebase()) {
            try {
                $user = $request->user();
                $public = (string) $user->public_id;
                $groups = $this->access->visibleTo($user)->pluck('community_groups.id')->mapWithKeys(fn ($id) => [(string) $id => FirebaseRealtime::key('g', $id)])->all();

                return $this->ok(['provider' => 'firebase', 'firebase' => [
                    'apiKey' => $cfg->firebase_api_key, 'projectId' => $cfg->firebase_project_id, 'databaseURL' => $cfg->firebase_database_url,
                    'appId' => $cfg->firebase_app_id, 'authDomain' => $cfg->firebase_auth_domain ?: $cfg->firebase_project_id.'.firebaseapp.com',
                    'keys' => ['n' => FirebaseRealtime::key('n', $public), 'c' => FirebaseRealtime::key('c', $public), 'g' => (object) $groups],
                ]]);
            } catch (Throwable $e) {
                report($e); // fall through: the screens keep their slow refresh

                return $this->ok(['provider' => 'none']);
            }
        }

        return $this->ok(['provider' => 'reverb', 'reverb' => ['key' => $cfg?->reverb_key ?: null]]);
    }

    public function show(): JsonResponse
    {
        return $this->ok(['settings' => $this->present(RealtimeSetting::current())]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', 'in:reverb,firebase'],
            'reverb_key' => ['nullable', 'string', 'max:255'],
            'reverb_secret' => ['nullable', 'string', 'max:255'],
            'firebase_api_key' => ['nullable', 'string', 'max:255'],
            'firebase_project_id' => ['nullable', 'string', 'max:255'],
            'firebase_database_url' => ['nullable', 'url', 'max:255'],
            'firebase_app_id' => ['nullable', 'string', 'max:255'],
            'firebase_auth_domain' => ['nullable', 'string', 'max:255'],
            'firebase_database_secret' => ['nullable', 'string', 'max:500'],
        ]);

        $row = RealtimeSetting::current();
        // A blank secret means "keep the saved one".
        foreach (['reverb_secret', 'firebase_database_secret'] as $secret) {
            if (($data[$secret] ?? '') === '') {
                unset($data[$secret]);
            }
        }
        $row->fill($data + ['updated_by' => $request->user()->id]);
        if ($row->provider === RealtimeSetting::FIREBASE && ! $row->firebaseReady()) {
            throw ValidationException::withMessages(['provider' => 'Firebase needs the API key, project id, database URL, app id and the database secret before it can be switched on.']);
        }
        $row->save();
        RealtimeSetting::forget();

        $this->audit->record($request->user(), 'Changed live update settings', 'Settings', 'Live updates now use '.ucfirst($row->provider));

        return $this->ok(['settings' => $this->present($row->refresh())]);
    }

    /** Checks the saved keys of one provider (`provider`: reverb or firebase) by sending one harmless test event. */
    public function test(Request $request): JsonResponse
    {
        if ($request->input('provider') === RealtimeSetting::REVERB) {
            return $this->testReverb();
        }

        $row = RealtimeSetting::current();
        if (! $row->firebaseReady()) {
            return $this->ok(['works' => false, 'message' => 'Save every Firebase field first.']);
        }
        try {
            (new FirebaseRealtime($row))->check();

            return $this->ok(['works' => true, 'message' => 'Firebase accepted a test write.']);
        } catch (Throwable $e) {
            return $this->ok(['works' => false, 'message' => $e->getMessage()]);
        }
    }

    /** Publishes one event to the Reverb server with the key and secret in use (Settings, else .env). */
    private function testReverb(): JsonResponse
    {
        $cfg = config('broadcasting.connections.reverb');
        if (empty($cfg['key']) || empty($cfg['secret']) || empty($cfg['app_id'])) {
            return $this->ok(['works' => false, 'message' => 'Reverb has no key, secret or app id. Save them here or set REVERB_APP_* in .env.']);
        }
        try {
            Broadcast::purge('reverb'); // pick up keys just saved
            Broadcast::connection('reverb')->broadcast(['sharp-test'], 'ping', ['ts' => time()]);

            return $this->ok(['works' => true, 'message' => 'Reverb accepted a test event at '.($cfg['options']['host'] ?? '?').':'.($cfg['options']['port'] ?? '?').'.']);
        } catch (Throwable $e) {
            return $this->ok(['works' => false, 'message' => 'Reverb did not accept the event. Is "php artisan reverb:start" running, and do the key and secret match? ('.mb_substr($e->getMessage(), 0, 160).')']);
        }
    }

    private function present(RealtimeSetting $s): array
    {
        return [
            'provider' => $s->provider,
            'reverb_key' => $s->reverb_key,
            'has_reverb_secret' => (bool) $s->reverb_secret,
            'firebase_api_key' => $s->firebase_api_key,
            'firebase_project_id' => $s->firebase_project_id,
            'firebase_database_url' => $s->firebase_database_url,
            'firebase_app_id' => $s->firebase_app_id,
            'firebase_auth_domain' => $s->firebase_auth_domain,
            'has_database_secret' => (bool) $s->firebase_database_secret,
        ];
    }
}
