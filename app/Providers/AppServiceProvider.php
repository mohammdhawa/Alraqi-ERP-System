<?php

namespace App\Providers;

use App\Modules\Announcements\Models\Announcement;
use App\Modules\Announcements\Services\AnnouncementSenders;
use App\Modules\Approvals\Models\Approval;
use App\Modules\Approvals\Models\ApprovalReassignment;
use App\Modules\Approvals\Models\ApprovalStep;
use App\Modules\Attendance\Contracts\ApprovedLeave;
use App\Modules\Attendance\Contracts\ExpectedShifts;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Auth\Models\Permission;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Models\DocumentComment;
use App\Modules\Documents\Models\DocumentCounter;
use App\Modules\Documents\Models\DocumentLetterhead;
use App\Modules\Documents\Models\DocumentMark;
use App\Modules\Documents\Models\DocumentReferenceSequence;
use App\Modules\Documents\Models\DocumentTemplate;
use App\Modules\Documents\Models\DocumentTemplateCategory;
use App\Modules\Documents\Models\EmployeeSignature;
use App\Modules\Documents\Models\UnitStamp;
use App\Modules\Documents\Observers\DocumentStepGuard;
use App\Modules\Documents\Pdf\Repair\GhostscriptRepairer;
use App\Modules\Documents\Pdf\Repair\NullRepairer;
use App\Modules\Documents\Pdf\Repair\PdfRepairer;
use App\Modules\Documents\Pdf\Repair\QpdfRepairer;
use App\Modules\Documents\Services\DecisionGate;
use App\Modules\HR\Import\OpenSpoutWorkbookReader;
use App\Modules\HR\Import\WorkbookReader;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\EmployeeAssignment;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeePaperRequirement;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Models\EmployeeWarning;
use App\Modules\HR\Models\JobTitle;
use App\Modules\HR\Models\WarningType;
use App\Modules\Leave\Models\LeaveBalance;
use App\Modules\Leave\Models\LeaveRequest;
use App\Modules\Leave\Models\LeaveType;
use App\Modules\Leave\Services\ApprovedLeaveFromRequests;
use App\Modules\Leave\Services\BlockingLeaveFromRequests;
use App\Modules\Performance\Models\ImprovementPlan;
use App\Modules\Performance\Models\PerformanceCycle;
use App\Modules\Performance\Models\PerformanceCycleExtension;
use App\Modules\Performance\Models\PerformanceEvaluation;
use App\Modules\Performance\Models\PerformanceNote;
use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Models\PerformanceTemplate;
use App\Modules\Performance\Models\PerformanceTemplateVersion;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Modules\Requests\Models\AdministrativeRequestType;
use App\Modules\Scheduling\Contracts\BlockingLeave;
use App\Modules\Scheduling\Models\EmployeeWorkSchedule;
use App\Modules\Scheduling\Models\OfficialHoliday;
use App\Modules\Scheduling\Models\Shift;
use App\Modules\Scheduling\Models\ShiftChange;
use App\Modules\Scheduling\Models\ShiftRule;
use App\Modules\Scheduling\Models\ShiftSwap;
use App\Modules\Scheduling\Models\WorkSchedule;
use App\Modules\Scheduling\Models\WorkScheduleDay;
use App\Modules\Scheduling\Services\ScheduleResolver;
use App\Modules\Scheduling\Services\ShiftSwapPlan;
use App\Modules\Tasks\Models\Task;
use App\Modules\Tasks\Models\TaskComment;
use App\Modules\Tasks\Models\TaskSeries;
use App\Modules\Tasks\Models\TaskSubmission;
use App\Shared\Models\Attachment;
use App\Shared\Push\FcmPushTransport;
use App\Shared\Push\LogPushTransport;
use App\Shared\Push\PushTransport;
use App\Shared\Support\DevClock;
use App\Shared\Support\RequestContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Kreait\Firebase\Contract\Messaging;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The dev clock (`php artisan dev:clock`): a LOCAL environment's "now",
        // moved for hand-run scenarios that cannot wait for a shift to end.
        // First, so nothing reads the time before it; and a no-op everywhere
        // but APP_ENV=local, whatever file is on the disk.
        $this->app->bind(DevClock::class, fn (): DevClock => new DevClock((string) config('dev_clock.path')));
        $this->app->make(DevClock::class)->boot($this->app->environment());

        // Push delivery (work order §4.3). FCM when Firebase credentials are
        // configured (FIREBASE_CREDENTIALS — the legacy project's service
        // account, D8); otherwise every push is a log line, and the
        // notification row still reaches the app's list. Decided at resolve
        // time, so a server without credentials never builds a Firebase client.
        $this->app->bind(PushTransport::class, function ($app): PushTransport {
            $project = config('firebase.default', 'app');

            return filled(config("firebase.projects.{$project}.credentials"))
                ? new FcmPushTransport($app->make(Messaging::class))
                : new LogPushTransport;
        });

        // The employee importer reads HR's workbooks through this (§4.4).
        $this->app->bind(WorkbookReader::class, OpenSpoutWorkbookReader::class);

        // What rewrites a PDF the printing cannot open (documents design
        // §11.5): qpdf by default. Decided at resolve time from config, so a
        // server without the tool can be set to `none` or `ghostscript`.
        $this->app->bind(PdfRepairer::class, static function (): PdfRepairer {
            $binary = (string) config('documents.pdf.repair.binary');
            $timeout = (int) config('documents.pdf.repair.timeout', 60);

            return match (config('documents.pdf.repair.driver')) {
                'ghostscript' => new GhostscriptRepairer($binary, $timeout),
                'none'        => new NullRepairer,
                default       => new QpdfRepairer($binary, $timeout),
            };
        });

        // Attendance asks "is this person on approved leave today?" through a
        // contract it owns (§4.5), answered by the Leave module from approved
        // requests and excuses (§4.7) — so the dependency runs Leave →
        // Attendance only. NoApprovedLeave stays for a test that wants none.
        $this->app->bind(ApprovedLeave::class, ApprovedLeaveFromRequests::class);

        // Who is expected when (work shifts spec §4.1): a contract Attendance
        // owns, answered by the Scheduling module from people's schedules — the
        // dependency runs Scheduling → Attendance, as Leave's does.
        $this->app->bind(ExpectedShifts::class, ScheduleResolver::class);

        // What Scheduling must know of leave to check a duty exchange (work
        // shifts piece 2, §6.2): a contract Scheduling owns, answered by Leave,
        // so Scheduling never imports Leave's models.
        $this->app->bind(BlockingLeave::class, BlockingLeaveFromRequests::class);

        // Scoped, so a list controller preloads a page of exchanges' duties and
        // the resource rendering it reads them (piece 2, final review I6).
        $this->app->scoped(ShiftSwapPlan::class);

        // One context per request OR per queued job, shared by everything that
        // needs to know who is calling and under which correlation id (GAP-5).
        //
        // SCOPED, NOT SINGLETON. A queue worker is one long-lived process
        // handling many jobs; between jobs it calls forgetScopedInstances() and
        // nothing else. A singleton therefore SURVIVES that reset, so every job
        // a worker ever ran would share one correlation id — and the audit rows
        // of unrelated jobs would be indistinguishable from each other, which is
        // the precise failure this context was introduced to fix. Verified: the
        // same instance and id came back across forgetScopedInstances().
        //
        // The deliberate answer for non-HTTP work: a job gets its OWN generated
        // request id (not null), so its audit rows group together and can be
        // told apart from another job's. SetRequestContext replaces that id with
        // the real one on an HTTP request.
        $this->app->scoped(RequestContext::class);

        // The open door a document step's decision goes through (documents
        // design §7.3); held in memory, one per process.
        $this->app->singleton(DecisionGate::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A document's steps are decided and reassigned only through the
        // documents module (documents design §7.3).
        ApprovalStep::observe(DocumentStepGuard::class);

        // MORPH MAP — the public name of every polymorphic type (C12).
        //
        // Without this, getMorphClass() returns the fully-qualified class name,
        // and two places published it: NotificationResource emitted
        // `reference.type: "App\Modules\HR\Models\Employee"` to API clients —
        // which API_DOCUMENTATION.md showed as the contract — and every
        // audit_logs.auditable_type row stored the same. C12 forbids exposing a
        // fully-qualified model name to a client in any environment, and a
        // resource docblock claiming it did "without leaking the internal
        // Eloquent morph map" did not make it so.
        //
        // ENFORCED, not merely mapped: an unmapped model raises
        // ClassMorphViolationException rather than quietly falling back to the
        // class name. A silent fallback is how the leak survived in the first
        // place, and P3 says a forgotten registration must fail loudly.
        //
        // ⚠️ ADD EVERY NEW MORPHABLE OR AUDITED MODEL HERE, in the same commit.
        // MorphMapTest fails if a model using HasAuditLog is missing.
        //
        // These aliases are now a PUBLIC contract (clients deep-link on
        // `reference.type`) and a stored value. Renaming one is a data
        // migration, not an edit. They are stable strings deliberately
        // decoupled from namespaces, so moving a class between modules — which
        // the legacy merge will do — no longer rewrites history.
        Relation::enforceMorphMap([
            'employee'            => Employee::class,
            'employee_assignment' => EmployeeAssignment::class,
            'employee_document'   => EmployeeDocument::class,
            'employee_paper_upload'      => EmployeePaperUpload::class,
            'employee_paper_requirement' => EmployeePaperRequirement::class,
            'employee_contract'   => EmployeeContract::class,
            'employee_separation' => EmployeeSeparation::class,
            'employee_warning'    => EmployeeWarning::class,
            'warning_type'        => WarningType::class,
            'job_title'           => JobTitle::class,
            'department'          => Department::class,
            'user'                => User::class,
            'role'                => Role::class,
            'permission'          => Permission::class,
            'attendance_record'   => AttendanceRecord::class,
            'approval'              => Approval::class,
            'approval_step'         => ApprovalStep::class,
            'approval_reassignment' => ApprovalReassignment::class,
            'leave_type'            => LeaveType::class,
            'leave_request'         => LeaveRequest::class,
            'leave_balance'         => LeaveBalance::class,
            'attachment'            => Attachment::class,
            'shift'                  => Shift::class,
            'work_schedule'          => WorkSchedule::class,
            'work_schedule_day'      => WorkScheduleDay::class,
            'employee_work_schedule' => EmployeeWorkSchedule::class,
            'shift_change'           => ShiftChange::class,
            'shift_rule'             => ShiftRule::class,
            'shift_swap'             => ShiftSwap::class,
            'official_holiday'       => OfficialHoliday::class,
            'task'                   => Task::class,
            'task_submission'        => TaskSubmission::class,
            'task_comment'           => TaskComment::class,
            'task_series'            => TaskSeries::class,
            'employee_signature'     => EmployeeSignature::class,
            'unit_stamp'             => UnitStamp::class,
            'document_letterhead'    => DocumentLetterhead::class,
            'document'               => Document::class,
            'document_mark'          => DocumentMark::class,
            'document_comment'       => DocumentComment::class,
            'document_template'      => DocumentTemplate::class,
            'document_template_category' => DocumentTemplateCategory::class,
            'document_counter'       => DocumentCounter::class,
            'document_reference_sequence' => DocumentReferenceSequence::class,
            'announcement'           => Announcement::class,
            'performance_cycle'      => PerformanceCycle::class,
            'performance_cycle_extension' => PerformanceCycleExtension::class,
            'performance_evaluation' => PerformanceEvaluation::class,
            'performance_template'   => PerformanceTemplate::class,
            'performance_template_version' => PerformanceTemplateVersion::class,
            'performance_rule_version'     => PerformanceRuleVersion::class,
            'performance_note'       => PerformanceNote::class,
            'performance_improvement_plan' => ImprovementPlan::class,
            'administrative_request'      => AdministrativeRequest::class,
            'administrative_request_type' => AdministrativeRequestType::class,
            'custody_item'      => CustodyItem::class,
            'custody_handover'  => CustodyHandover::class,
            'custody_incident'  => CustodyIncident::class,
            'custody_deduction' => CustodyDeduction::class,
        ]);

        // Super-admin bypass: a super admin passes EVERY Gate/policy check
        // without holding the matching permission. Returning null (not false)
        // for everyone else lets the normal permission checks decide — false
        // here would short-circuit and deny. This is the architecture's mandated
        // alternative to syncing every permission onto one role: new permissions
        // are instantly available to super admins with no re-seed. The
        // CheckPermission middleware honours the same rule via hasPermission().
        Gate::before(fn (User $user) => $user->isSuperAdmin() ? true : null);

        // The documents rights that belong to the system administrator alone
        // (documents design §5): uploading a unit's stamp (D23.1), deleting
        // an employee's signature (D15, "never given to HR"), and closing a
        // stuck document «لم يُستكمل» with the list of those needing
        // attention (§7.8). Each is an ability nobody passes, so only the
        // super-admin bypass above lets anyone through. They must never
        // become permission rows: a row is something a role editor can grant.
        Gate::define('documents.stamps.manage', static fn (): bool => false);
        Gate::define('documents.signatures.delete', static fn (): bool => false);
        Gate::define('documents.close', static fn (): bool => false);

        // Sending an announcement (D26.1): the HR manager here, the system
        // administrator through the bypass above. Never a permission row.
        Gate::define('announcements.send', static fn (User $user): bool => app(AnnouncementSenders::class)->canSend($user));

        // The baseline limit for every API route ($middleware->throttleApi() in
        // bootstrap/app.php applies it). Keyed on the authenticated user where
        // there is one, so a shared office IP does not throttle a whole floor,
        // and on the IP otherwise.
        //
        // The guard is named EXPLICITLY. The default guard is `web`, and this
        // limiter now runs BEFORE auth:sanctum (see the priority list in
        // bootstrap/app.php), so a bare $request->user() would resolve nothing
        // and silently key every authenticated caller by IP instead — putting a
        // whole office behind one 60/min budget. Naming the guard makes the key
        // independent of middleware ordering.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(
                $request->user('sanctum')?->getAuthIdentifier() ?: $request->ip(),
            );
        });

        // Brute-force / credential-stuffing protection on the auth endpoints.
        //
        // Keyed on IP **and** email, not IP alone. Keying on IP alone means one
        // attacker behind a NAT can lock out every legitimate user sharing that
        // address — the throttle becomes the denial of service. Pairing the two
        // limits attempts per account per origin, which is the thing actually
        // worth rationing. The email is lower-cased so casing variants do not
        // buy an attacker five more attempts each.
        RateLimiter::for('auth-login', function (Request $request) {
            // ⚙️ KEYED ON `login`, NOT `email` (account model, 2026-09-22). The
            // field was renamed when the employee number became the identifier,
            // and a limiter still reading `email` would have keyed every attempt
            // on the same empty string — collapsing all logins into one bucket
            // and locking the whole company out after five failures anywhere.
            // The protection would have looked present and behaved as an
            // outage, which is the same failure this key was widened to avoid
            // when it was IP-only.
            $identifier = Str::lower(trim((string) $request->input('login')));

            return Limit::perMinute(5)->by($request->ip().'|'.$identifier);
        });

        RateLimiter::for('auth-refresh', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });
    }
}
