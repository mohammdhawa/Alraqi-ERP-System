# Documents — piece 5, announcements: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The system administrator and the HR manager send an announcement (a title, a text, up to 10 files and images) to every account, to the managers only, or to one unit and every unit under it. Each recipient is told by a notification and opens it in the app. Senders see what they sent; the sender or the administrator deletes one.

**Architecture:**
- **A new module, `app/Modules/Announcements`** (spec §2), with two tables: `announcements` and `announcement_recipients`.
- **The recipients are fixed when it is sent:** the audience is resolved once, in the sending transaction, into recipient rows. Those rows are both who may open it and who was told.
- **Files** go through the shared `AttachmentStore`, as piece 2's attachments do.
- **The notification** goes through `NotificationService::sendToUsers()`. Its rows commit with the announcement; only the push waits for the commit.

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit (sqlite in memory), Pint.

**Spec:** [`docs/superpowers/specs/2026-11-22-documents-design.md`](../specs/2026-11-22-documents-design.md) §2, §12, §15.2, §16, §17 piece 5, §18 call 10; D26 of [`DECISION_ROUND_DOCUMENTS.md`](../../DECISION_ROUND_DOCUMENTS.md) (with §K: a unit reaches the units below it). It builds on pieces 1–4 on `main` (merge `5c85f64`).

## Global Constraints

