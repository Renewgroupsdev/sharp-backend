<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\ApiController;
use App\Models\RealtimeSetting;
use App\Services\AuditLogger;
use App\Services\PushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A person's browsers that allowed desktop notifications. */
class PushController extends ApiController
{
    public function __construct(private readonly PushService $push, private readonly AuditLogger $audit) {}

    /** Whether an admin turned desktop notifications on, and the public key a browser subscribes with (null when the server cannot make keys). */
    public function key(): JsonResponse
    {
        $on = RealtimeSetting::pushOn();

        return $this->ok(['enabled' => $on, 'public_key' => $on ? $this->push->publicKey() : null]);
    }

    /** Admin / Super Admin: offer desktop notifications to every login, or stop. */
    public function setEnabled(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        RealtimeSetting::current()->update(['push_enabled' => $data['enabled']]);
        RealtimeSetting::forget();
        $this->audit->record($request->user(), 'Changed desktop notifications', 'Settings', $data['enabled'] ? 'Turned on for everyone' : 'Turned off for everyone');

        return $this->ok(['enabled' => (bool) $data['enabled']]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url', 'max:2000'],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'contentEncoding' => ['nullable', 'in:aes128gcm,aesgcm'],
        ]);
        $this->push->subscribe($request->user(), $data, $request->userAgent());

        return $this->ok(['subscribed' => true]);
    }

    public function unsubscribe(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'url', 'max:2000']]);
        $this->push->unsubscribe($request->user(), $data['endpoint']);

        return $this->ok(['subscribed' => false]);
    }
}
