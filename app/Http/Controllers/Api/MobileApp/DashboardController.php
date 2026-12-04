<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\RoleDashboardService;
use App\Support\MobileSession;
use App\Support\StudentScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Home dashboard: focus, quick actions, KPI tiles, "needs attention" list and recent activity, scoped to the caller's role. */
class DashboardController extends MobileAppController
{
    private const TONES = ['blue', 'green', 'amber', 'purple', 'teal', 'red'];

    public function __construct(private readonly RoleDashboardService $dashboards) {}

    public function index(Request $request): JsonResponse
    {
        return $this->read(function () use ($request) {
            $user = $this->actor($request);
            $board = $this->dashboards->for($user);
            $list = collect($board['blocks'] ?? [])->firstWhere('type', 'list');

            return $this->success([
                'focus' => ['title' => $board['title'] ?? 'Dashboard', 'note' => $board['note'] ?? null],
                'quick_actions' => MobileSession::quickActions($user->role),
                'kpis' => collect($board['kpis'] ?? [])->values()->map(fn (array $k, int $i) => [
                    'key' => Str::slug((string) $k[0], '_'),
                    'label' => $k[0],
                    'value' => $k[1],
                    'hint' => $k[2] ?? '',
                    'icon' => 'chart',
                    'tone' => self::TONES[$i % count(self::TONES)],
                    'filled' => true,
                ])->all(),
                'attentionTitle' => $list['title'] ?? 'Needs attention',
                'attention' => array_map(fn (array $i) => [
                    'text' => $i['text'], 'badge' => $i['badge'], 'tone' => $i['tone'], 'target' => $this->target($i['url'] ?? null),
                ], $list['items'] ?? []),
                'blocks' => $board['blocks'] ?? [],
                'activity' => $this->activity($user),
            ]);
        });
    }

    /** The web link of a dashboard line, as the app screen it opens. */
    private function target(?string $url): ?array
    {
        $screen = match (true) {
            $url === null => null,
            str_contains($url, 'submissions') => 'submissions',
            str_contains($url, 'attendance') => 'attendance',
            str_contains($url, 'certificate') => 'certificates',
            str_contains($url, 'learning') => 'my_learning',
            str_contains($url, 'assessments') => 'assessments',
            default => null,
        };

        return $screen ? ['screen' => 'module', 'key' => $screen] : null;
    }

    /** The latest ten entries of the activity log the caller may read: everything for staff, otherwise themselves and their students. */
    private function activity(User $user): array
    {
        $students = in_array($user->role, Role::staff(), true) ? null : StudentScope::studentIds($user);
        $hideSuper = ! Role::seesSuperAdmin($user);
        $superIds = User::where('role', Role::SuperAdmin->value)->select('id');

        return AuditLog::with('actor:id,name')
            ->when($hideSuper, fn ($q) => $q->where(fn ($w) => $w->whereNull('actor_id')->orWhereNotIn('actor_id', $superIds)))
            ->when($students !== null || ! in_array($user->role, Role::staff(), true), fn ($q) => $q->where(fn ($w) => $w
                ->where('actor_id', $user->id)
                ->when($students, fn ($s) => $s->orWhereIn('actor_id', $students))))
            ->latest('created_at')->latest('id')->limit(10)->get()
            ->map(fn (AuditLog $l) => [
                'id' => (string) $l->id,
                'text' => trim(($l->actor?->name ? $l->actor->name.' · ' : '').$l->action.($l->details ? ': '.$l->details : '')),
                'at' => $l->created_at?->toIso8601String(),
            ])->all();
    }
}
