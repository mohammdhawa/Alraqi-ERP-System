<?php

declare(strict_types=1);

namespace App\Modules\Custody\Controllers;

use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Enums\ItemCondition;
use App\Modules\Custody\Enums\ItemType;
use App\Modules\Custody\Exports\CustodyExport;
use App\Modules\Custody\Requests\CustodyIndexRequest;
use App\Modules\Custody\Resources\HandoverResource;
use App\Modules\Custody\Services\CustodyPage;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\Custody\Support\PersonSearch;
use App\Modules\Custody\Support\SignedText;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Models\Employee;
use App\Shared\Export\ExportDownload;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;

/**
 * The custody page and what its forms offer (custody design §12, §13).
 *
 * ENDPOINTS (module prefix /api/custody):
 *   GET /          a tab; `counts` obeys every filter but `tab`
 *   GET /export    the same tab and filters, in Excel
 *   GET /options   types, conditions and the sentence above the signature
 *   GET /people    whom an item may be handed to, with custody.manage
 */
class CustodyController extends Controller
{
    use ApiRespond;

    public function index(CustodyIndexRequest $request, CustodyPage $page): JsonResponse
    {
        CustodyReach::ensureReads($request->user());

        return $this->paginated(
            data: JsonResource::collection($page->rows($request->user(), $request->tab(), $request->filters(), $this->perPage($request))),
            message: 'تم جلب العهد.',
            extra: ['counts' => $page->counts($request->user(), $request->filters())],
        );
    }

    /** The tab as it stands, all pages of it, in Excel. */
    public function export(CustodyIndexRequest $request, CustodyExport $export, ExportDownload $download): Response
    {
        CustodyReach::ensureReads($request->user());

        return $download->send($export->file($request->user(), $request->tab(), $request->filters()), $request);
    }

    public function options(Request $request): JsonResponse
    {
        CustodyReach::ensureReads($request->user());
        $describe = static fn (array $cases): array => array_map(static fn ($case): array => $case->toArray(), $cases);

        return $this->success([
            'types'              => array_map(static fn (ItemType $type): array => [...$type->toArray(), 'number_label' => $type->numberLabel()], ItemType::cases()),
            'handing_conditions' => $describe(ItemCondition::handingOver()),
            'return_conditions'  => $describe(ItemCondition::returning()),
            'kinds'              => $describe(IncidentKind::cases()),
            'statement'          => SignedText::STATEMENT,
        ]);
    }

    /**
     * Name, number and unit, nothing else: Finance needs no permission over
     * employees (design §9). Every word typed must match a part of the name or
     * the number.
     */
    public function people(Request $request): JsonResponse
    {
        $query = Employee::query()->where('status', EmployeeStatus::Active)
            ->when($request->user()->employee_id, static fn ($people, int $own) => $people->whereKeyNot($own));

        $page = PersonSearch::apply($query, $request->validate(['search' => ['sometimes', 'nullable', 'string']])['search'] ?? null)->with('department')->orderBy('first_name')->orderBy('last_name')->orderBy('id')->paginate($this->perPage($request, 20));

        return $this->paginated(JsonResource::collection($page->through(HandoverResource::person(...))));
    }
}
