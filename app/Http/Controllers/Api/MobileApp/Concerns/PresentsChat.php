<?php

namespace App\Http\Controllers\Api\MobileApp\Concerns;

use App\Enums\Role;
use App\Exceptions\MobileApiException;
use App\Models\CommonFloorMessage;
use App\Models\CommunityGroup;
use App\Models\CommunityMessage;
use App\Models\User;
use App\Services\CommunityAccess;
use App\Services\CommunityChatStateService;
use App\Support\MobileUploadStore;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Maps the community model (groups, messages, people) onto the chat shapes of the mobile spec (sections 22-25).
 * The using controller holds `$access` (CommunityAccess) and, for message status, `$states` (CommunityChatStateService).
 *
 * @property-read CommunityAccess $access
 * @property-read CommunityChatStateService $states
 */
trait PresentsChat
{
    /** Roles that may create groups (same list as the web route). */
    private function canCreate(User $user): bool
    {
        return in_array($user->role, [Role::SuperAdmin, Role::Admin, Role::Ob, Role::Member, Role::Institution], true);
    }

    /** Staff, or the person who created the group (the same rule CommunityGroupService enforces). */
    private function canManage(User $user, CommunityGroup $group): bool
    {
        return $this->access->isStaff($user) || $group->created_by === $user->id;
    }

    /** The group of the URL; 404 when it does not exist, 403 when the caller may not read it. */
    private function resolveGroup(User $user, string $id): CommunityGroup
    {
        $group = CommunityGroup::query()->find((int) $id) ?? throw MobileApiException::notFound('Conversation not found.');
        if (! $this->access->canView($user, $group)) {
            throw MobileApiException::forbidden('You are not a member of this conversation.');
        }

        return $group;
    }

    private function kindKey(CommunityGroup $group): string
    {
        return match (true) {
            $group->isDm() => 'personal',
            $group->isAnnouncement() => 'announcement',
            default => 'group',
        };
    }

    private function scopeKey(CommunityGroup $group): string
    {
        return match ($group->source) {
            CommunityGroup::FLOOR => 'org',
            CommunityGroup::COURSE => 'course',
            default => 'custom',
        };
    }

    /**
     * Conversation items for groups already decorated by CommunityGroupService (unread, pinned, member count).
     *
     * @param  Collection<int, CommunityGroup>  $groups
     * @return Collection<int, array<string, mixed>>
     */
    private function conversationItems(Collection $groups, User $viewer, bool $manage = false): Collection
    {
        $ids = $groups->pluck('id');
        $handAdded = DB::table('community_group_members')->whereIn('group_id', $ids)->get(['group_id', 'user_id'])->groupBy('group_id');
        $last = $this->lastMessages($groups);

        return $groups->map(function (CommunityGroup $g) use ($viewer, $manage, $handAdded, $last) {
            $custom = $g->source === CommunityGroup::CUSTOM;
            $pinned = $g->getAttribute('pinned_at') !== null;

            return [
                'id' => (string) $g->id,
                'kind' => $this->kindKey($g),
                'scope' => $this->scopeKey($g),
                'title' => (string) $g->getAttribute('title'),
                'created_by' => $g->created_by ? (string) $g->created_by : null,
                // Floor and course groups follow enrolment, so only people added by hand are listed.
                'member_ids' => $custom ? $handAdded->get($g->id, collect())->pluck('user_id')->map(fn ($id) => (string) $id)->values()->all() : [],
                'member_count' => (int) $g->getAttribute('members_total'),
                'pinned' => $pinned,
                'unread' => (int) $g->getAttribute('unread'),
                'last_message' => $last[$g->id] ?? null,
                'actions' => $manage
                    ? ($this->canManage($viewer, $g) && $custom ? ['rename', 'members', 'delete'] : [])
                    : ['open', $pinned ? 'unpin' : 'pin'],
            ];
        })->values();
    }

    /**
     * The newest visible message of each group, in the last_message shape.
     *
     * @param  Collection<int, CommunityGroup>  $groups
     * @return array<int, array<string, mixed>>
     */
    private function lastMessages(Collection $groups): array
    {
        $out = [];
        $regular = $groups->reject(fn (CommunityGroup $g) => $g->usesFloorMessages())->pluck('id');
        if ($regular->isNotEmpty()) {
            CommunityMessage::visible()->whereIn('group_id', $regular)->selectRaw('distinct on (group_id) *')
                ->orderBy('group_id')->orderByDesc('id')->with('author:id,name')->get()
                ->each(function (CommunityMessage $m) use (&$out) {
                    $out[$m->group_id] = $this->lastMessageItem($m);
                });
        }
        $floor = $groups->first(fn (CommunityGroup $g) => $g->usesFloorMessages());
        if ($floor && $m = CommonFloorMessage::visible()->with('author:id,name')->latest('id')->first()) {
            $out[$floor->id] = $this->lastMessageItem($m);
        }

        return $out;
    }

