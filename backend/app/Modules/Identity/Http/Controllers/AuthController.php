<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Http\Requests\LoginRequest;
use App\Modules\Identity\Http\Requests\RegisterRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuthService;
use App\Modules\Identity\Services\VerificationCodeService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Two-step token auth for the apps (Sanctum personal access tokens, sent as
 * `Authorization: Bearer <token>`, expiring per config):
 *
 *   POST auth/register | auth/login  -> 202 {challenge_id}   (SMS code sent)
 *   POST auth/login/verify {challenge_id, code} -> 200 {token, user}
 */
class AuthController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly VerificationCodeService $codes,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $user = $this->auth->register($request->validated());

        return $this->challenge($user, $request, 201);
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = $this->auth->checkPassword($request->input('phone'), $request->input('password'));

        return $this->challenge($user, $request, 202);
    }

    public function verify(LoginRequest $request): JsonResponse
    {
        $user = $this->auth->completeChallenge($request->validated('challenge_id'), $request->validated('code'));

        return ApiResponse::ok([
            'user' => (new UserResource($user->load('roles')))->resolve($request),
            'token' => $this->auth->issueToken($user, (string) $request->userAgent()),
            'token_type' => 'Bearer',
            'expires_in_minutes' => (int) config('sanctum.expiration') ?: null,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::ok(new UserResource($request->user()->load('roles')));
    }

    /** Revokes the token used for this request (this device only). */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::noContent();
    }

    /** Revokes every token: "sign out of all devices". */
    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();

        return ApiResponse::noContent();
    }

    private function challenge(User $user, Request $request, int $status): JsonResponse
    {
        ['challenge' => $challenge, 'code' => $code, 'sent' => $sent] =
            $this->auth->startChallenge($user, (string) $request->userAgent(), $request->ip());

        $meta = [];
        if ($code !== null && $this->codes->exposesCodes()) {
            $meta['dev_code'] = $code; // local development only, see exposesCodes()
        }

        return ApiResponse::ok([
            'challenge_id' => $challenge->id,
            'expires_at' => $challenge->expires_at->toIso8601String(),
            // Only the last 3 digits: enough to recognise the number.
            'sent_to' => '•••• ••• '.substr($user->phone, -3),
            'code_sent' => $sent,
            'message' => $sent
                ? 'أرسلنا رمز الدخول إلى رقمك.'
                : 'أرسلنا لك رمزاً قبل قليل، وهو ما زال صالحاً.',
        ], $meta, $status);
    }
}
