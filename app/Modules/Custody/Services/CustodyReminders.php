<?php

declare(strict_types=1);

namespace App\Modules\Custody\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\HR\Enums\EmployeeStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What was handed over and not signed for, 3 days and 7 days after it was
 * asked (custody design §5.2): one message a person for all that is due that
 * morning (plan K12). Whoever is موقوف is reminded once they are back.
 */
class CustodyReminders
{
    public function __construct(
        private readonly CustodyNotifier $notifier,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @return int how many people were told */
    public function run(string $today): int
    {
        $due = CustodyHandover::query()->where('status', HandoverStatus::Awaiting)->whereNull('reminded_7_at')
            ->whereHas('employee', static fn (Builder $employee) => $employee->where('status', EmployeeStatus::Active))
            ->with('item')->orderBy('id')->get()
            ->filter(fn (CustodyHandover $one): bool => $this->marksDue($one, $today) !== [])
            ->groupBy('employee_id');

        foreach ($due as $handovers) {
            foreach ($handovers as $one) {
                $this->mark($one, $this->marksDue($one, $today));
            }
            $this->notifier->reminded($handovers);
        }

        return $due->count();
    }

    /** @return list<string> empty when nothing is due; both after mornings missed, so that one goes and not two */
    private function marksDue(CustodyHandover $handover, string $today): array
    {
        $asked = $handover->asked_at?->copy()->setTimezone($this->calendar->timezone())->toDateString();
        $days = $asked === null ? 0 : (int) Carbon::parse($asked)->diffInDays(Carbon::parse($today));

        return match (true) {
            $days >= 7                                      => ['reminded_3_at', 'reminded_7_at'],
            $days >= 3 && $handover->reminded_3_at === null => ['reminded_3_at'],
            default                                         => [],
        };
    }

    /**
     * Before it is sent, so that a failure loses one message and repeats none;
     * and past the audit trail. A mark already there stays.
     *
     * @param  list<string>  $columns
     */
    private function mark(CustodyHandover $handover, array $columns): void
    {
        $unmarked = array_filter($columns, static fn (string $column): bool => $handover->{$column} === null);
        CustodyHandover::query()->whereKey($handover->getKey())->toBase()->update(array_fill_keys($unmarked, now()));
    }
}
