<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Exceptions\PaperException;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeePaperRequirement;
use App\Modules\HR\Models\JobTitle;
use App\Modules\HR\Requests\PaperRequirementsRequest;
use App\Modules\HR\Requests\PaperStatusRequest;
use App\Modules\HR\Resources\RequiredPaperResource;
use App\Modules\HR\Services\PaperStatusList;
use App\Modules\HR\Services\PaperUploads;
use App\Modules\HR\Services\RequiredPapers;
use App\Modules\HR\Support\PaperReach;
use App\Shared\Services\AccessScope;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Controller;

/**
 * The papers HR requires, and who is missing what (employee file design §6).
 *
 * ENDPOINTS (module prefix /api/hr), all `hr.papers.manage`:
 *   GET /api/hr/paper-requirements
 *   PUT /api/hr/paper-requirements                      a company-wide grant: the list is everyone's
 *   GET /api/hr/employees/{employee}/required-papers    `can:managePapers,employee`
 *   GET /api/hr/paper-status                            filtered to the caller's scope
 *
 * Types the caller may not read are left out of what is said of a person.
 */
class PaperRequirementController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly RequiredPapers $required,
        private readonly AccessScope $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->success(data: $this->list($request), message: 'تم جلب الأوراق المطلوبة.');
    }

    public function update(PaperRequirementsRequest $request): JsonResponse
    {
        if (! $this->access->reachesEverything($request->user(), PaperUploads::PERMISSION)) {
            throw PaperException::forbidden('تعديل الأوراق المطلوبة يحتاج صلاحية على الشركة كلها.');
        }

        $this->required->save($request->lines());

        return $this->success(data: $this->list($request), message: 'تم حفظ الأوراق المطلوبة.');
    }

    public function employee(Request $request, Employee $employee): JsonResponse
    {
        $states = array_filter(
            $this->required->statesOf($employee->newCollection([$employee]))[$employee->getKey()],
            static fn (array $line): bool => PaperReach::mayRead($request->user(), $line['type'], $employee),
        );

        return $this->success(data: RequiredPaperResource::list($states), message: 'تم جلب أوراق الموظف المطلوبة.');
    }

    public function status(PaperStatusRequest $request, PaperStatusList $list): JsonResponse
    {
        $filters = $request->validated();
        $rows = $list->rows(
            $request->user(),
            isset($filters['department_id']) ? (int) $filters['department_id'] : null,
            isset($filters['type']) ? EmployeeDocumentType::from((int) $filters['type']) : null,
            $filters['state'] ?? null,
        );
        $perPage = $this->perPage($request);
        $page = LengthAwarePaginator::resolveCurrentPage();

        return $this->paginated(
            data: JsonResource::collection(new LengthAwarePaginator(
                array_slice($rows, ($page - 1) * $perPage, $perPage),
                count($rows),
                $perPage,
                $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath()],
            )),
            message: 'تم جلب حالة الأوراق.',
        );
    }

    /** @return array<string, mixed> */
    private function list(Request $request): array
    {
        return [
            'requirements' => $this->required->list()->map(static fn (EmployeePaperRequirement $line): array => [
                'type'         => $line->type->toArray(),
                'for_everyone' => $line->for_everyone,
                'job_titles'   => $line->jobTitles->map(static fn (JobTitle $title): array => $title->only(['id', 'name']))->all(),
            ])->all(),
            'types'        => array_map(static fn (EmployeeDocumentType $type): array => $type->describeForHr(), EmployeeDocumentType::cases()),
            'editable'     => $this->access->reachesEverything($request->user(), PaperUploads::PERMISSION),
        ];
    }
}
