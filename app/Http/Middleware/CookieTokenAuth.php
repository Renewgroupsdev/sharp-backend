<?php

namespace App\Http\Middleware;

use App\Support\AuthCookie;
use Closure;
use Illuminate\Http\Request;

/**
 * Web portal calls carry the sign-in token in an HttpOnly cookie. This hands it to Sanctum as a bearer token.
 * A request that already has a bearer header is left alone. State-changing requests must also send
 * `X-Requested-With`, which a cross-site form cannot add (CSRF guard on top of SameSite).
 */
class CookieTokenAuth
{
    private const SAFE = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next)
    {
        $token = $request->cookie(AuthCookie::NAME);

        if ($token && ! $request->bearerToken() && $this->isPortalCall($request)
            && (in_array($request->method(), self::SAFE, true) || $request->headers->has('X-Requested-With'))) {
            $request->headers->set('Authorization', 'Bearer '.$token);
        }

        return $next($request);
    }

    /** Only the web API and the websocket auth endpoint accept the cookie; the mobile API stays bearer-only. */
    private function isPortalCall(Request $request): bool
    {
        return $request->is('api/web/*', 'broadcasting/auth');
    }
}
