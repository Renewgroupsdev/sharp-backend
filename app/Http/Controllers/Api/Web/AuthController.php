<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\Mobile\AuthController as MobileAuthController;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\AuthCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Web sign-in: same flow as mobile, open to every role. The token goes into an HttpOnly cookie, never into the response body. */
class AuthController extends MobileAuthController
{
    protected function device(): string
    {
        return 'web';
    }

    protected function signedIn(Request $request, User $user, string $token): JsonResponse
    {
        return $this->ok(['user' => new UserResource($user)])->withCookie(AuthCookie::make($token, $request));
    }

    public function logout(Request $request): JsonResponse
    {
        return parent::logout($request)->withCookie(AuthCookie::forget($request));
    }
}
