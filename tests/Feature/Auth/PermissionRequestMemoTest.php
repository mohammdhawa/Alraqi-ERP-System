<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Support\PermissionCache;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A request reads the caller's RBAC state from the cache once.
 *
 * Production keeps the cache in the DATABASE, so every cache read is a query.
 * The suite runs on the array driver, where those reads cost nothing and a
 * check repeated per row is invisible — these tests switch the store to see
 * what production pays.
 */
class PermissionRequestMemoTest extends TestCase
{
    use RefreshDatabase;

    private Department $division;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'database']);

        $root = Department::create(['name' => 'الإدارة العامة', 'level' => 1]);
        $this->division = Department::create(['name' => 'إدارة أ', 'level' => 2, 'parent_id' => $root->id, 'sector' => 1]);
        Employee::factory()->count(5)->create(['department_id' => $this->division->id]);

        $this->user = $this->actingAsScopedUser(
            ['hr.employees.view', 'hr.employees.viewSalary', 'hr.employees.viewIdentity'],
            ScopeType::Unit,
            $this->division->id,
        );
    }

    /** The reads of the RBAC state — the version and the user's entry — $work makes. */
    private function rbacReads(callable $work): int
    {
        $reads = 0;
        $counting = true;
        DB::listen(function ($query) use (&$reads, &$counting): void {
            if ($counting && str_starts_with($query->sql, 'select') && str_contains(implode('|', array_map('strval', $query->bindings)), 'rbac:v')) {
                $reads++;
            }
        });

        $work();
        $counting = false;

        return $reads;
    }

    public function test_a_request_reads_the_permission_state_once(): void
    {
        // Warm the stored entry: the first request of all also computes it.
        $this->getJson('/api/hr/employees')->assertOk();

        // The version, then the entry under it. Not twice per check.
        $this->assertSame(2, $this->rbacReads(fn () => $this->getJson('/api/hr/employees')->assertOk()));
    }

    public function test_a_revocation_holds_from_the_next_request(): void
    {
        $this->getJson('/api/hr/employees')->assertOk();

        // As another worker would leave it: the grant gone and the version
        // bumped in the store, this process's request memo never told.
        $this->user->roles()->detach();
        DB::table('cache')->where('key', 'like', '%rbac:version')->delete();
        DB::table('cache')->where('key', 'like', '%rbac:v%:user:%')->delete();

        $this->getJson('/api/hr/employees')->assertForbidden();
    }

    public function test_a_change_made_by_the_request_itself_is_seen_at_once(): void
    {
        $this->assertTrue($this->user->hasPermission('hr.employees.view'));

        $this->user->roles()->detach();
        PermissionCache::flush();

        $this->assertFalse($this->user->hasPermission('hr.employees.view'));
    }

    public function test_one_users_state_never_answers_for_another(): void
    {
        $this->assertTrue($this->user->hasPermission('hr.employees.view'));

        $other = User::factory()->create();

        $this->assertFalse($other->hasPermission('hr.employees.view'));
        $this->assertTrue($this->user->hasPermission('hr.employees.view'));
    }

    /** With no signed-in caller — a queue worker, a command — nothing is remembered. */
    public function test_without_a_request_user_every_check_reads_the_store(): void
    {
        $this->app['auth']->forgetGuards();
        $this->user->hasPermission('hr.employees.view');

        // Two reads for each of hasPermission()'s two questions.
        $this->assertSame(4, $this->rbacReads(fn () => $this->user->hasPermission('hr.employees.view')));
    }
}
