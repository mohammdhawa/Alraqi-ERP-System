<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\PaperUploadStatus;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A paper an employee sent from the app (employee file design §5). The row
 * keeps what they entered, whatever HR corrected while accepting it, and
 * outlives its file: `file_path` is null once that is deleted.
 *
 * `PaperReach` applies here as on the record: a passport waiting is a passport.
 */
class EmployeePaperUpload extends Model
{
    use HasAuditLog;

    protected $fillable = [
        'employee_id', 'type', 'title', 'issuer', 'issued_at', 'expires_at',
        'file_path', 'original_name', 'mime_type', 'size_bytes', 'uploaded_by',
        'status', 'decided_by', 'decided_at', 'rejection_reason', 'employee_document_id',
    ];

    protected $attributes = ['status' => PaperUploadStatus::Waiting->value];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type'       => EmployeeDocumentType::class,
            'status'     => PaperUploadStatus::class,
            'issued_at'  => 'date',
            'expires_at' => 'date',
            'decided_at' => 'datetime',
            'size_bytes' => 'integer',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @param  Builder<self>  $query */
    public function scopeWaiting(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), PaperUploadStatus::Waiting);
    }
}
