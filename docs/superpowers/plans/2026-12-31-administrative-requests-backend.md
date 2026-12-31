# Administrative requests, part 1 — the requests, backend — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** An employee sends an administrative request, whoever decides it answers, an approved change of data reaches the record by itself, and HR adds types without a developer.

**Architecture:** A new module, `app/Modules/Requests` (routes under `/api/requests`), with two tables: the types and the requests. `RequestRoute` turns a type into an approvals route for one person, `RequestSending` files a request, and the model's `onApprovalDecided()` hands the outcome to `RequestOutcome`, the only place a request's state is written and the only one that touches the employee. The approvals engine gains three small, general abilities.

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-31-administrative-requests-design.md` (approved 2026-12-31): §4, §5, §8, §9, §11 and step 1 of §12. Not §6 and §7, the certificate and the resignation (part 2), nor the screens (parts 3 and 4). Base: `origin/main` at `6b7ba0b`; work on a new local branch `administrative-requests`.

**Commits:** the owner decides them. No task commits; each ends with its tests green and Pint clean.

## Global Constraints

- "A refusal at any step ends the request. It must say why." (§4)
- "When the only one left to decide is the requester, it goes to المدير العام." "المدير العام's own requests go to the HR manager. A type whose only step is the direct manager is not offered to them." (§4)
- "With the HR manager's post empty, or its holder without an account, sending is refused with the reason, as for leave." (§4)
- "One undecided request at a time for a certificate, a data change and a resignation; any number of the others." (§4) The employee must be نشط.
- What may be changed: `phone`, `phone_secondary`, `residence_governorate`, `address`, `marital_status`, `wives_count`, `sons_count`, `daughters_count`. Nothing else, the email included. (§5)
- "On approval, only those fields are written, by the same rules as the employee form." "The approval is enough by itself." (§5)
- "A change applies to requests sent after it. Those already sent keep their name and their approvers." "A type that has been used is switched off, never deleted." (§8)
- "What approval does runs inside the decision's transaction: if it fails, nothing is decided." (§11)
- Lock order: the approval, then the employee. Nullable timestamps only, but the framework's own.
- States: قيد الاعتماد 1، معتمد 2، مرفوض 3، مسحوب 4.
- Permissions, given to no role: `hr.requests.view` «عرض الطلبات الإدارية», row-scoped through the employee's current unit; `hr.requests.types.manage` «إدارة أنواع الطلبات», company-wide only.
- `API_BUILD_STANDARD.md`: thin controllers with `ApiRespond`, services, form requests, resources, Arabic messages, `audit` middleware, fixed query counts on lists, Pint clean.
- Never run `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` or `schema:dump`; the owner's `raqi_erp` is not touched. Never open or repeat the values of the Postman collection's variables.

## Decisions this plan makes (R1–R8)

Those marked ★ add to the design or settle something it left open; the owner should know them.

- **R1 — Two types now, two with part 2.** This migration adds تعديل بيانات and طلب عام; part 2's adds شهادة عمل and استقالة with what they do. Nothing half-built is ever offered.
- **R2 — A unit is named by its id, not its code.** The engine finds a unit's manager by `departments.code`, which most units may not have. It gains `StepDefinition::managerOf(int $unitId)`. HR's step keeps `config('leave.hr_unit_code')`, so HR has one setting for both.
- **R3 ★ — The company-wide holder of `hr.requests.view` also sees these in the general approvals list,** if they hold `approvals.view`, and may reassign with `approvals.reassign`. Somebody has to be able to move a request whose approver has left. A holder over some units alone does not, since that list cannot tell the two reaches apart.
- **R4 — Reassigning HR's step is limited for the built-in types only:** to HR's manager now, or المدير العام. The types HR adds print nothing and write nothing, so theirs are reassigned as any other. *Refusal:* «خطوة الموارد البشرية لا تُسند إلا إلى مدير الموارد البشرية أو المدير العام.»
- **R5 ★ — A data change is checked again when it is approved.** If HR meanwhile changed the record so that the request contradicts it (two wives asked for, now عازب), approval is refused with the rule's own words, and the HR manager refuses it or corrects the record.
- **R6 ★ — A type HR adds may ask at most three people,** and the same person twice in a row is asked once, by the engine's rule.
- **R7 — Reading the page gives no right to decide.** `can.decide` is true only for whoever's turn it is.
- **R8 ★ — File names are kept to the request's readers.** The audit log serves attachments' rows to whoever reads leave; those of these requests need `hr.requests.view` too, as do their approvals' rows.

## Review Focus

- **The HR manager and المدير العام ask for something themselves,** a data change, a general request, and a type whose only step is their own unit. Expected: someone else decides, always. Task 3 `test_nobody_decides_their_own`.
- **The record moved while the request waited:** HR changed the same phone, or the marital status. Expected: the approver sees today's value and that it changed; nothing outside the request is written; a contradiction is refused and nothing is decided. Task 5 `test_the_record_moved_meanwhile`.
- **Send pressed twice,** or from two phones. Expected: one data change, the second told so (409), no orphan files. Task 5 `test_one_change_at_a_time`, and Task 9 on MySQL with two connections.
- **HR edits, switches off or deletes a type** between the form's opening and the sending, or after. Expected: a clear refusal before; no effect after. Task 7 `test_what_was_sent_is_not_changed`.
- **The person is transferred, suspended or leaves while it waits.** Expected: transferred, today's unit decides who reads it, the approvers stay; suspended, it can still be decided; left, it is closed. Task 6 `test_who_reads_it_follows_the_unit`, Task 8.

## File structure

| File (`app/Modules/Requests/…` unless said) | Responsibility |
|---|---|
| `Enums/RequestKind.php` | the built-in types: what each is |
| `Enums/RequestStatus.php`, `AttachmentRule.php` | the states; none, optional, required |
| `Models/AdministrativeRequestType.php`, `AdministrativeRequest.php` | the rows; the second is the approval's subject |
| `Support/RequestRoute.php` | who is asked, for one type and one person |
| `Support/DataChange.php` | the fields that may be changed: checking, comparing, labels |
| `Support/RequestReach.php` | who reads one; the audit rows about them |
| `Services/RequestTypes.php` | what is offered to someone; HR's writing |
| `Services/RequestSending.php` | sending one |
| `Services/RequestOutcome.php` | approved, refused, withdrawn |
| `Services/RequestPage.php` | the page's rows and counts |
| `Exceptions/RequestException.php` | 422, 409, as `SeparationException` |
| `Controllers/RequestController.php`, `RequestTypeController.php` | the page, one request, files; the types |
| `Requests/SendRequest.php`, `RequestsIndexRequest.php`, `SaveRequestTypeRequest.php` | |
| `Resources/RequestResource.php`, `RequestTypeResource.php` | |
| `routes.php` | |
| `app/Modules/Me/Controllers/MyRequestsController.php` | one's own |
| `app/Modules/Approvals/Contracts/RefusedWithReason.php`, `LimitsReassignment.php` | what a subject may ask of the engine |

Tests go in `tests/Feature/Requests/`, on a trait `RequestFixtures`.

---

### Task 1: What the engine gains

**Files:**
- Create: `Contracts/RefusedWithReason.php`, `Contracts/LimitsReassignment.php` in `app/Modules/Approvals`
- Modify: `Contracts/DecidedInPerson.php`, `Enums/StepResolver.php`, `Support/StepDefinition.php`, `Services/ApproverResolver.php`, `Services/ApprovalService.php`
- Test: `tests/Feature/Approvals/ApprovalSubmissionTest.php`, `ApprovalActingTest.php`, `ApprovalReassignmentTest.php`, with fakes in `Fakes/`

**Interfaces — Produces:**
- `interface RefusedWithReason {}`; `DecidedInPerson extends RefusedWithReason`. `act()` refuses a rejection with no note for either, 422 on `note`: «اكتب سبب الرفض.»
- `interface LimitsReassignment { public function refusalToReassign(ApprovalStep $step, Employee $to): ?string; }`, asked by `reassign()` after the engine's own rules, before anything is written.
- `StepResolver::ManagerOf = 4`, «مدير وحدة محددة»; `StepDefinition::managerOf(int $unitId): self`. A unit that is gone: «لا يمكن تقديم الطلب: الوحدة المحددة لم تعد موجودة.»; an empty post: the text `unitManager` gives today.

- [ ] **Step 1: Write the failing tests.** `test_a_subject_may_ask_for_a_reason_and_still_be_reassigned`: rejection with `''` and with `'  '`: 422 on `note`, the step still pending; `reassign()` succeeds. `test_a_subject_limits_whom_a_step_goes_to`: its text as the exception, no `approval_reassignments` row, the approver unchanged; for an allowed person it goes. `test_a_unit_named_by_id`: a unit with a null `code` resolves to its manager; vacant and deleted units give the texts above.
- [ ] **Step 2: Run them.** `php vendor/bin/phpunit tests/Feature/Approvals` — Expected: FAIL (interface, method not found).
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/Approvals tests/Feature/HR/Separations tests/Feature/Documents`. Expected: PASS.

