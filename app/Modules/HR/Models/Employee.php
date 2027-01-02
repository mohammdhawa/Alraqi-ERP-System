<?php

declare(strict_types=1);

namespace App\Modules\HR\Models;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Exceptions\CustodyException;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Departments\Models\Department;
use App\Modules\HR\Enums\ActivityType;
use App\Modules\HR\Enums\AssignmentReason;
use App\Modules\HR\Enums\EducationLevel;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Enums\EngineeringRank;
use App\Modules\HR\Enums\Gender;
use App\Modules\HR\Enums\Governorate;
use App\Modules\HR\Enums\MaritalStatus;
use App\Modules\HR\Enums\SalaryMode;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Exceptions\AssignmentConflictException;
use App\Modules\HR\Exceptions\EmployeeClassificationException;
use App\Modules\HR\Exceptions\EmployeeNumberException;
use App\Modules\HR\Exceptions\SeparationException;
use App\Modules\HR\Policies\EmployeePolicy;
use App\Modules\HR\Support\EmployeeClassificationGuard;
use App\Modules\HR\Support\HireDateGuard;
use App\Shared\Support\SearchTerm;
use App\Shared\Traits\HasAuditLog;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Employee Model
 *
 * Every person who works at the company, whether or not they ever log in.
 * `users` holds only those with system access, and `User belongsTo Employee`
 * through a nullable-unique `users.employee_id`: every user is an employee, not
 * every employee is a user.
 *
 * ───────────────────────────────────────────────────────────────────────────
 * WHAT THIS ROW HOLDS, AND WHAT IT DELIBERATELY DOES NOT
 * ───────────────────────────────────────────────────────────────────────────
 * It holds the person (identity, contact, family, education), their current
 * posting as a denormalised pointer, and the CRITERIA their pay is computed
 * from. It does not hold their pay.
 *
 * There is no `salary` column. For the large majority — `salary_mode = scale` —
 * the number is not a stored fact but the output of the criteria calculation,
 * and caching a derived value with no invalidation strategy means one change to
 * the company scale factor silently makes every row wrong (P1/C25). Only the
 * إتفاق track has a real negotiated amount, in `agreed_salary`, and
 * EmployeeClassificationGuard refuses to let the two tracks blur.
 *
 * There is no `seniority_years` either: it is `hire_date` and the payroll
 * period. Storing it needs a nightly job to keep hundreds of rows honest, and
 * the day that job fails every payslip is wrong.
 *
 * ⚠️ `organizational_grade` (السوية التنظيمية) IS NOT `departments.level`.
 * Both are integers 1–5; they are different facts. A section head (السوية 3)
 * can sit in a division (level 2) row. Conflating them corrupts every payslip,
 * and nothing complains.
 *
 * ───────────────────────────────────────────────────────────────────────────
 * INVARIANTS — enforced here, where every writer crosses (P2, C4)
 * ───────────────────────────────────────────────────────────────────────────
 * `saving`  runs EmployeeClassificationGuard: axis exclusivity, the pay-track
 *           pairing, grade ranges, the Sham Cash shape, family coherence, date
 *           order. EmployeeRequest runs the SAME guard for a friendly 422; this
 *           hook is what binds the Batch 4 importer, the seeders and tinker.
 *
 * `creating` assigns `employee_number` when the writer omits one.
 *
 * `saved`   keeps the posting history in step with the pointer columns — see
 *           `recordPostingChange()` and the EmployeeAssignment docblock, which
 *           together describe the two-way synchronisation and how its recursion
 *           is broken.
 *
 * WHY SoftDeletes: a person is FK'd to by `users.employee_id`,
 * `departments.manager_id`, their own postings, warnings and documents, and
 * every future module. Their identity must stay resolvable after they leave.
 *
 * ROW-LEVEL AUTHORIZATION (GAP-3) is `EmployeePolicy`, registered by the
 * attribute below so the module needs no provider edit.
 */
#[UsePolicy(EmployeePolicy::class)]
class Employee extends Model
{
    use HasAuditLog;

    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    use SoftDeletes;

    /**
     * The employee number is the person's Kobo id — HR's KoboToolbox `_id`,
     * the `ID_Sarah` of the workbook — and the identity they sign in with
     * (KOBO_EMPLOYEE_NUMBER_DESIGN.md, K1–K3). Digits only, no leading zero —
     * 0582974643 and the import's 582974643 would be two people — at most 20;
     * nothing generates it any more. The one pattern: the API's create rule
     * and the importer's reading of ID_Sarah use it too.
     */
    public const NUMBER_PATTERN = '/^[1-9]\d{0,19}$/';

