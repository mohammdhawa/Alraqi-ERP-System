<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Performance\Enums\CycleStatus;
use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Requests\ExtendEntryRequest;
use App\Modules\Performance\Requests\StoreCycleRequest;
use App\Modules\Performance\Requests\UpdateCycleRequest;
use App\Modules\Performance\Resources\CycleResource;
use App\Modules\Performance\Services\CycleDeadlines;
use App\Modules\Performance\Services\CycleReadiness;
use App\Modules\Performance\Services\CycleStart;
use App\Modules\Performance\Services\EntryReminders;
use App\Shared\Traits\ApiRespond;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** HR's cycles (evaluation design §7), under `performance.cycles.manage`. */
class CycleController extends Controller
{
    use ApiRespond;

    public function index(Request $request): JsonResponse
    {
        $page = PerformanceCycle::query()->with('units')->orderByDesc('starts_on')->paginate($this->perPage($request));

        return $this->paginated(CycleResource::collection($page));
    }

    public function store(StoreCycleRequest $request): JsonResponse
    {
        $period = $request->quarter();

        $cycle = DB::transaction(function () use ($request, $period): PerformanceCycle {
            $cycle = PerformanceCycle::create([
                'year'       => $period->year,
                'quarter'    => $period->number,
                'starts_on'  => $period->startsOn(),
                'ends_on'    => $period->endsOn(),
                'created_by' => $request->user()?->id,
            ]);
            $cycle->units()->sync($request->validated('department_ids', []));

            return $cycle;
        });

        return $this->created(new CycleResource($cycle->load('units')), 'تم فتح الدورة.');
    }

    public function show(PerformanceCycle $cycle): JsonResponse
    {
        return $this->success((new CycleResource($cycle))->detailed());
    }

    /** What to settle before starting: a warning, never a gate. */
    public function readiness(PerformanceCycle $cycle, CycleReadiness $readiness): JsonResponse
    {
        return $this->success($readiness->for($cycle));
    }

    public function update(UpdateCycleRequest $request, PerformanceCycle $cycle): JsonResponse
    {
        $this->whileOpen($cycle, static fn (PerformanceCycle $open) => $open->units()->sync($request->validated('department_ids')));

        return $this->success(new CycleResource($cycle->fresh('units')), 'تم تعديل الدورة.');
    }

    public function destroy(PerformanceCycle $cycle): JsonResponse
    {
        $this->whileOpen($cycle, static fn (PerformanceCycle $open) => $open->delete());

        return $this->success(message: 'تم حذف الدورة.');
    }

    public function start(PerformanceCycle $cycle, CycleStart $start, EntryReminders $reminders): JsonResponse
    {
        $cycle = $start->start($cycle);
        $reminders->started($cycle);

        return $this->success(
            (new CycleResource($cycle))->detailed(),
            $cycle->status === CycleStatus::Entry ? 'بدأ إدخال التقييمات.' : 'لا أحد يُقيَّم في هذه الدورة، فاكتملت.',
        );
    }

    public function extend(ExtendEntryRequest $request, PerformanceCycle $cycle, CycleDeadlines $deadlines): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $division = $request->validated('department_id');
        $deadlines->extend($cycle, $division === null ? null : (int) $division, $request->validated('due_on'), $request->validated('reason'), $user);

        return $this->success((new CycleResource($cycle->refresh()))->detailed(), 'تم تمديد المهلة.');
    }

    /**
     * Act on the cycle only while entry has not started, under its lock: an
     * edit racing the start waits for it, then is refused.
     *
     * @param  Closure(PerformanceCycle): mixed  $act
     */
    private function whileOpen(PerformanceCycle $cycle, Closure $act): void
    {
        DB::transaction(function () use ($cycle, $act): void {
            $locked = PerformanceCycle::query()->lockForUpdate()->findOrFail($cycle->getKey());

            if ($locked->status !== CycleStatus::Open) {
                throw new PerformanceException(PerformanceException::ENTRY_STARTED);
            }

            $act($locked);
        });
    }
}
