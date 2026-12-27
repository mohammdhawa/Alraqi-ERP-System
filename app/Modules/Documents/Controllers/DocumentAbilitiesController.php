<?php

declare(strict_types=1);

namespace App\Modules\Documents\Controllers;

use App\Modules\Auth\Models\User;
use App\Modules\Documents\Services\HrSenders;
use App\Modules\Documents\Services\UnitManagers;
use App\Modules\HR\Models\Employee;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;

/**
 * GET /api/me/documents-abilities — what the documents screens may offer the
 * caller, so a client hides what the server would refuse. It decides
 * nothing: every endpoint still checks for itself, with the same services.
 */
class DocumentAbilitiesController extends Controller
{
    use ApiRespond;

    public function __invoke(Request $request, UnitManagers $managers, HrSenders $senders): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $employee = $user->employee_id === null ? null : Employee::query()->find($user->employee_id);

        $unit = $employee === null ? null : $managers->unitOf($employee);
        $register = $unit === null ? null : $managers->registerOf($unit);

        return $this->success([
            'creates_documents'   => $unit !== null,
            // Signing first while sending (owner, 2026-12-03): every creator,
            // المدير العام included.
            'signs_when_sending'  => $unit !== null,
            'unit'                => $unit === null ? null : ['id' => $unit->id, 'name' => $unit->name],
            'register'            => $register === null ? null : ['id' => $register->id, 'name' => $register->name],
            // A register is read by its own إدارة's manager (or `documents.view`).
            'reads_register'      => $unit !== null && $unit->is($register),
            'sends_to_employees'  => $employee !== null && $senders->isSender($employee),
            'sends_announcements' => Gate::forUser($user)->allows('announcements.send'),
            'is_system_admin'     => $user->isSuperAdmin(),
            // Who the evaluation's batches wait for (evaluation design §9.6).
            'is_general_manager'  => $employee !== null && $employee->is($managers->generalManager()),
        ]);
    }
}
