<?php

declare(strict_types=1);

namespace App\Modules\Requests\Controllers;

use App\Modules\Requests\Exceptions\RequestException;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Requests\Requests\SaveRequestTypeRequest;
use App\Modules\Requests\Resources\RequestTypeResource;
use App\Modules\Requests\Services\RequestTypes;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;

/**
 * The types of request HR manages (administrative requests design §8), under
 * /api/requests/types with `hr.requests.types.manage`. What was already sent
 * keeps its name and its approvers.
 */
class RequestTypeController extends Controller
{
    use ApiRespond;

    public function index(): JsonResponse
    {
        $types = RequestTypes::ordered(AdministrativeRequestType::query()->withExists('requests')->get());

        return $this->success(RequestTypeResource::list($types), 'تم جلب أنواع الطلبات.');
    }

    public function store(SaveRequestTypeRequest $request): JsonResponse
    {
        $type = AdministrativeRequestType::create($request->values())->refresh();

        return $this->created(RequestTypeResource::of($type), 'أُضيف نوع الطلب.');
    }

    public function update(SaveRequestTypeRequest $request, AdministrativeRequestType $administrativeRequestType): JsonResponse
    {
        $administrativeRequestType->update($request->values());

        return $this->success(RequestTypeResource::of($administrativeRequestType), 'حُفظ نوع الطلب.');
    }

    /** One that was used is switched off instead. */
    public function destroy(AdministrativeRequestType $administrativeRequestType): JsonResponse
    {
        if ($administrativeRequestType->isBuiltIn()) {
            throw RequestException::refused('لا يُحذف نوع أساسي.');
        }

        if ($administrativeRequestType->requests()->exists()) {
            $administrativeRequestType->update(['is_active' => false]);

            return $this->success(RequestTypeResource::of($administrativeRequestType), 'نوع الطلب مستخدم، فأُوقف بدلاً من حذفه.');
        }

        $administrativeRequestType->delete();

        return $this->success(message: 'حُذف نوع الطلب.');
    }
}
