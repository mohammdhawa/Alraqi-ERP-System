<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Documents\Models\Document;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * EmployeeDocument Model — وثائق الموظف
 *
 * A file held on a person: the four images the new-hire intake form collects,
 * plus whatever else HR files against them.
 *
 * It holds only papers HR added or accepted (`EmployeePapers`): one an employee
 * sent waits in `employee_paper_uploads` until then (employee file design §3).
 * A replaced paper stays, `replaced_by_id` naming the newer one.
 *
 * The rows also come from the Batch 3/4 importer (the intake form's images), from
 * `/api/me/photo` (`App\Modules\Me\Services\ProfilePhotos`, the personal photo
 * only), and from the Documents module, which files a document sent to the
 * employee once they sign or refuse it (`RecordFiling`, `document_id`). The
 * record reads them through the filed list and its file
 * (`GET /api/hr/employees/{employee}/filed-documents`, `FiledDocumentController`).
 *
 * ⚠️ TWO GATES. The pay papers read only through hr.employees.viewSalary, and
 * the identity papers through hr.employees.viewIdentity, exactly as the columns
 * they show do (C11) — `EmployeeDocumentType` names them, `PaperReach` decides
 * for a caller, one paper or a query. Any new way of reading these rows goes
 * through it, or it walks around both.
 */
class EmployeeDocument extends Model
{
    use HasAuditLog;
    use SoftDeletes;

    /** How long before its last day a paper is «expiring» (employee file design §7). */
    public const EXPIRING_DAYS = 30;

    protected $fillable = [
        'employee_id',
        'type',
        'title',
        'issuer',
        'file_path',
        'original_name',
        'mime_type',
        'size_bytes',
        'uploaded_by',
        'issued_at',
        'expires_at',
        'document_id',
        'replaced_by_id',
        'removal_reason',
        'expiry_soon_notified_at',
        'expiry_notified_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type'       => EmployeeDocumentType::class,
            'issued_at'  => 'date',
            'expires_at' => 'date',
            'size_bytes' => 'integer',
            'expiry_soon_notified_at' => 'datetime',
            'expiry_notified_at'      => 'datetime',
        ];
    }

    /**
     * The person this document belongs to.
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** The sent document this row files, if any; a deleted one still shows. */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class)->withTrashed();
    }

    /**
     * The account that filed it. Null for rows created by the importer, which
     * has no authenticated user — an honest null rather than crediting the
     * person who happened to run the script.
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return HasMany<self, $this> the previous copies this paper replaced */
    public function replaces(): HasMany
    {
        return $this->hasMany(self::class, 'replaced_by_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('replaced_by_id'));
    }

    /**
     * Of the types with a last day of their own: a date left on another means nothing.
     *
     * @param  Builder<self>  $query
     */
    public function scopeExpiring(Builder $query): void
    {
        $query->whereNotIn($query->qualifyColumn('type'), array_filter(
            EmployeeDocumentType::cases(),
            static fn (EmployeeDocumentType $type): bool => ! $type->hasExpiry(),
        ));
    }

    /**
     * `expired` from the day after its expiry date, through which it is valid;
     * `expiring` for the 30 days up to and including that date; else null. A
     * previous copy is neither, nor a type with no last day of its own.
     */
    public function expiryOn(string $today): ?string
    {
        if ($this->expires_at === null || $this->replaced_by_id !== null || ! $this->type->hasExpiry()) {
            return null;
        }

        return match (true) {
            $this->expires_at->toDateString() < $today                                                              => 'expired',
            $this->expires_at->toDateString() <= Carbon::parse($today)->addDays(self::EXPIRING_DAYS)->toDateString() => 'expiring',
            default                                                                                                 => null,
        };
    }

    /** Whether HR edits, replaces or removes it: not what Documents filed, nor the personal photo. */
    public function isManageable(): bool
    {
        return $this->document_id === null && $this->type !== EmployeeDocumentType::PersonalPhoto;
    }
}
