<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Services;

use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\Tasks\Enums\SeriesStopReason;
use App\Modules\Tasks\Models\TaskSeries;
use App\Modules\Tasks\Support\SeriesSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Makes a series' occurrences ahead of their due dates (tasks design §8): a
 * weekly one 6 days ahead, a monthly one 7 (Q5), never for a date already
 * past (E1). Each run first checks the series may go on (E3, E4): an assignee
 * who left, or an assigner who no longer manages them, stops it and tells the
 * assigner once; an assignee suspended or without an active account has the
 * occurrence skipped, and the series resumes when they are back (Q8).
 *
 * The series row is locked and re-read, `last_generated_due` moves past every
 * date handled, and `(series_id, original_due_date)` is unique: a second run,
 * or a run racing a series' creation, makes nothing twice.
 */
final class OccurrenceGenerator
{
    public function __construct(
        private readonly SeriesSchedule $schedule,
        private readonly TaskPeople $people,
        private readonly TaskCreation $creation,
        private readonly TaskNotifier $notifier,
    ) {}

    /**
     * Every series not stopped. A failure on one is reported and does not
     * stop the others.
     *
     * @return array{generated: int, skipped: int, stopped: int}
     */
    public function run(string $today): array
    {
        $totals = ['generated' => 0, 'skipped' => 0, 'stopped' => 0];

        TaskSeries::query()->whereNull('stopped_at')->chunkById(200, function ($chain) use ($today, &$totals): void {
            foreach ($chain as $series) {
                try {
                    $result = $this->forSeries($series, $today);
                } catch (Throwable $e) {
                    report($e);

                    continue;
                }

                $totals['generated'] += $result['generated'];
                $totals['skipped'] += $result['skipped'];
                $totals['stopped'] += (int) $result['stopped'];
            }
        });

        return $totals;
    }

    /**
     * @return array{generated: int, skipped: int, stopped: bool}
     */
    public function forSeries(TaskSeries $series, string $today): array
    {
        $result = DB::transaction(function () use ($series, $today): array {
            $series = TaskSeries::query()->lockForUpdate()->findOrFail($series->id);
            $none = ['generated' => 0, 'skipped' => 0, 'stopped' => false, 'series' => $series];

            // Stopped, or ended (no date left before its end): nothing to
            // make, and no one to tell if its people have since changed.
            if ($series->isStopped() || $this->schedule->nextDue($series) === null) {
                return $none;
            }

            $reason = $this->stopReason($series);

            if ($reason !== null) {
                $series->update(['stopped_at' => now(), 'stop_reason' => $reason, 'stopped_by' => null]);

                return ['stopped' => true] + $none;
            }

            $this->passOver($series, $today);

            $from = max($today, $this->schedule->earliest($series));
            $to = CarbonImmutable::parse($today)->addDays($this->schedule->leadDays($series->frequency))->toDateString();
            $working = $this->people->isOnDuty($series->assignee);
            $counts = ['generated' => 0, 'skipped' => 0];

            foreach ($this->schedule->dueDates($series, $from, $to) as $due) {
                if ($working) {
                    $this->creation->createOccurrence($series, $due);
                    $counts['generated']++;
                } else {
                    $counts['skipped']++;
                }

                $series->last_generated_due = $due;
            }

            $series->save();

            return $counts + $none;
        });

        if ($result['stopped']) {
            $this->notifier->seriesStopped($result['series']);
        }

        return ['generated' => $result['generated'], 'skipped' => $result['skipped'], 'stopped' => $result['stopped']];
    }

    /** E4, in that order; null when the series goes on. */
    private function stopReason(TaskSeries $series): ?SeriesStopReason
    {
        $assignee = $series->assignee;
        $assigner = $series->assigner;

        if ($assignee === null || $assignee->trashed() || $assignee->status === EmployeeStatus::Terminated) {
            return SeriesStopReason::AssigneeLeft;
        }

        if ($assigner === null || ! $this->people->manages($assigner, $assignee)) {
            return SeriesStopReason::AssignerCannotAssign;
        }

        return null;
    }

    /**
     * Due dates before today that were never handled (the command did not
     * run) are passed over for good (E1): `last_generated_due` moves to the
     * last of them.
     */
    private function passOver(TaskSeries $series, string $today): void
    {
        $from = $this->schedule->earliest($series);
        $yesterday = CarbonImmutable::parse($today)->subDay()->toDateString();
        $missed = $this->schedule->dueDates($series, $from, $yesterday);

        if ($missed !== []) {
            $series->last_generated_due = end($missed);
        }
    }
}
