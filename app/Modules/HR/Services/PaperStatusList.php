<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\PaperState;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\HR\Support\PaperReach;
use App\Shared\Support\RequestRowScopes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Who is missing what, and what expires (employee file design §11.1): one row
 * an employee the reader manages papers for, and only those with something to
 * do. Missing and waiting come from the required list; expired and expiring
 * from every current paper. Worked out whole and then paged, since no state is
 * stored; the queries do not grow with the company.
 */
class PaperStatusList
{
    public const KINDS = ['missing', 'waiting', 'expired', 'expiring'];

    public function __construct(
        private readonly RequiredPapers $required,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @return list<array<string, mixed>> by name */
    public function rows(User $reader, ?int $departmentId = null, ?EmployeeDocumentType $type = null, ?string $kind = null): array
    {
        $employees = RequestRowScopes::forUser($reader, PaperUploads::PERMISSION)->applyTo(Employee::query()->employed())
            ->when($departmentId, static fn ($query, int $id) => $query->whereIn('department_id', Department::subtreeIds([$id])))
            ->with('department')
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get();

        $states = $this->required->statesOf($employees);
        $dated = $this->dated($reader, $type);
        $rows = [];

        foreach ($employees as $employee) {
            $id = (int) $employee->getKey();
            $row = array_fill_keys(self::KINDS, []);

            foreach ($states[$id] as ['type' => $of, 'state' => $state]) {
                if (in_array($state, [PaperState::Missing, PaperState::Waiting], true)
                    && ($type === null || $of === $type) && PaperReach::mayRead($reader, $of, $employee)) {
                    $row[$state->value][] = $of->toArray();
                }
            }

            $row = [...$row, ...($dated[$id] ?? [])];

            if ($kind === null ? array_filter($row) !== [] : $row[$kind] !== []) {
                $rows[] = [
                    'employee' => [...EmployeeStub::from($employee), 'department' => $employee->department?->only(['id', 'name'])],
                    ...$row,
                ];
            }
        }

        return $rows;
    }

    /**
     * The current papers past their date or within 30 days of it, soonest
     * first: of whoever works here in this reader's scope, and of the types
     * they read. The morning counts HR's from it.
     *
     * @return Builder<EmployeeDocument>
     */
    public function datedFor(User $reader, string $today): Builder
    {
        $scope = RequestRowScopes::forUser($reader, PaperUploads::PERMISSION);

        return PaperReach::readable(EmployeeDocument::query()->current()->expiring(), $reader)
            ->whereHas('employee', static fn (Builder $employee) => $scope->applyTo($employee->employed()))
            ->whereDate('expires_at', '<=', Carbon::parse($today)->addDays(EmployeeDocument::EXPIRING_DAYS)->toDateString())
            ->orderBy('expires_at')->orderBy('id');
    }

    /** @return array<int, array<string, list<array<string, mixed>>>> by employee id, then `expired` / `expiring` */
    private function dated(User $reader, ?EmployeeDocumentType $type): array
    {
        $today = $this->calendar->today();
        $dated = [];

        foreach ($this->datedFor($reader, $today)->when($type, static fn (Builder $query, EmployeeDocumentType $of) => $query->where('type', $of))->get() as $paper) {
            $dated[(int) $paper->employee_id][$paper->expiryOn($today)][] = [
                'id'         => $paper->id,
                'type'       => $paper->type->toArray(),
                'title'      => $paper->title,
                'expires_at' => $paper->expires_at->toDateString(),
            ];
        }

        return $dated;
    }
}
