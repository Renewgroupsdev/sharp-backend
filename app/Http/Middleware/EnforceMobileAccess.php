<?php

namespace App\Http\Middleware;

use App\Support\MobileAccess;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies App\Support\MobileAccess to every /{role_id}/... route of the mobile app: the signed-in role must hold the module (and
 * action) on Roles & Permissions, otherwise the request is refused with 403 "Unauthorized access.".
 */
class EnforceMobileAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = preg_replace('#^api/mobile/\{role_id\}/#', '', $request->route()->uri());
        $rule = MobileAccess::rules()[$request->method().' '.$path] ?? null;

        if ($rule !== null && ! MobileAccess::allows(MobileAccess::permissionsOf($request->user()), $rule)) {
            throw new AuthorizationException(MobileAccess::DENIED);
        }

        return $next($request);
    }
}
