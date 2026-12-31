<?php

declare(strict_types=1);

namespace App\Modules\Me\Controllers;

use App\Modules\Me\Services\SelfEmployee;
use App\Modules\Requests\Requests\RequestsIndexRequest;
use App\Modules\Requests\Requests\SendRequest;
use App\Modules\Requests\Resources\RequestResource;
use App\Modules\Requests\Services\RequestPage;
use App\Modules\Requests\Services\RequestSending;
use App\Modules\Requests\Services\RequestTypes;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The caller's own administrative requests (their design §4, §11).
 *
 * ENDPOINTS (module prefix /api/me):
 *   GET  /api/me/requests
 *   GET  /api/me/requests/types
 *   POST /api/me/requests
 *
 * Withdrawing one is the approvals' own endpoint.
 */
class MyRequestsController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly SelfEmployee $self) {}

    public function index(RequestsIndexRequest $request, RequestPage $page): JsonResponse
    {
        $employee = $this->self->of($request->user());
        RequestRowScopes::warm($request, ['approvals.reassign']);

        return $this->paginated(
            RequestResource::collection($page->own($employee, $request->state(), $this->perPage($request))),
            'تم جلب طلباتك.',
        );
    }

    public function types(Request $request, RequestTypes $types): JsonResponse
    {
        return $this->success($types->describeFor($this->self->of($request->user())), 'تم جلب أنواع الطلبات.');
    }

    public function store(SendRequest $request, RequestSending $sending): JsonResponse
    {
        $sent = $sending->send(
            $this->self->of($request->user()),
            $request->user(),
            $request->type(),
            $request->text(),
            $request->changes(),
            $request->uploads(),
        );

        return $this->created(['id' => $sent->id], 'أُرسل طلبك.');
    }
}