---

### Task 2: The tables, the models and the permissions

**Files:**
- Create: the three enums, the two models, `database/migrations/Requests/2026_12_31_100000_create_administrative_requests_tables.php`
- Modify: `app/Providers/AppServiceProvider.php` (morph map), `app/Modules/Auth/Resources/AuditTargetStub.php`, `AuditLogDetailResource.php`, `app/Modules/Auth/Support/PermissionReach.php`, `database/seeders/PermissionSeeder.php`
- Test: `RequestFixtures.php`, `RequestTablesTest.php`, `tests/Feature/Auth/PermissionSeederTest.php`

**Interfaces — Produces:**
- `RequestKind: string`: `DataChange = 'data_change'`, `General = 'general'`; `oneAtATime(): bool`, true for `DataChange`.
- `RequestStatus: int`: `Pending`, `Approved`, `Rejected`, `Withdrawn` = 1…4; `label()`, `toArray()`.
- `AttachmentRule: int`: `None`, `Optional`, `Required` = 1…3; `label()`.
- `administrative_request_types`: `key` string 40 null unique, `name` string 100, `description` string 500 null, `route` json, `attachment` unsigned tiny, `is_active` boolean default true, `timestamps()`, `softDeletes()`. `route` is a list of `"manager"`, `"hr"` or `{"unit": id}`, in order.
- Rows the migration adds: `data_change`, «تعديل بيانات», `["hr"]`, optional; `general`, «طلب عام», `["manager", "hr"]`, optional.
- `administrative_requests`: `employee_id` → employees, `type_id` → types, `type_name` string 100, `details` json null, `text` string 2000 null, `status` unsigned tiny default 1, `decided_at` null, `timestamps()`. Indexes `(employee_id, status)`, `(status, id)`, `(type_id)`.
- `AdministrativeRequestType` (`HasAuditLog`, `SoftDeletes`): casts; `kind(): ?RequestKind`; `isBuiltIn(): bool`; `requests(): HasMany`; scope `active()`.
- `AdministrativeRequest` (`HasAuditLog`): `employee()` and `type()` with trashed, `approval(): MorphOne`, `attachments(): MorphMany`; scope `inState(RequestStatus)`.
- Morph aliases `administrative_request` «طلب إداري», audit values `['hr.requests.view']`; `administrative_request_type` «نوع طلب», `['auth.audit.view']`.
- `hr.requests.view` in `PermissionReach::ROW_SCOPED`; `hr.requests.types.manage` not.
- Fixtures: `company(): void` builds الإدارة العامة with المدير العام, the unit coded `HR` with its manager, and a unit with a manager and an employee, all with accounts, as `$this->gm`, `$this->hrManager`, `$this->manager`, `$this->staff` (`Employee`) and `$this->unit`; `as(Employee): User` acting; `typeOf(RequestKind): AdministrativeRequestType`; `addedType(array $with = []): AdministrativeRequestType`, active, `["hr"]`, no attachment, unless said; `send(Employee, AdministrativeRequestType, array $body = []): TestResponse` through the API; `decide(AdministrativeRequest, Employee $by, bool $approve, ?string $note = null): TestResponse` through the approvals' endpoints; `reader(ScopeType $scope = ScopeType::Company, ?int $unitId = null, array $extra = []): User` acting, with `hr.requests.view`.

