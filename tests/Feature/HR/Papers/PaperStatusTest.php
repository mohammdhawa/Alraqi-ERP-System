<?php

declare(strict_types=1);

namespace Tests\Feature\HR\Papers;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Who is missing what, and what expires (employee file design §6, §11.1). */
class PaperStatusTest extends TestCase
{
    use PaperFixtures;
    use RefreshDatabase;

    private const URL = '/api/hr/paper-status';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /** @return list<int> employee ids */
    private function listed(string $query = ''): array
    {
        return $this->getJson(self::URL.$query)->assertOk()->json('data.*.employee.id');
    }

    /** An HR account whose own row never shows: they have left the count as Terminated. */
    private function reader(array $extra = [], ScopeType $scope = ScopeType::Company, ?int $unitId = null): void
    {
        $this->papersUser($extra, $scope, $unitId, Employee::factory()->create(['status' => EmployeeStatus::Terminated]));
    }

    public function test_it_lists_only_who_has_something(): void
    {
        $this->requirePapers(EmployeeDocumentType::Cv);
        [$missing, $complete, $waiting, $left, $suspended] = Employee::factory()->count(5)->create();
        $this->paper($complete, EmployeeDocumentType::Cv);
        $this->uploadOf($waiting, EmployeeDocumentType::Cv);
        $left->update(['status' => EmployeeStatus::Terminated]);
        $suspended->update(['status' => EmployeeStatus::Suspended]);
        $this->reader();

        $this->assertEqualsCanonicalizing([$missing->id, $waiting->id, $suspended->id], $this->listed());
        $this->assertSame([$waiting->id], $this->listed('?state=waiting'));
        $this->assertEqualsCanonicalizing([$missing->id, $suspended->id], $this->listed('?state=missing'));

        $row = $this->getJson(self::URL.'?state=missing&per_page=1')->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(1, 'data')->json('data.0');
        $this->assertSame([['value' => 6, 'label' => 'السيرة الذاتية']], $row['missing']);
        $this->assertSame([[], [], []], [$row['waiting'], $row['expired'], $row['expiring']]);
    }

    public function test_expiring_is_thirty_days(): void
    {
        $employee = Employee::factory()->create();
        $days = [-1 => 'expired', 0 => 'expiring', 30 => 'expiring', 31 => null];
        $ids = [];
        foreach ($days as $day => $state) {
            $ids[$day] = $this->paper($employee, EmployeeDocumentType::CourseCertificate, ['expires_at' => $this->day($day)])->id;
        }
        $this->paper($employee, EmployeeDocumentType::Cv, ['expires_at' => $this->day(-1), 'replaced_by_id' => $ids[31]]); // a previous copy
        $this->reader();

        $row = $this->getJson(self::URL)->assertOk()->json('data.0');
        $this->assertSame([$ids[-1]], array_column($row['expired'], 'id'));
        $this->assertSame([$ids[0], $ids[30]], array_column($row['expiring'], 'id'));
        $this->assertSame($this->day(-1), $row['expired'][0]['expires_at']);
        $this->assertSame([$employee->id], $this->listed('?state=expired&type=15'));
        $this->assertSame([], $this->listed('?type=6'));
        $this->getJson(self::URL.'?state=present')->assertUnprocessable();
    }

    public function test_the_status_hides_what_the_reader_may_not_read(): void
    {
        $this->requirePapers(EmployeeDocumentType::Passport);
        $employee = Employee::factory()->create();
        $this->paper($employee, EmployeeDocumentType::IdFront, ['expires_at' => $this->day(-1)]);
        $this->reader();
        $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.total', 0);

        $this->reader(['hr.employees.viewIdentity']);
        $row = $this->getJson(self::URL)->assertJsonPath('meta.total', 1)->json('data.0');
        $this->assertSame([13], array_column($row['missing'], 'value'));
        $this->assertCount(1, $row['expired']);
    }

    public function test_the_status_keeps_to_the_scope(): void
    {
        $this->requirePapers(EmployeeDocumentType::Cv);
        [$a, $b] = [$this->unit('إدارة أ'), $this->unit('إدارة ب')];
        $mine = Employee::factory()->create(['department_id' => $a->id]);
        $theirs = Employee::factory()->create(['department_id' => $b->id]);

        $this->reader(scope: ScopeType::Unit, unitId: $a->id);
        $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.employee.id', $mine->id)
            ->assertJsonPath('data.0.employee.department', ['id' => $a->id, 'name' => 'إدارة أ']);
        $this->assertSame([], $this->listed("?department_id={$b->id}"));

        $this->reader();
        $this->assertSame([$theirs->id], $this->listed("?department_id={$b->id}"));

        $this->actingAsUserWithPermissions(['hr.employees.view']);
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_the_query_count_is_fixed(): void
    {
        $this->requirePapers(EmployeeDocumentType::Cv);
        $unit = $this->unit('إدارة أ');
        $someone = function () use ($unit): void {
            $employee = Employee::factory()->create(['department_id' => $unit->id]);
            $this->paper($employee, EmployeeDocumentType::Other, ['expires_at' => $this->day(-1)]);
        };
        $this->reader();
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson(self::URL)->assertOk();

            return count(DB::getQueryLog());
        };
        $someone();
        $count();
        $one = $count();
        foreach (range(1, 9) as $n) {
            $someone();
        }

        $this->assertSame($one, $count());
    }
}
