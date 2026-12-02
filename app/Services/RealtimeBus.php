<?php

namespace App\Services;

use App\Events\CommunityChatsChanged;
use App\Events\CommunityMessagePosted;
use App\Events\CommunityMessageRemoved;
use App\Events\NotificationsPushed;
use App\Models\RealtimeSetting;

/**
 * The one place live events leave the API. The provider chosen in Settings (Reverb or Firebase) decides the transport, the
 * same on every server that shares the setting. Callers already swallow and log failures.
 */
class RealtimeBus
{
    private function firebase(): ?FirebaseRealtime
    {
        $cfg = RealtimeSetting::cached();

        return $cfg && $cfg->usesFirebase() ? new FirebaseRealtime($cfg) : null;
    }

    /** @param  list<string>  $publicIds */
    public function notifications(array $publicIds, array $payload): void
    {
        if ($fb = $this->firebase()) {
            $fb->publish(collect($publicIds)->mapWithKeys(fn ($id) => ['n/'.FirebaseRealtime::key('n', $id) => $payload])->all());

            return;
        }
        event(new NotificationsPushed($publicIds, $payload));
    }

    public function messagePosted(int $groupId, array $message): void
    {
        if ($fb = $this->firebase()) {
            $fb->publish(['g/'.FirebaseRealtime::key('g', $groupId) => ['event' => 'posted', 'message' => $message]]);

            return;
        }
        event(new CommunityMessagePosted($groupId, $message));
    }

    public function messageRemoved(int $groupId, int $messageId): void
    {
        if ($fb = $this->firebase()) {
            $fb->publish(['g/'.FirebaseRealtime::key('g', $groupId) => ['event' => 'removed', 'message_id' => $messageId]]);

            return;
        }
        event(new CommunityMessageRemoved($groupId, $messageId));
    }

    /** @param  list<string>  $publicIds */
    public function chatsChanged(array $publicIds, ?int $groupId): void
    {
        if ($fb = $this->firebase()) {
            $fb->publish(collect($publicIds)->mapWithKeys(fn ($id) => ['c/'.FirebaseRealtime::key('c', $id) => ['group_id' => $groupId]])->all());

            return;
        }
        event(new CommunityChatsChanged($publicIds, $groupId));
    }
}
