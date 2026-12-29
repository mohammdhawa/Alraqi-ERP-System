<?php

declare(strict_types=1);

namespace Tests\Feature\Performance\Concerns;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Enums\EvaluationStatus;
use App\Modules\Performance\Enums\PerformanceEventType;
use App\Modules\Performance\Enums\VersionOrigin;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Services\EntryService;
use App\Modules\Performance\Services\EvaluationRoute;
use App\Modules\Performance\Services\EvaluationSteps;
use App\Modules\Performance\Services\Publication;
use App\Modules\Performance\Support\PartCriteria;
use Illuminate\Support\Facades\DB;

/** A started cycle with two scorers, and evaluations carried to a step through the module's own services. */
trait RouteFixtures
{
    use EntryFixtures;

    protected PerformanceCycle $cycle;

    protected function setUpRoute(): void
    {
        $this->setUpPerformance();
        $this->scorer('clerk1');
        $this->scorer('clerk2');
        $this->cycle = $this->started();
    }

    /** In the cycle worked on: the last one started. */
    protected function evaluationOf(string $person, ?PerformanceCycle $cycle = null): PerformanceEvaluation
    {
        return PerformanceEvaluation::query()
            ->where('employee_id', $this->people[$person]->id)
            ->where('cycle_id', ($cycle ?? $this->cycle)->id)
            ->sole();
    }

    /**
     * The second quarter of 2027, started in July, with these people published
     * at these scores; the first stays the cycle worked on.
     *
     * @param  array<string, int|float>  $scores  person → one score throughout, or a result in place of the scores'
     */
    protected function secondQuarter(array $scores): PerformanceCycle
    {
        $first = $this->cycle;
        $this->today('2027-07-03');
        $second = $this->cycle = $this->started($this->cycle([], 2027, 2));
        foreach ($scores as $person => $score) {
            is_float($score) ? $this->publish($person, result: $score) : $this->publish($person, $score);
        }
        $this->cycle = $first;

        return $second;
    }

    /** The account of one of the fixture's people. */
    protected function user(string $person): User
    {
        return $this->accountOf($this->people[$person]);
    }

    protected function nameOf(?int $employeeId): ?string
    {
        $name = array_search($employeeId, array_map(static fn (Employee $person): int => $person->id, $this->people), true);

        return $name === false ? null : $name;
    }

    /**
     * Submit every part still missing: one score throughout, each with its
     * reason, the manager's by the evaluator and HR's by a clerk.
     *
     * @param  array<int, int>  $notAvailable  criteria marked «غير متاح»
     * @param  array<int, int>  $scores  criterion → its own score
     */
    protected function complete(string $person, int $score = 4, array $notAvailable = [], array $scores = []): PerformanceEvaluation
    {
        foreach (EvaluationPart::cases() as $part) {
            $evaluation = $this->evaluationOf($person);
            if (PartCriteria::for($evaluation, $part) === [] || $evaluation->isSubmitted($part)) {
                continue;
            }
            $this->submitPart($person, $part, $part === EvaluationPart::Manager
                ? $this->accountOf(Employee::findOrFail($evaluation->evaluator_id))
                : $this->user($person === 'clerk1' ? 'clerk2' : 'clerk1'), $score, $notAvailable, $scores);
        }

        return $this->evaluationOf($person);
    }

    /**
     * Complete it and take every step before المدير العام's.
     *
     * @param  array<int, int>  $notAvailable
     */
    protected function toApproval(string $person, int $score = 4, array $notAvailable = []): PerformanceEvaluation
    {
        $this->complete($person, $score, $notAvailable);

        while (in_array($this->statusOf($person), [EvaluationStatus::Review, EvaluationStatus::Verification], true)) {
            $evaluation = $this->evaluationOf($person);
            $holder = app(EvaluationSteps::class)->holders(collect([$evaluation]))[$evaluation->id];
            app(EvaluationRoute::class)->pass($evaluation, $this->accountOf(Employee::findOrFail($holder)));
        }

        return $this->evaluationOf($person);
    }

    /** Publish it alone, as المدير العام's approval of its batch would; `$result` in place of the scores' own. */
    protected function publish(string $person, int $score = 4, ?float $result = null): PerformanceEvaluation
    {
        $evaluation = $this->toApproval($person, $score);
        if ($result !== null) {
            $evaluation->update(['result' => $result, 'band' => Band::of($result)]);
        }

        DB::transaction(function () use ($evaluation): void {
            $version = app(Publication::class)->publish($evaluation, VersionOrigin::Approval, $this->user('gm'));
            $evaluation->record(PerformanceEventType::Approved, $this->user('gm'), ['version' => $version->number]);
        });

        return $this->evaluationOf($person);
    }

    /**
     * @param  array<int, int>  $notAvailable
     * @param  array<int, int>  $scores
     */
    protected function submitPart(string $person, EvaluationPart $part, User $by, int $score = 4, array $notAvailable = [], array $scores = []): void
    {
        $evaluation = $this->evaluationOf($person);
        $draft = [];
        foreach (PartCriteria::for($evaluation, $part) as $criterion) {
            $draft[$criterion->value] = in_array($criterion->value, $notAvailable, true)
                ? ['not_available' => true, 'reason' => 'لا ينطبق']
                : ['score' => $scores[$criterion->value] ?? $score, 'reason' => 'سبب الدرجة'];
        }
        app(EntryService::class)->draft($evaluation, $part, $by, ['scores' => $draft]);
        app(EntryService::class)->submit($evaluation, $part, $by);
    }

    /** headA leaves the post, headA1 is promoted to it, and staff takes theirs. */
    protected function promote(bool $filed = true): void
    {
        $this->units['a1']->update(['manager_id' => null]);
        $this->units['a']->update(['manager_id' => $this->people['headA1']->id]);
        $this->units['a1']->update(['manager_id' => $this->people['staff']->id]);
        if ($filed) {
            Employee::findOrFail($this->people['headA1']->id)->update(['department_id' => $this->units['a']->id]);
        }
    }

    protected function statusOf(string $person): EvaluationStatus
    {
        return $this->evaluationOf($person)->status;
    }
}
