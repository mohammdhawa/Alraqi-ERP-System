<?php

declare(strict_types=1);

namespace App\Modules\Requests\Services;

use App\Modules\Approvals\Services\ApprovalService;
use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\Employee;
use App\Modules\Leave\Exceptions\LeaveException;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Exceptions\RequestException;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Requests\Support\DataChange;
use App\Modules\Requests\Support\RequestRoute;
use App\Shared\Services\AttachmentStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Sends one request (administrative requests design §4). The request, its
 * files' rows and the approval's submission commit together; a refusal leaves
 * nothing, the files on the disk included.
 */
class RequestSending
{
    public function __construct(
        private readonly RequestTypes $types,
        private readonly RequestRoute $route,
        private readonly AttachmentStore $attachments,
        private readonly ApprovalService $approvals,
    ) {}

    public const NOTHING_CHANGED = 'لم تغيّر شيئاً.';

    /**
     * @param  array<string, mixed>  $changes  the data form's
     * @param  list<UploadedFile>  $files
     */
    public function send(Employee $employee, User $by, AdministrativeRequestType $type, ?string $text, array $changes, array $files): AdministrativeRequest
    {
        $stored = [];

        try {
            return DB::transaction(function () use ($employee, $by, $type, $text, $changes, $files, &$stored): AdministrativeRequest {
                $employee = Employee::query()->lockForUpdate()->findOrFail($employee->getKey());
                if (! $employee->isOnDuty()) {
                    throw RequestException::refused(LeaveException::NOT_ON_DUTY);
                }
                // HR may have changed it since the form was opened, or since this was checked.
                $type = $this->types->offered($type->id, $employee) ?? throw ValidationException::withMessages(['type_id' => RequestTypes::NOT_OFFERED]);

                if ($type->key?->oneAtATime() === true && $type->requests()->whereBelongsTo($employee)->inState(RequestStatus::Pending)->exists()) {
                    throw RequestException::conflict('لديك طلب من هذا النوع بانتظار القرار.');
                }

                $request = AdministrativeRequest::create([
                    'employee_id' => $employee->getKey(),
                    'type_id'     => $type->getKey(),
                    'type_name'   => $type->name,
                    'details'     => $type->key === RequestKind::DataChange ? ['changes' => $this->changes($employee, $changes)] : null,
                    'text'        => $text,
                    'status'      => RequestStatus::Pending,
                ]);
                foreach ($files as $file) {
                    $stored[] = $this->attachments->store($file, $request, $by)->path;
                }
                $this->approvals->submit($request, $this->route->for($type, $employee));

                return $request;
            });
        } catch (Throwable $failure) {
            $this->attachments->deleteFiles($stored);

            throw $failure;
        }
    }

    /**
     * @param  array<string, mixed>  $sent
     * @return array<string, array{from: int|string|null, to: int|string|null}>
     */
    private function changes(Employee $employee, array $sent): array
    {
        $changes = DataChange::of($employee, $sent);
        $refusal = $changes === [] ? self::NOTHING_CHANGED : DataChange::refusal($employee, $changes);

        return $refusal === null ? $changes : throw ValidationException::withMessages(['changes' => $refusal]);
    }
}
