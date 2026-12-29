<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Performance\Requests\TemplateRequest;
use App\Modules\Performance\Resources\TemplateResource;
use App\Modules\Performance\Support\Weights;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** Evaluation templates (evaluation design §6.1), under `performance.templates.manage`. */
class TemplateController extends Controller
{
    use ApiRespond;
    use ShowsVersions;

    /** A bare list, the default first: a company has a handful. */
    public function index(Request $request): JsonResponse
    {
        $standing = $this->standing();
        $templates = PerformanceTemplate::query()->with(['jobTitles', 'versions'])->orderByDesc('is_default')->orderBy('id')->get();

        return $this->success($templates->map(static fn (PerformanceTemplate $template): array => (new TemplateResource($template, $standing))->resolve($request))->all());
    }

    /**
     * With its first weights, in force from the start. Allowed whatever has
     * started: an evaluation keeps the version it was created with.
     */
    public function store(TemplateRequest $request): JsonResponse
    {
        $template = DB::transaction(function () use ($request): PerformanceTemplate {
            $template = PerformanceTemplate::create(['name' => $request->validated('name')]);
            $template->jobTitles()->sync($request->validated('job_title_ids', []));
            $template->versions()->create(Weights::columns($request->validated('weights')) + [
                'effective_from' => PerformanceTemplateVersion::FIRST_DAY,
                'created_by'     => $request->user()?->id,
            ]);

            return $template;
        });

        return $this->created(new TemplateResource($template, $this->standing()), 'تم إنشاء القالب.');
    }

    public function update(TemplateRequest $request, PerformanceTemplate $template): JsonResponse
    {
        DB::transaction(function () use ($request, $template): void {
            $template->update($request->safe()->only('name'));
            if ($request->has('job_title_ids')) {
                $template->jobTitles()->sync($request->validated('job_title_ids'));
            }
        });

        return $this->success(new TemplateResource($template, $this->standing()), 'تم تعديل القالب.');
    }

    /** Its job titles take the default from then on (plan F5). */
    public function destroy(PerformanceTemplate $template): JsonResponse
    {
        if ($template->is_default) {
            throw new PerformanceException('لا يُحذف القالب العام.');
        }

        if (PerformanceEvaluation::query()->whereIn('template_version_id', $template->versions()->select('id'))->exists()) {
            throw new PerformanceException('استُعمل هذا القالب في تقييمات، فلا يُحذف.');
        }

        $template->delete();

        return $this->success(message: 'تم حذف القالب.');
    }
}
