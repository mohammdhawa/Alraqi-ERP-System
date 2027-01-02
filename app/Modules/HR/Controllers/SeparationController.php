<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Exports\SeparationsExport;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Requests\CancelSeparationRequest;
use App\Modules\HR\Requests\SeparationsIndexRequest;
use App\Modules\HR\Requests\UpdateSeparationRequest;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Modules\HR\Services\SeparationPage;
use App\Shared\Export\ExportDownload;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * The ending of services (end-of-service design §12). One's own is a 404.
 *
 * ENDPOINTS (module prefix /api/hr/separations), with hr.separations.manage
 * over the employee:
 *   GET   /                      the page; `counts` obeys every filter but `state`
 *   GET   /export                the same tab and filters, in Excel
 *   GET   /{separation}          also whoever its approval was sent to, with no permission
 *   PATCH /{separation}          the unit until it is closed, corrections after
 *   POST  /{separation}/cancel
 *
 * Approving, refusing and withdrawing are the approvals' own endpoints.
 */
class SeparationController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly EmployeeSeparations $separations,
        private readonly AttendanceCalendar $calendar,
    ) {}

    public function index(SeparationsIndexRequest $request, SeparationPage $page): JsonResponse
    {
        $filters = $request->validated();

        return $this->paginated(
            data: JsonResource::collection($page->rows($request->user(), $filters['state'] ?? 'pending', $filters, $this->perPage($request), $this->calendar->today())),
            message: 'تم جلب إنهاءات الخدمة.',
            extra: [
                'counts'  => $page->counts($request->user(), $filters),
                'reasons' => SeparationReason::describeAll(),
            ],
        );
    }

    /** The tab as it stands, all pages of it, in Excel. */
    public function export(SeparationsIndexRequest $request, SeparationsExport $export, ExportDownload $download): Response
    {
        $filters = $request->validated();

        return $download->send($export->file($request->user(), $filters['state'] ?? 'pending', $filters), $request);
    }

    public function show(Request $request, EmployeeSeparation $separation): JsonResponse
    {
        abort_if(EmployeeSeparations::isOwn($request->user(), (int) $separation->employee_id), 404);
        abort_unless(EmployeeSeparations::mayRead($request->user(), $separation), 403);

        return $this->success($this->separations->describe($separation, $request->user()));
    }

    public function update(UpdateSeparationRequest $request, EmployeeSeparation $separation): JsonResponse
    {
        if ($request->corrects()) {
            $this->separations->correct($separation, $request->changes(), $request->user());
            $message = 'حُفظ التصحيح.';
        } else {
            $next = $request->validated('next_manager_id');
            $this->separations->changeUnit($separation, $next === null ? null : (int) $next, $request->boolean('leave_vacant'), $request->user());
            $message = 'حُفظ خيار الوحدة.';
        }

        return $this->success($this->separations->describe($separation->refresh(), $request->user()), $message);
    }

    public function cancel(CancelSeparationRequest $request, EmployeeSeparation $separation): JsonResponse
    {
        $this->separations->cancel($separation, $request->validated('reason'), $request->user());

        return $this->success(message: 'أُلغي إنهاء الخدمة.');
    }
}
