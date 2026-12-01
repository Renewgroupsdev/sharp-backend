<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AuditLogger
{
    /** Never written to the log, whatever changed. */
    private const SKIP = ['password', 'remember_token', 'avatar_url', 'created_at', 'updated_at', 'deleted_at'];

    private const MAX_VALUE = 200;

    /**
     * @param  list<array{field: string, label: string, from: ?string, to: ?string}>|null  $changes  see `track()`
     */
    public function record(?User $actor, string $action, ?string $target = null, ?string $details = null, ?array $changes = null): AuditLog
    {
        $changes = $changes ?: null;

        return AuditLog::create([
            'actor_id' => $actor?->getKey(),
            'action' => Str::limit($action, 250, ''),
            'target' => $target !== null ? Str::limit($target, 100, '') : null,
            // With no details given, the changed field names are the summary ("Changed Name, Mobile").
            'details' => $details ?? ($changes ? 'Changed '.implode(', ', array_column($changes, 'label')) : null),
            'changes' => $changes,
        ]);
    }

    /**
     * Runs `$apply` (the update) and returns what it changed on the model as field / old value / new value rows.
     * `$present` can turn a raw value into what a person reads, e.g. `['batch_id' => fn ($id) => Batch::find($id)?->name]`.
     *
     * @param  array<string, Closure(mixed): mixed>  $present
     * @return list<array{field: string, label: string, from: ?string, to: ?string}>
     */
    public function track(Model $model, Closure $apply, array $present = []): array
    {
        $before = $model->getAttributes();
        $apply();

        return $this->diff($before, $model->getAttributes(), $present);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, Closure(mixed): mixed>  $present
     * @return list<array{field: string, label: string, from: ?string, to: ?string}>
     */
    public function diff(array $before, array $after, array $present = []): array
    {
        $rows = [];
        foreach ($after as $field => $to) {
            $from = $before[$field] ?? null;
            if (in_array($field, self::SKIP, true) || $this->plain($from) === $this->plain($to)) {
                continue;
            }
            $show = $present[$field] ?? null;
            $rows[] = [
                'field' => $field,
                'label' => Str::headline(Str::beforeLast($field, '_id') ?: $field),
                'from' => $this->plain($show && $from !== null ? $show($from) : $from),
                'to' => $this->plain($show && $to !== null ? $show($to) : $to),
            ];
        }

        return $rows;
    }

    private function plain(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return Str::limit(trim(strip_tags($text)), self::MAX_VALUE);
    }
}
