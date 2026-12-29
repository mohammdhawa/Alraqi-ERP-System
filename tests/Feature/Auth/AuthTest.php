<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\AuthService;
use App\Modules\HR\Models\Employee;
use App\Shared\Support\RequestContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Core Auth flow coverage.
 *
 * Exercises the full Route -> Controller -> AuthService -> DB path through
 * real HTTP requests (not mocked) so token issuance, rotation, revocation,
 * and audit logging are verified end to end.
 *
 * NOTE: The auth rate limiters are relaxed here so repeated login/refresh
 * calls across tests (which all share the 127.0.0.1 test IP) don't trip the
 * intentionally low production limits. The real throttle middleware still
 * runs, exercising the full middleware stack including 'audit'.
 */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::for('auth-login', fn () => Limit::none());
        RateLimiter::for('auth-refresh', fn () => Limit::none());
    }

    /**
     * Forget resolved auth guards so the next request re-resolves the user
     * from its token, exactly as a fresh request would in production.
     *
     * Laravel reuses a single application instance across the simulated
     * requests in one test method, so the Sanctum guard would otherwise
     * cache the user from a previous request and mask token revocation.
     */
    private function asFreshRequest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function createUser(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'email'    => 'user@example.com',
            'password' => 'password123',
        ], $overrides));
    }

    /**
     * Log in and return the decoded `data` payload (user + tokens).
     *
     * @return array<string, mixed>
     */
    private function loginAs(string $email = 'user@example.com', string $password = 'password123'): array
    {
        return $this->postJson('/api/auth/login', [
            'login'    => $email,
            'password' => $password,
        ])->json('data');
    }

    public function test_login_succeeds_with_valid_credentials(): void
    {
        $user = $this->createUser();

        $response = $this->postJson('/api/auth/login', [
            'login'    => 'user@example.com',
            'password' => 'password123',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.email', 'user@example.com')
            ->assertJsonStructure([
                'data' => ['user', 'access_token', 'refresh_token', 'expires_in'],
            ]);

        // WHO, not just what (GAP-18): the request is unauthenticated, and the
        // row used to carry user_id NULL — every sign-in shown as «النظام».
        $this->assertDatabaseHas('audit_logs', ['event' => 'user_logged_in', 'user_id' => $user->id]);
    }

    public function test_login_fails_with_wrong_password(): void
    {
        $this->createUser();

        $response = $this->postJson('/api/auth/login', [
            'login'    => 'user@example.com',
            'password' => 'wrong-password',
        ]);

        $response->assertUnauthorized()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'بيانات الاعتماد غير صحيحة.');

        // No tokens should have been issued.
        $this->assertDatabaseCount('refresh_tokens', 0);
    }

    public function test_login_fails_for_disabled_account(): void
    {
        $this->createUser(['is_active' => false]);

        $response = $this->postJson('/api/auth/login', [
            'login'    => 'user@example.com',
            'password' => 'password123',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'تم تعطيل هذا الحساب.');

        $this->assertDatabaseCount('refresh_tokens', 0);
    }

    public function test_refresh_rotates_the_token_pair(): void
    {
        $user = $this->createUser();
        $first = $this->loginAs();

        $response = $this->postJson('/api/auth/refresh', [
            'refresh_token' => $first['refresh_token'],
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

        $new = $response->json('data');

        // The rotated token must differ from the original.
        $this->assertNotSame($first['refresh_token'], $new['refresh_token']);

        // The original refresh token is now revoked, the new one is active.
        $this->assertSame(1, DB::table('refresh_tokens')->where('revoked', true)->count());
        $this->assertSame(1, DB::table('refresh_tokens')->where('revoked', false)->count());

        $this->assertDatabaseHas('audit_logs', ['event' => 'tokens_refreshed', 'user_id' => $user->id]);
    }

    public function test_refresh_fails_with_expired_token(): void
    {
        $this->createUser();
        $tokens = $this->loginAs();

        // Force the stored refresh token past its expiry.
        DB::table('refresh_tokens')->update(['expires_at' => now()->subDay()]);

        $this->postJson('/api/auth/refresh', [
            'refresh_token' => $tokens['refresh_token'],
        ])->assertUnauthorized()
            ->assertJsonPath('success', false);

        // A failed refresh issues no new token pair; the expired token remains
        // (and is re-rejected by the expiry check on every subsequent attempt).
        $this->assertDatabaseCount('refresh_tokens', 1);

        $this->asFreshRequest();
        $this->postJson('/api/auth/refresh', [
            'refresh_token' => $tokens['refresh_token'],
        ])->assertUnauthorized();
    }

    public function test_reusing_a_revoked_refresh_token_terminates_all_sessions(): void
    {
        $user = $this->createUser();
        $first = $this->loginAs();

        // First refresh succeeds and revokes the original token.
        $rotated = $this->postJson('/api/auth/refresh', [
            'refresh_token' => $first['refresh_token'],
        ])->json('data');

        // Replaying the original (now revoked) token must be rejected...
        $this->asFreshRequest();
        $this->postJson('/api/auth/refresh', [
            'refresh_token' => $first['refresh_token'],
        ])->assertUnauthorized()
            ->assertJsonPath('success', false);

        // ...and theft detection must revoke the freshly rotated token too.
        $this->asFreshRequest();
        $this->postJson('/api/auth/refresh', [
            'refresh_token' => $rotated['refresh_token'],
        ])->assertUnauthorized();

        $this->assertSame(0, DB::table('refresh_tokens')->where('revoked', false)->count());

        // A possible theft, attributed to the account whose credential was
        // presented — filtering the trail by the victim must find it (GAP-18).
        $this->assertDatabaseHas('audit_logs', ['event' => 'refresh_token_replay_detected', 'user_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'all_tokens_revoked', 'user_id' => $user->id]);
        $this->assertSame(
            0,
            DB::table('audit_logs')->whereIn('event', ['user_logged_in', 'tokens_refreshed', 'refresh_token_replay_detected', 'all_tokens_revoked'])->whereNull('user_id')->count(),
            'no sign-in or session event is left unattributed',
        );
    }

    /**
     * The account passed to the audit row is a FALLBACK for an unauthenticated
     * request, not an override (GAP-18): an administrator revoking someone's
     * tokens is recorded as the administrator.
     */
    public function test_an_authenticated_actor_still_wins_over_the_account_the_event_concerns(): void
    {
        $victim = $this->createUser();
        $admin = $this->actingAsAdmin();

        // No route revokes another user's tokens yet, so the service is called
        // directly — with the context given its caller exactly as the
        // SetRequestContext middleware gives it one on a real request.
        app(RequestContext::class)->resolveUserUsing(fn (): int => $admin->id);

        app(AuthService::class)->revokeAllUserTokens($victim->id);

        $this->assertDatabaseHas('audit_logs', ['event' => 'all_tokens_revoked', 'user_id' => $admin->id]);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'all_tokens_revoked', 'user_id' => $victim->id]);
    }

    public function test_logout_revokes_access_and_refresh_tokens(): void
    {
        $this->createUser();
        $tokens = $this->loginAs();

        $logout = $this->withToken($tokens['access_token'])
            ->postJson('/api/auth/logout');

        $logout->assertOk()->assertJsonPath('success', true);

        // Access token is revoked: protected routes now reject it.
        $this->asFreshRequest();
        $this->withToken($tokens['access_token'])
            ->getJson('/api/auth/me')
            ->assertUnauthorized();

        // Refresh token is revoked: it can no longer be exchanged.
        $this->asFreshRequest();
        $this->postJson('/api/auth/refresh', [
            'refresh_token' => $tokens['refresh_token'],
        ])->assertUnauthorized();

        $this->assertSame(0, DB::table('refresh_tokens')->where('revoked', false)->count());
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseHas('audit_logs', ['event' => 'user_logged_out']);
    }

    public function test_me_says_which_employee_the_account_is_of(): void
    {
        $employee = Employee::factory()->create();
        Sanctum::actingAs(User::factory()->create(['employee_id' => $employee->id]));
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.employee_id', $employee->id);

        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.employee_id', null)->assertJsonStructure(['data' => ['employee_id']]);
    }

    public function test_me_returns_the_authenticated_user(): void
    {
        // The account's display name is the linked employee's name.
        $employee = Employee::factory()->named('Jane Doe')->create();
        $this->createUser(['employee_id' => $employee->id]);
        $tokens = $this->loginAs();

        $response = $this->withToken($tokens['access_token'])
            ->getJson('/api/auth/me');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.email', 'user@example.com')
            ->assertJsonPath('data.name', 'Jane Doe')
            ->assertJsonMissingPath('data.password');
    }

    /** The names come from PermissionCache: the roles' permission rows are not read again beside it. */
    public function test_me_gives_roles_and_permissions_without_reading_permission_rows(): void
    {
        $user = $this->actingAsUserWithPermissions(['departments.view', 'hr.employees.view']);
        $user->hasPermission('departments.view');   // warms the cache

        DB::enableQueryLog();
        $response = $this->getJson('/api/auth/me')->assertOk();
        $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertEqualsCanonicalizing(['departments.view', 'hr.employees.view'], $response->json('data.permissions'));
        $this->assertCount(1, $response->json('data.roles'));
        $this->assertStringNotContainsString('from "permissions"', $queries);
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_audit_middleware_records_authenticated_requests(): void
    {
        $this->createUser();
        $tokens = $this->loginAs();

        $this->withToken($tokens['access_token'])->getJson('/api/auth/me');

        // The 'audit' middleware on protected routes logs a request-level event.
        $this->assertDatabaseHas('audit_logs', ['event' => 'api_request']);
    }
}
