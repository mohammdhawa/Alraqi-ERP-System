<?php

declare(strict_types=1);

namespace App\Modules\Auth\Resources;

use App\Modules\Auth\Models\User;
use App\Modules\Custody\Support\CustodyPrivacy;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Modules\HR\Support\SeparationPrivacy;
use App\Modules\Requests\Support\RequestReach;
use App\Shared\Services\AccessScope;
use Illuminate\Http\Request;

/**
 * AuditLogDetailResource
 *
 * One audit row IN FULL: everything the list item carries, plus the before/after
 * values and the user agent.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE VALUES BLOCK IS A SEPARATE PERMISSION, and this is why
 * ──────────────────────────────────────────────────────────────────────────
 * `AuditLogService::sanitize()` redacts credentials plus `national_id`,
 * `salary`, `agreed_salary` and `sham_cash_account` before storage. It does NOT
 * redact the nine classification axes — `activity_type`,
 * `organizational_grade`, `experience_level`, `engineering_rank`,
 * `industrial_experience_years`, the three pay flags and `distinction_grade` —
 * which `hr.employees.viewSalary` gates everywhere else precisely because they
 * are the inputs pay is computed from. So an employee update writes them
 * verbatim, and without a second gate the audit trail would be a way around a
 * permission the rest of the system enforces (C11).
 *
 * `auth.audit.viewValues` is that gate. It is field-level, like
 * viewSalary/viewIdentity: no route carries it, and holding `auth.audit.view`
 * alone gets you the whole trail — who, what, when, from where, and which
 * fields moved — without the values themselves.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * AND IT IS SCOPED TO THE TARGET'S OWN MODULE, which is the second half
 * ──────────────────────────────────────────────────────────────────────────
 * viewValues on its own was not a read-around for `hr.employees.viewSalary`;
 * it was a read-around for EVERY read permission in the system. `HasAuditLog`
 * fills `new_values` from `$model->getAttributes()`, so a caller holding
 * `auth.audit.view` + `viewValues` and nothing else could page
 * `?event=created,updated,deleted&auditable_type=employee` and reconstruct the
 * whole of employees, departments, job_titles, users and roles — minus only the
 * eleven strings `AuditLogService::sanitize()` redacts — without
 * `hr.employees.view` or `auth.users.view` ever being granted. Neither option
 * GAP-13 recorded (redact the axes, or imply viewSalary) touches that, because
 * GAP-13 was written about the axes and this is about every column there is.
 *
 * So the values also require THE VIEW PERMISSION OF THE MODULE THE ROW IS
 * ABOUT. An audit row is a copy of someone else's record; the permission to
 * read audit rows is not the permission to read that record. Rows with no
 * target at all (login, `api_request`) need only viewValues — their blobs hold
 * request and auth metadata, which is nobody else's data.
 *
 * THE AXES ARE CLOSED TOO (GAP-13, 2026-09-23): an `employee` row needs
 * `hr.employees.viewSalary` as well as `hr.employees.view` — see the map below.
 * They are gated rather than redacted, because redacting at write time would
 * make "who changed this person's grade, and to what" unanswerable forever, on
 * a table that cannot be scrubbed OR un-scrubbed after the fact.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * AND EVERY MODULE PERMISSION MUST BE HELD COMPANY-WIDE (GAP-3, 2026-09-24)
 * ──────────────────────────────────────────────────────────────────────────
 * Since grants carry scopes, holding a permission no longer means holding it
 * for every row. The trail is NOT row-scoped — it holds every employee's
 * history — so a `viewSalary` granted over one section, checked with the
 * scope-blind `hasPermission()`, read the whole company's pay history here.
 * `mayReadTarget()` therefore asks `AccessScope::reachesEverything()` for each
 * permission in the map: a super admin, or a company-wide grant carrying it.
 * This is stricter for every type, not only employees, and it is meant to be:
 * fail closed until the trail is scoped itself.
 *
 * ABSENT ≠ NULL, and both occur here (C11, C31):
 *   key missing  → you may not read this
 *   key null     → there is nothing to read: `created` has no old values,
 *                  `deleted` has no new ones
 * A client that reads a missing key as "no changes" will report an edit as an
 * empty diff, which is why the API doc states this rule in §1.
 *
 * `***REDACTED***` inside the blob is a third thing again: the field existed,
 * and the real value was never written to this table at all.
 */