- **Prerequisite:** pieces 1–4 are on `main` (`5c85f64`). Branch `announcements` from `main`. If they are not there, stop and ask.
- **No commit, stage, reset, stash or push without the owner's explicit go-ahead.** Leave changes in the working tree; `git add -N` new files (if refused, list them). Another agent may edit this tree: run `git status` and re-read a file before editing it.
- **Untouched:** the Approvals, Leave, Scheduling and Documents modules, and `NotificationService`. Every existing test passes unchanged.
- **Who sends** (D26.1): the system administrator (`User::isSuperAdmin()`) and **the HR manager**. The HR manager is the manager of the HR unit itself (`HrSenders::hrUnit()`'s `manager_id`), not of a unit under it, and that unit must be active (`UnitManagers::unitOf`).
  - It is a Gate ability, `announcements.send`, true for the HR manager. The super-admin bypass passes it. It is never a permission row (spec §5's pattern for the administrator's rights).
- **The audience** (D26.2, §K), resolved once, when sent:
  - `all`: every active account (`users.is_active`) linked to an employee;
  - `managers`: the active account of the manager of every active unit;
  - `unit` with a `unit_id`: the active accounts of the employees whose unit is that unit or any unit under it (`Department::subtreeIds([$unitId])`), whatever the flag of the units in between.

  The sender is left out of their own recipients. An audience that reaches nobody is refused. The recipients never change afterwards: someone who joins the unit later does not get it.
- **What:**
  - a title, 1–150 characters;
  - a text, 1–5000 characters, kept as typed (plain text; line breaks kept by the client);
  - up to 10 files, each ≤ 20480 KB, of types `pdf,jpg,jpeg,png,webp,gif,doc,docx,xls,xlsx,ppt,pptx,txt`. Nothing is printed on them, so any common type is accepted (spec §12). A file is an image when its stored MIME type starts with `image/`.
- **Delivery:**
  - one in-app notification and push per recipient, through `NotificationService::sendToUsers()`, inside the sending transaction;
  - type `announcement.sent`, label «إعلان»;
  - the notification's title is the announcement's title, its body the text cut to 200 characters (`Str::limit`), its reference the announcement.
- **Afterwards** (spec §12, call 10):
  - no editing;
  - **deleting:** the sender or the system administrator soft-deletes it, with `deleted_by`. It is then gone from every list, and opening it answers 410;
  - **the sent list:** each sender sees what they sent, with its recipient count; the system administrator sees every announcement.
- **Data:**
  - **`announcements`:** `id`, `sender_id` (FK users), `title` string(150), `body` text, `audience` unsignedTinyInteger (`AnnouncementAudience`: All = 1, Managers = 2, Unit = 3), `unit_id` (nullable FK departments, restrictOnDelete), `recipients_count` unsignedInteger, `deleted_by` (nullable FK users), timestamps, softDeletes.
  - **`announcement_recipients`:** `announcement_id` (FK, cascadeOnDelete), `user_id` (FK users, cascadeOnDelete), `read_at` timestamp nullable, `unique(announcement_id, user_id)`, `index(user_id, announcement_id)`.
  - `Announcement` uses `HasAuditLog` and is registered three times (the morph map, `AuditTargetStub::TYPE_LABELS` «إعلان», and `AuditLogDetailResource::TYPE_VIEW_PERMISSIONS` `['auth.audit.view']`, a read permission, as `AuditTargetStubTest` requires).
  - The recipient rows are written by one bulk insert, chunked by 500, not as audited models: one audit row per recipient would flood the trail (the plan's call 3).
- **Arabic copy, exact:**
  - «تم إرسال الإعلان.» (201)
  - «لا يرسل الإعلانات إلا مدير النظام ومدير الموارد البشرية.» (403)
  - «عنوان الإعلان مطلوب.»
  - «عنوان الإعلان لا يزيد على 150 حرفاً.»
  - «نص الإعلان مطلوب.»
  - «نص الإعلان لا يزيد على 5000 حرف.»
  - «الفئة المستهدفة مطلوبة.»
  - «الفئة المستهدفة غير صالحة.»
  - «الوحدة المحددة غير موجودة.»
  - «لا يصل هذا الإعلان إلى أحد.» (422)
  - «لا تزيد المرفقات على 10.»
  - «المرفق يجب أن يكون ملفاً أو صورة شائعة لا يتجاوز 20 ميغابايت.»
  - «تم حذف الإعلان.» (200)
  - «حُذف هذا الإعلان.» (410)
- **Gates at the end of every task:** `php artisan test` (the full suite, run alone, never two at once) and `vendor/bin/pint --test`, both clean.

## Review Focus

1. **An audience of every account.** Expected: one transaction, chunked inserts, no query per recipient, and a `recipients_count` equal to the rows written. Tested in Task 2, with a query-count assertion over 30 and 300 accounts.
2. **A notification opened after the announcement was deleted.** Expected: 410 «حُذف هذا الإعلان.» to a recipient, never a 404 or the content. Tested in Task 3.
3. **A recipient guessing another announcement's id or attachment id.** Expected: 404 for an announcement they did not receive, and 404 for an attachment that belongs to another announcement. Tested in Task 3.
4. **A unit announcement with an inactive unit between, a deleted employee, or an inactive account.** Expected: the employees of every unit in the subtree, with active accounts only; no one else. Tested in Task 2.
5. **A failure while storing the third of five files, or while inserting the notifications.** Expected: no announcement, no recipients, no notification and no stored file left. Tested in Task 2.

---

### Task 1: The module, the data and who sends

**Files:**
- Create:
  - `app/Modules/Announcements/` with `routes.php` (empty group for now), `Models/Announcement.php`, `Enums/AnnouncementAudience.php`, `Services/AnnouncementSenders.php`;
  - migrations `database/migrations/Announcements/2026_11_28_100000_create_announcements_table.php`, `…_100100_create_announcement_recipients_table.php`.
- Modify:
  - `app/Providers/AppServiceProvider.php` (the morph alias `announcement`; `Gate::define('announcements.send', …)`);
  - `AuditTargetStub.php`, `AuditLogDetailResource.php`.

  `ModuleServiceProvider` loads `database/migrations/{Module}/` and `app/Modules/{Module}/routes.php` (under `/api/announcements`) on its own.
- Test: `tests/Feature/Announcements/AnnouncementSendersTest.php`, `tests/Feature/Announcements/AnnouncementModelTest.php`

**Interfaces:**
- Produces:
  - `AnnouncementAudience` (int-backed: All = 1, Managers = 2, Unit = 3, `label()`: «الجميع», «المدراء», «وحدة»);
  - `Announcement` (`sender(): BelongsTo` User, `unit(): BelongsTo` Department `withTrashed`, `recipients(): BelongsToMany` User via `announcement_recipients` with `read_at`, `attachments(): MorphMany` as piece 2's `Document`);
  - `AnnouncementSenders::canSend(User): bool` (the HR manager rule; the gate calls it).

- [ ] **Step 1:** Write the failing tests:
  - `test_the_hr_manager_sends`
  - `test_a_manager_under_hr_does_not_send`
  - `test_a_plain_employee_does_not_send`
  - `test_the_system_administrator_sends` (through the gate)
  - `test_the_hr_manager_of_an_inactive_hr_unit_does_not_send`
  - `test_an_announcement_is_audited_under_its_alias`
  - `test_the_recipients_relation_reads_read_at`
- [ ] **Step 2:** Run the two files. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the files; PASS. Run the gates.

---

### Task 2: Sending

**Files:**
- Create: `Requests/SendAnnouncementRequest.php`, `Services/AnnouncementAudiences.php`, `Services/AnnouncementSending.php`, `Controllers/AnnouncementController.php` (`store`), `Resources/AnnouncementResource.php`.
- Modify: `routes.php`; `app/Shared/Support/NotificationEventCatalogue.php` (`announcement.sent` «إعلان»).
- Test: `tests/Feature/Announcements/SendAnnouncementTest.php`

**Interfaces:**
- Produces:
  - **`POST /api/announcements`** (`can:announcements.send`), fields:
    - `title`, `body`;
    - `audience` (1, 2 or 3);
    - `unit_id` (required when 3, a live unit; prohibited otherwise);
    - `attachments[]`.

    201 answers «تم إرسال الإعلان.» with `AnnouncementResource`.
  - **`AnnouncementAudiences::resolve(AnnouncementAudience $audience, ?int $unitId, User $sender): array<int>`**: the user ids of Global Constraints' rule, the sender excluded, with no query per user.
  - **`AnnouncementSending::send(User $sender, array $input): Announcement`**: resolves the recipients (422 when none) BEFORE any write. Then one transaction:
    1. the row, with `recipients_count`;
    2. the recipient rows, chunked by 500;
    3. the attachments through `AttachmentStore`;
    4. `NotificationService::sendToUsers()`.

    A throw removes every stored file (`AttachmentStore::deleteFiles`), as piece 2's creation does.
  - **`AnnouncementResource`:**
    - `id`, `title`, `body`;
    - `audience` `{value, label}`, `unit` `{id, name}` or null;
    - `sender` `{id, name}`, `recipients_count`, `created_at`;
    - `attachments` (`id`, `original_name`, `mime_type`, `size`, `is_image`);
    - `can.delete`.

- [ ] **Step 1:** Write the failing tests:
  - `test_the_hr_manager_sends_to_everyone`: rows for every active account except the sender's, the count, one notification each with the exact title, the cut body and type `announcement.sent`.
  - `test_managers_only`: managers of active units with active accounts.
  - `test_a_unit_reaches_every_unit_under_it` (Review Focus 4): an office under an inactive section under the unit is included; another unit's employees, a deleted employee and an inactive account are not.
  - `test_an_audience_of_nobody_is_refused`: 422, nothing written.
  - `test_ten_files_and_images_are_attached`: `is_image` for a PNG, not for a PDF; an eleventh file is refused with its copy.
  - `test_the_validation_copy`: each field rule with its exact message.
  - `test_only_the_two_senders_may_send`: 403 for a manager under HR and a plain employee.
  - `test_every_account_costs_no_query_each` (Review Focus 1): the number of queries for 30 and for 300 accounts is the same.
  - `test_a_failure_leaves_nothing` (Review Focus 5): a failing third attachment, and separately a failing notification insert at the connection. No announcement, no recipient rows, no notifications and no files remain.
- [ ] **Step 2:** Run the file. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the file; PASS. Run the gates.

---

### Task 3: Reading

**Files:**
- Modify: `Controllers/AnnouncementController.php` (`index`, `show`, `attachment`), `routes.php`; `app/Modules/Me/routes.php` and a new `Controllers/MyAnnouncementController.php` in the Announcements module (`index`, `show`, `attachment`).
- Test: `tests/Feature/Announcements/ReadAnnouncementTest.php`

**Interfaces:**
- Produces:
  - **The sender's side** (`can:announcements.send`):
    - `GET /api/announcements`: the caller's own, newest first, paginated (`ApiRespond::perPage`); the system administrator sees all;
    - `GET /api/announcements/{announcement}`: the sender or the administrator;
    - `GET /api/announcements/{announcement}/attachments/{attachment}`: `scopeBindings`, streamed through `AttachmentStore::stream()`.
  - **The recipient's side:**
    - `GET /api/me/announcements`: the caller's received ones, newest first, paginated; each with `read_at`, deleted ones left out;
    - `GET /api/me/announcements/{announcement}`: only a recipient (any other is a 404, even an existing id); a deleted one answers 410 «حُذف هذا الإعلان.» to its recipient (`withTrashed` binding). The first open sets `read_at`;
    - `GET /api/me/announcements/{announcement}/attachments/{attachment}`: the same rule, `scopeBindings`.

- [ ] **Step 1:** Write the failing tests:
  - `test_a_recipient_lists_and_opens_an_announcement`: `read_at` is set on the first open, not changed on the second.
  - `test_a_non_recipient_gets_not_found` (Review Focus 3): their show and the attachment are 404.
  - `test_an_attachment_of_another_announcement_is_not_found` (Review Focus 3)
  - `test_a_deleted_announcement_answers_gone_to_its_recipient` (Review Focus 2)
  - `test_the_sender_sees_what_they_sent_with_counts` and `test_the_administrator_sees_every_announcement`
  - `test_a_sender_does_not_see_another_senders_announcement`: 403 on its show.
- [ ] **Step 2:** Run the file. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the file; PASS. Run the gates.

---

### Task 4: Deleting

**Files:**
- Modify: `Controllers/AnnouncementController.php` (`destroy`), `routes.php`, `Resources/AnnouncementResource.php` (`can.delete`).
- Test: `tests/Feature/Announcements/DeleteAnnouncementTest.php`

**Interfaces:**
- Produces: **`DELETE /api/announcements/{announcement}`**:
  - the sender or the system administrator; anyone else 403;
  - soft-deletes with `deleted_by` and answers «تم حذف الإعلان.»;
  - the recipient rows and files are kept, for the audit trail.

- [ ] **Step 1:** Write the failing tests:
  - `test_the_sender_deletes`
  - `test_the_administrator_deletes_anyones`
  - `test_another_sender_may_not_delete`
  - `test_a_deleted_one_leaves_every_list`: the recipient's and the sender's.
- [ ] **Step 2:** Run the file. Expect FAIL.
- [ ] **Step 3:** Implement.
- [ ] **Step 4:** Run the file; PASS. Run the gates.

---

### Task 5: Docs, Postman, the work order

- [ ] **Step 1:** `docs/API_DOCUMENTATION.md`:
  - a new §21 *Announcements*: who sends, the audiences, the fields and limits, delivery, the two sides' endpoints, deleting, the 404 and 410 rules;
  - §6's notification type and what its tap opens (the announcement, `/api/me/announcements/{id}`);
  - quick-reference rows.
- [ ] **Step 2:** Postman: a folder "Announcements", TAB formatting kept. Validate the JSON.
- [ ] **Step 3:** Work order §8: a dated entry on piece 5 and the calls below; end with "Next: piece 6, the dashboard's screens".
- [ ] **Step 4:** `docs/START_HERE.md`: piece 5's line.
- [ ] **Step 5:** Run the gates. Stop.

---

## Calls made in this plan, for the owner to check

1. **"The HR manager" is the HR unit's own manager**, not the managers of HR's sections: D26.1 says "the HR manager", where D29 (sending documents) said "every manager inside HR".
2. **The sender is not among their own recipients.** They see it in their sent list.
3. **Recipient rows are written in bulk, not audited one by one.** The announcement itself is audited.
4. **`managers` means the managers of active units**, as documents count managers (piece 2's rule). A vacant post reaches no one.
5. **Files of any common type, up to 10, each ≤ 20 MB**, as D26.3 and call 14 of the design.
6. **The text is plain text.** Formatting would need the editor and sanitiser of piece 3, and D26 asks for "a title and a text".
7. **The administrator sees every announcement in the sent list**, so they can find one to delete.