    /** Set by renumberTo() alone: the one way past the never-changed guard. */
    private bool $renumbering = false;

    /**
     * The manager `ManagementChain::attachTo()` resolved from the tree.
     *
     * A PLAIN PROPERTY, NOT A RELATION. It used to be set with setRelation(),
     * but there is no relation method behind it, and `refresh()` reloads every
     * key in `$relations` by name — so refreshing an employee that had been
     * through the walk threw RelationNotFoundException. Kept out of the
     * attribute bag too, so it can never be saved.
     */
    private ?Employee $managerFromTree = null;

    /**
     * Defaults that mirror the column defaults in the migration.
     *
     * These are NOT decoration and NOT a second copy of the schema's defaults
     * in any harmful sense — they exist because a database default is applied
     * by the INSERT, which is far too late for the `saving` hook. Without them,
     * `Employee::create(['agreed_salary' => 500])` reaches
     * EmployeeClassificationGuard with no `salary_mode` at all, the pay-track
     * rule finds nothing to check, and the row lands as نظام رواتب carrying a
     * stored salary — exactly the state that rule exists to forbid.
     *
     * Stated once here so the guard always sees the row as it will actually be.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status'            => 1,   // نشط
        'salary_mode'       => 1,   // نظام رواتب
        'nationality'       => 'سوري',
        'wives_count'       => 0,
        'sons_count'        => 0,
        'daughters_count'   => 0,
        'has_hazard_pay'    => false,
        'has_scarcity_pay'  => false,
        'has_dual_role_pay' => false,
    ];

    /**
     * Point Eloquent at the factory explicitly.
     *
     * Required because this model lives in a module rather than under
     * App\Models, so Laravel's convention-based discovery would look for
     * Database\Factories\Modules\HR\Models\EmployeeFactory and find nothing.
     * The same reason User declares one.
     */
    protected static function newFactory(): Factory
    {
        return EmployeeFactory::new();
    }

