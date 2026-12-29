<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\EvaluationPart;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Requests\PartRequest;
use App\Modules\Performance\Requests\SubmitHrPartsRequest;
use App\Modules\Performance\Services\EntryPeople;
use App\Modules\Performance\Services\EntryService;
use App\Modules\Performance\Services\PartPresenter;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;

/** One part of one evaluation: read, drafted, submitted (evaluation design §9.1). `EntryPeople` says by whom. */
class PartController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly EntryPeople $people,
        private readonly EntryService $entry,
        private readonly PartPresenter $presenter,
    ) {}

    public function show(Request $request, PerformanceEvaluation $evaluation, string $part): JsonResponse
    {
        $part = EvaluationPart::fromKey($part);
        /** @var User $user */
        $user = $request->user();

        if (! $this->people->mayRead($evaluation, $part, $user)) {
            throw PerformanceException::forbidden(EntryPeople::CANNOT_OPEN);
        }

        return $this->success($this->presenter->for($evaluation, $part, $user));
    }

    public function draft(PartRequest $request, PerformanceEvaluation $evaluation, string $part): JsonResponse
    {
        $part = EvaluationPart::fromKey($part);
        /** @var User $user */
        $user = $request->user();
        $this->entry->draft($evaluation, $part, $user, $request->validated());

        return $this->success($this->presenter->for($evaluation->refresh(), $part, $user), 'تم حفظ المسودة.');
    }

    public function submit(Request $request, PerformanceEvaluation $evaluation, string $part): JsonResponse
    {
        $part = EvaluationPart::fromKey($part);
        /** @var User $user */
        $user = $request->user();
        $evaluation = $this->entry->submit($evaluation, $part, $user);

        return $this->success($this->presenter->for($evaluation, $part, $user), 'تم رفع التقييم.');
    }

    /** A page of HR's parts, each on its own: one refused stops no other. */
    public function submitHr(SubmitHrPartsRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $ids = $request->ids();
        $evaluations = PerformanceEvaluation::query()->whereKey($ids)->get()->keyBy('id');
        $submitted = $refused = [];

        foreach ($ids as $id) {
            try {
                $this->entry->submit($evaluations[$id] ?? throw PerformanceException::forbidden(EntryPeople::CANNOT_OPEN), EvaluationPart::Hr, $user);
                $submitted[] = $id;
            } catch (ValidationException $faults) {
                $refused[] = ['id' => $id, 'errors' => $faults->errors()];
            } catch (PerformanceException $refusal) {
                $refused[] = ['id' => $id, 'errors' => ['evaluation' => [$refusal->getMessage()]]];
            }
        }

        return $this->success(['submitted' => $submitted, 'refused' => $refused], sprintf('رُفع %d من %d.', count($submitted), count($ids)));
    }
}