class AuditLogDetailResource extends AuditLogResource
{
    /**
     * Permission gating the before/after values.
     */
    public const VIEW_VALUES = 'auth.audit.viewValues';

    /**
     * Morph alias => the permission that grants reading THAT KIND OF RECORD
     * anywhere else in the system. Held in addition to VIEW_VALUES before an
     * audit row's blobs are served.
     *
     * The values are the same strings the modules' own read routes carry, read
     * off `HR/routes.php`, `Departments/routes.php` and `Auth/routes.php` —
     * this table decides nothing, it only points at the existing gate.
     * `permission` takes `auth.roles.view`, having no route of its own.
     *
     * ⚠️ AN ALIAS MISSING FROM THIS MAP FAILS CLOSED — no values, for anyone
     * short of a super admin. That is deliberate and it is why there is no
     * default: "we have not decided who may read this record" must not resolve
     * to "everybody with viewValues". AuditTargetStubTest fails the build when
     * a morph alias is missing here, so the closed state is a build error and
     * not something a user discovers.
     *
     * @var array<string, string>
     */
    public const TYPE_VIEW_PERMISSIONS = [
        // ✅ GAP-13, closed 2026-09-23. An employee row carries the nine
        // classification axes — activity type, organizational grade, experience
        // level, engineering rank, industrial years, the three pay flags and
        // the distinction grade — in cleartext, because `sanitize()` redacts
        // credentials, `national_id`, `salary`, `agreed_salary` and
        // `sham_cash_account` but never the axes. Those axes are what the pay
        // is COMPUTED FROM, which is why `hr.employees.viewSalary` gates them
        // everywhere else. So a caller holding `hr.employees.view` +
        // `auth.audit.viewValues` and nothing more could read them straight out
        // of an employee's history — the gate closed at the front door and open
        // at the back.
        //
        // ⚠️ THE RATIFIED ANSWER WAS THE REVERSIBLE ONE. The alternative was to
        // add the axes to the redaction list, which would have destroyed "who
        // changed this person's grade, and to what" FOREVER, on an append-only
        // table that can be neither scrubbed nor un-scrubbed after the fact.
        // Requiring the permission instead loses nothing: a grant that turns
        // out to be wrong can be revoked tomorrow, and the history is still
        // there when it is.
        'employee'            => ['hr.employees.view', 'hr.employees.viewSalary'],
        'employee_assignment' => ['hr.assignments.view'],
        // A paper's type, dates and file name, and the reason HR gave: any of
        // them may be of an identity or a pay paper, so both reaches (employee
        // file design §8). The same of what an employee sent. The papers HR
        // requires are configuration about nobody, as the holiday calendar.
        'employee_document'          => ['hr.employees.view', 'hr.employees.viewSalary', 'hr.employees.viewIdentity'],
        'employee_paper_upload'      => ['hr.employees.view', 'hr.employees.viewSalary', 'hr.employees.viewIdentity'],
        'employee_paper_requirement' => ['auth.audit.view'],
        // A contract's kind and dates, which the record shows with the same
        // permission. HR's note is redacted and the manager's opinion left out before
        // storage: whoever works in HR could otherwise read here what was said
        // of them (contracts design §7, §8).
        'employee_contract'   => ['hr.employees.view'],
        // Why someone leaves, HR's note and what they had open (end-of-service
        // design §9). Their own rows reach nobody: `SeparationPrivacy`.
        'employee_separation' => ['hr.separations.manage'],
        'employee_warning'    => ['hr.warnings.view'],
        'job_title'           => ['hr.job_titles.view'],
        'department'          => ['departments.view'],
        'user'                => ['auth.users.view'],
        'role'                => ['auth.roles.view'],
        'permission'          => ['auth.roles.view'],
        // A check-in row carries a GPS position, a time and a selfie path.
        'attendance_record'   => ['attendance.records.view'],
        // An approval names who asked, who decided and why (the note) — the
        // chain HR reads to see where a request is stuck (§9 Q5).
        'approval'              => ['approvals.view'],
        'approval_step'         => ['approvals.view'],
        'approval_reassignment' => ['approvals.view'],
        // A catalogue row with no personal data, readable by every account
        // (the leave form needs it), so no module read permission exists to
        // gate it on: reading the trail is enough (LEAVE_BUILD.md §3).
        'leave_type'            => ['auth.audit.view'],
        // A person's leave: dates, the reason, who decided (LEAVE_BUILD.md §7).
        'leave_request'         => ['leave.requests.view'],
        'leave_balance'         => ['leave.balances.view'],
        // A file's name and its subject: leave's, and the administrative
        // requests', which need their own read too (`RequestReach`).
        'attachment'            => ['leave.requests.view'],
        // Work shifts: who works when (work shifts spec §9.1), HR only.
        'shift'                  => ['scheduling.view'],
        'work_schedule'          => ['scheduling.view'],
        'work_schedule_day'      => ['scheduling.view'],
        'employee_work_schedule' => ['scheduling.view'],
        'shift_change'           => ['scheduling.view'],
        'shift_swap'             => ['scheduling.view'],
        'shift_rule'             => ['scheduling.view'],
        // The official holiday calendar (tasks design §10): anyone signed in
        // reads it, so — as leave types and the letterhead — the audit read.
        'official_holiday'       => ['auth.audit.view'],
        // Tasks (tasks design §5): not under the model-level audit — the
        // task's own events are its record (plan D10) — but morph aliases for
        // their files and notifications, so they need a gate: the audit read.
        'task'                   => ['auth.audit.view'],
        'task_submission'        => ['auth.audit.view'],
        'task_comment'           => ['auth.audit.view'],
        'task_series'            => ['auth.audit.view'],
        // Documents (documents design §6.3). A signature row is an encrypted
        // file's name, its dates and a deletion reason: what HR reads on the
        // employee's record. The image itself is never in the trail.
        'employee_signature'     => ['hr.employees.view'],
        // A unit's stamp version: an encrypted file's name and who uploaded it.
        'unit_stamp'             => ['departments.view'],
        // The letterhead: two image file names and who changed them, no
        // personal data. As leave_type: reading the trail is enough.
        'document_letterhead'    => ['auth.audit.view'],
        'document'               => ['documents.view'],
        'document_mark'          => ['documents.view'],
        'document_comment'       => ['documents.view'],
        'document_template'      => ['documents.view'],
        'document_template_category' => ['documents.view'],
        'document_counter'       => ['documents.view'],
        'document_reference_sequence' => ['documents.view'],
        // An announcement: who sent what to whom. It has no permission of its
        // own (the senders are a gate), so reading the trail is enough.
        'announcement'           => ['auth.audit.view'],
        // HR's list of warning types: anyone signed in reads it, so — as leave
        // types — the audit read.
        'warning_type'           => ['auth.audit.view'],
        // The evaluation's setup: weights, thresholds, dates and deadlines,
        // nothing about a person. Its only permissions are to manage it, so —
        // as the holiday calendar — the audit read.
        'performance_cycle'            => ['auth.audit.view'],
        'performance_cycle_extension'  => ['auth.audit.view'],
        'performance_template'         => ['auth.audit.view'],
        'performance_template_version' => ['auth.audit.view'],
        'performance_rule_version'     => ['auth.audit.view'],
        // Never under the model-level audit (evaluation design §10), so no
        // row of any exists to read; morph aliases all the same, as tasks.
        'performance_evaluation'       => ['auth.audit.view'],
        'performance_note'             => ['auth.audit.view'],
        'performance_improvement_plan' => ['auth.audit.view'],
        // What someone asked of HR: phones, a family, their own words
        // (administrative requests design §9). The types are HR's list, as
        // the warnings'.
        'administrative_request'       => ['hr.requests.view'],
        'administrative_request_type'  => ['auth.audit.view'],
        // Who has what, what was lost and what was proposed for it (custody
        // design §9).
        'custody_item'      => ['custody.view'],
        'custody_handover'  => ['custody.view'],
        'custody_incident'  => ['custody.view'],
        'custody_deduction' => ['custody.view'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            ...$this->valuesBlock($request),

            // Ungated: a user agent is transport metadata, not a fact about a
            // person. Clients truncate it — a raw UA string is long enough to
            // wreck a layout.
            'user_agent' => $this->user_agent,
        ];
    }

