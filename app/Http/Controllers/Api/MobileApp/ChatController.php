<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Exceptions\MobileApiException;
use App\Http\Controllers\Api\MobileApp\Concerns\PresentsChat;
use App\Models\Batch;
use App\Models\College;
use App\Models\CommunityGroup;
use App\Models\User;
use App\Services\CommunityAccess;
use App\Services\CommunityChatStateService;
use App\Services\CommunityGroupService;
use App\Services\CommunityMessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Chat list, chat room details, community groups (create, rename, members, delete) and pinned messages. Spec sections 22-25. */
class ChatController extends MobileAppController
{
    use PresentsChat;

    public function __construct(
        private readonly CommunityGroupService $groups,
        private readonly CommunityMessageService $messages,
        private readonly CommunityChatStateService $states,
        private readonly CommunityAccess $access,
    ) {}

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $user = $this->actor($request);
            $q = $this->validate($request, [
                'tab' => ['nullable', 'in:all,group,announcement'],
                'kind' => ['nullable', 'in:group,announcement'],
                'manage' => ['nullable', 'boolean'],
            ], ['tab.in' => 'Tab must be all, group or announcement.', 'kind.in' => 'Kind must be group or announcement.']);

            $manage = (bool) ($q['manage'] ?? false);
            if ($manage && ! $this->canCreate($user)) {
                throw MobileApiException::forbidden('You are not allowed to manage chat groups.');
            }

            $groups = $this->groups->list($user);
            if ($manage) {
                $groups = $groups->filter(fn (CommunityGroup $g) => $this->canManage($user, $g));
            }
            $tab = $q['tab'] ?? $q['kind'] ?? 'all';
            $shown = $tab === 'all' ? $groups : $groups->filter(fn (CommunityGroup $g) => $this->kindKey($g) === $tab);

            // Pinned chats first, then the most recently active.
            $items = $this->conversationItems($shown, $user, $manage)->sortBy([
                fn ($a, $b) => $b['pinned'] <=> $a['pinned'],
                fn ($a, $b) => strcmp($b['last_message']['created_at'] ?? '', $a['last_message']['created_at'] ?? ''),
                fn ($a, $b) => strcasecmp($a['title'], $b['title']),
            ])->values();

            $canCreate = $this->canCreate($user);

