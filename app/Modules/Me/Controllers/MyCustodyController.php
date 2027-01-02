<?php

declare(strict_types=1);

namespace App\Modules\Me\Controllers;

use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Requests\ReasonRequest;
use App\Modules\Custody\Requests\SignCustodyRequest;
use App\Modules\Custody\Resources\MyCustodyResource;
use App\Modules\Custody\Services\CustodyAnswers;
use App\Modules\Me\Services\SelfEmployee;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * What the caller was handed (custody design §5.2, §12).
 *
 * ENDPOINTS (module prefix /api/me/custody):
 *   GET  /
 *   POST /sign                  several at once, all or none
 *   POST /{handover}/object
 */
class MyCustodyController extends Controller
{
    use ApiRespond;

    public function __construct(
        private readonly SelfEmployee $self,
        private readonly CustodyAnswers $answers,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->success($this->lists($request), 'تم جلب عهدتك.');
    }

    public function sign(SignCustodyRequest $request): JsonResponse
    {
        $this->answers->sign($this->self->of($request->user()), $request->user(), $request->versions(), $request->confirmation(), $request->password());

        return $this->success($this->lists($request), 'وقّعت الاستلام.');
    }

    public function object(ReasonRequest $request, CustodyHandover $handover): JsonResponse
    {
        $this->answers->object($this->self->of($request->user()), $handover, $request->reason());

        return $this->success($this->lists($request), 'أُرسل اعتراضك.');
    }

    /** @return array<string, mixed> */
    private function lists(Request $request): array
    {
        $mine = CustodyHandover::query()
            ->where('employee_id', $this->self->of($request->user())->getKey())
            ->where('status', '!=', HandoverStatus::Cancelled)
            ->with(MyCustodyResource::LOADS)->orderBy('id')->get();

        return MyCustodyResource::lists($mine);
    }
}
