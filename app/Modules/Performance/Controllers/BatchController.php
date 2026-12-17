<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Requests\ApproveBatchRequest;
use App\Modules\Performance\Services\Batches;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** المدير العام's approvals (evaluation design §9.6): by position, no permission. */
class BatchController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly Batches $batches) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->generalManager($request);

        return $this->success($this->batches->all($user, $request->integer('cycle_id') ?: null));
    }

    public function show(Request $request, PerformanceCycle $cycle, int $division): JsonResponse
    {
        $user = $this->generalManager($request);

        return $this->success($this->batches->show($user, $cycle, $this->division($cycle, $division)));
    }

    public function approve(ApproveBatchRequest $request, PerformanceCycle $cycle, int $division): JsonResponse
    {
        $user = $this->generalManager($request);
        $done = $this->batches->approve($user, $cycle, $this->division($cycle, $division), $request->validated('stamp'));

        return $this->success($done, "تم اعتماد {$done['published']} تقييماً.");
    }

    private function generalManager(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        $this->batches->assertMine($user);

        return $user;
    }

    /** One of the cycle's divisions, dissolved since or not. */
    private function division(PerformanceCycle $cycle, int $id): Department
    {
        abort_unless($cycle->evaluations()->where('division_id', $id)->exists(), 404);

        return Department::withTrashed()->findOrFail($id);
    }
}