- [ ] **Step 1: Write the failing tests.** `PermissionSeederTest`: `TOTAL = 63`, the two in their sorted places. `RequestTablesTest`: the two built-in types exactly as above; a second row with the same `key` refused by the database.
- [ ] **Step 2: Run them.** `php vendor/bin/phpunit tests/Feature/Requests tests/Feature/Auth` — Expected: FAIL.
- [ ] **Step 3: Implement.** The migration writes its rows with the query builder, not the models.
- [ ] **Step 4: Run again, with** `tests/Feature/Shared/MorphMapTest.php`. Expected: PASS, `AuditTargetStubTest` included.

---

### Task 3: Who is asked, and sending

**Files:**
- Create: `Support/RequestRoute.php`, `Services/RequestTypes.php` (`offeredTo` alone), `Services/RequestSending.php`, `Exceptions/RequestException.php`, `Requests/SendRequest.php`, `app/Modules/Me/Controllers/MyRequestsController.php`
- Modify: `AdministrativeRequest.php` (`Approvable`, without outcomes yet), `app/Modules/Me/routes.php`
- Test: `RequestRouteTest.php`, `SendRequestTest.php`

**Interfaces — Produces:**
- `RequestRoute::for(AdministrativeRequestType $type, Employee $requester): ApprovalRoute`, `sequential(RejectionPolicy::Ends, …)`. When every step resolves to the requester it is one step instead: المدير العام, or HR's manager when the requester is المدير العام.
- `RequestRoute::offers(AdministrativeRequestType $type, Employee $requester): bool`, false only for المدير العام and a route of `"manager"` alone.
- `RequestTypes::offeredTo(Employee): Collection`, active, built-in first, then by name.
- `GET /api/me/requests/types`: `[{id, key, name, description, attachment: {value, label}, form: 'data_change'|'text', waiting: bool}]`. `waiting` is true when one of theirs is undecided and the kind takes one at a time. Task 5 adds what the data form needs.
- `POST /api/me/requests` (multipart): `type_id`, `text`, `changes[…]`, `attachments[]`. **201**, «أُرسل طلبك.»
- `RequestSending::send(Employee $employee, User $by, AdministrativeRequestType $type, ?string $text, array $changes, array $files): AdministrativeRequest`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_nobody_decides_their_own(): void
{
    $this->company();
    $change = ['changes' => ['phone' => '0944000111']];
    $own = $this->addedType(['name' => 'طلب مستودع', 'route' => [['unit' => $this->unit->id]]]);

    // Who is asked, in order, the skipped left out.
    foreach ([
        [$this->staff, $this->typeOf(RequestKind::General), ['text' => 'نص الطلب'], [$this->manager, $this->hrManager]],
        [$this->staff, $this->typeOf(RequestKind::DataChange), $change, [$this->hrManager]],
        [$this->hrManager, $this->typeOf(RequestKind::DataChange), $change, [$this->gm]],
        [$this->hrManager, $this->typeOf(RequestKind::General), ['text' => 'نص الطلب'], [$this->gm]],
        [$this->gm, $this->typeOf(RequestKind::DataChange), $change, [$this->hrManager]],
        [$this->gm, $this->typeOf(RequestKind::General), ['text' => 'نص الطلب'], [$this->hrManager]],
        [$this->manager, $own, ['text' => 'نص الطلب'], [$this->gm]],
    ] as [$from, $type, $body, $asked]) {
        $id = $this->send($from, $type, $body)->assertCreated()->json('data.id');

        $this->assertSame(
            array_map(static fn (Employee $one): int => $one->id, $asked),
            AdministrativeRequest::findOrFail($id)->approval->steps->filter->isPending()->pluck('approver_id')->values()->all(),
        );
    }
}
```

| Test | Asserts |
|---|---|
| `test_what_is_offered` | the two built-in first, then HR's by name; one switched off or deleted absent; a type of `["manager"]` offered to staff and not to المدير العام, whose sending it by id is 422 |
| `test_a_text_is_required` | general and added: `text` missing, blank or over 2000: 422 on it; `changes` sent with them: 422 |
| `test_attachments_by_the_type` | none: any file 422 «هذا الطلب لا يقبل مرفقات.»; required without one: 422 «يجب إرفاق ملف.»; optional: both; leave's limits (five, 10 MB, PDF or image) |
| `test_an_empty_post_refuses` | HR's post empty, and its manager without an active account: 422 with the engine's text; no row, no file left on the disk |
| `test_who_may_send` | موقوف: 422 as leave; an account with no employee: 403; a type that is off or deleted: 422 on `type_id` «هذا النوع من الطلبات غير متاح الآن.» |
| `test_the_approver_is_told` | «طلب عام جديد» over «{name} أرسل طلباً.», the request as reference; the line in «الموافقات» is «{type_name}: {name}» over the first 80 characters of the text |

- [ ] **Step 2: Run them.** Expected: FAIL (404).
- [ ] **Step 3: Implement.** `RequestRoute` asks `ApproverResolver` who each step is, so a vacant post is refused in the engine's words. Sending follows `LeaveRequestService::file()`: lock the employee, re-read the type, create, store, submit; a throw deletes the files. The files' rules are leave's `AttachmentRules`, as the tasks and the evaluation use them.
- [ ] **Step 4: Run** `tests/Feature/Requests tests/Feature/Me`. Expected: PASS.

---

### Task 4: Deciding

**Files:**
- Create: `Services/RequestOutcome.php`, `Support/RequestReach.php`
- Modify: `AdministrativeRequest.php` (`RefusedWithReason`, `LimitsReassignment`, `RestrictsApprovalVisibility`), `app/Shared/Support/NotificationEventCatalogue.php`, `AuditLogDetailResource.php`
- Test: `DecideRequestTest.php`, `RequestApprovalVisibilityTest.php`

**Interfaces — Produces:**
- `RequestOutcome::decided(AdministrativeRequest, Approval): void`: the state and `decided_at`; what the kind does (nothing yet); the message.
- Notifications, to the employee, after the commit, the request as reference:

| Type, title | Body |
|---|---|
| `request.approved` «تمت الموافقة على طلبك» | «{type_name}.», and with a note «{type_name}. {note}» |
| `request.rejected` «رُفض طلبك» | «{type_name}: {note}» |

- `mayReadApprovalsWithoutBeingParty(User): bool`: `hr.requests.view` company-wide (R3).
- `RequestReach::auditPermissions(AuditLog): array<string>`: `['hr.requests.view']` for a row of these requests' approvals, steps, reassignments and attachments; `[]` for any other.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_the_employee_hears_the_answer` | the manager approves: no message, still قيد الاعتماد; HR approves with a note: معتمد, one message with it; a refusal at either step: مرفوض, its reason in the message |
| `test_a_refusal_says_why` | 422 on `note` with none; nothing decided |
| `test_withdrawing` | before any decision: مسحوب, nobody told; after the manager's: 422 |
| `test_whom_hrs_step_goes_to` | R4: another manager 422 with its text; المدير العام and a new HR manager: accepted; the direct manager's step and an added type's: anyone the engine lets |
| `test_the_general_list_does_not_show_them` | `approvals.view` alone: absent from `/api/approvals` and 403 on one; with `hr.requests.view` company-wide: both; over one unit: neither; a party always |
| `test_the_audit_log_keeps_them` | `auth.audit.view`, `viewValues`, `approvals.view` and `leave.requests.view` together: no values on the request, its approval, step, reassignment or file; with `hr.requests.view` company-wide: values; a leave's rows as before |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The final note is that of the last decided step.
- [ ] **Step 4: Run** `tests/Feature/Requests tests/Feature/Approvals tests/Feature/Auth tests/Feature/Shared`. Expected: PASS.

