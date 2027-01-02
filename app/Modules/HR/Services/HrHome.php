<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Approvals\Services\ApprovalList;
use App\Modules\Approvals\Support\WithHrManager;
use App\Modules\Attendance\Services\AttendanceReportService;
use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\EmployeePaperRequirement;
use App\Modules\HR\Support\Headcount;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Services\OnLeaveRoster;
use App\Modules\Requests\Services\RequestPage;
use App\Shared\Support\RequestRowScopes;
use Closure;
use Illuminate\Support\Carbon;

/**
 * لوحة الموارد البشرية — the numbers HR starts the day from (its design §4).
 *
 * IT HOLDS NO RULE OF ITS OWN. Every number is asked of the service behind the
 * page it opens, so the two cannot disagree; a rule written here would be a
 * second answer to a question some page already answers.
 *
 * A LINE NEEDS THE PERMISSION OF THE PAGE IT OPENS, and is absent without it:
 * a 0 would say there is nothing.
 */
class HrHome
{
    /** Any of these opens the page. Attendance alone does not: that is every manager. */
    public const OPENED_BY = [
        'hr.employees.view', PaperUploads::PERMISSION, EmployeeContracts::PERMISSION, EmployeeSeparations::PERMISSION, 'hr.requests.view',
    ];

    public function __construct(
        private readonly AttendanceCalendar $calendar,
        private readonly EmployeeService $employees,
        private readonly SeparationPage $separations,
        private readonly AttendanceReportService $attendance,
        private readonly OnLeaveRoster $onLeave,
        private readonly ContractStatusList $contracts,
        private readonly PaperStatusList $papers,
        private readonly PaperUploads $uploads,
        private readonly RequestPage $requests,
        private readonly ApprovalList $approvals,
    ) {}

    public static function opensFor(User $user): bool
    {
        return collect(self::OPENED_BY)->contains($user->hasPermission(...));
    }

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $today = $this->calendar->today();
        $month = Carbon::parse($today)->startOfMonth()->toDateString();

        return [
            'as_of'      => now()->toIso8601String(),
            'date'       => $today,
            'month_from' => $month,
            ...array_filter([
                'employees' => $this->card($user, [
                    'hr.employees.view'             => fn (): array => $this->staff($user, $month, $today),
                    EmployeeSeparations::PERMISSION => fn (): array => $this->left($user, $month, $today),
                ]),
                'attendance' => $this->card($user, ['attendance.records.view' => fn (): array => $this->day($user, $today)]),
                'contracts'  => $this->card($user, [
                    EmployeeContracts::PERMISSION => fn (): array => array_intersect_key(
                        $this->contracts->counts($this->contracts->rows($user, $today)),
                        ['ending' => 1, 'ended' => 1, 'missing' => 1],
                    ),
                ]),
                'papers'  => $this->card($user, [PaperUploads::PERMISSION => fn (): array => $this->papers($user)]),
                'waiting' => $this->card($user, [
                    PaperUploads::PERMISSION => fn (): array => ['papers' => $this->uploads->waitingFor($user)->count()],
                    'hr.requests.view'       => fn (): array => $this->withHr('requests', fn (): int => $this->requests->counts($user, ['with_hr' => true])['pending']),
                    'approvals.view'         => fn (): array => $this->withHr('leave', fn (): int => $this->approvals
                        ->query($user, ['subject_type' => (new LeaveRequest)->getMorphClass()], withHr: true)->count()),
                ]),
            ]),
        ];
    }

    /**
     * The lines this reader may see; null when there are none. `whole_company`
     * is false when any of them covers some units alone, so that a part is not
     * read as the whole.
     *
     * @param  array<string, Closure(): array<string, mixed>>  $lines  by permission
     * @return array<string, mixed>|null
     */
    private function card(User $user, array $lines): ?array
    {
        $held = array_filter($lines, $user->hasPermission(...), ARRAY_FILTER_USE_KEY);
        if ($held === []) {
            return null;
        }

        return [
            'whole_company' => collect(array_keys($held))->every(static fn (string $permission): bool => RequestRowScopes::forUser($user, $permission)->isUnrestricted()),
            ...array_merge(...array_map(static fn (Closure $line): array => $line(), array_values($held))),
        ];
    }

    /** @return array<string, mixed> */
    private function staff(User $user, string $month, string $today): array
    {
        $scope = RequestRowScopes::forUser($user, 'hr.employees.view');
        $now = $this->employees->matching($scope, ['employed' => true])->setEagerLoads([])->get(['id', 'department_id', 'employment_type', 'status']);

        return [
            'total'     => $now->count(),
            'suspended' => $now->where('status', EmployeeStatus::Suspended)->count(),
            'joined'    => $this->employees->matching($scope, ['hired_from' => $month, 'hired_to' => $today])->count(),
            'table'     => Headcount::of($now, UnitPath::load()),
        ];
    }

    /** @return array{left: int, left_unrecorded: int} */
    private function left(User $user, string $month, string $today): array
    {
        $counts = $this->separations->counts($user, ['from' => $month, 'to' => $today]);

        return ['left' => $counts['closed'], 'left_unrecorded' => $counts[SeparationPage::UNRECORDED]];
    }

    /** @return array<string, mixed> */
    private function day(User $user, string $today): array
    {
        $absent = fn (string $date, bool $notYet = false): int => $this->attendance->absent($user, $date, [], null, 1, $notYet)->total();
        $last = $this->attendance->lastWorkingDayBefore($today);

        return [
            'present'          => $this->attendance->daily($user, $today, [], null)['summary']['present'],
            'not_yet'          => $absent($today, true),
            'on_leave'         => $this->onLeave->page($user, ['date' => $today], 1)->total(),
            'absent'           => $absent($today),
            'last_working_day' => $last === null ? null : ['date' => $last, 'absent' => $absent($last)],
        ];
    }

    /**
     * People, not papers. With no paper required nobody can lack one, which is
     * not the same as everyone being complete: null, not 0.
     *
     * @return array<string, mixed>
     */
    private function papers(User $user): array
    {
        $rows = $this->papers->rows($user);
        $with = static fn (string $kind): int => count(array_filter($rows, static fn (array $row): bool => $row[$kind] !== []));
        $isSet = EmployeePaperRequirement::query()->exists();

        return [
            'required_set' => $isSet,
            'missing'      => $isSet ? $with('missing') : null,
            'expired'      => $with('expired'),
            'expiring'     => $with('expiring'),
        ];
    }

    /**
     * Null while HR's post is vacant: nothing can be with someone who is not there.
     *
     * @param  Closure(): int  $count
     * @return array<string, mixed>
     */
    private function withHr(string $line, Closure $count): array
    {
        $isHeld = WithHrManager::id() !== null;

        return ['hr_manager' => $isHeld, $line => $isHeld ? $count() : null];
    }
}