    private function lastMessageItem(CommonFloorMessage|CommunityMessage $m): array
    {
        return [
            'id' => (string) $m->id,
            'sender_id' => $m->user_id ? (string) $m->user_id : null,
            'sender_name' => $m->author?->name,
            'type' => $this->typeOf($m->attachment_mime),
            'text' => (string) ($m instanceof CommonFloorMessage ? $m->message : $m->body),
            'created_at' => $m->created_at->toIso8601String(),
            'deleted' => false,
        ];
    }

    private function typeOf(?string $mime): string
    {
        return match (true) {
            $mime === null || $mime === '' => 'text',
            str_starts_with($mime, 'image/') => 'image',
            str_starts_with($mime, 'video/') => 'video',
            default => 'file',
        };
    }

    /** A message row in the same array shape CommunityMessageService returns. */
    private function shapeMessage(CommunityGroup $group, CommonFloorMessage|CommunityMessage $m): array
    {
        return [
            'id' => $m->id,
            'group_id' => $group->id,
            'body' => $m instanceof CommonFloorMessage ? $m->message : $m->body,
            'at' => $m->created_at,
            'author' => $m->author,
            'attachment' => $m->attachment_path ? ['name' => $m->attachment_name, 'mime' => $m->attachment_mime, 'size' => $m->attachment_size] : null,
        ];
    }

    /**
     * "read" when the other side has read past the message (own messages) or the viewer has (other people's), else "sent".
     *
     * @return Closure(array): string
     */
    private function statusResolver(User $viewer, CommunityGroup $group): Closure
    {
        $mine = $this->states->lastRead($viewer, $group);
        $others = (int) DB::table('community_chat_states')->where('group_id', $group->id)->where('user_id', '<>', $viewer->id)->max('last_read_message_id');

        return fn (array $m) => ($m['author']?->id === $viewer->id ? $m['id'] <= $others : $m['id'] <= $mine) ? 'read' : 'sent';
    }

    /** Ids of the messages this person pinned in the group. */
    private function pinnedIds(User $viewer, CommunityGroup $group): array
    {
        return DB::table('community_pinned_messages')->where(['group_id' => $group->id, 'user_id' => $viewer->id])->pluck('message_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @param  array<string, mixed>  $m  as shapeMessage() / CommunityMessageService build it
     * @param  Closure(array): string  $statusOf
     */
    private function messageItem(array $m, CommunityGroup $group, User $viewer, bool $pinned, Closure $statusOf): array
    {
        $file = $m['attachment'] ?? null;
        $delete = $this->access->isStaff($viewer) && ! $group->isDm();

        return [
            'id' => (string) $m['id'],
            'conversation_id' => (string) $m['group_id'],
            'sender_id' => $m['author'] ? (string) $m['author']->id : null,
            'sender_name' => $m['author']?->name,
            'type' => $this->typeOf($file['mime'] ?? null),
            'text' => (string) ($m['body'] ?? ''),
            'attachment' => $file ? [
                'name' => $file['name'],
                'size_bytes' => (int) $file['size'],
                'url' => url("/api/web/community/groups/{$m['group_id']}/messages/{$m['id']}/file"),
            ] : null,
            'created_at' => $m['at']->toIso8601String(),
            'pinned' => $pinned,
            'deleted' => false,
            'status' => $statusOf($m),
            'actions' => array_values(array_filter([$pinned ? 'unpin' : 'pin', $delete ? 'delete' : null])),
        ];
    }

    /** One person in the ChatPerson shape. */
    private function personItem(User $u): array
    {
        $seen = $u->last_seen_at ?? $u->last_login;

        return [
            'id' => (string) $u->id,
            'name' => $u->name,
            'role_key' => $u->role->value,
            'role_label' => ucwords(str_replace('_', ' ', $u->role->value)),
            'institute_id' => $u->college_id ? (string) $u->college_id : null,
            'institute_name' => $u->college?->name ?? $u->org,
            'batch' => $u->batch?->name,
            'code' => $u->public_id,
            'last_seen' => $seen?->toIso8601String(),
        ];
    }

    /** Size limits (MB) of what a chat message may carry: the same limits the upload endpoint enforces. */
    private function limits(): array
    {
        $mb = fn (string $type) => (int) (MobileUploadStore::TYPES[$type]['max_kb'] / 1024);

        return ['image_mb' => $mb('image'), 'video_mb' => $mb('video'), 'file_mb' => $mb('document')];
    }
}
