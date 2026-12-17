<?php

declare(strict_types=1);

namespace App\Modules\Performance\Resources;

use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Performance\Models\PerformanceNote;
use App\Shared\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PerformanceNote */
class NoteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'employee'    => EmployeeStub::from($this->employee),
            'author'      => EmployeeStub::from($this->author),
            'body'        => $this->body,
            'noted_on'    => $this->noted_on->toDateString(),
            'created_at'  => $this->created_at?->toIso8601String(),
            // Each is at /api/performance/notes/{note}/attachments/{id}.
            'attachments' => $this->attachments->map(static fn (Attachment $file): array => [
                'id' => $file->id, 'name' => $file->original_name, 'mime_type' => $file->mime_type, 'size' => $file->size,
            ])->all(),
        ];
    }
}
