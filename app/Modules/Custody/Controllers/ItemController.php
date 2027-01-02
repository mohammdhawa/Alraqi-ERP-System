<?php

declare(strict_types=1);

namespace App\Modules\Custody\Controllers;

use App\Modules\Custody\Models\CustodyItem;
use App\Modules\Custody\Requests\ReasonRequest;
use App\Modules\Custody\Requests\SaveItemRequest;
use App\Modules\Custody\Resources\ItemResource;
use App\Modules\Custody\Services\CustodyItems;
use App\Modules\Custody\Services\CustodyRecords;
use App\Modules\Custody\Support\CustodyReach;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * The cards (custody design §4, §13), with custody.manage; reading one is for
 * custody.view too.
 *
 * ENDPOINTS (module prefix /api/custody/items):
 *   POST   /
 *   GET    /{item}            its page: the card, and everyone who had it
 *   PATCH  /{item}
 *   DELETE /{item}            only one never handed over
 *   POST   /{item}/retire
 *   POST   /{item}/restore    back in use, or found
 */
class ItemController extends Controller
{
    use ApiRespond;

    public function __construct(private readonly CustodyItems $items) {}

    public function store(SaveItemRequest $request): JsonResponse
    {
        return $this->created(ItemResource::card($this->items->add($request->validated(), $request->user())), 'أُضيف الغرض.');
    }

    public function show(Request $request, CustodyItem $item, CustodyRecords $records): JsonResponse
    {
        CustodyReach::ensureReads($request->user());

        return $this->success($records->item($item, $request->user()), 'تم جلب الغرض.');
    }

    public function update(SaveItemRequest $request, CustodyItem $item): JsonResponse
    {
        $this->items->edit($item, $request->validated(), $request->user());

        return $this->success(ItemResource::card($item->refresh()), 'حُفظت البطاقة.');
    }

    public function destroy(CustodyItem $item): JsonResponse
    {
        $this->items->delete($item);

        return $this->success(message: 'حُذفت البطاقة.');
    }

    public function retire(ReasonRequest $request, CustodyItem $item): JsonResponse
    {
        $this->items->retire($item, $request->reason(), $request->user());

        return $this->success(ItemResource::card($item->refresh()), 'أُخرج الغرض من الاستعمال.');
    }

    public function restore(Request $request, CustodyItem $item): JsonResponse
    {
        $this->items->restore($item, $request->user());

        return $this->success(ItemResource::card($item->refresh()), 'عاد الغرض متاحاً.');
    }
}
