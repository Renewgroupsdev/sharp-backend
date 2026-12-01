<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The web portal's sign-in token lives in an HttpOnly cookie, so page scripts (and any XSS) can never read it.
 * The mobile app keeps using the bearer token in the response body.
 */
class AuthCookie
{
    public const NAME = 'sharp_token';

    public static function make(string $token, Request $request): Cookie
    {
        return Cookie::create(
            self::NAME, $token, now()->addMinutes((int) config('sanctum.expiration', 43200)),
            '/', null, $request->isSecure(), true, false, config('sharp.cookie_same_site', 'lax'),
        );
    }

    public static function forget(Request $request): Cookie
    {
        return Cookie::create(self::NAME, '', 1, '/', null, $request->isSecure(), true, false, config('sharp.cookie_same_site', 'lax'));
    }
}
