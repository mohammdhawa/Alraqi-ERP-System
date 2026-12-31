<?php

declare(strict_types=1);

namespace App\Modules\HR\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\EmployeeSeparation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * HR's morning (end-of-service design §8): 7 days and 1 day before a last day,
 * with how much is still open, and once when a last day has passed with no
 * decision. A missed morning is made up by the next; a leaving approved with
 * less notice gets only the reminders still ahead of it.
 */
class SeparationReminders
{
    public function __construct(
        private readonly SeparationNotifier $notifier,
        private readonly HandoverList $handover,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @return array{soon: int, overdue: int} how many leavings HR was told of */
    public function run(string $today): array
    {
        $soon = EmployeeSeparation::query()->inState(SeparationStatus::Approved)
            ->whereDate('last_day', '>=', $today)
            ->whereDate('last_day', '<=', Carbon::parse($today)->addDays(7)->toDateString())
            ->with('employee')->orderBy('last_day')->orderBy('id')->get()
            ->filter(fn (EmployeeSeparation $record): bool => $this->isDue($record, $today))->values();

        $open = $this->handover->countsFor($soon->pluck('employee_id')->map(intval(...))->all());
        foreach ($soon as $record) {
            $this->mark($record, self::markFor($record, $today)[1]);
            $this->notifier->soon($record, $open[(int) $record->employee_id]['to_settle']);
        }

        $overdue = $this->undecided($today);
        foreach ($overdue as $record) {
            $this->mark($record, 'overdue_notified_at');
            $this->notifier->overdue($record);
        }

        return ['soon' => $soon->count(), 'overdue' => $overdue->count()];
    }

    /** @return Collection<int, EmployeeSeparation> */
    private function undecided(string $today): Collection
    {
        return EmployeeSeparation::query()->inState(SeparationStatus::Pending)
            ->whereDate('last_day', '<', $today)->whereNull('overdue_notified_at')
            ->with('employee')->orderBy('last_day')->orderBy('id')->get();
    }

    private function isDue(EmployeeSeparation $record, string $today): bool
    {
        [$days, $mark] = self::markFor($record, $today);
        $approvedOn = $record->approved_at->copy()->setTimezone($this->calendar->timezone())->toDateString();

        return $record->{$mark} === null && self::daysBetween($approvedOn, $record->last_day->toDateString()) >= $days;
    }

    /** @return array{0: int, 1: string} the reminder whose turn it is, and its mark */
    private static function markFor(EmployeeSeparation $record, string $today): array
    {
        return self::daysBetween($today, $record->last_day->toDateString()) <= 1 ? [1, 'notified_1_at'] : [7, 'notified_7_at'];
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int) Carbon::parse($from)->diffInDays(Carbon::parse($to));
    }

    /** Before it is sent, so that a failure loses one message and repeats none; and past the audit trail. */
    private function mark(EmployeeSeparation $record, string $column): void
    {
        EmployeeSeparation::query()->whereKey($record->getKey())->toBase()->update([$column => now()]);
    }
}
