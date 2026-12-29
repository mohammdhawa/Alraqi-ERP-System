<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Performance\Exceptions\PerformanceException;
use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Requests\RuleVersionRequest;
use App\Modules\Performance\Resources\RuleVersionResource;
use App\Modules\Performance\Services\PerformanceVersions;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The company's rules by quarter (evaluation design §6.2; plan F3, F4). */
class RuleController extends Controller
{
    use ApiRespond;
    use ShowsVersions;

    public function __construct(private readonly PerformanceVersions $versions) {}

    /** A bare list, newest quarter first. */
    public function index(Request $request): JsonResponse
    {
        [$all, $standing] = [$this->all(), $this->standing()];

        return $this->success($all->map(static fn (PerformanceRuleVersion $version): array => (new RuleVersionResource($version, $all, $standing))->resolve($request))->all());
    }

    public function store(RuleVersionRequest $request): JsonResponse
    {
        $from = $request->quarter()->startsOn();

        $version = DB::transaction(function () use ($request, $from): PerformanceRuleVersion {
            $this->versions->assertOpen($from);

            return PerformanceRuleVersion::create([
                'effective_from' => $from, 'rules' => $request->performanceRules()->toArray(), 'created_by' => $request->user()?->id,
            ]);
        });

        return $this->created(new RuleVersionResource($version, $this->all(), $this->standing()), 'تمت إضافة النسخة.');
    }

    public function update(RuleVersionRequest $request, PerformanceRuleVersion $version): JsonResponse
    {
        DB::transaction(function () use ($request, $version): void {
            $this->versions->assertOpen($version->effective_from->toDateString());
            $version->update(['rules' => $request->performanceRules()->toArray()]);
        });

        return $this->success(new RuleVersionResource($version, $this->all(), $this->standing()), 'تم تعديل النسخة.');
    }

    public function destroy(PerformanceRuleVersion $version): JsonResponse
    {
        if ($version->isFirst()) {
            throw new PerformanceException('لا تُحذف النسخة الأولى.');
        }

        DB::transaction(function () use ($version): void {
            $this->versions->assertOpen($version->effective_from->toDateString());
            $version->delete();
        });

        return $this->success(message: 'تم حذف النسخة.');
    }

    /** @return Collection<int, PerformanceRuleVersion> */
    private function all(): Collection
    {
        return PerformanceRuleVersion::query()->orderByDesc('effective_from')->get();
    }
}