            return $this->listResponse(
                $request,
                $items,
                ['title'],
                [$this->stat('pinned_total', 'Pinned', $groups->filter(fn (CommunityGroup $g) => $g->getAttribute('pinned_at') !== null)->count(), 'pin', 'amber')],
                [],
                [
                    $this->tab('all', 'All', $groups->count()),
                    $this->tab('group', 'Groups', $groups->filter(fn (CommunityGroup $g) => $this->kindKey($g) === 'group')->count()),
                    $this->tab('announcement', 'Announcements', $groups->filter(fn (CommunityGroup $g) => $this->kindKey($g) === 'announcement')->count()),
                ],
                ['create_group' => $canCreate, 'create_channel' => $canCreate, 'manage' => $canCreate],
            );
        });
    }

    public function store(Request $request, string $role_id): JsonResponse
    {
        return $this->write(function () use ($request) {
            $user = $this->actor($request);
            if (! $this->canCreate($user)) {
                throw MobileApiException::forbidden('You are not allowed to create groups or channels.');
            }

            $data = $this->validate($request, [
                'kind' => ['required', 'in:group,announcement'],
                'title' => ['required', 'string', 'min:2', 'max:120'],
                'member_ids' => ['required', 'array', 'min:1', 'max:1000'],
                'member_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            ], [
                'kind.in' => 'Kind must be group or announcement.',
                'title.required' => 'Enter a group name.',
                'member_ids.required' => 'Select at least one member.',
                'member_ids.min' => 'Select at least one member.',
                'member_ids.*.exists' => 'One of the selected people does not exist.',
            ], ['title' => trim((string) $request->input('title'))] + $request->all());

            $this->assertNameFree($data['title']);

            $group = $this->groups->create(
                $user,
                $data['title'],
                $data['kind'] === 'announcement' ? CommunityGroup::ANNOUNCEMENT : CommunityGroup::CHAT,
                $this->publicIds($data['member_ids']),
            );

            return $this->created(['item' => $this->itemOf($group, $user)], 'Conversation created.');
        });
    }

    public function people(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $user = $this->actor($request);
            $this->validate($request, [
                'role' => ['nullable', Rule::in(['all', ...Role::values()])],
                'institute' => ['nullable', 'regex:/^(all|\d+)$/'],
                'batch' => ['nullable', 'regex:/^(all|\d+)$/'],
            ], ['role.in' => 'Unknown role.', 'institute.regex' => 'Institute must be an id.', 'batch.regex' => 'Batch must be an id.']);

            $role = $this->filterValue($request, 'role');
            $institute = $this->filterValue($request, 'institute');
            $batch = $this->filterValue($request, 'batch');

            $items = User::query()->with(['college:id,name', 'batch:id,name'])
                ->where('status', '<>', UserStatus::Suspended->value)->whereKeyNot($user->id)
                ->when(! Role::seesSuperAdmin($user), fn ($q) => $q->where('role', '<>', Role::SuperAdmin->value))
                ->when($role, fn ($q) => $q->where('role', $role))
                ->when($institute, fn ($q) => $q->where('college_id', (int) $institute))
                ->when($batch, fn ($q) => $q->where('batch_id', (int) $batch))
                ->orderBy('name')->limit(2000)->get()
                ->map(fn (User $u) => $this->personItem($u));

            return $this->listResponse($request, $items, ['name', 'code'], [], [
                $this->filter('role', 'Role', collect(Role::values())->mapWithKeys(fn ($r) => [$r => ucwords(str_replace('_', ' ', $r))])->all(), 'All roles', 'user', 'select', $role),
                $this->filter('institute', 'Institute', College::query()->orderBy('name')->pluck('name', 'id')->all(), 'All institutes', 'institute', 'select', $institute),
                $this->filter('batch', 'Batch', Batch::query()->orderBy('name')->pluck('name', 'id')->all(), 'All batches', 'batch', 'select', $batch),
            ]);
        });
    }

    public function pinned(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $user = $this->actor($request);
            $q = $this->validate($request, ['conversation_id' => ['nullable', 'integer', 'min:1']], ['conversation_id.integer' => 'conversation_id must be a number.']);

            if (isset($q['conversation_id'])) {
                $groups = collect([$this->resolveGroup($user, (string) $q['conversation_id'])]);
            } else {
                $withPins = DB::table('community_pinned_messages')->where('user_id', $user->id)->distinct()->pluck('group_id');
                $groups = $this->groups->list($user)->filter(fn (CommunityGroup $g) => $withPins->contains($g->id));
            }

            $items = $groups->flatMap(function (CommunityGroup $g) use ($user) {
                $status = $this->statusResolver($user, $g);
                $conversation = ['id' => (string) $g->id, 'title' => $this->groups->titleOf($g)];

                return $this->messages->pinned($user, $g)
                    ->map(fn (array $m) => ['message' => $this->messageItem($m, $g, $user, true, $status), 'conversation' => $conversation]);
            })->values()->all();

            return $this->success(['items' => $items]);
        });
    }

    public function show(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $user = $this->actor($request);
            $group = $this->groups->find($user, $this->resolveGroup($user, $id));

            $rows = $this->groups->memberList($group);
            $people = User::query()->with(['college:id,name', 'batch:id,name'])->whereIn('id', $rows->pluck('user.id'))->get()->keyBy('id');
            $members = $rows->map(fn (array $r) => $this->personItem($people[$r['user']->id]) + ['removable' => $r['removable'], 'online' => $r['online']])->values()->all();

            $canPost = $this->access->canPost($user, $group);

            return $this->success([
                'item' => $this->itemOf($group, $user),
                'members' => $members,
                'capabilities' => [
                    'send' => $canPost,
                    'mention' => $canPost,
                    'manage' => $this->canManage($user, $group),
                    'delete_any' => $this->access->isStaff($user) && ! $group->isDm(),
                    'limits' => $this->limits(),
                ],
            ]);
        });
    }

    public function update(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $user = $this->actor($request);
            $group = $this->resolveGroup($user, $id);
            $data = $this->validate($request, [
                'title' => ['required', 'string', 'min:2', 'max:120'],
            ], ['title.required' => 'Enter a group name.'], ['title' => trim((string) $request->input('title'))] + $request->all());

            $this->assertNameFree($data['title'], $group->id);

            return $this->updated(['item' => $this->itemOf($this->groups->update($user, $group, $data['title'], null), $user)], 'Conversation renamed.');
        });
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $user = $this->actor($request);
            $this->groups->delete($user, $this->resolveGroup($user, $id));

            return $this->deleted($id, 'Conversation deleted.');
        });
    }

    public function pin(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->setPinned($request, $id, true);
    }

    public function unpin(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->setPinned($request, $id, false);
    }

    public function markRead(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $user = $this->actor($request);
            $q = $this->validate($request, ['message_id' => ['nullable', 'integer', 'min:0']]);
            $this->states->markRead($user, $this->resolveGroup($user, $id), $q['message_id'] ?? null);

            return $this->success(['unread' => 0]);
        });
    }

    public function addMembers(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $user = $this->actor($request);
            $group = $this->resolveGroup($user, $id);
            $data = $this->validate($request, [
                'user_ids' => ['required', 'array', 'min:1', 'max:1000'],
                'user_ids.*' => ['integer', 'distinct', 'exists:users,id'],
            ], [
                'user_ids.required' => 'Select at least one person to add.',
                'user_ids.min' => 'Select at least one person to add.',
                'user_ids.*.exists' => 'One of the selected people does not exist.',
            ]);

            return $this->updated(['item' => $this->itemOf($this->groups->addMembers($user, $group, $this->publicIds($data['user_ids'])), $user)], 'Members added.');
        });
    }

    public function removeMember(Request $request, string $role_id, string $id, string $user_id): JsonResponse
    {
        return $this->write(function () use ($request, $id, $user_id) {
            $user = $this->actor($request);
            $group = $this->resolveGroup($user, $id);
            $member = User::query()->find((int) $user_id) ?? throw MobileApiException::notFound('Person not found.');

            return $this->updated(['item' => $this->itemOf($this->groups->removeMember($user, $group, $member->public_id), $user)], 'Member removed.');
        });
    }

    private function setPinned(Request $request, string $id, bool $pinned): JsonResponse
    {
        return $this->write(function () use ($request, $id, $pinned) {
            $user = $this->actor($request);
            $group = $this->resolveGroup($user, $id);
            $this->states->pin($user, $group, $pinned);

            return $this->success(['item' => $this->itemOf($group, $user)], $pinned ? 'Pinned.' : 'Unpinned.');
        });
    }

    /** One conversation item for a group; undecorated groups are decorated through the service first. */
    private function itemOf(CommunityGroup $group, User $viewer): array
    {
        $decorated = $group->getAttribute('title') === null ? $this->groups->find($viewer, $group) : $group;

        return $this->conversationItems(collect([$decorated]), $viewer)->first();
    }

    private function assertNameFree(string $name, ?int $ignoreId = null): void
    {
        if (CommunityGroup::nameTaken($name, $ignoreId)) {
            throw MobileApiException::conflict('A group with this name already exists.');
        }
    }

    /**
     * The community services identify people by public id; the mobile API uses numeric ids.
     *
     * @param  list<int|string>  $ids
     * @return list<string>
     */
    private function publicIds(array $ids): array
    {
        return User::query()->whereIn('id', $ids)->pluck('public_id')->all();
    }
}