---

### Task 5: Changing one's data

**Files:**
- Create: `Support/DataChange.php`
- Modify: `SendRequest.php`, `RequestSending.php`, `RequestTypes.php`, `RequestOutcome.php`, `AdministrativeRequest.php` (`canBeApproved()`, the summary)
- Test: `DataChangeTest.php`

**Interfaces — Produces:**
- `DataChange::FIELDS`: field → label: الهاتف، هاتف آخر، محافظة الإقامة، العنوان، الحالة الاجتماعية، عدد الزوجات، عدد الأبناء، عدد البنات.
- `DataChange::rules(): array`, those of `EmployeeRequest` for the same fields, taken from one place that both read.
- `DataChange::of(Employee $employee, array $sent): array<string, array{from: mixed, to: mixed}>`, only what differs; adds `wives_count` → 0 when the marital status becomes other than متزوج and there were any.
- `DataChange::refusal(Employee $employee, array $changes): ?string`, `EmployeeClassificationGuard`'s words for the record as it would be.
- `details` is `{"changes": {…}}` in that shape.
- `GET /api/me/requests/types`, on `data_change`: `current: {field: value}` for the eight, and `options: {governorates, marital_statuses}` as `[{value, label}]`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_only_what_was_asked_is_written(): void
{
    $this->company();
    $this->staff->update(['phone' => '0933000111', 'address' => 'دمشق', 'sons_count' => 1]);
    $request = AdministrativeRequest::findOrFail(
        $this->send($this->staff, $this->typeOf(RequestKind::DataChange), ['changes' => ['phone' => ' 0944000111 ', 'sons_count' => 1]])
            ->assertCreated()->json('data.id'),
    );
    $this->assertSame(['changes' => ['phone' => ['from' => '0933000111', 'to' => '0944000111']]], $request->details);
    $this->assertSame('0933000111', $this->staff->fresh()->phone);

    $this->staff->update(['address' => 'حلب']);   // HR, meanwhile
    $this->decide($request, $this->hrManager, true)->assertOk();

    $after = $this->staff->fresh();
    $this->assertSame(['0944000111', 'حلب', 1], [$after->phone, $after->address, $after->sons_count]);
}
```

| Test | Asserts |
|---|---|
| `test_what_may_be_asked` | nothing changed: 422 on `changes` «لم تغيّر شيئاً.»; `email`, `national_id`, `salary`: 422; `text` optional, kept as the employee's note; each field's own rule |
| `test_wives_follow_the_marital_status` | متزوج with one wife asks for أرمل: `wives_count` 1 → 0 in the request, and written; عازب asks for two wives: 422; عازب asks for متزوج and one: 201 |
| `test_the_record_moved_meanwhile` | the same phone changed by HR: approval writes the one asked for; the marital status changed so that it contradicts: 422 with the guard's words, the request still waiting and the record as HR left it |
| `test_one_change_at_a_time` | a second while one waits: 409 «لديك طلب من هذا النوع بانتظار القرار.», no file left; after a decision or a withdrawal: 201; general requests: as many as wished |
| `test_the_approver_needs_no_permission` | an HR manager with no role: written, and the employee's audit row names their account |
| `test_a_refusal_writes_nothing` | the record as it was |
| `test_the_summary` | «تعديل بيانات: {name}» over «الهاتف، العنوان» |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** `canBeApproved()` and the write both hold the employee's lock and read the record after it.
- [ ] **Step 4: Run** `tests/Feature/Requests tests/Feature/HR`. Expected: PASS.

---

### Task 6: Reading them

**Files:**
- Create: `Controllers/RequestController.php`, `Services/RequestPage.php`, `Requests/RequestsIndexRequest.php`, `Resources/RequestResource.php`, `routes.php`
- Modify: `RequestReach.php`, `MyRequestsController.php`, `app/Modules/Me/routes.php`
- Test: `ReadRequestTest.php`, `RequestPageTest.php`

**Interfaces — Produces:**
- `RequestReach::mayRead(User, AdministrativeRequest): bool`: the person themself, whoever holds a step, or `hr.requests.view` over their current unit.
- `GET /api/requests/{request}`: `{id, type: {id, key, name}, state: {value, label}, employee: EmployeeStub, text, changes: [{field, label, from, to, now, moved}]|null, attachments: [{id, name, mime_type, size}], approval: ApprovalResource, sent_at, decided_at, can: {decide, withdraw}}`. `from`, `to` and `now` are `{value, label}`. `now` and `moved` only while it waits, and null afterwards.
- `GET /api/requests/{request}/attachments/{attachment}`, streamed, bound to its request.
- `GET /api/requests`, `permission:hr.requests.view`: `state` (`pending` by default, `approved`, `rejected`, `withdrawn`), `type_id`, `department_id`, `search`, `per_page`. Waiting ones oldest first, the others newest first. A row: `{id, type, state, employee, summary, waiting_with: [names], sent_at, decided_at}`. `meta.counts` has the four, under the same filters but `state`; `meta.types` all types `{id, name}`, those off or deleted but used included.
- `GET /api/me/requests`: one's own as the full request, newest first, paged; `state` as above, all by default.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_who_reads_it_follows_the_unit` | the person, each approver before and after deciding, a holder over the unit: 200; another manager, a holder elsewhere, `approvals.view` alone: 403; after a transfer, the new unit's holder 200 and the old one's 403 |
| `test_before_and_after` | labels for the governorate and marital status; `moved` true with today's value when HR changed it; both null once decided |
| `test_the_page` | each state, the four counts, each filter, the order, `waiting_with` at each step; one's own is there, as any other |
| `test_the_page_asks_a_fixed_number_of_queries` | 2 rows and 12 |
| `test_a_file` | streamed to whoever reads it, 403 to others, 404 for another request's |
| `test_mine_are_mine` | nobody else's; `can.withdraw` until the first decision |
| `test_the_contract_of_the_resources` | the exact keys of the row and of the request |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** One route binding, `request` → `AdministrativeRequest`, named so as not to meet the HTTP request in a controller's arguments: `{administrativeRequest}` in the route file.
- [ ] **Step 4: Run** `tests/Feature/Requests tests/Feature/Shared`. Expected: PASS, `PaginationContractTest` and `CachedRoutesTest` included.

