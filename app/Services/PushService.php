<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\RealtimeSetting;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Throwable;

/**
 * Desktop notifications that reach a browser even when the SHARP tab is closed (standard Web Push with VAPID keys, so it works
 * in Chrome, Edge, Firefox and Safari without a Firebase service account). Sending never blocks or fails the action that
 * caused it.
 */
class PushService
{
    /** The public key the browser subscribes with. The pair is made once, on first use, and kept in the live-update settings row. */
    public function publicKey(): ?string
    {
        try {
            return $this->keys()['publicKey'];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @param  array{endpoint: string, keys: array{p256dh: string, auth: string}, contentEncoding?: string}  $sub */
    public function subscribe(User $user, array $sub, ?string $userAgent): void
    {
        // The browser's endpoint is unique: if another person signed in on it before, it now belongs to this person.
        PushSubscription::updateOrCreate(['endpoint_hash' => hash('sha256', $sub['endpoint'])], [
            'user_id' => $user->id, 'endpoint' => $sub['endpoint'], 'public_key' => $sub['keys']['p256dh'], 'auth_token' => $sub['keys']['auth'],
            'content_encoding' => $sub['contentEncoding'] ?? 'aes128gcm', 'user_agent' => $userAgent ? mb_substr($userAgent, 0, 255) : null,
        ]);
    }

    public function unsubscribe(User $user, string $endpoint): void
    {
        PushSubscription::where('user_id', $user->id)->where('endpoint_hash', hash('sha256', $endpoint))->delete();
    }

    /**
     * Sends one notification to every browser of the given people.
     *
     * @param  list<int>  $userIds
     * @param  array{title: string, body?: string, url?: string, tag?: string}  $payload  `url` is an app path such as /app/community?chat=3
     */
    public function toUsers(array $userIds, array $payload): void
    {
        if (! $userIds || ! RealtimeSetting::pushOn()) {
            return;
        }
        // After the response, so the person who caused it never waits for the push services.
        dispatch(fn () => $this->deliver($userIds, $payload))->afterResponse();
    }

    private function deliver(array $userIds, array $payload): void
    {
        try {
            $subs = PushSubscription::whereIn('user_id', $userIds)->get();
            if ($subs->isEmpty()) {
                return;
            }
            $keys = $this->keys();
            $push = new WebPush(['VAPID' => ['subject' => config('app.url') ?: 'mailto:admin@example.com', 'publicKey' => $keys['publicKey'], 'privateKey' => $keys['privateKey']]], ['TTL' => 3600, 'urgency' => 'high'], null);
            $push->setAutomaticPadding(false);
            $json = json_encode([
                'title' => mb_substr((string) $payload['title'], 0, 120), 'body' => mb_substr((string) ($payload['body'] ?? ''), 0, 240),
                'url' => (string) ($payload['url'] ?? ''), 'tag' => (string) ($payload['tag'] ?? ''),
            ], JSON_UNESCAPED_UNICODE);

            foreach ($subs as $s) {
                $push->queueNotification(Subscription::create([
                    'endpoint' => $s->endpoint, 'publicKey' => $s->public_key, 'authToken' => $s->auth_token, 'contentEncoding' => $s->content_encoding,
                ]), $json);
            }
            foreach ($push->flush() as $report) {
                // A browser that was uninstalled or revoked the permission answers 404/410: forget it.
                if ($report->isSubscriptionExpired()) {
                    PushSubscription::where('endpoint_hash', hash('sha256', $report->getEndpoint()))->delete();
                } elseif (! $report->isSuccess()) {
                    Log::info('Web push not delivered: '.$report->getReason());
                }
            }
        } catch (Throwable $e) {
            Log::warning('Web push failed: '.$e->getMessage());
        }
    }

    /** @return array{publicKey: string, privateKey: string} */
    private function keys(): array
    {
        $row = RealtimeSetting::current();
        if (! $row->vapid_public_key || ! $row->vapid_private_key) {
            $pair = VAPID::createVapidKeys();
            $row->forceFill(['vapid_public_key' => $pair['publicKey'], 'vapid_private_key' => $pair['privateKey']])->save();
            RealtimeSetting::forget();
        }

        return ['publicKey' => $row->vapid_public_key, 'privateKey' => $row->vapid_private_key];
    }
}
