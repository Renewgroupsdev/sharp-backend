<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Services\AuditLogger;
use App\Services\AuthService;
use App\Support\MobileSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Splash (bootstrap), login, logout and token refresh. Login and bootstrap return the same session payload. */
class AuthController extends MobileAppController
{
    public function __construct(private readonly AuthService $auth, private readonly AuditLogger $audit) {}

    public function login(Request $request): JsonResponse
    {
        return $this->write(function () use ($request) {
            $data = $this->validate($request, [
                'username' => ['required', 'string', 'max:100'],
                'password' => ['required', 'string', 'max:200'],
                'device_name' => ['nullable', 'string', 'max:100'],
            ], ['required' => 'Username and password are required.'], [
                'username' => strtolower(trim((string) $request->input('username'))),
            ] + $request->all());

            [$user, $token] = $this->auth->login($data['username'], $data['password'], 'mobile-app');

            $payload = ['token' => $token, 'token_type' => 'Bearer'] + MobileSession::payload($user);

            // Older mobile clients read `ok`, `token` and `user` at the top level of the same URL; keep those too.
            return $this->success($payload, 'Signed in.')->setData([
                'success' => true, 'code' => 'OK', 'message' => 'Signed in.', 'data' => $payload, 'meta' => (object) [], 'errors' => null,
                'ok' => true, 'token' => $token, 'user' => new \App\Http\Resources\UserResource($user),
            ]);
        });
    }

    public function bootstrap(Request $request): JsonResponse
    {
        return $this->read(fn () => $this->success(MobileSession::payload($this->actor($request))));
    }

    public function logout(Request $request): JsonResponse
    {
        return $this->write(function () use ($request) {
            $user = $this->actor($request);
            $user->currentAccessToken()->delete();
            $this->audit->record($user, 'Signed out', null, 'mobile-app');

            return $this->success(null, 'Signed out.')->setData([
                'success' => true, 'code' => 'OK', 'message' => 'Signed out.', 'data' => null, 'meta' => (object) [], 'errors' => null, 'ok' => true,
            ]);
        });
    }

    /** Swaps the current token for a new one. */
    public function refresh(Request $request): JsonResponse
    {
        return $this->write(function () use ($request) {
            $user = $this->actor($request);
            $user->currentAccessToken()->delete();
            $token = $user->createToken('mobile-app')->plainTextToken;

            return $this->success(['token' => $token, 'token_type' => 'Bearer'], 'Token refreshed.');
        });
    }
}