---

### Task 7: The types HR manages

**Files:**
- Create: `Controllers/RequestTypeController.php`, `Requests/SaveRequestTypeRequest.php`, `Resources/RequestTypeResource.php`
- Modify: `RequestTypes.php`, `routes.php`
- Test: `RequestTypesTest.php`

**Interfaces — Produces:** all with `permission:hr.requests.types.manage`.
- `GET /api/requests/types`: `[{id, key, name, description, route: [{kind: 'manager'|'hr'|'unit', unit: {id, name}|null, label}], attachment, is_active, built_in, used, problem}]`. `problem` is null, «الوحدة لم تعد موجودة.» or «لا مدير لوحدة «{name}».»
- `POST`, `PATCH /{type}`: `name`, `description`, `route`, `attachment`, `is_active`. For a built-in one, `description` and `is_active` only; any other key: 422 «لا يتغيّر في الأنواع الأساسية إلا الشرح والتفعيل.»
- `DELETE /{type}`: a used one is switched off and says so, as the warning types; a built-in one: 422 «لا يُحذف نوع أساسي.»

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_adding_one` | 201, and offered to staff at once; its request goes to whom `route` names |
| `test_what_a_type_needs` | `name` missing, over 100, or already used by a live type, a built-in one included: 422; `route` empty, over three, with an unknown entry, a deleted unit or the same entry twice: 422 on `route` |
| `test_a_built_in_type` | explanation and switching off saved; `name` or `route`: 422, nothing saved |
| `test_what_was_sent_is_not_changed` | renamed, rerouted, set to require a file and switched off while one waits: its `type_name` and approvers as they were, decided as usual; a new sending meets the new rules |
| `test_deleting` | unused: gone; used: `is_active` false, the message says so, its requests still read |
| `test_a_unit_that_is_gone` | `problem` for a dissolved unit and for an empty post; sending is refused by the engine's text |
| `test_who_may` | without the permission, or with it over one unit alone: 403 on each |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/Requests`. Expected: PASS.

