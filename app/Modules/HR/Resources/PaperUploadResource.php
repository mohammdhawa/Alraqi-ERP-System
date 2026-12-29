<?php

declare(strict_types=1);

namespace App\Modules\HR\Resources;

use App\Modules\HR\Models\EmployeePaperUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A paper an employee sent, for them and for HR's review (employee file design
 * §5). The path on disk is never shown.
 *
 * @mixin EmployeePaperUpload
 */
class PaperUploadResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'type'             => ['value' => $this->type->value, 'label' => $this->type->label()],
            'title'            => $this->title,
            'issuer'           => $this->issuer,
            'issued_at'        => $this->issued_at?->toDateString(),
            'expires_at'       => $this->expires_at?->toDateString(),
            'status'           => ['value' => $this->status->value, 'label' => $this->status->label()],
            'rejection_reason' => $this->rejection_reason,
            'original_name'    => $this->original_name,
            'mime_type'        => $this->mime_type,
            'size_bytes'       => $this->size_bytes,
            'has_file'         => $this->file_path !== null,
            'sent_at'          => $this->created_at?->toIso8601String(),
            // For HR: who sent it. Their own list does not say.
            'employee'         => $this->whenLoaded('employee', fn (): array => [
                ...EmployeeStub::from($this->employee),
                'department' => $this->employee->department?->only(['id', 'name']),
            ]),
        ];
    }
}
