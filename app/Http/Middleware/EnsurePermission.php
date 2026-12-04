<?php

namespace App\Http\Middleware;

use App\Services\PermissionTree;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request through only when the signed-in role holds a slug on Roles & Permissions, so a change made there takes effect
 * on the server too and not just in the menu. Give several slugs to accept any of them.
 * Usage: ->middleware('perm:a_users_acct.reset')   or   ->middleware('perm:a_orgs.create,a_orgs_x.import')
 */
class EnsurePermission
{
    public function __construct(private readonly PermissionTree $tree) {}

    public function handle(Request $request, Closure $next, string ...$slugs): Response
    {
        $role = $request->user()?->role->value;
        $allowed = $role && collect($slugs)->contains(fn (string $slug) => $this->tree->allows($role, $slug));
        if (! $allowed) {
            throw new AuthorizationException('You do not have permission to do that.');
        }

        return $next($request);
    }
}
