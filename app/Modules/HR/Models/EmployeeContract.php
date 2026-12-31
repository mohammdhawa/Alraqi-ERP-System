<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\RenewalAdvice;
use App\Modules\HR\Enums\SeparationStatus;
use App\Shared\Traits\HasAuditLog;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * One contract of an employee's (contracts design §4, §9), as it was signed.
 *
 * `ends_on` is the date in the signed contract. When it really ends also
 * depends on the one after it: `ContractHistory::endOf()` answers that, and
 * nothing stores it. `EmployeeContracts` writes these rows.
 *
 * ⚠️ `hr_note` is HR's, and the opinion (`advice…`) is about the employee:
 * never the employee's to read, one who works in HR included. The audit trail
 * redacts them (`AuditLogService::sanitize()`).
 */
class EmployeeContract extends Model
{
    use HasAuditLog;
    use SoftDeletes;

    protected $fillable = [
        'employee_id', 'kind', 'starts_on', 'ends_on', 'employee_document_id', 'hr_note', 'recorded_by',
        'advice', 'advice_note', 'advised_by', 'advised_at',
        'hr_60_notified_at', 'notified_30_at', 'ended_notified_at',
        'removal_reason',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind'              => ContractKind::class,
            'starts_on'         => 'date',
            'ends_on'           => 'date',
            'advice'            => RenewalAdvice::class,
            'advised_at'        => 'datetime',
            'hr_60_notified_at' => 'datetime',
            'notified_30_at'    => 'datetime',
            'ended_notified_at' => 'datetime',
        ];
    }

    /**
     * The last contract of whoever works here, in force and ending this many
     * days from today or sooner, or ended with none after it. A renewal, or
     * leaving, takes one out; coming back does not bring it in again.
     *
     * @param  Builder<self>  $query
     */
    public function scopeEndingWithin(Builder $query, int $days, string $today): void
    {
        $query->unrenewed()->ofThisPeriod()
            ->whereDate('starts_on', '<=', $today)
            ->whereDate('ends_on', '<=', Carbon::parse($today)->addDays($days)->toDateString())
            ->whereHas('employee', static fn (Builder $employee) => $employee->employed()->notLeaving())
            ->orderBy('ends_on')->orderBy('id');
    }

    /** @param  Builder<self>  $query  neither begun nor recorded in a period of work that is over: `ContractHistory` says why */
    public function scopeOfThisPeriod(Builder $query): void
    {
        $query->whereNotExists(self::pastPeriodOf('employee_contracts'));
    }

    /** The closed records of leaving that ended a contract. */
    private static function pastPeriodOf(string $contracts): Closure
    {
        return static fn (QueryBuilder $past) => $past->selectRaw('1')
            ->from('employee_separations')
            ->whereColumn('employee_separations.employee_id', "{$contracts}.employee_id")
            ->where('employee_separations.status', SeparationStatus::Closed->value)
            ->where(static fn (QueryBuilder $of) => $of
                ->whereColumn('employee_separations.last_day', '>=', "{$contracts}.starts_on")
                ->orWhereColumn('employee_separations.closed_at', '>', "{$contracts}.created_at"));
    }

    /** @param  Builder<self>  $query  the last of its employee's: none that counts starts after it */
    public function scopeUnrenewed(Builder $query): void
    {
        $query->whereNotExists(static fn (QueryBuilder $later) => $later->selectRaw('1')
            ->from('employee_contracts', 'later')
            ->whereColumn('later.employee_id', 'employee_contracts.employee_id')
            ->whereColumn('later.starts_on', '>', 'employee_contracts.starts_on')
            ->whereNull('later.deleted_at')
            ->whereNotExists(self::pastPeriodOf('later')));
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<EmployeeDocument, $this> the signed copy; a paper removed from the record is none */
    public function copy(): BelongsTo
    {
        return $this->belongsTo(EmployeeDocument::class, 'employee_document_id');
    }

    /** @return BelongsTo<Employee, $this> whose opinion stands, though they have left since */
    public function adviser(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'advised_by')->withTrashed();
    }
}
