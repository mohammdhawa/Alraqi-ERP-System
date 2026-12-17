<?php

declare(strict_types=1);

namespace App\Modules\Performance\Services;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceNote;
use App\Modules\Performance\Support\Quarter;
use App\Shared\Services\AttachmentStore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Managers' notes (evaluation design §11.1; plan G14). Whoever managed the
 * employee during the note's quarter writes; whoever manages them now reads
 * everything, any other author their own. The employee, never.
 *
 * A manager counts in the unit they manage, not the one they are filed in,
 * and the board's unit has nobody over it but المدير العام, as everywhere in
 * the evaluation.
 */
class PerformanceNotes
{
    public const CANNOT_WRITE = 'لا يمكنك كتابة ملاحظة عن هذا الموظف.';

    public const CANNOT_READ = 'لا يمكنك الاطلاع على ملاحظات هذا الموظف.';

    public function __construct(
        private readonly AttendanceCalendar $calendar,
        private readonly UnitManagers $managers,
        private readonly EntryPeople $entry,
        private readonly EvaluationReaders $readers,
        private readonly AttachmentStore $files,
    ) {}

    /** @param  array<int, UploadedFile>  $files */
    public function write(Employee $about, User $by, string $body, string $notedOn, array $files = []): PerformanceNote
    {
        $quarter = Quarter::of($notedOn);
        $author = $by->employee;

        if ($author === null || $author->is($about) || ! $this->isOver($author, $this->unitsIn($about, $quarter)) || $this->managesNow($about, $author)) {
            throw PerformanceException::forbidden(self::CANNOT_WRITE);
        }

        $stored = [];

        try {
            return DB::transaction(function () use ($about, $author, $by, $body, $notedOn, $quarter, $files, &$stored): PerformanceNote {
                // Under the evaluation's lock, as its submission: a note is in
                // before the part is, or refused.
                $submitted = PerformanceEvaluation::query()
                    ->where('employee_id', $about->id)
                    ->whereHas('cycle', static fn (Builder $cycle) => $cycle->whereDate('starts_on', $quarter->startsOn()))
                    ->lockForUpdate()->first()?->isSubmitted(EvaluationPart::Manager) ?? false;
                if ($submitted) {
                    throw new PerformanceException('رُفع تقييم هذا الربع، فلا تُضاف إليه ملاحظات.');
                }

                $note = PerformanceNote::create(['employee_id' => $about->id, 'author_id' => $author->id, 'body' => $body, 'noted_on' => $notedOn]);
                foreach ($files as $file) {
                    $stored[] = $this->files->store($file, $note, $by)->path;
                }

                return $note;
            });
        } catch (Throwable $e) {
            $this->files->deleteFiles($stored);

            throw $e;
        }
    }

    /** @return Builder<PerformanceNote> what this user may read about the employee, newest first; maybe nothing */
    public function readable(Employee $about, User $user): Builder
    {
        $reader = $user->employee;
        if ($reader === null || $reader->is($about)) {
            throw PerformanceException::forbidden(self::CANNOT_READ);
        }

        return $this->newestFirst(PerformanceNote::query()->where('employee_id', $about->id))
            ->when(! $this->managesNow($reader, $about), static fn (Builder $query) => $query->where('author_id', $reader->id));
    }

    /** Beside `readable()`: whoever may read the manager's part it is evidence for, or opens that evaluation in full. */
    public function mayRead(PerformanceNote $note, User $user): bool
    {
        $reader = $user->employee;
        if ($reader === null || $reader->id === (int) $note->employee_id) {
            return false;
        }

        return $reader->id === (int) $note->author_id
            || $this->managesNow($reader, $note->employee)
            || $this->isEvidenceIn($note, $this->entry->readable($user, EvaluationPart::Manager))
            || $this->isEvidenceIn($note, $this->readers->inFull($user));
    }

    /** @param  Builder<PerformanceEvaluation>  $evaluations */
    private function isEvidenceIn(PerformanceNote $note, Builder $evaluations): bool
    {
        return $evaluations
            ->where('employee_id', $note->employee_id)
            ->whereHas('cycle', static fn (Builder $cycle) => $cycle->whereDate('starts_on', Quarter::of($note->noted_on->toDateString())->startsOn()))
            ->exists();
    }

    /** @return Builder<PerformanceNote> everyone's, for the evaluation's quarter: evidence for its manager's part */
    public function of(PerformanceEvaluation $evaluation): Builder
    {
        return $this->newestFirst(self::within(PerformanceNote::query()->where('employee_id', $evaluation->employee_id), $evaluation->cycle->period()));
    }

    /**
     * @param  Builder<PerformanceNote>  $query
     * @return Builder<PerformanceNote>
     */
    public static function within(Builder $query, Quarter $quarter): Builder
    {
        return $query->whereDate('noted_on', '>=', $quarter->startsOn())->whereDate('noted_on', '<=', $quarter->endsOn());
    }

    /**
     * The units they were in during the quarter, by their postings; where they
     * stand now as well in the current one, or when no posting names a unit.
     *
     * @return list<int>
     */
    public function unitsIn(Employee $employee, Quarter $quarter): array
    {
        $units = $employee->assignments()->whereNotNull('department_id')
            ->whereDate('from_date', '<=', $quarter->endsOn())
            ->where(static fn (Builder $open) => $open->whereNull('to_date')->orWhereDate('to_date', '>=', $quarter->startsOn()))
            ->pluck('department_id')->map(intval(...));

        if ($units->isEmpty() || $quarter->startsOn() === Quarter::of($this->calendar->today())->startsOn()) {
            $units->push((int) $employee->department_id);
        }

        // Where they are filed now gives way to the unit they manage.
        $managed = $this->managers->unitOf($employee)?->id;

        return $units->map(static fn (int $unit): int => $managed !== null && $unit === (int) $employee->department_id ? $managed : $unit)
            ->filter()->unique()->values()->all();
    }

    private function managesNow(Employee $manager, Employee $employee): bool
    {
        return $this->isOver($manager, array_filter([(int) ($this->managers->unitOf($employee)->id ?? $employee->department_id)]));
    }

    /** @param  array<int, int>  $units */
    private function isOver(Employee $manager, array $units): bool
    {
        $unit = $this->managers->unitOf($manager);

        return $unit !== null && $unit->code !== config('performance.board_unit_code')
            && array_intersect($units, Department::subtreeIds([$unit->id])) !== [];
    }

    /**
     * @param  Builder<PerformanceNote>  $query
     * @return Builder<PerformanceNote>
     */
    private function newestFirst(Builder $query): Builder
    {
        return $query->with(['employee', 'author', 'attachments'])->orderByDesc('noted_on')->orderByDesc('id');
    }
}
