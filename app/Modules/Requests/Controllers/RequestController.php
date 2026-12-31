<?php

declare(strict_types=1);

namespace App\Modules\Requests\Controllers;

use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Requests\RequestsIndexRequest;
use App\Modules\Requests\Resources\RequestResource;
use App\Modules\Requests\Services\RequestPage;
use App\Shared\Models\Attachment;
use App\Shared\Services\AttachmentStore;
use App\Shared\Support\RequestRowScopes;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Administrative requests, for whoever reads them (their design §9, §11).
 *
 * ENDPOINTS (module prefix /api/requests):
 *   GET /                                           hr.requests.view; `counts` obeys every filter but `state`
 *   GET /{administrativeRequest}                    its parties too
 *   GET /{administrativeRequest}/attachments/{id}   the same
 *
 * Approving, refusing, withdrawing and reassigning are the approvals' own.
 */
class RequestController extends Controller
{
    use ApiRespond;

    public function index(RequestsIndexRequest $request, RequestPage $page): JsonResponse
    {
        $rows = $page->rows($request->user(), $request->state() ?? RequestPage::STATES['pending'], $request->validated(), $this->perPage($request));

        return $this->paginated(
            data: JsonResource::collection($rows->through(RequestResource::row(...))),
            message: 'تم جلب الطلبات.',
            extra: ['counts' => $page->counts($request->user(), $request->validated()), 'types' => $page->types()],
        );
    }

    public function show(Request $request, AdministrativeRequest $administrativeRequest): JsonResponse
    {
        RequestRowScopes::warm($request, ['approvals.reassign']);

        return $this->success(new RequestResource($administrativeRequest->load(RequestPage::whole())), 'تم جلب الطلب.');
    }

    public function attachment(AdministrativeRequest $administrativeRequest, Attachment $attachment, AttachmentStore $store): StreamedResponse
    {
        return $store->stream($attachment);
    }
}
