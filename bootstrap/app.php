<?php

use App\Http\Middleware\CookieTokenAuth;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Private WebSocket channels are authorised with the same bearer token as the API (POST /broadcasting/auth).
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['auth:sanctum', 'active']])
    ->withMiddleware(function (Middleware $middleware): void {
        // API-only app: there is no login page to redirect guests to.
        $middleware->redirectGuestsTo(fn () => null);

        // The web portal's HttpOnly sign-in cookie becomes a bearer token before Sanctum looks for one.
        $middleware->prepend(CookieTokenAuth::class);

        $middleware->alias([
            'role' => EnsureRole::class,
            'perm' => \App\Http\Middleware\EnsurePermission::class,
            'mobile.role' => \App\Http\Middleware\EnsureMobileRole::class,
            'mobile.access' => \App\Http\Middleware\EnforceMobileAccess::class,
            'active' => EnsureAccountActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);

        // Every error uses the legacy envelope: {"ok": false, "error": "..."}.
        $fail = fn (string $message, int $status, array $extra = []) => response()->json(
            ['ok' => false, 'error' => $message] + $extra,
            $status,
            [],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        // The mobile app's routes (controllers in the MobileApp folder, under /api/mobile) use their own envelope: {success, code, message, data, meta, errors}.
        $mobile = fn (Request $r) => str_contains((string) $r->route()?->getActionName(), 'Controllers\Api\MobileApp');
        $mobileFail = fn (string $code, string $message, int $status, ?array $errors = null) => response()->json(
            ['success' => false, 'code' => $code, 'message' => $message, 'data' => null, 'meta' => (object) [], 'errors' => $errors],
            $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        $exceptions->render(fn (ValidationException $e, Request $r) => $mobile($r) ? $mobileFail('VALIDATION_ERROR', $e->validator->errors()->first(), 422, $e->errors()) : null);
        $exceptions->render(fn (AuthenticationException $e, Request $r) => $mobile($r) ? $mobileFail('UNAUTHENTICATED', 'Not signed in.', 401) : null);
        $exceptions->render(fn (AuthorizationException $e, Request $r) => $mobile($r) ? $mobileFail('FORBIDDEN', $e->getMessage() ?: 'You do not have permission to do that.', 403) : null);
        $exceptions->render(fn (ModelNotFoundException $e, Request $r) => $mobile($r) ? $mobileFail('NOT_FOUND', class_basename($e->getModel()).' not found.', 404) : null);
        $exceptions->render(fn (HttpExceptionInterface $e, Request $r) => $mobile($r) ? $mobileFail(match ($e->getStatusCode()) { 401 => 'UNAUTHENTICATED', 403 => 'FORBIDDEN', 404 => 'NOT_FOUND', 409 => 'CONFLICT', 422 => 'VALIDATION_ERROR', 429 => 'TOO_MANY_REQUESTS', default => 'ERROR' }, $e->getMessage() ?: 'Request failed.', $e->getStatusCode()) : null);

        $exceptions->render(fn (ValidationException $e) => $fail($e->validator->errors()->first(), 422, ['errors' => $e->errors()]));
        $exceptions->render(fn (AuthenticationException $e) => $fail(
            $e->getMessage() === 'Unauthenticated.' ? 'Not signed in.' : $e->getMessage(), 401,
        ));
        $exceptions->render(fn (AuthorizationException $e) => $fail($e->getMessage() ?: 'You do not have permission to do that.', 403));
        $exceptions->render(fn (ModelNotFoundException $e) => $fail(class_basename($e->getModel()).' not found.', 404));
        $exceptions->render(fn (HttpExceptionInterface $e) => $fail(
            $e->getMessage() ?: 'Request failed.', $e->getStatusCode(),
        ));
    })->create();
