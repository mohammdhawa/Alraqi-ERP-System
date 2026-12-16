<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\HR\Models\WarningType;
use App\Modules\HR\Requests\WarningTypeRequest;
use App\Modules\HR\Resources\WarningTypeResource;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * HR's list of warning types (evaluation design §11.7). Anyone signed in reads
 * it, as the leave types; `hr.warning_types.manage` writes.
 */
class WarningTypeController extends Controller
{
    use ApiRespond;

    /** A bare list in the order the types were added; `?active=1` is the form's. */
    public function index(Request $request): JsonResponse
    {
        $types = WarningType::query()
            ->when($request->boolean('active'), fn ($query) => $query->where('is_active', true))
            ->orderBy('id')->get();

        return $this->success(WarningTypeResource::collection($types)->resolve($request));
    }

    public function store(WarningTypeRequest $request): JsonResponse
    {
        return $this->created(new WarningTypeResource(WarningType::create($request->validated())), 'تم إنشاء نوع الإنذار.');
    }

    public function update(WarningTypeRequest $request, WarningType $warningType): JsonResponse
    {
        $warningType->update($request->validated());

        return $this->success(new WarningTypeResource($warningType), 'تم تعديل نوع الإنذار.');
    }

    /** A type a warning was issued under is retired instead (plan F2). */
    public function destroy(WarningType $warningType): JsonResponse
    {
        if ($warningType->warnings()->withTrashed()->exists()) {
            $warningType->update(['is_active' => false]);

            return $this->success(new WarningTypeResource($warningType), 'نوع الإنذار مستخدم، فتم إيقافه بدلاً من حذفه.');
        }

        $warningType->delete();

        return $this->success(message: 'تم حذف نوع الإنذار.');
    }
}