---

### Task 8: When someone leaves

**Files:**
- Modify: `app/Modules/HR/Services/SeparationClosing.php`, `HandoverList.php`, `RequestOutcome.php`
- Test: `tests/Feature/HR/Separations/CloseSeparationsTest.php`, `HandoverListTest.php`

**Interfaces — Produces:** `own_requests` gains `requests: int`. Records closed before this keep their snapshot without it.

- [ ] **Step 1: Write the failing tests.** `test_what_they_had_asked_is_closed` in `CloseSeparationsTest`: a general request the manager has approved and HR has not: مسحوب, its open step «أُغلقت بانتهاء خدمة مقدِّم الطلب», no message to the person, `handover.own_requests.requests` 1. `HandoverListTest`: the count in each of its three expectations; a request waiting for the leaver as approver counts in `approvals`.
- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/HR/Separations tests/Feature/Requests`. Expected: PASS.

---

### Task 9: The contract with the clients, the engines, the whole suite

**Files:**
- Modify: `docs/API_DOCUMENTATION.md` (§2 the two permissions; §6 notifications and aliases; §8.10 the new count; §10; §15 the two contracts, resolver 4 and R3; a new §24 الطلبات الإدارية), `docs/APPROVALS_ENGINE_DESIGN.md` (the three additions), `postman/Alraqi-ERP.postman_collection.json` (new folder `Administrative requests`; its variables untouched), `docs/START_HERE.md` §2 and §10, the spec (status, and a §14 with R1–R8)

- [ ] **Step 1: Write the documentation.** Each endpoint: who, parameters, a real answer taken from a test, every refusal with its text.
- [ ] **Step 2: Check it.** Every route of `php artisan route:list --path=requests` that is new is in the doc and in Postman; the JSON parses; the collection's `variable` block is byte for byte as before.
- [ ] **Step 3: The migration and the new tests on MySQL 8 and MariaDB,** on throwaway databases, never `raqi_erp`. Expected: they run, and `tests/Feature/Requests` passes on both. There too, with two connections: two data changes sent at once, one 201 and one 409; an approval against a withdrawal, one winning; an approval against HR's edit of the same employee, both finishing with both kept.
- [ ] **Step 4: The whole suite,** in parallel parts, and `php vendor/bin/pint --test`. Expected: no failure: the 2,990 earlier tests and the new ones.
- [ ] **Step 5: One independent review** of the whole change against the spec and the Review Focus, by a fresh reviewer; its findings settled test-first.

---

## Left for later parts

- **Part 2:** شهادة عمل and استقالة, with their own approval door, the template's choice on the type, and the two new template values.
- **Part 3, the dashboard,** and **part 4, the app.** Until they are built, HR can see and decide these in «الموافقات», but the app offers no way to send one.
- Running the migration and the seeder on `raqi_erp`, and granting the two permissions, wait for the owner's word.
