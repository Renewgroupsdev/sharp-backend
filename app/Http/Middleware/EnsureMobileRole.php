<?php

namespace App\Http\Middleware;

use App\Support\MobileRoleId;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The role id in the URL must be the role of the token's user, otherwise 403 (the app also sends X-Role-Id / X-Role). */
class EnsureMobileRole
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $urlRole = MobileRoleId::resolve($request->route('role_id'));

        if (! $user || $urlRole === null || $user->role !== $urlRole) {
            return response()->json([
                'success' => false, 'code' => 'ROLE_MISMATCH', 'message' => 'Your account does not hold this role.',
                'data' => null, 'meta' => (object) [], 'errors' => null,
            ], 403, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $next($request);
    }
}
