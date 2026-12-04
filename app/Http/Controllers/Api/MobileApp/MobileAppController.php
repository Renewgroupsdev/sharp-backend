<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Exceptions\MobileApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Base of every mobile-app controller (/api/mobile/...).
 *
 * Rules every action follows:
 *   - validate the input first (validate()), with the rules written in the action;
 *   - read actions run inside read(): try / catch, no transaction;
 *   - write actions run inside write(): DB::beginTransaction(), DB::commit() on success, DB::rollBack() on any failure;
 *   - every failure becomes the one envelope { success, code, message, data, meta, errors } with the right HTTP status;
 *   - unexpected errors are logged and the person only sees a generic message.
 */
abstract class MobileAppController extends Controller
{
    /** Run a read-only action: try / catch, no transaction. */
    protected function read(Closure $work): JsonResponse
    {
        try {
            return $work();
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    /** Run a write action in one database transaction: begin, commit, and roll back on any failure. */
    protected function write(Closure $work): JsonResponse
    {
        $level = DB::transactionLevel();

        try {
            DB::beginTransaction();
            $response = $work();
            DB::commit();

            return $response;
        } catch (Throwable $e) {
            // Roll back to where we started, which also closes any transaction a service opened inside ours.
            if (DB::transactionLevel() > $level) {
                DB::rollBack($level);
            }

            return $this->failure($e);
        }
    }

    /** @return array<string, mixed> the validated input; throws ValidationException (422) on failure */
    protected function validate(Request $request, array $rules, array $messages = [], ?array $input = null): array
    {
        return Validator::make($input ?? $request->all(), $rules, $messages)->validate();
    }

    protected function actor(Request $request): User
    {
        return $request->user();
    }

    // ---- envelope -----------------------------------------------------------------------------------------------

    protected function success(mixed $data = null, string $message = 'OK', string $code = 'OK', int $status = 200, array $meta = []): JsonResponse
    {
        return $this->envelope(true, $code, $message, $data, $meta, null, $status);
    }

    protected function created(mixed $data, string $message = 'Created.'): JsonResponse
    {
        return $this->success($data, $message, 'CREATED', 201);
    }

    protected function updated(mixed $data, string $message = 'Updated.'): JsonResponse
    {
        return $this->success($data, $message, 'UPDATED');
    }

    protected function deleted(string|int $id, string $message = 'Deleted.'): JsonResponse
    {
        return $this->success(['id' => (string) $id, 'deleted' => true], $message, 'DELETED');
    }

    private function envelope(bool $ok, string $code, string $message, mixed $data, array $meta, ?array $errors, int $status): JsonResponse
    {
        return response()->json([
            'success' => $ok,
            'code' => $code,
            'message' => $message,
            'data' => $data,
            'meta' => (object) $meta,
            'errors' => $errors,
        ], $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Turn any exception into the error envelope. Unknown errors are logged, never shown. */
    protected function failure(Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof ValidationException => $this->envelope(false, 'VALIDATION_ERROR', $e->validator->errors()->first() ?: 'The given data was invalid.', null, [], $e->errors(), 422),
            $e instanceof MobileApiException => $this->envelope(false, $e->errorCode, $e->getMessage(), null, [], $e->errors, $e->status),
            $e instanceof AuthenticationException => $this->envelope(false, 'UNAUTHENTICATED', 'Not signed in.', null, [], null, 401),
            $e instanceof AuthorizationException => $this->envelope(false, 'FORBIDDEN', $e->getMessage() ?: 'You do not have permission to do that.', null, [], null, 403),
            $e instanceof ModelNotFoundException => $this->envelope(false, 'NOT_FOUND', class_basename($e->getModel()).' not found.', null, [], null, 404),
            $e instanceof HttpExceptionInterface => $this->envelope(false, $this->codeFor($e->getStatusCode()), $e->getMessage() ?: 'Request failed.', null, [], null, $e->getStatusCode()),
            default => $this->unexpected($e),
        };
    }

    private function unexpected(Throwable $e): JsonResponse
    {
        Log::error('Mobile API error: '.$e->getMessage(), ['exception' => $e::class, 'file' => $e->getFile(), 'line' => $e->getLine()]);

        return $this->envelope(false, 'SERVER_ERROR', config('app.debug') ? $e->getMessage() : 'Something went wrong. Please try again.', null, [], null, 500);
    }

    private function codeFor(int $status): string
    {
        return match ($status) {
            401 => 'UNAUTHENTICATED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND', 409 => 'CONFLICT', 422 => 'VALIDATION_ERROR', 429 => 'TOO_MANY_REQUESTS',
            default => $status >= 500 ? 'SERVER_ERROR' : 'BAD_REQUEST',
        };
    }

    // ---- list screens (section A2) -------------------------------------------------------------------------------

    /**
     * The standard list response: items, stats, filters, tabs, capabilities, with meta.pagination.
     * Search, sort/order and paging run here, in memory, over rows the screen already scoped to the caller.
     *
     * @param  Collection<int, array<string, mixed>>  $rows  already mapped to the item shape
     * @param  list<string>  $searchKeys  item keys that `search` looks in
     */
    protected function listResponse(Request $request, Collection $rows, array $searchKeys = ['name'], array $stats = [], array $filters = [], array $tabs = [], array $capabilities = [], array $extra = []): JsonResponse
    {
        $q = $this->validate($request, [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', 'max:50'],
            'order' => ['nullable', 'in:asc,desc'],
        ]);

        if (! empty($q['search'])) {
            $needle = mb_strtolower($q['search']);
            $rows = $rows->filter(fn (array $r) => collect($searchKeys)->contains(fn ($k) => str_contains(mb_strtolower((string) ($r[$k] ?? '')), $needle)));
        }
        if (! empty($q['sort'])) {
            $desc = ($q['order'] ?? 'asc') === 'desc';
            $rows = $rows->sortBy(fn (array $r) => $r[$q['sort']] ?? null, SORT_REGULAR, $desc);
        }

        $page = (int) ($q['page'] ?? 1);
        $perPage = (int) ($q['per_page'] ?? 20);
        $total = $rows->count();
        $totalPages = max(1, (int) ceil($total / $perPage));

        return $this->success([
            'items' => $rows->forPage($page, $perPage)->values()->all(),
            'stats' => $stats,
            'filters' => $filters,
            'tabs' => $tabs,
            'capabilities' => (object) $capabilities,
        ] + $extra, 'OK', 'OK', 200, ['pagination' => [
            'page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => $totalPages, 'has_more' => $page < $totalPages,
        ]]);
    }

    /** One stat tile of a list screen. */
    protected function stat(string $key, string $label, int|float $value, string $icon = 'chart', string $tone = 'blue', bool $filled = true): array
    {
        return compact('key', 'label', 'value', 'icon', 'tone', 'filled');
    }

    /**
     * One filter of a list screen. `$options` maps value => label (or value => [label, count]); an "all" option is added first.
     *
     * @param  array<string, string|array{0:string,1:int}>  $options
     */
    protected function filter(string $key, string $label, array $options, string $allLabel = 'All', string $icon = 'filter', string $type = 'select', ?string $value = null): array
    {
        $list = [['value' => 'all', 'label' => $allLabel]];
        foreach ($options as $v => $o) {
            $list[] = is_array($o) ? ['value' => (string) $v, 'label' => $o[0], 'count' => $o[1]] : ['value' => (string) $v, 'label' => $o];
        }

        return ['key' => $key, 'label' => $label, 'type' => $type, 'icon' => $icon, 'value' => $value ?? 'all', 'options' => $list];
    }

    /** "all" and empty mean no filter (section A2). */
    protected function filterValue(Request $request, string $key): ?string
    {
        $v = $request->query($key);

        return ($v === null || $v === '' || $v === 'all') ? null : (string) $v;
    }

    protected function tab(string $key, string $label, ?int $count = null): array
    {
        return ['key' => $key, 'label' => $label] + ($count === null ? [] : ['count' => $count]);
    }
}
