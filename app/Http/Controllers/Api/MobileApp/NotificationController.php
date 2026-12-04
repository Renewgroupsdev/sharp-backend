<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Models\Notification;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The bell: the caller's own notifications. */
class NotificationController extends MobileAppController
{
    /** Notification type stored by the services => `kind` the app filters by. */
    private const KINDS = [
        'account' => 'user', 'enrollment' => 'course', 'learning' => 'course', 'assessment' => 'course', 'batch' => 'course',
        'attendance' => 'attendance', 'certificate' => 'certificate', 'community' => 'community', 'message' => 'system',
    ];

    private const KIND_LABELS = [
        'user' => 'Users', 'course' => 'Courses', 'attendance' => 'Attendance', 'certificate' => 'Certificates',
        'community' => 'Community', 'chat' => 'Chat', 'gallery' => 'Gallery', 'security' => 'Security', 'system' => 'System',
    ];

    /** kind => screen the notification opens. */
    private const SCREENS = ['certificate' => 'certificates', 'attendance' => 'attendance', 'course' => 'course_list', 'user' => 'users'];

    public function __construct(private readonly NotificationService $notifications) {}

    public function index(Request $request): JsonResponse
    {
        return $this->read(function () use ($request) {
            $q = $this->validate($request, [
                'kind' => ['nullable', 'string', 'in:all,'.implode(',', array_keys(self::KIND_LABELS))],
                'unread' => ['nullable', 'in:0,1,true,false'],
            ]);
            $user = $this->actor($request);

            $all = Notification::where('user_id', $user->id)->orderByDesc('id')->limit(500)->get()->map(fn (Notification $n) => $this->item($n));
            $counts = $all->countBy('kind');
            $rows = $all
                ->when(($q['kind'] ?? 'all') !== 'all', fn ($c) => $c->where('kind', $q['kind']))
                ->when(in_array($q['unread'] ?? null, ['1', 'true', 1, true], true), fn ($c) => $c->where('read', false));

            return $this->listResponse(
                $request, $rows->values(), ['title', 'message'],
                [$this->stat('unread', 'Unread', $all->where('read', false)->count(), 'alert', 'amber')],
                [$this->filter('kind', 'Type', collect(self::KIND_LABELS)->filter(fn ($l, $k) => $counts->has($k))->map(fn ($l, $k) => [$l, $counts[$k]])->all(), 'All')],
                [],
                ['mark_all_read' => true],
            );
        });
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return $this->read(fn () => $this->success(['count' => $this->notifications->unreadCount($this->actor($request))]));
    }

    public function markRead(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $user = $this->actor($request);
            $notification = Notification::where('user_id', $user->id)->findOrFail($id);
            $this->notifications->markRead($user, $notification);

            return $this->success(['item' => $this->item($notification->refresh())], 'Marked as read.');
        });
    }

    public function readAll(Request $request): JsonResponse
    {
        return $this->write(function () use ($request) {
            $user = $this->actor($request);
            $updated = $this->notifications->unreadCount($user);
            $this->notifications->markAllRead($user);

            return $this->success(['updated' => $updated], 'All notifications marked as read.');
        });
    }

    private function item(Notification $n): array
    {
        $kind = self::KINDS[$n->type] ?? (array_key_exists($n->type, self::KIND_LABELS) ? $n->type : 'system');
        $screen = self::SCREENS[$kind] ?? null;

        return [
            'id' => (string) $n->id,
            'kind' => $kind,
            'title' => $n->title,
            'message' => (string) $n->body,
            'created_at' => $n->created_at?->toIso8601String(),
            'read' => $n->read_at !== null,
            'target' => $kind === 'community' ? ['screen' => 'community'] : ($screen ? ['screen' => 'module', 'key' => $screen] : ['screen' => 'notifications']),
            'actions' => $n->read_at ? [] : ['read'],
        ];
    }
}
