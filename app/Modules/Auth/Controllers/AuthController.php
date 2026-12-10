<?php

declare(strict_types=1);

namespace App\Modules\Auth\Controllers;

use App\Modules\Auth\Enums\DevicePlatform;
use App\Modules\Auth\Requests\ChangePasswordRequest;
use App\Modules\Auth\Requests\LoginRequest;
use App\Modules\Auth\Requests\RefreshTokenRequest;
use App\Modules\Auth\Resources\AuthResource;
use App\Modules\Auth\Services\AuthService;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * AuthController
 *
 * Thin controller: receives HTTP requests, delegates to AuthService,
 * formats responses. Zero business logic lives here.
 *
 * WHY thin controllers:
 * - Business logic in services is reusable (CLI commands, jobs, other controllers).
 * - Controllers are hard to unit test (need HTTP context); services are easy.
 * - When auth flow changes, you update AuthService, not the controller.
 * - SOLID: Single Responsibility — controller handles HTTP, service handles auth.
 *
 * ENDPOINTS:
 *   POST   /api/auth/login    → Authenticate and get tokens
 *   POST   /api/auth/refresh  → Rotate tokens
 *   POST   /api/auth/logout     → End the caller's session
 *   POST   /api/auth/logout-all → End every session
 *   GET    /api/auth/sessions   → The caller's signed-in devices
 *   DELETE /api/auth/sessions/{id} → End one of them
 *   POST   /api/auth/password → Replace own password (self-scoped)
 *   GET    /api/auth/me       → Get authenticated user profile
 */
class AuthController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly AuthService $authService,
    ) {}

    /**
     * POST /api/auth/login
     *
     * Authenticates the user with `login` + password, where `login` is an
     * employee number or an email — see LoginRequest for why it is one field.
     * Returns access token + refresh token pair.
     *
     * The client should:
     * - Store access_token in memory (SPA) or secure storage (mobile).
     * - Store refresh_token in an httpOnly cookie (SPA) or secure storage (mobile).
     * - Send access_token in the Authorization: Bearer header on API requests.
     * - When a 401 is received, call /auth/refresh with the refresh_token.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        // Auth failures (invalid credentials, disabled account) throw typed
        // exceptions that are rendered centrally in bootstrap/app.php. This
        // keeps the controller thin and prevents internal error disclosure.
        $result = $this->authService->login(
            login: $request->validated('login'),
            password: $request->validated('password'),
            deviceName: $request->validated('device_name'),
            platform: DevicePlatform::tryFrom((string) $request->validated('platform')),
        );

        // `roles` so the response carries the user's roles and full permission
        // set (the frontend uses it to build a permission-aware UI without an
        // extra round-trip); the set itself comes from PermissionCache, so the
        // roles' permission rows are not loaded. `employee` because the
        // account's display name comes from there.
        $result['user']->loadMissing(['roles', 'employee']);

        return $this->success(
            data: [
                'user'          => new AuthResource($result['user']),
                'access_token'  => $result['access_token'],
                'refresh_token' => $result['refresh_token'],
                'token_type'    => 'Bearer',
                // Passed through from the service, not computed here. This was
                // `15 * 60`, one of four independent copies of the token
                // lifetime, and the only one a client could see.
                'expires_in'    => $result['expires_in'],
            ],
            message: 'تم تسجيل الدخول بنجاح.',
        );
    }

    /**
     * POST /api/auth/refresh
     *
     * Exchanges a valid refresh token for a new access + refresh token pair.
     * The old refresh token is immediately revoked (single-use).
     *
     * NOTE: This endpoint is NOT behind auth:sanctum middleware because
     * the access token has expired — that's the whole point of refreshing.
     * Authentication here is done by validating the refresh token.
     */
    public function refresh(RefreshTokenRequest $request): JsonResponse
    {
        // InvalidRefreshTokenException is rendered centrally (see bootstrap/app.php).
        $result = $this->authService->refreshTokens(
            plainRefreshToken: $request->validated('refresh_token'),
        );

        return $this->success(
            data: [
                'access_token'  => $result['access_token'],
                'refresh_token' => $result['refresh_token'],
                'token_type'    => 'Bearer',
                'expires_in'    => $result['expires_in'],
            ],
            message: 'تم تحديث الرموز بنجاح.',
        );
    }

    /**
     * POST /api/auth/logout
     *
     * Revokes all access and refresh tokens for the authenticated user.
     * After this, the user must log in again on all devices.
     *
     * WHY POST not DELETE:
     * - POST is idempotent for this operation (calling twice is safe).
     * - Some corporate proxies/firewalls block DELETE requests.
     * - It's the industry convention for logout endpoints.
     */
    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user());

        return $this->success(message: 'تم تسجيل الخروج بنجاح.');
    }

    /**
     * POST /api/auth/password
     *
     * Replaces the caller's own password and returns a fresh token pair.
     *
     * WHY IT RETURNS TOKENS: the service revokes every session on a successful
     * change, including this one — a temporary password issued by HR may be
     * held by more than one person, and a change that left their sessions alive
     * would lock nobody out. Handing the caller a new pair here is what keeps
     * the person who legitimately changed it signed in.
     *
     * This is one of three routes reachable while `must_change_password` is
     * set. It is the only one that clears it.
     */
    /**
     * POST /api/auth/logout-all — sign out of every device.
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $this->authService->logoutEverywhere($request->user());

        return $this->success(message: 'تم تسجيل الخروج من جميع الأجهزة.');
    }

    /**
     * GET /api/auth/sessions — the caller's signed-in devices.
     */
    public function sessions(Request $request): JsonResponse
    {
        return $this->success(
            data: $this->authService->sessions($request->user()),
            message: 'تم جلب الجلسات.',
        );
    }

    /**
     * DELETE /api/auth/sessions/{session} — end one of them.
     */
    public function revokeSession(Request $request, string $session): JsonResponse
    {
        $this->authService->revokeSession($request->user(), $session);

        return $this->success(message: 'تم إنهاء الجلسة.');
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $result = $this->authService->changePassword(
            user: $request->user(),
            currentPassword: $request->validated('current_password'),
            newPassword: $request->validated('password'),
        );

        return $this->success(
            data: [
                'access_token'  => $result['access_token'],
                'refresh_token' => $result['refresh_token'],
                'token_type'    => 'Bearer',
                'expires_in'    => $result['expires_in'],
            ],
            message: 'تم تغيير كلمة المرور بنجاح. تم إنهاء الجلسات الأخرى.',
        );
    }

    /**
     * GET /api/auth/me
     *
     * Returns the currently authenticated user's profile.
     * Used by frontends to verify the session and get user data.
     */
    public function me(Request $request): JsonResponse
    {
        // Eager-load roles so a client can refresh its cached permission set on
        // session bootstrap (same shape as the login payload). `employee`
        // supplies the display name.
        $user = $request->user()->loadMissing(['roles', 'employee']);

        return $this->success(
            data: new AuthResource($user),
            message: 'تم جلب بيانات المستخدم الحالي.',
        );
    }
}
