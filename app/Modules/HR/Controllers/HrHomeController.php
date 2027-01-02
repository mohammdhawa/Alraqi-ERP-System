<?php

declare(strict_types=1);

namespace App\Modules\HR\Controllers;

use App\Modules\HR\Services\HrHome;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/** GET /api/hr/home — any one of five permissions opens it, which the `permission:` middleware cannot say. */
class HrHomeController extends Controller
{
    use ApiRespond;

    public function __invoke(Request $request, HrHome $home): JsonResponse
    {
        if (! HrHome::opensFor($request->user())) {
            return $this->forbidden('ليس لديك الصلاحيات الكافية لتنفيذ هذا الإجراء.');
        }

        return $this->success($home->for($request->user()), 'تم جلب لوحة الموارد البشرية.');
    }
}
