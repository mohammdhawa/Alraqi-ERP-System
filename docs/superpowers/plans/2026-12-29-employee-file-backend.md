# The employee file, part 1 — backend — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR puts papers on an employee's record and reviews those employees send; required papers, what is missing and what expires are readable through the API, with reminders.

**Architecture:** `employee_documents` stays the record and holds only papers HR added or accepted. An employee's upload is a row of `employee_paper_uploads`; accepting it creates the record's row over the same file. One class decides who reads which type (`PaperReach`), one writes the record (`EmployeePapers`), one runs the waiting list (`PaperUploads`), one works out what is missing (`RequiredPapers`).

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-29-employee-file-design.md` (approved 2026-12-29), all but §11. Base: `main` at `6ba523b`; work on a new branch `employee-file`.

**Commits:** the owner decides them. No task commits; each ends with its tests green and Pint clean.

## Global Constraints

- "The record holds only papers HR has put there or accepted." Nothing waiting or rejected is ever a row of `employee_documents`. (§1.1, §1.3)
- "**Nobody decides their own paper, or adds, edits or removes papers on their own record.**" (§5 rule 2) The administrator included.
- "**the identity card and passport also need `viewIdentity`**, for the list and for the file." Contract, the two decisions and Sham Cash need `viewSalary`, as today. (§8)
- New types: جواز السفر = 13, شهادة خبرة = 14, شهادة دورة = 15. (§4)
- A file: PDF, JPG or PNG, up to 10 MB (10240 KB). At most 20 waiting per person. (§4, §5)
- "A paper is valid **through** its expiry date and is «منتهية» from the next day." Expiring means within 30 days. Dates are company dates (`AttendanceCalendar::today()`). (§7)
- A rejected upload's file is deleted after 30 days, a withdrawn one's at once; the row stays. (§5 rule 5)
- Files on the private disk under `employee-documents/{employee}`, names the server chooses, streamed `private, no-store`; a failed save leaves no file. (§9)
- "Timestamps that are not nullable use `useCurrent()`." (§9)
- `API_BUILD_STANDARD.md`: thin controllers with `ApiRespond`, services, form requests, resources, Arabic messages, `audit` middleware, `permission:` before `can:`, fixed query counts on lists, Pint clean.
- `app/Modules/Me/routes.php`: no route takes someone else's id; another's row is a 404.
- Never run `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` or `schema:dump`; the owner's `raqi_erp` is not touched.

## Decisions this plan makes (E1–E11)

- **E1 — The own-paper rule lives in the services**, not in a policy: `Gate::before` lets the administrator past every policy.
- **E2 — `scopeReadableWithout()` takes what the caller lacks:** `readableWithout(bool $salary = true, bool $identity = true)`. With no arguments it hides both, so a forgotten argument hides too much, never too little.
- **E3 — Replacing.** Adding a one-copy paper sets the current one's `replaced_by_id`. Removing a paper hands what it replaced to what replaced it (`replaced_by_id = removed.replaced_by_id`), so removing the newest makes the previous current, and removing a middle one keeps the chain.
- **E4 — A type may be corrected** only on a paper outside any chain, and not into a one-copy type that already has a current paper: **422**.
- **E5 — Previous copies** (`?previous=1`, and their files) need `hr.papers.manage` over the employee: **403** otherwise.
- **E6 — The review list leaves out the reader's own uploads** and the types they may not read; HR's morning count is the same query.
- **E7 — `paper-status` is computed in memory, then paged.** The company is about 250 people and the states are never stored (§6). It lists only employees with something to show. *Missing* and *waiting* come from the required list; *expired* and *expiring* from every current paper, required or not.
- **E8 — A required line's titles** are saved through the model and logged with `AuditLogService::log()`, since a pivot has no audit of its own.
- **E9 — The reminder columns are written without the audit trail:** they are bookkeeping, not a change to the paper. They are set before the message is sent, so a failure can lose a reminder but never repeat one every morning.
- **E10 — Notices** to the employee point at the upload (accepted, rejected) or the paper (expiring, expired); HR's two point at nothing and name nobody.
- **E11 — An issue date is not in the future.** An expiry date in the past is accepted: HR files old papers, and the paper then reads as expired.

## Review Focus

- **An identity or pay paper leaking by a side door**: the review list, its file, `paper-status`, HR's counts, `required-papers`. Expected: absent without the reach. Task 5 `test_hidden_types_are_absent_from_the_review_list`, Task 6 `test_the_status_hides_what_the_reader_may_not_read`, Task 7 `test_hr_counts_only_what_they_read`.
- **A decision made on a stale screen**: accepting what was withdrawn, rejected or accepted meanwhile. Expected: 409, no second row, no lost file. Task 5 `test_the_first_decision_stands`.
- **Deleting a file the record still points at**: the 30-day clean-up, a withdrawal, a removed paper. Task 7 `test_only_a_rejected_uploads_file_is_deleted`.
- **An employee moved to another division while a paper waits**: today's unit decides who reviews it. Task 5 `test_a_scoped_reviewer_follows_todays_unit`.
- **Two one-copy papers accepted one after the other from a double tap.** Expected: exactly one current. Task 3 `test_a_one_copy_paper_replaces_the_current_one`.

## File structure

| File | Responsibility |
|---|---|
| `app/Modules/HR/Enums/EmployeeDocumentType.php` | what each type is: gates, one copy, who may add it, whether it needs a title |
| `app/Modules/HR/Enums/PaperUploadStatus.php`, `PaperState.php` | an upload's status; a required paper's state |
| `app/Modules/HR/Support/PaperDetails.php`, `PaperReach.php` | the details of a paper; who reads which type |
| `app/Modules/HR/Services/PaperFiles.php` | store, stream and delete a file |
| `app/Modules/HR/Services/EmployeePapers.php` | the record: add, correct, remove |
| `app/Modules/HR/Services/PaperUploads.php` | send, withdraw, accept, reject, the review query |
| `app/Modules/HR/Services/RequiredPapers.php`, `PaperStatusList.php` | the required list and states; the status page |
| `app/Modules/HR/Services/PaperNotifier.php`, `PaperReminders.php` | the messages; the morning |

---

### Task 1: The types, and the identity gap closed

**Files:**
- Modify: `app/Modules/HR/Enums/EmployeeDocumentType.php`, `app/Modules/HR/Models/EmployeeDocument.php`, `app/Modules/HR/Controllers/FiledDocumentController.php`
- Create: `app/Modules/HR/Support/PaperReach.php`
- Test: `tests/Unit/HR/EmployeeDocumentTypeTest.php`, `tests/Feature/Documents/FiledDocumentsTest.php`

**Interfaces:**
- Produces, on `EmployeeDocumentType`: cases `Passport = 13`, `ExperienceCertificate = 14`, `CourseCertificate = 15`; `readsThroughIdentity(): bool` (1, 2, 13); `hasOneCopy(): bool` (1, 2, 4, 5, 6, 13); `needsTitle(): bool` (3, 8, 14, 15); static `fromEmployee(): list<self>` (1, 2, 3, 4, 6, 8, 13, 14, 15); static `fromHr(): list<self>` (all but 5).
- Produces: `EmployeeDocument::scopeReadableWithout(Builder $query, bool $salary = true, bool $identity = true): void` (E2).
- Produces: `PaperReach::mayRead(User $user, EmployeeDocumentType $type, ?int $departmentId): bool`; `PaperReach::readable(Builder $papers, User $user): Builder` for a query over many employees, on any table with `type` and an `employee` relation.

- [ ] **Step 1: Write the failing tests**

In `EmployeeDocumentTypeTest`, the counts become 15 and `isDefined(16)` false; `test_the_salary_types` expects `readableWithout()` → `[3, 5, 6, 8, 11, 12, 14, 15]`, `readableWithout(salary: true, identity: false)` → `[1, 2, 3, 5, 6, 8, 11, 12, 13, 14, 15]`. Add:

```php
public function test_what_each_type_is(): void
{
    $values = static fn (array $types): array => array_map(static fn (EmployeeDocumentType $t): int => $t->value, $types);
    $where = static fn (string $is): array => $values(array_values(array_filter(EmployeeDocumentType::cases(), static fn ($t) => $t->{$is}())));

    $this->assertSame([1, 2, 13], $where('readsThroughIdentity'));
    $this->assertSame([1, 2, 4, 5, 6, 13], $where('hasOneCopy'));
    $this->assertSame([3, 8, 14, 15], $where('needsTitle'));
    $this->assertEqualsCanonicalizing([1, 2, 3, 4, 6, 8, 13, 14, 15], $values(EmployeeDocumentType::fromEmployee()));
    $this->assertNotContains(5, $values(EmployeeDocumentType::fromHr()));
    $this->assertCount(14, EmployeeDocumentType::fromHr());
}
```

In `FiledDocumentsTest`:

```php
public function test_identity_papers_need_the_identity_reach(): void
{
    $employee = Employee::factory()->create();
    $front = $this->row($employee, EmployeeDocumentType::IdFront);
    $passport = $this->row($employee, EmployeeDocumentType::Passport);
    $url = "/api/hr/employees/{$employee->id}/filed-documents";

    $this->actingAsUserWithPermissions(['hr.employees.view', 'hr.employees.viewSalary']);
    $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson("{$url}/{$front->id}/file")->assertForbidden();
    $this->getJson("{$url}/{$passport->id}/file")->assertForbidden();

    $this->actingAsUserWithPermissions(['hr.employees.view', 'hr.employees.viewIdentity']);
    $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 2);
    $this->getJson("{$url}/{$passport->id}/file")->assertOk();
}
```

- [ ] **Step 2: Run them.** `php vendor/bin/phpunit tests/Unit/HR/EmployeeDocumentTypeTest.php tests/Feature/Documents/FiledDocumentsTest.php` — Expected: FAIL (undefined case `Passport`).
- [ ] **Step 3: Implement the interfaces above.** `PaperReach` reads `RequestRowScopes::forUser()` for `EmployeeResource::VIEW_SALARY` and `VIEW_IDENTITY`. `readable()` adds, for each gate not unrestricted, "the type is not gated, **or** the employee's `department_id` is among the units covered". `FiledDocumentController` uses it for both reads and keeps its refusal text.
- [ ] **Step 4: Run again.** Expected: PASS. Then every test naming the table: `php vendor/bin/phpunit tests/Feature/Documents tests/Feature/Me` — Expected: PASS.

---

### Task 2: Tables, models and the permission

**Files:**
- Create: `database/migrations/2026_12_30_090000_add_paper_columns_to_employee_documents.php`, `…_090100_create_employee_paper_uploads_table.php`, `…_090200_create_employee_paper_requirements_tables.php`
- Create: `app/Modules/HR/Models/EmployeePaperUpload.php`, `EmployeePaperRequirement.php`, `app/Modules/HR/Enums/PaperUploadStatus.php`
- Modify: `EmployeeDocument.php`, `Employee.php`, `app/Providers/AppServiceProvider.php` (morph map), `AuditTargetStub.php`, `AuditLogDetailResource.php`, `PermissionReach.php`, `database/seeders/PermissionSeeder.php`
- Test: `tests/Feature/HR/Papers/PaperTablesTest.php`, `tests/Feature/Auth/PermissionSeederTest.php`

**Interfaces — Produces:**
- `PaperUploadStatus: int { Waiting = 1; Accepted = 2; Rejected = 3; Withdrawn = 4 }` with `label()`: بانتظار المراجعة، مقبولة، مرفوضة، مسحوبة.
- `EmployeeDocument`: columns of §9; `scopeCurrent(Builder)` (`replaced_by_id` null); `isManageable(): bool` (no `document_id`, not the personal photo); `replaces(): HasMany`.
- `EmployeePaperUpload` (`HasAuditLog`, no soft delete): `employee()`, `uploader()`, `decider()`, `paper()`; `scopeWaiting(Builder)`.
- `EmployeePaperRequirement` (`HasAuditLog`): `type`, `for_everyone`, `jobTitles(): BelongsToMany`.
- `Employee::paperUploads(): HasMany`.
- Morph aliases `employee_paper_upload` («ورقة مرسلة»), `employee_paper_requirement` («ورقة مطلوبة»). Audit values: `['hr.papers.manage']` for both.
- Permission `hr.papers.manage`, «إدارة أوراق الموظفين», in the `hr` group and in `PermissionReach::ROW_SCOPED`; no role is given it.

- [ ] **Step 1: Write the failing tests.** `PermissionSeederTest`: `TOTAL = 59`, `'hr.papers.manage'` between `hr.job_titles.view` and `hr.warning_types.manage`, and a docblock line. `PaperTablesTest`:

```php
public function test_existing_rows_are_current_and_complete_nothing(): void
{
    $row = EmployeeDocument::create(['employee_id' => Employee::factory()->create()->id, 'type' => EmployeeDocumentType::Cv, 'file_path' => 'x.pdf']);

    $this->assertTrue(EmployeeDocument::query()->current()->whereKey($row->id)->exists());
    $this->assertNull($row->fresh()->issuer);
    $this->assertTrue($row->isManageable());
}