    protected $fillable = [
        // Identity
        'employee_number',
        'first_name',
        'middle_name',
        'last_name',
        'mother_name',
        'nickname',
        'national_id',
        'gender',
        'birth_date',
        'birth_place',
        'origin_governorate',
        'residence_governorate',
        'nationality',
        'second_nationality',
        'marital_status',
        'wives_count',
        'sons_count',
        'daughters_count',
        // Contact
        'phone',
        'phone_secondary',
        'email',
        'address',
        // Military service
        'did_military_service',
        'military_discharge_date',
        // Education
        'education_level',
        'qualification',
        'specialization',
        'is_graduated',
        'graduation_date',
        // Classification — pay-determining
        'activity_type',
        'organizational_grade',
        'experience_level',
        'engineering_rank',
        'industrial_experience_years',
        'has_hazard_pay',
        'has_scarcity_pay',
        'has_dual_role_pay',
        'distinction_grade',
        // Employment
        'department_id',
        'job_title_id',
        'employment_type',
        'workplace',
        'hire_date',
        'termination_date',
        'status',
        // Pay reference
        'sham_cash_account',
        'payroll_location',
        'salary_mode',
        'agreed_salary',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date'                  => 'date',
            'military_discharge_date'     => 'date',
            'graduation_date'             => 'date',
            'hire_date'                   => 'date',
            'termination_date'            => 'date',
            'gender'                      => Gender::class,
            'marital_status'              => MaritalStatus::class,
            'origin_governorate'          => Governorate::class,
            'residence_governorate'       => Governorate::class,
            'education_level'             => EducationLevel::class,
            'activity_type'               => ActivityType::class,
            'engineering_rank'            => EngineeringRank::class,
            'employment_type'             => EmploymentType::class,
            'status'                      => EmployeeStatus::class,
            'salary_mode'                 => SalaryMode::class,
            'is_graduated'                => 'boolean',
            'did_military_service'        => 'boolean',
            'has_hazard_pay'              => 'boolean',
            'has_scarcity_pay'            => 'boolean',
            'has_dual_role_pay'           => 'boolean',
            'wives_count'                 => 'integer',
            'sons_count'                  => 'integer',
            'daughters_count'             => 'integer',
            'organizational_grade'        => 'integer',
            'experience_level'            => 'integer',
            'industrial_experience_years' => 'integer',
            'distinction_grade'           => 'integer',
            'agreed_salary'               => 'decimal:2',
        ];
    }

    /**
     * True only inside correct(): tells recordPostingChange() that a change to
     * the unit, title or grade is a correction, not a move.
     */
    private bool $correcting = false;

    /**
     * Save $attributes as a CORRECTION of the record, not as an event in the
     * person's working life.
     *
     * An ordinary update of the unit, title or grade closes the open posting
     * and opens a نقل داخلي dated today — right for a real move. When the
     * source was simply wrong (the importer re-running against HR's
     * corrections), that would invent a transfer on the day of the re-run. Here
     * the open posting is amended in place instead, keeping its date and
     * reason. Everything else is an ordinary save: the guards run, and
     * HasAuditLog records the change.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function correct(array $attributes): void
    {
        $this->correcting = true;

        try {
            $this->fill($attributes)->save();
        } finally {
            $this->correcting = false;
        }
    }

    /**
     * Give an existing employee a new number — for `hr:renumber-from-kobo`
     * alone, which moves development rows from `EMP-…` onto their Kobo id
     * (spec §5). Everything else is refused by the `updating` guard (K2).
     */
    /** What a deleted employee's number carries, so it is free for someone else. */
    private const RELEASED = '-deleted-';

    /** Write the number past the K2 guard, on the hooks' and renumberTo's behalf only. */
    private function writeNumber(string $number): void
    {
        $this->renumbering = true;

        try {
            $this->forceFill(['employee_number' => $number])->saveQuietly();
        } finally {
            $this->renumbering = false;
        }
    }

    public function renumberTo(string $number): void
    {
        self::assertDigits($number);
        $this->renumbering = true;

        try {
            $this->forceFill(['employee_number' => $number])->save();
        } finally {
            $this->renumbering = false;
        }
    }

    private static function assertDigits(?string $number): void
    {
        if (blank($number)) {
            throw EmployeeNumberException::required();
        }
        if (preg_match(self::NUMBER_PATTERN, (string) $number) !== 1) {
            throw EmployeeNumberException::notDigits();
        }
    }

    protected static function booted(): void
    {
        // Spec §3, beneath every writer: a number is required and digits at
        // creation, and never changes after. Digits are judged at creation
        // (and in renumberTo) only, never on every save: development rows
        // numbered EMP-… before this change must stay editable.
        static::creating(function (self $employee): void {
            self::assertDigits($employee->employee_number);
        });

        static::updating(function (self $employee): void {
            if ($employee->isDirty('employee_number') && ! $employee->renumbering) {
                throw EmployeeNumberException::immutable();
            }
        });

        // Someone whose leaving is under way is not deleted from under it
        // (end-of-service design §4.2).
        static::deleting(function (self $employee): void {
            if ($employee->separations()->open()->exists()) {
                throw SeparationException::conflict('أُلغِ إنهاء خدمته أولاً، ثم احذف السجل.');
            }
            // Nor someone with an item of the company's in their hands (custody design §8).
            if (CustodyHandover::query()->open()->where('employee_id', $employee->getKey())->exists()) {
                throw CustodyException::conflict('لديه عهدة لم تُعَد. سجّل إعادتها أولاً، ثم احذف السجل.');
            }
        });

        // A deleted employee frees their number (I1, 2026-10-24): K2's answer
        // to a wrong number is "delete and add again", and the deleted record
        // must not keep the number from its owner — nor be what the import
        // finds when that owner's row arrives. The number stays readable
        // («582974643-deleted-12»), and a restore takes it back if it is free.
        static::softDeleted(function (self $employee): void {
            $employee->writeNumber($employee->employee_number.self::RELEASED.$employee->getKey());
        });

        static::restoring(function (self $employee): void {
            $pattern = '/^(.+)'.preg_quote(self::RELEASED, '/').'\d+$/';
            if (preg_match($pattern, (string) $employee->employee_number, $m) !== 1) {
                return;   // deleted before deleting freed the number
            }
            if (static::withTrashed()->where('employee_number', $m[1])->exists()) {
                throw EmployeeNumberException::takenOnRestore($m[1]);
            }
            $employee->writeNumber($m[1]);
        });

        static::saving(function (self $employee): void {
            // Raw attributes, so the guard judges what this row would STORE.
            $violations = (new EmployeeClassificationGuard)->violations($employee->getAttributes());

            if ($violations !== []) {
                throw new EmployeeClassificationException($violations[0]->message);
            }

            // GAP-19: judged BEFORE the write, so a refused correction leaves
            // the row and its history exactly as they were.
            if ($employee->isDirty('hire_date')) {
                $violation = (new HireDateGuard)->hireDateViolation($employee, $employee->hire_date);

                if ($violation !== null) {
                    throw new AssignmentConflictException($violation->message);
                }
            }
        });

        // ⚙️ `created` and `updated`, NOT `saved` + `wasRecentlyCreated` (fixed
        // 2026-09-28, found with GAP-19). Laravel leaves `wasRecentlyCreated`
        // true for the instance's whole life, so any later save of a model
        // created in the same process — a phone edit, say — was read as the
        // insert, and wrote a spurious نقل داخلي posting dated today. The two
        // events fire only on a real insert and a real update.
        static::created(function (self $employee): void {
            $employee->recordPostingChange(created: true);
        });

        static::updated(function (self $employee): void {
            // Hire date first: a correction and a transfer in one save must
            // see the opening posting already on its corrected date.
            $employee->followHireDate();
            $employee->followHireDateOfWhoLeft();
            $employee->recordPostingChange(created: false);

            // Termination disables the account (EMPLOYEE_APP_REQUIREMENTS.md
            // §7.1 C), on every path — the importer included. On the change to
            // terminated only: a later edit of a terminated row must not
            // overrule an administrator who re-enabled the account, and a
            // rehire does not re-enable it either. That is a person's decision.
            if ($employee->wasChanged('status') && $employee->status === EmployeeStatus::Terminated) {
                $employee->user?->disable();
            }

            // Suspension ends the sessions already open, and AuthService
            // refuses the next sign-in while it lasts (owner, 2026-10-20,
            // parity audit C-3). The account itself stays enabled: a
            // suspension is temporary, and back on duty the same account works.
            if ($employee->wasChanged('status') && $employee->status === EmployeeStatus::Suspended) {
                $employee->user?->endAllSessions();
            }
        });
    }

    /**
     * On duty: neither suspended nor terminated. An employee who is not takes
     * no action and has none taken on them — records stay readable, nothing
     * new is written (owner, 2026-10-20, parity audit C-3).
     */
    public function isOnDuty(): bool
    {
        return $this->status === EmployeeStatus::Active;
    }

    /**
     * Carry a `hire_date` correction onto the opening تعيين posting (GAP-19).
     *
     * That posting is dated FROM the hire — recordPostingChange() writes it
     * so — and until 2026-09-28 only its creation read `hire_date`: a later
     * correction left the history saying the person was posted before they
     * were hired, or was employed on days they held no unit. HireDateGuard,
     * in the saving hook, has already refused any correction the posting
     * cannot follow.
     *
     * Through the model, not DB::table(): the moved date is an event worth an
     * audit row ("the history was corrected to match"), and the posting's own
     * guards run on it. Called from `updated` only: a new employee's opening
     * posting is written from the hire date already.
     */
    private function followHireDate(): void
    {
        if (! $this->wasChanged('hire_date') || $this->hire_date === null) {
            return;
        }

        $this->endPostingsOfThePast();
        $first = HireDateGuard::earliestPosting($this);

        if ($first === null || ! HireDateGuard::followsHireDate($first)
            || $first->from_date?->isSameDay($this->hire_date)) {
            return;
        }

        $first->update(['from_date' => $this->hire_date->toDateString()]);
    }

    /**
     * The postings of a period that is over end with it. A leaving approved
     * late, or its last day corrected, leaves some past it (end-of-service plan
     * S11); once the next period is dated, two would share a day. One that
     * began past the last day was never worked.
     */
    private function endPostingsOfThePast(): void
    {
        $ended = HireDateGuard::previousEnd($this);
        if ($ended === null) {
            return;
        }

        $this->assignments()
            ->when(! $this->isReturning(), fn (Builder $past) => $past->whereDate('from_date', '<', $this->getOriginal('hire_date')))
            ->where(static fn (Builder $over) => $over->whereNull('to_date')->orWhereDate('to_date', '>', $ended))
            ->get()
            ->each(static fn (EmployeeAssignment $posting) => $posting->from_date->toDateString() > $ended
                ? $posting->delete()
                : $posting->update(['to_date' => $ended]));
    }

    /**
     * The period of someone who has left is on the record that closed it, so a
     * correction of the hire date is carried there (return-to-work plan R8).
     */
    private function followHireDateOfWhoLeft(): void
    {
        if ($this->wasChanged('hire_date') && ! $this->wasChanged('status') && $this->status === EmployeeStatus::Terminated) {
            $this->pastPeriods()->get()->last()?->update(['starts_on' => $this->hire_date?->toDateString()]);
        }
    }

    /** Whether this save brings back someone who had left. */
    public function isReturning(): bool
    {
        return $this->isDirty('status')
            && $this->getOriginal('status') === EmployeeStatus::Terminated
            && $this->status !== EmployeeStatus::Terminated;
    }

    /**
     * Keep the posting history in step with the pointer columns.
     *
     * This is the employee -> assignment half of the synchronisation pair
     * described in EmployeeAssignment's docblock. It fires only when one of the
     * three mirrored columns actually changed, so an ordinary edit to a phone
     * number writes no history.
     *
     * Three cases, and the third is the one worth reading twice:
     *
     *   no open posting      -> open one, reason تعيين, dated from `hire_date`.
     *                           This is the row that replaces the workbook's
     *                           three frozen `بداية التعيين` columns, and it is
     *                           created automatically so the Batch 4 importer
     *                           gets it by writing the employee alone.
     *
     *   open posting that    -> nothing but an amendment in place. Keeps the
     *   has not yet elapsed     hook idempotent, which is what lets the
     *                           assignment hook write back without a ping-pong,
     *                           and what makes a same-day correction a
     *                           correction rather than a transfer with a
     *                           zero-day posting in front of it. "Not yet
     *                           elapsed" rather than "started today" so that a
     *                           future `hire_date` — which EmployeeRequest
     *                           permits — is amended too, instead of being
     *                           closed on a date before it began and refused by
     *                           EmployeeAssignment's own date guard.
     *
     *   open posting, older  -> close it YESTERDAY and open a new one today. A
     *                           change of unit, title or grade IS a transfer,
     *                           and the previous posting stays readable with the
     *                           dates it really had.
     *
     * ⚠️ THE OUTGOING POSTING CLOSES THE DAY BEFORE THE NEW ONE OPENS, exactly
     * as EmployeeAssignmentService::record() does it, and for the same reason.
     * `scopeOnDate()` matches `from_date <= D AND (to_date IS NULL OR
     * to_date >= D)`, so closing the old row on the new row's start date makes
     * BOTH match on that date and "which unit were they in on D?" has two
     * answers. Payroll asks that question for every employee every month, and
     * this hook is the path the Batch 4 importer and every plain employee edit
     * take — so a discrepancy here would be the common case, not the rare one.
     *
     * WHY reason = نقل داخلي for the automatic case: it is the truthful default
     * for "something about this posting changed". A caller who knows it was a
     * ترقية says so through the assignments endpoint, which writes the history
     * row directly and leaves this hook nothing to do.
     */
    private function recordPostingChange(bool $created): void
    {
        $changed = $created
            ? array_filter(EmployeeAssignment::SYNCED_COLUMNS, fn (string $column): bool => $this->{$column} !== null)
            : array_filter(EmployeeAssignment::SYNCED_COLUMNS, fn (string $column): bool => $this->wasChanged($column));

        // Someone back at work is posted from their return, though nothing
        // about the posting changed: the one they had ended with them.
        $isBack = ! $created && $this->isReturning();

        if ($changed === [] && ! $isBack) {
            return;
        }

        $open = $this->currentAssignment()->first();

        if ($changed === [] && $open !== null) {
            return;
        }

        $posting = [
            'department_id'        => $this->department_id,
            'job_title_id'         => $this->job_title_id,
            'organizational_grade' => $this->organizational_grade,
        ];

        // Someone who has left does not move: the record is being corrected
        // (end-of-service design §6).
        $hasLeft = ! $created && $this->status === EmployeeStatus::Terminated && ! $this->wasChanged('status');

        if (! $open instanceof EmployeeAssignment) {
            if ($hasLeft) {
                return;
            }
            $this->assignments()->create($posting + [
                'from_date' => $this->hire_date ?? now()->toDateString(),
                'reason'    => AssignmentReason::Hire,
            ]);

            return;
        }

        // A correction (see correct()) amends the open posting in place: the
        // person did not move, the record was wrong.
        if ($this->correcting || $hasLeft) {
            $open->update($posting);

            return;
        }

        $effective = now()->startOfDay();

        // The open posting never covered an elapsed period, so there is no
        // history to preserve: amend it instead of stacking a zero-length one
        // in front of it.
        if ($open->from_date !== null && $open->from_date->gte($effective)) {
            $open->update($posting);

            return;
        }

        $open->update(['to_date' => $effective->copy()->subDay()->toDateString()]);

        $this->assignments()->create($posting + [
            'from_date' => $effective->toDateString(),
            'reason'    => AssignmentReason::Transfer,
        ]);
    }

    /**
     * The three name parts joined — الاسم الثلاثي.
     *
     * An ACCESSOR, never a column. Storing the parts and the joined string is
     * two columns for one fact, and the workbook shows where that ends: it
     * carries الإسم الثلاثي, الاسم القديم *and* a مقارنة الأسماء column whose
     * only job is to flag where the two disagree (P1).
     *
     * ⚠️ NOT SEARCHABLE IN SQL. `WHERE full_name LIKE ?` does not exist, because
     * the column does not. Search the parts — EmployeeService::paginate() does.
     */
    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): string => trim(implode(' ', array_filter([
            $this->first_name,
            $this->middle_name,
            $this->last_name,
        ]))));
    }

    /**
     * Total children — عدد الأبناء.
     *
     * Derived, because the intake form counts sons and daughters separately and
     * those two are the facts. A third stored column would be the same number
     * twice, and the first edit that updated one without the other would make
     * the row disagree with itself.
     */
    protected function childrenCount(): Attribute
    {
        return Attribute::get(fn (): int => (int) $this->sons_count + (int) $this->daughters_count);
    }

    /**
     * Set by `ManagementChain::attachTo()` only; nothing else knows the rules.
     */
    public function setResolvedManager(?Employee $manager): void
    {
        $this->managerFromTree = $manager;
    }

    /**
     * This employee's manager as the tree gives it, or null — at the top of
     * the tree, with no unit, or when nobody called `ManagementChain` first.
     *
     * A method, not a property: `$employee->resolvedManager` would be read by
     * Eloquent as a relation and fail.
     */
    public function resolvedManager(): ?Employee
    {
        return $this->managerFromTree;
    }

    /**
     * The unit this employee currently belongs to — the denormalised pointer,
     * kept in step with the open assignment by the hook pair.
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * The catalogue title this employee currently holds.
     */
    public function jobTitle(): BelongsTo
    {
        return $this->belongsTo(JobTitle::class);
    }

    /**
     * The import-source rows that resolve to this employee — more than one
     * for a rehire, who appears in both إنهاء عمل and قاعدة البيانات.
     */
    public function importSources(): HasMany
    {
        return $this->hasMany(EmployeeImportSource::class);
    }

    /**
     * The login account linked to this employee, if any. The FK lives on
     * `users`, so this is a hasOne.
     */
    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    /**
     * Every posting this person has held, newest first.
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(EmployeeAssignment::class)->orderByDesc('from_date')->orderByDesc('id');
    }

    /**
     * The posting in force now — the row with `to_date IS NULL`.
     */
    public function currentAssignment(): HasOne
    {
        return $this->hasOne(EmployeeAssignment::class)->whereNull('to_date');
    }

    /**
     * Files held on this person.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    /** @return HasMany<EmployeePaperUpload, $this> papers sent from the app, whatever became of them */
    public function paperUploads(): HasMany
    {
        return $this->hasMany(EmployeePaperUpload::class);
    }

    /** @return HasMany<EmployeeContract, $this> every one recorded; `ContractHistory` says which is in force */
    public function contracts(): HasMany
    {
        return $this->hasMany(EmployeeContract::class);
    }

    /** @return HasMany<EmployeeSeparation, $this> every leaving recorded, whatever became of it */
    public function separations(): HasMany
    {
        return $this->hasMany(EmployeeSeparation::class);
    }

    /** @return HasMany<EmployeeSeparation, $this> the periods of work that are over, oldest first: `WorkPeriods` reads them */
    public function pastPeriods(): HasMany
    {
        return $this->separations()->inState(SeparationStatus::Closed)->orderBy('last_day')->orderBy('id');
    }

    /** @return HasOne<EmployeeSeparation, $this> the one waiting for a decision or for its last day */
    public function openSeparation(): HasOne
    {
        return $this->hasOne(EmployeeSeparation::class)->open();
    }

    /**
     * The personal photo (الصورة الشخصية) — the newest live one. An upload
     * replaces the previous one (work order §4.8, 2026-10-19), so there is
     * normally one; the newest wins if two ever coexist.
     */
    public function personalPhoto(): HasOne
    {
        return $this->hasOne(EmployeeDocument::class)->ofMany(
            ['id' => 'max'],
            static fn (Builder $query) => $query->where('type', EmployeeDocumentType::PersonalPhoto->value),
        );
    }

    /**
     * Disciplinary warnings, most recent first.
     */
    public function warnings(): HasMany
    {
        return $this->hasMany(EmployeeWarning::class)->orderByDesc('issued_on')->orderByDesc('id');
    }

    /**
     * Only staff who still work here — نشط or موقوف, but not منتهي الخدمة.
     *
     * Reads the enum's own `isEmployed()` rather than listing cases, so a future
     * state is classified in one place (P4).
     *
     * @param  Builder<self>  $query
     */
    public function scopeEmployed(Builder $query): void
    {
        $query->whereIn('status', array_map(
            static fn (EmployeeStatus $status): int => $status->value,
            array_filter(EmployeeStatus::cases(), static fn (EmployeeStatus $status): bool => $status->isEmployed()),
        ));
    }

    /**
     * Who worked here on any day between the two, in whichever period. A
     * deletion proves no departure — it is also how HR corrects a wrong
     * number — so someone who left counts only with a last day of work.
     *
     * @param  Builder<self>  $query
     */
    public function scopeEmployedBetween(Builder $query, string $from, string $to): void
    {
        $query->where(static fn (Builder $worked) => $worked
            ->where(static fn (Builder $now) => $now
                ->where(static fn (Builder $hired) => $hired->whereNull('hire_date')->orWhereDate('hire_date', '<=', $to))
                ->where(static fn (Builder $kept) => $kept->whereDate('termination_date', '>=', $from)
                    ->orWhere(static fn (Builder $still) => $still->whereNull('termination_date')->whereNull('deleted_at')
                        ->where('status', '!=', EmployeeStatus::Terminated))))
            ->orWhereHas('pastPeriods', static fn (Builder $past) => $past->whereDate('last_day', '>=', $from)
                ->where(static fn (Builder $begun) => $begun->whereNull('starts_on')->orWhereDate('starts_on', '<=', $to))));
    }

    /** @param  Builder<self>  $query  but those whose leaving is approved: nothing is planned for them past it */
    public function scopeNotLeaving(Builder $query): void
    {
        $query->whereDoesntHave('separations', static fn (Builder $record) => $record->where('status', SeparationStatus::Approved));
    }

    /** @param  Builder<self>  $query  those who left with no reason on record (end-of-service design §11) */
    public function scopeUnrecorded(Builder $query): void
    {
        $query->where('status', EmployeeStatus::Terminated)
            ->whereDoesntHave('separations', static fn (Builder $record) => $record->where('status', SeparationStatus::Closed));
    }

    /**
     * The person filters every list and report shares: employees by id, units
     * by id — each WITH its subtree — and a name part or staff number. They
     * only ever narrow the query.
     *
     * @param  Builder<Employee>  $query
     * @param  array<string, mixed>  $filters
     */
    public function scopeMatchingPeople(Builder $query, array $filters): void
    {
        $ids = static fn (string $one, string $many): array => array_values(array_unique(array_map('intval', [
            ...($filters[$many] ?? []),
            ...(isset($filters[$one]) ? [$filters[$one]] : []),
        ])));

        $people = $ids('employee_id', 'employee_ids');
        if ($people !== []) {
            $query->whereIn($query->qualifyColumn('id'), $people);
        }

        $units = $ids('department_id', 'department_ids');
        if ($units !== []) {
            $query->whereIn($query->qualifyColumn('department_id'), Department::subtreeIds($units));
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function (Builder $inner) use ($search): void {
                foreach (['first_name', 'middle_name', 'last_name', 'employee_number'] as $column) {
                    SearchTerm::orWhere($inner, $column, $search);
                }
            });
        }
    }

    /**
     * Only staff at a given status.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithStatus(Builder $query, EmployeeStatus $status): void
    {
        $query->where('status', $status->value);
    }
}
