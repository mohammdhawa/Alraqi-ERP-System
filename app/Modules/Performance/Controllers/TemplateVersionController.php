<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Performance\Requests\TemplateVersionRequest;
use App\Modules\Performance\Resources\TemplateResource;
use App\Modules\Performance\Services\PerformanceVersions;
use App\Modules\Performance\Support\Weights;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** A template's weights by quarter (evaluation design §6.1; plan F3, F4). Each answers with the whole template. */
class TemplateVersionController extends Controller
{
    use ApiRespond;
    use ShowsVersions;

    public function __construct(private readonly PerformanceVersions $versions) {}

    public function store(TemplateVersionRequest $request, PerformanceTemplate $template): JsonResponse
    {
        $from = $request->quarter()->startsOn();

        DB::transaction(function () use ($request, $template, $from): void {
            $this->versions->assertOpen($from);
            $template->versions()->create(Weights::columns($request->validated('weights')) + [
                'effective_from' => $from, 'created_by' => $request->user()?->id,
            ]);
        });

        return $this->created(new TemplateResource($template, $this->standing()), 'تمت إضافة النسخة.');
    }

    public function update(TemplateVersionRequest $request, PerformanceTemplate $template, PerformanceTemplateVersion $version): JsonResponse
    {
        DB::transaction(function () use ($request, $version): void {
            $this->versions->assertOpen($version->effective_from->toDateString());
            $version->update(Weights::columns($request->validated('weights')));
        });

        return $this->success(new TemplateResource($template, $this->standing()), 'تم تعديل النسخة.');
    }

    public function destroy(PerformanceTemplate $template, PerformanceTemplateVersion $version): JsonResponse
    {
        if ($version->isFirst()) {
            throw new PerformanceException('لا تُحذف النسخة الأولى.');
        }

        DB::transaction(function () use ($version): void {
            $this->versions->assertOpen($version->effective_from->toDateString());
            $version->delete();
        });

        return $this->success(new TemplateResource($template, $this->standing()), 'تم حذف النسخة.');
    }
}