public function test_a_type_is_required_once(): void
{
    EmployeePaperRequirement::create(['type' => EmployeeDocumentType::Passport, 'for_everyone' => true]);
    $this->expectException(QueryException::class);
    EmployeePaperRequirement::create(['type' => EmployeeDocumentType::Passport, 'for_everyone' => true]);
}
```

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Columns exactly as §9. Foreign keys: `employee_id` cascade; `uploaded_by`, `decided_by`, `employee_document_id`, `replaced_by_id` null on delete; pivot both cascade, unique pair. Name the pivot's keys by hand: the generated names pass MySQL's 64 characters.
- [ ] **Step 4: Run** the two files, `--filter=MorphMapTest` and `--filter=AuditTargetStubTest`. Expected: PASS.

---

### Task 3: HR adds, corrects and removes

**Files:**
- Create: `PaperDetails.php`, `PaperFiles.php`, `EmployeePapers.php`, `app/Modules/HR/Exceptions/PaperException.php`, `app/Modules/HR/Requests/StorePaperRequest.php`, `UpdatePaperRequest.php`, `RemovePaperRequest.php`
- Modify: `FiledDocumentController.php`, `FiledDocumentResource.php`, `EmployeePolicy.php`, `app/Modules/HR/routes.php`
- Test: `tests/Feature/HR/Papers/RecordPapersTest.php`, trait `tests/Feature/HR/Papers/PaperFixtures.php`

**Interfaces — Produces:**
- `final readonly class PaperDetails(EmployeeDocumentType $type, ?string $title, ?string $issuer, ?string $issuedAt, ?string $expiresAt)`; `titleOrLabel(): string`.
- `PaperFiles::DISK = 'local'`; `store(UploadedFile, Employee): array{path, original_name, mime_type, size_bytes}`; `delete(?string ...$paths): void`; `stream(string $path, ?string $mime): StreamedResponse` (404 when gone).
- `EmployeePapers::add(Employee, PaperDetails, UploadedFile, User $by, ?int $replacesId = null): EmployeeDocument`
- `EmployeePapers::file(Employee, PaperDetails, array $file, ?int $uploadedBy, ?int $replacesId = null): EmployeeDocument` — the row alone, inside the caller's transaction, after locking the employee's row; Task 5 uses it.
- `EmployeePapers::correct(EmployeeDocument, PaperDetails, User $by): EmployeeDocument`, `remove(EmployeeDocument, string $reason, User $by): void`
- `EmployeePapers::refuseOwn(Employee, User): void` — 403 «أوراقك ترسلها من تطبيق الموظف، ويراجعها شخص آخر.» (E1)
- `PaperException` as `TaskException`: 422 by default, `forbidden()` 403, `conflict()` 409.
- `EmployeePolicy::managePapers(User, Employee): Response` on `hr.papers.manage`.
- Fixtures: `papersUser(array $extra = []): User` (an employee's account with `hr.employees.view`, `hr.papers.manage` and `$extra`, acting), `pdf(string $name = 'ورقة.pdf', int $kb = 100): UploadedFile`, `paper(Employee, EmployeeDocumentType, array $extra = []): EmployeeDocument`.

**Routes** (`permission:hr.papers.manage`, `can:managePapers,employee`, scoped bindings): `POST …/filed-documents` (multipart: `file`, `type`, `title`, `issuer`, `issued_at`, `expires_at`, `replaces_id`) 201 «تمت إضافة الورقة.»; `PATCH …/{document}` «تم حفظ التعديل.»; `DELETE …/{document}` with `reason` (5–1000 characters) «أُزيلت الورقة من الملف.»

- [ ] **Step 1: Write the failing tests**

```php
public function test_hr_adds_a_paper(): void
{
    $employee = Employee::factory()->create();
    $this->papersUser();

    $id = $this->post("/api/hr/employees/{$employee->id}/filed-documents", [
        'file' => $this->pdf(), 'type' => 14, 'title' => 'مهندس موقع', 'issuer' => 'شركة البناء', 'issued_at' => '2024-05-01',
    ], ['Accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('data.issuer', 'شركة البناء')->assertJsonPath('data.manageable', true)->json('data.id');

    $row = EmployeeDocument::findOrFail($id);
    Storage::disk('local')->assertExists($row->file_path);
    $this->assertStringStartsWith("employee-documents/{$employee->id}/", $row->file_path);
}

public function test_a_one_copy_paper_replaces_the_current_one(): void
{
    $employee = Employee::factory()->create();
    $by = $this->papersUser(['hr.employees.viewIdentity']);
    $papers = app(EmployeePapers::class);
    $details = new PaperDetails(EmployeeDocumentType::Passport, null, null, null, '2030-01-01');

    $first = $papers->add($employee, $details, $this->pdf(), $by);
    $second = $papers->add($employee, $details, $this->pdf(), $by);
    $third = $papers->add($employee, $details, $this->pdf(), $by);

    $this->assertSame([$third->id], $employee->documents()->current()->pluck('id')->all());
    $papers->remove($second, 'أُضيفت بالخطأ', $by);
    $this->assertSame($third->id, $first->fresh()->replaced_by_id);
    $papers->remove($third, 'أُضيفت بالخطأ', $by);
    $this->assertSame([$first->id], $employee->documents()->current()->pluck('id')->all());
    Storage::disk('local')->assertExists($third->file_path);
}
```

And, one test each:

| Test | Asserts |
|---|---|
| `test_nobody_writes_on_their_own_record` | store, patch and delete are 403 with the `refuseOwn` text, for a holder **and** for an administrator with an employee |
| `test_a_type_the_caller_may_not_read_is_refused` | passport without `viewIdentity`, contract without `viewSalary`: 403 on store, and on a PATCH to or from that type |
| `test_the_details_are_checked` | 422 on `title` for type 14 without one, `expires_at` before `issued_at`, `issued_at` tomorrow, type 5, type 99, a `.docx`, 10241 KB |
| `test_a_renewal_of_another_type_names_what_it_replaces` | type 8 with `replaces_id` replaces it; another employee's, another type's or a previous copy's id: 422 on `replaces_id` |
| `test_a_type_is_corrected_only_outside_a_chain` | E4's two refusals, and one allowed |
| `test_what_the_documents_module_filed_cannot_be_touched` | a row with `document_id`, and the photo: PATCH and DELETE 422 «لا تُعدَّل هذه الورقة من هنا.»; `manageable` false |
| `test_previous_copies_are_for_managers` | default list shows current only; `?previous=1` the replaced; without `hr.papers.manage` `?previous=1` and a previous copy's file are 403 (E5) |
| `test_another_divisions_employee_is_refused` | a unit-scoped holder: 403 on all three |
| `test_a_failed_save_leaves_no_file` | a `creating` listener that throws: no file under `employee-documents` |
| `test_removal_keeps_the_reason` | soft-deleted, `removal_reason` saved, an audit row for it |

- [ ] **Step 2: Run them.** Expected: FAIL (404/405).
- [ ] **Step 3: Implement.** `FiledDocumentResource` gains `issuer`, `expires_at`, `expiry` (`null`, `expiring`, `expired`), `manageable`, `previous`. Changing `expires_at` clears both reminder columns.
- [ ] **Step 4: Run** `tests/Feature/HR/Papers tests/Feature/Documents`. Expected: PASS.

---

### Task 4: The employee sends and withdraws

**Files:**
- Create: `PaperUploads.php`, `app/Modules/Me/Controllers/MyPapersController.php`, `app/Modules/Me/Requests/SendPaperRequest.php`, `app/Modules/HR/Resources/PaperUploadResource.php`, `MyPaperResource.php`
- Modify: `app/Modules/Me/routes.php`
- Test: `tests/Feature/HR/Papers/MyPapersTest.php`

**Interfaces — Produces:**
- `PaperUploads::MAX_WAITING = 20`, `KEEP_REJECTED_DAYS = 30`
- `send(Employee, PaperDetails, UploadedFile, User $by): EmployeePaperUpload`, `withdraw(EmployeePaperUpload): void`
- `GET /api/me/papers` → `{ papers: [...], uploads: [...] }` (Task 6 adds `required`): current papers of every type but the photo; uploads waiting, and rejected in the last 30 days, newest first.
- `PaperUploadResource`: `id, type, title, issuer, issued_at, expires_at, status {value,label}, rejection_reason, original_name, mime_type, size_bytes, sent_at, has_file`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_what_is_sent_waits_and_is_not_on_the_record(): void
{
    $this->send(['type' => 13, 'expires_at' => '2031-04-02'])->assertCreated()
        ->assertJsonPath('data.status.value', 1)->assertJsonPath('message', 'أُرسلت الورقة إلى الموارد البشرية.');

    $this->assertDatabaseCount('employee_documents', 0);
    $this->getJson('/api/me/papers')->assertOk()->assertJsonCount(0, 'data.papers')->assertJsonCount(1, 'data.uploads');
}
```

| Test | Asserts |
|---|---|
| `test_sending_a_one_copy_type_again_withdraws_the_one_waiting` | one waiting; the first is withdrawn, its file deleted, `file_path` null |
| `test_several_certificates_wait_together` | two of type 14: both waiting |
| `test_a_company_paper_cannot_be_sent` | types 5, 7, 9, 10, 11, 12: 422 on `type` |
| `test_no_more_than_twenty_wait` | the 21st: 422 «لديك 20 ورقة بانتظار المراجعة.» and no file stored |
| `test_withdrawing` | withdrawn, file gone; again, or once decided: 409 |
| `test_another_persons_paper_is_not_found` | their upload's file and withdraw, their paper's file: 404 |
| `test_the_employee_reads_their_own_gated_papers` | own contract, passport and warning listed, files 200, with no permission at all |
| `test_a_previous_copy_is_not_the_employees` | absent from the list, its file 404 |
| `test_an_account_without_an_employee` | the module's existing refusal |

- [ ] **Step 2: Run them.** Expected: FAIL (404).
- [ ] **Step 3: Implement.** `send()` locks the employee's row, as `ProfilePhotos` does; files are deleted after the commit. Routes follow the file's comment style, `whereNumber`, looked up among the caller's own rows.
- [ ] **Step 4: Run** `tests/Feature/HR/Papers tests/Feature/Me`. Expected: PASS.

---

### Task 5: HR reviews

**Files:**
- Create: `app/Modules/HR/Controllers/PaperUploadController.php`, `app/Modules/HR/Requests/PaperUploadsIndexRequest.php`, `AcceptPaperRequest.php`, `RejectPaperRequest.php`, `PaperNotifier.php`
- Modify: `PaperUploads.php`, `app/Modules/HR/routes.php`, `app/Shared/Support/NotificationEventCatalogue.php`
- Test: `tests/Feature/HR/Papers/ReviewPapersTest.php`

**Interfaces:**
- Consumes: `EmployeePapers::file()`, `refuseOwn()`; `PaperReach::readable()`, `mayRead()`.
- Produces:
  - `PaperUploads::waitingFor(User $user): Builder<EmployeePaperUpload>` — waiting, in the scope of `hr.papers.manage` by today's unit, types they read, not their own, employee not deleted.
  - `accept(EmployeePaperUpload, PaperDetails, User $by, ?int $replacesId = null): EmployeeDocument`; `reject(EmployeePaperUpload, string $reason, User $by): void`.
  - `PaperNotifier::accepted(EmployeePaperUpload)`, `rejected(EmployeePaperUpload)`.
  - Events `PAPER_ACCEPTED = 'paper.accepted'` «قُبلت ورقتك», `PAPER_REJECTED = 'paper.rejected'` «لم تُقبل ورقتك». Body: the type's name only (§7).
- Routes, `permission:hr.papers.manage`: `GET /api/hr/paper-uploads` (`department_id` with its subtree, `type`, `employee_id`; oldest first; with `employee {id, full_name, department}`), `GET …/{upload}/file`, `POST …/{upload}/accept`, `POST …/{upload}/reject` (`reason` 5–1000).

- [ ] **Step 1: Write the failing tests**

```php
public function test_accepting_puts_the_same_file_on_the_record(): void
{
    $upload = $this->uploadOf($this->employee, EmployeeDocumentType::ExperienceCertificate, ['title' => 'مهندس', 'issued_at' => '2020-01-01']);
    $this->papersUser();

    $this->postJson("/api/hr/paper-uploads/{$upload->id}/accept", ['type' => 14, 'title' => 'مهندس موقع', 'issued_at' => '2021-01-01'])->assertOk();

    $paper = $this->employee->documents()->sole();
    $this->assertSame($upload->file_path, $paper->file_path);
    $this->assertSame(['مهندس موقع', '2021-01-01'], [$paper->title, $paper->issued_at->toDateString()]);
    $this->assertSame(['مهندس', $paper->id], [$upload->fresh()->title, $upload->fresh()->employee_document_id]); // what was sent stays
}

public function test_the_first_decision_stands(): void
{
    $upload = $this->uploadOf($this->employee, EmployeeDocumentType::Cv);
    $stale = EmployeePaperUpload::findOrFail($upload->id);
    $by = $this->papersUser();
    $details = new PaperDetails(EmployeeDocumentType::Cv, null, null, null, null);

    app(PaperUploads::class)->accept($upload, $details, $by);
    foreach ([fn () => app(PaperUploads::class)->accept($stale, $details, $by), fn () => app(PaperUploads::class)->reject($stale, 'غير واضحة', $by)] as $late) {
        try {
            $late();
            $this->fail('A second decision was taken.');
        } catch (PaperException $e) {
            $this->assertSame(409, $e->statusCode());
        }
    }
    $this->assertSame(1, $this->employee->documents()->count());
}
```

| Test | Asserts |
|---|---|
| `test_rejecting_tells_the_employee_why` | status, reason in `/api/me/papers`; one notification, its body without the reason; the file kept; no record row |
| `test_nobody_decides_their_own` | absent from their list; accept, reject **and** file 403, administrator included |
| `test_hidden_types_are_absent_from_the_review_list` | passport and Sham Cash without the reach: absent, not in `meta.total`; file, accept and reject 403 |
| `test_a_correction_to_a_hidden_type_is_refused` | accept a CV as a passport without `viewIdentity`: 403, still waiting |
| `test_a_scoped_reviewer_follows_todays_unit` | the employee moves from A to B: A's reviewer loses it, B's gains it |
| `test_a_withdrawn_upload_cannot_be_accepted` | 409 |
| `test_a_leavers_upload_can_be_decided` | accept 200, no notification to a disabled account |
| `test_the_list_is_filtered_and_oldest_first` | the three filters |
| `test_the_query_count_is_fixed` | same number for 2 and 12 rows |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Both decisions re-read the upload with `lockForUpdate()` inside the transaction: not waiting → `PaperException::conflict('سبق البت في هذه الورقة.')`. Notifications after the commit.
- [ ] **Step 4: Run** `tests/Feature/HR/Papers`. Expected: PASS.

---

### Task 6: Required papers, and who is missing what

**Files:**
- Create: `RequiredPapers.php`, `PaperStatusList.php`, `app/Modules/HR/Enums/PaperState.php`, `app/Modules/HR/Controllers/PaperRequirementController.php`, `PaperStatusController.php`, `app/Modules/HR/Requests/PaperRequirementsRequest.php`, `PaperStatusRequest.php`
- Modify: `app/Modules/HR/routes.php`, `MyPapersController.php`
- Test: `tests/Feature/HR/Papers/RequiredPapersTest.php`, `PaperStatusTest.php`

**Interfaces — Produces:**
- `PaperState: string { Present = 'present'; Expired = 'expired'; Waiting = 'waiting'; Missing = 'missing' }`, labels موجودة، منتهية، قيد المراجعة، ناقصة.
- `RequiredPapers::statesOf(Collection<int, Employee> $employees): array<int, list<array{type: EmployeeDocumentType, state: PaperState}>>` — fixed queries; Terminated employees get `[]`.
- `RequiredPapers::save(array $lines): void` — the whole list; a line absent is deleted.
- `GET`, `PUT /api/hr/paper-requirements` — `{ requirements: [{ type, for_everyone, job_title_ids }] }`; the PUT needs `AccessScope::reachesEverything($user, 'hr.papers.manage')`, else 403 «تعديل الأوراق المطلوبة يحتاج صلاحية على الشركة كلها.»
- `GET /api/hr/employees/{employee}/required-papers`; `required` on `GET /api/me/papers`.
- `GET /api/hr/paper-status?department_id=&type=&state=missing|waiting|expired|expiring` → per employee `{ employee, missing: [type], waiting: [type], expired: [{id,type,title,expires_at}], expiring: [...] }`, by name, paged (E7).

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_four_states(): void
{
    $this->require(EmployeeDocumentType::IdFront, EmployeeDocumentType::Passport, EmployeeDocumentType::Cv, EmployeeDocumentType::GraduationCertificate);
    $this->paper($this->employee, EmployeeDocumentType::IdFront, ['expires_at' => $this->today]);            // valid through today
    $this->paper($this->employee, EmployeeDocumentType::Passport, ['expires_at' => $this->daysFromToday(-1)]);
    $this->uploadOf($this->employee, EmployeeDocumentType::Cv);

    $this->assertSame(['1' => 'present', '13' => 'expired', '6' => 'waiting', '3' => 'missing'], $this->states($this->employee));
}
```

The state's order of precedence is: a current, unexpired paper → present; otherwise a waiting upload → waiting; otherwise an expired paper → expired; otherwise missing.

| Test | Asserts |
|---|---|
| `test_nothing_is_required_at_first` | `[]`, and an empty status page |
| `test_a_line_for_some_titles` | the driver has it, the accountant does not |
| `test_a_refused_document_does_not_count` | a work certificate filed from a refused document: missing; from a signed one: present |
| `test_one_valid_certificate_is_enough` | one expired and one valid of type 15: present |
| `test_a_renewal_waiting_shows_as_waiting` | expired passport and one waiting: waiting |
| `test_saving_the_list` | replaces it whole; a line for nobody 422; a type twice 422; audit rows, the titles' change included (E8) |
| `test_only_a_company_wide_grant_saves_it` | unit-scoped: GET 200, PUT 403 |
| `test_the_status_lists_only_who_has_something` | complete employees and leavers absent; Suspended included |
| `test_the_status_hides_what_the_reader_may_not_read` | a missing or expired passport absent without `viewIdentity`; someone with nothing else is not listed |
| `test_the_status_keeps_to_the_scope` | another division absent, `meta.total` too |
| `test_expiring_is_thirty_days` | day 30 in, day 31 out, today in, yesterday is expired |
| `test_the_query_count_is_fixed` | same for 3 and 20 employees |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The design's table (§6) reads "منتهية: the only current ones have expired" and "قيد المراجعة: none valid, and one is waiting"; both hold when an expired paper's renewal waits, and the plan rules **waiting**, since nothing is left for the employee to do.
- [ ] **Step 4: Run** `tests/Feature/HR/Papers`. Expected: PASS.

---

### Task 7: The morning

**Files:**
- Create: `PaperReminders.php`, `app/Console/Commands/SendPaperReminders.php`
- Modify: `PaperNotifier.php`, `NotificationEventCatalogue.php`, `routes/console.php`
- Test: `tests/Feature/HR/Papers/PaperRemindersTest.php`

**Interfaces — Produces:**
- `hr:papers-daily`, daily at 08:00 company time, beside `performance:daily`.
- `PaperReminders::run(string $today): array{expiring: int, expired: int, hr: int, files_deleted: int}`
- Events: `PAPER_EXPIRING = 'paper.expiring'` «ورقة تقترب من الانتهاء», `PAPER_EXPIRED = 'paper.expired'` «انتهت صلاحية ورقة», `PAPERS_EXPIRING = 'papers.expiring'` «أوراق موظفين تنتهي», `PAPERS_WAITING = 'papers.waiting'` «أوراق تنتظر المراجعة».
- Bodies: «جواز السفر — تنتهي في 2027-01-20.» · «تقترب من الانتهاء: 3. انتهت: 1.» · «العدد: 12.»

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_each_reminder_goes_once` | run on days −31, −30, −29, 0, +1: one expiring, one expired |
| `test_a_missed_morning_is_made_up` | first run at day −27: expiring sent; first run at +2: expired only |
| `test_a_new_expiry_date_starts_again` | PATCH `expires_at` after a reminder: reminded for the new date |
| `test_who_is_not_reminded` | previous copy, removed paper, Terminated employee: nothing, and HR's count leaves them out |
| `test_hr_counts_only_what_they_read` | a holder without `viewIdentity`: the passport not counted; a unit-scoped one: their unit only; nothing to count: no message |
| `test_hr_is_told_what_waits` | the number of `waitingFor()`; own upload not counted |
| `test_the_reminder_leaves_no_audit_row` | E9 |
| `test_only_a_rejected_uploads_file_is_deleted` | rejected 30 days ago: file gone, row and reason kept; 29 days: kept; accepted, waiting, and a path the record points at: kept |

- [ ] **Step 2: Run them.** Expected: FAIL (command not found).
- [ ] **Step 3: Implement.** Holders are found as `EntryPeople::scorers()` finds its own: active accounts of an employee whose roles carry the permission, then checked against their scope. `RequestRowScopes` caches only for the request's own user, so other users resolve through `AccessScope`.
- [ ] **Step 4: Run** `tests/Feature/HR/Papers`. Expected: PASS.

---

### Task 8: The contract, the engines, the whole suite

**Files:**
- Modify: `docs/API_DOCUMENTATION.md` (§2 permission, §6 notification table and aliases, §8.6 rewritten, new §8.7 uploads, §8.8 required and status, §10 quick reference, §17 `/api/me/papers`), `postman/Alraqi-ERP.postman_collection.json` (new folder `HR - Employee papers`), `docs/START_HERE.md` §10, the spec (status, and a §14 «What the plan settled» with E1–E11 and Task 6's waiting-over-expired rule)
- Load `postman:api-documentation` before the Postman file. Local only; nothing is published.

- [ ] **Step 1: Write the documentation.** Each endpoint: who, parameters, a real response taken from a test, every refusal with its text. State plainly that identity papers now need `viewIdentity` (a change for the dashboard) and what a client does with each notification.
- [ ] **Step 2: Check it.** Every route in `php artisan route:list --path=papers` and `--path=paper-` and `--path=filed-documents` appears in the doc and in Postman; the JSON parses.
- [ ] **Step 3: The three migrations and the papers' tests on MySQL 8 and MariaDB**, on throwaway databases as on 2026-12-29, never `raqi_erp`. Expected: they run, and `tests/Feature/HR/Papers` passes on both.
- [ ] **Step 4: The whole suite**, in parallel parts, and `php vendor/bin/pint --test`. Expected: no failure; 2,649 earlier tests plus the new ones.

---

## Left for later parts

The dashboard (the record's tab, «أوراق الموظفين») and the app («أوراقي») each have their own plan, on this contract. Running the three migrations and the seeder on `raqi_erp`, and granting `hr.papers.manage`, wait for the owner's word.