    /**
     * The two values keys, or an empty array for a caller without the
     * permission.
     *
     * Built as one block rather than two `when()` calls so the pair can never
     * half-appear: one key present and the other absent would say "you may read
     * the new values but not the old", which is not a permission that exists.
     *
     * @return array<string, mixed>
     */
    private function valuesBlock(Request $request): array
    {
        $user = $request->user();

        // FAILS CLOSED, matching EmployeeResource: no authenticated user — a
        // console render, a queued job — means no values. A super admin passes
        // through hasPermission()'s own bypass.
        if ($user === null || ! $user->hasPermission(self::VIEW_VALUES)) {
            return [];
        }

        if (! $this->mayReadTarget($user)) {
            return [];
        }

        return [
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
        ];
    }

    /**
     * Whether the caller may read the KIND OF RECORD this row is about.
     *
     * The RAW column decides whether there is a target at all, not the accessor:
     * `auditable_type` reads as null both for an action-level row (no target
     * ever existed) and for a stored type that no longer resolves to a class
     * (a target exists and we cannot name it). Those are opposite answers here —
     * the first has no module data in its blobs, the second has a full copy of
     * some module's row and merely lost the label. Reading the accessor would
     * hand the second one out under the first one's reasoning.
     *
     * An alias with no entry in the map is refused, including one that is in the
     * morph map but not yet here; see the constant.
     */
    private function mayReadTarget(User $user): bool
    {
        if ($this->resource->getRawOriginal('auditable_type') === null) {
            return true;
        }

        $type        = $this->auditable_type;
        $permissions = $type === null ? null : (self::TYPE_VIEW_PERMISSIONS[$type] ?? null);

        if ($permissions === null) {
            return false;
        }

        // Why an end of service was refused is on its approval's step, and is
        // no more for `approvals.view` than the record is (its design §9).
        if (SeparationPrivacy::isApprovalRow($this->resource)) {
            $permissions = [...$permissions, EmployeeSeparations::PERMISSION];
        }
        // Nor why a deduction was (custody design §9).
        if (CustodyPrivacy::isApprovalRow($this->resource)) {
            $permissions = [...$permissions, CustodyReach::VIEW];
        }
        $permissions = [...$permissions, ...RequestReach::auditPermissions($this->resource)];

        // EVERY permission listed, not any of them. The map is a conjunction:
        // `employee` needs the module's view grant AND the salary grant,
        // because one row holds both kinds of fact. `array_all` would read
        // better and does not exist on PHP 8.2, which this project still pins.
        //
        // ⚙️ AND EACH MUST REACH THE WHOLE COMPANY (GAP-3). The trail is not
        // row-scoped, so it holds every employee's history. `hasPermission()`
        // is scope-blind: with it, a viewSalary grant over ONE section plus
        // `viewValues` read the pay history of the entire company here — the
        // GAP-13 leak reopened by the back door scoped grants created. Until
        // the trail itself is scoped, reading a module's values through it
        // needs that module's grant company-wide.
        $scopes = app(AccessScope::class);

        foreach ($permissions as $permission) {
            if (! $scopes->reachesEverything($user, $permission)) {
                return false;
            }
        }

        return true;
    }
}
