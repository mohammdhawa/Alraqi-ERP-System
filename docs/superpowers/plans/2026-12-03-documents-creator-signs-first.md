# Documents: the creator signs first, while sending — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A unit's manager who sends a document between managers may sign it
themself, as its first approver, at the moment of sending.

**Architecture:** The approvals engine is not changed. A creator who signs first
gets an extra first step naming them, which the engine records skipped as the
requester's (`SkipReason::Requester`, as it already does for المدير العام as
creator). In the same transaction as the creation, Documents adds the creator's
approval card on that step, using the checks and the card that `DocumentDecisions`
uses, and prints the PDF. The document's API reports that step as approved.
The dashboard and the app gain a «أوقّع أولاً عند الإرسال» switch, a
confirmation (password, or fingerprint on the app), and the signature pad on a
428.

**Tech Stack:** Laravel 11 / PHPUnit (`alraqi-erp-system`); React + Vitest
(`erp-dashboard`); Flutter 3.44 + Riverpod 2 (`alraqi-erp-app`).

**Spec:** `docs/superpowers/specs/2026-11-22-documents-design.md` (§5, §7.1,
§7.2, §7.6, §10), amended by Task 3 with the owner's rulings of 2026-12-03:

1. The creator's signature happens **while sending** (not later from «بانتظار قراري»).
2. The creator may be **first only**.
3. The creator may still **delete** the document until another approver acts.
4. The creator may be the **only** named approver: the route is then the
   creator, then المدير العام.
5. المدير العام may sign first too (owner, 2026-12-03). His card is the first
   on the PDF, on an extra first step the engine records skipped as his (as
   his last, decisive step already is, §7.1). He must still name at least one
   other manager, as today: with none, «اختر معتمداً واحداً على الأقل.»,
   refused by Documents before the engine's «لا يوجد من يعتمده».

## Global Constraints

- Never modify `app/Modules/Approvals/**` (the engine) or `ManagementChain`.
- Never commit, stage, push or create branches: the owner does. Commit steps
  append to `.superpowers/sdd/2026-12-03-documents-creator-signs-first/commit-proposals.md`
  in the repository concerned.
- The checks for the creator's signature, in this order, with the words of
  `DocumentDecisions::decide`: the creator's unit stamp («لم يُرفع الختم
  الرسمي لوحدتك «{unit}» بعد، ولا يمكن التوقيع قبل رفعه. تم إبلاغ مدير
  النظام.», and the system administrators told once per unit), then the
  password («كلمة المرور غير صحيحة.», under `password`), then the signature
  (428, `SignatureRequiredException`). Nothing is stored before all three pass.
- Request field: `sign_first` (boolean, multipart `1`/`0`). With it, `confirmed_by`
  (1 fingerprint, 2 password) is required, and `password` is required when
  `confirmed_by` is 2, with the messages that `DecideDocumentRequest` uses.
- `approvers` stays the **other** approvers. Naming oneself there is still
  refused («لا يمكنك اختيار نفسك معتمداً.»). Without `sign_first`, at least
  one approver (unchanged). With it, zero to 10.
- New copy: the switch «أوقّع أولاً عند الإرسال»; its row in the approvers
  list «1. أنت — توقيعك عند الإرسال»; the confirmation sheet's title
  «التوقيع والإرسال».
- المدير العام as creator may sign first (ruling 5); `signs_when_sending`
  equals `creates_documents`.

## Review Focus

1. A failed check (stamp, password, 428) after the files are validated leaves no document, no folder and no claimed صادر number. The 428 flow resends the whole form.
2. A template document signed first: the صادر number is claimed once, and the printed PDF carries the creator's card at position 1.
3. Deletion after the creator's own card still works, and is refused once the next approver decides.
4. The generic approvals screens still read the engine's truth (the step is skipped as the requester's). Only `DocumentResource` reports it as approved.
5. A lost answer on a signed send behaves like the existing lost answer: the «تعذّر التأكد من إرسال المستند…» message, no blind resend.

---

### Task 1: Backend — the request, the input, the ability

**Files:**
- Modify: `app/Modules/Documents/Requests/CreateDocumentRequest.php`, `app/Modules/Documents/Support/CreateDocumentInput.php`, `app/Modules/Documents/Controllers/DocumentAbilitiesController.php`
- Test: `tests/Feature/Documents/CreatorSignsFirstTest.php` (new), `tests/Feature/Documents/DocumentAbilitiesTest.php`

**Interfaces:**
- Produces: `CreateDocumentInput::$signFirst (bool, default false)`, `::$confirmation (?Confirmation)`, `::$password (?string)`; abilities `signs_when_sending: bool` (= `creates_documents`).

- [ ] **Step 1: Write the failing tests:** `sign_first` without `confirmed_by` → 422 on `confirmed_by`; `confirmed_by` 2 without `password` → 422 on `password`; `sign_first` with no approvers passes validation (reaches the service); no `sign_first` with no approvers → «اختر معتمداً واحداً على الأقل.»; abilities: a unit manager and المدير العام get `signs_when_sending` true, a non-manager false.
- [ ] **Step 2: Run** `php artisan test --filter='CreatorSignsFirstTest|DocumentAbilitiesTest'`. Expected: the new cases FAIL.
- [ ] **Step 3: Implement** the rules (`approvers` becomes `Rule::requiredIf(! $this->boolean('sign_first'))`, `array`, `max:10`; `min:1` only without `sign_first`), `toInput()` filling the three new fields, the ability.
- [ ] **Step 4: Run** the same filter. Expected: PASS.
- [ ] **Step 5: Commit proposal** (files above; `feat(documents): sign_first on create — request, input, ability`).

### Task 2: Backend — the creator's card at creation

**Files:**
- Modify: `app/Modules/Documents/Services/DocumentCreation.php`, `app/Modules/Documents/Resources/DocumentResource.php`
- Possibly extract: the stamp refusal and the card building from `DocumentDecisions` into a shared `app/Modules/Documents/Services/ApprovalCards.php`, so both use one copy (`DocumentDecisions` keeps its behaviour; its tests must stay green).
- Test: `tests/Feature/Documents/CreatorSignsFirstTest.php`

**Interfaces:**
- Consumes: Task 1's input fields.
- Produces: the route `sequential(Advisory, named(creator)?, named₁…, GM->decisive())`; a `DocumentMark` `ApprovalCard` at position 1 on the creator's step; `printed_path` set; in `DocumentResource`, a step whose approver is the creator, skipped with `SkipReason::Requester`, that carries an `ApprovalCard` mark is reported as `status {value: Approved, label}`, `acted_at` = the card's `marked_at`, `skip_reason` null.

- [ ] **Step 1: Write the failing tests** (each asserts on the database and the JSON):
  - signs with a password: 201 «تم إرسال المستند للاعتماد.»; steps: creator (reported approved), named, GM; the creator's card at position 1 with `confirmed_by` 2; `printed_path` not null; the first named approver is notified, the creator is not.
  - fingerprint (`confirmed_by` 1) needs no password.
  - signs first alone: steps are the creator, then GM pending; GM is notified.
  - wrong password: 422 `password`; no document, no folder on disk, no attachment rows.
  - no signature: 428; nothing stored. After `POST /my-signature`, the same request → 201.
  - no unit stamp: 422 with the stamp message; the administrators are told once across two tries; nothing stored.
  - a template document signed first: one صادر number claimed; the PDF's card count is 1 (use `DocumentPrinterTest`'s way of reading marks).
  - المدير العام with `sign_first` and one named manager: 201; steps: GM (reported approved), the named manager pending, GM's decisive step skipped; once the named manager approves, the document is approved and its PDF has GM's card first.
  - المدير العام with `sign_first` and no named manager: 422 «اختر معتمداً واحداً على الأقل.» under `approvers`; nothing stored.
  - naming oneself in `approvers` with `sign_first`: still «لا يمكنك اختيار نفسك معتمداً.».
  - `GET /api/approvals/{id}` (the engine's view) still shows the step skipped as the requester's.
- [ ] **Step 2: Run** `php artisan test --filter=CreatorSignsFirstTest`. Expected: FAIL.
- [ ] **Step 3: Implement.** In `create()`, after the route and import number checks and the template check: for المدير العام, require one named approver; then the stamp, the password and the signature, as `DocumentDecisions` does. In `persist()`, after `submit()`: the creator's card on the step the engine stored for them, then `DocumentPrinter::print()` and `printed_path`, inside the same try (a throw deletes the printed copy as `DocumentDecisions` does).
- [ ] **Step 4: Run** the filter, then `php artisan test --filter=Documents`. Expected: PASS, with `DecideDocumentTest` unchanged.
- [ ] **Step 5: Commit proposal** (`feat(documents): the creator signs first while sending`).

### Task 3: Backend — deleting, and the documents

**Files:**
- Test: `tests/Feature/Documents/DeleteDocumentTest.php`
- Modify: `docs/superpowers/specs/2026-11-22-documents-design.md` (§5 "Be named as an approver" and "Delete" rows, §7.1, §7.6), `docs/API_DOCUMENTATION.md` (§20.5, §20.6 body and refusals and an example, §20.18 abilities), `postman/Alraqi-ERP.postman_collection.json` (a "Create — signing first" request), `docs/DECISION_ROUND_DOCUMENTS.md` (the four rulings, dated 2026-12-03)

- [ ] **Step 1: Write the failing test:** a document signed first by its creator can be deleted by the creator (204, approval Cancelled); after the next approver approves, deletion is refused with «لا يمكن حذف مستند بعد أول توقيع عليه.».
- [ ] **Step 2: Run** it. Expected: it may PASS already, since a skipped step is not a decision. If it passes, ledger it as a pinning test, not a fix.
- [ ] **Step 3: Write the documents**, with the exact body and refusals from Tasks 1–2. §7.6 gains: "the creator's own card on a step skipped as theirs is not a signature by someone else".
- [ ] **Step 4: Run** `php artisan test` (whole suite, to a log file) and `vendor/bin/pint --test` on the changed PHP files. Expected: green.
- [ ] **Step 5: Commit proposal.**

### Task 4: Dashboard — the switch, the password, the pad

**Repository:** `erp-dashboard`

**Files:**
- Modify: `src/sections/documents/documentPayload.js`, `src/sections/documents/CreateDocument.jsx`, `src/sections/documents/ApproverList.jsx`, and the abilities read (wherever `creates_documents` is read)
- Reuse: `signing.js` (`CONFIRMED_BY_PASSWORD`), `useSignatureRetry.js`, `SignaturePadModal.jsx`, the password field of `ConfirmMarkModal.jsx`
- Test: `src/sections/documents/documentPayload.test.js`

- [ ] **Step 1: Write the failing tests:** the payload with `signFirst` carries `sign_first=1`, `confirmed_by=2` and `password`, and no approver ids are needed; without it, unchanged; the form's own check allows zero approvers only with `signFirst`.
- [ ] **Step 2: Run** `npx vitest run src/sections/documents`. Expected: FAIL.
- [ ] **Step 3: Implement.** The switch appears only when `signs_when_sending` is true. When it is on, the approver list draws the fixed first row and numbers the others from 2. «إرسال للاعتماد» opens the password modal titled «التوقيع والإرسال». A 428 opens the pad and resends once (`useSignatureRetry`). A 422 on `password` shows in the modal, as for a decision.
- [ ] **Step 4: Run** the tests and `npm run build`. Then a browser walk with an owner-signed-in session: create signed first, then delete it, then create again and approve as the next approver. Expected: green; the walk's PDF shows the creator's card first.
- [ ] **Step 5: Commit proposal.**

### Task 5: App — the form and the body

**Repository:** `alraqi-erp-app`

**Files:**
- Modify: `lib/features/documents/domain/document_requests.dart` (`CreateDocumentForm.signFirst`, `createProblems`, `toCreateBody`), `lib/features/documents/domain/documents_abilities.dart` (or wherever `DocumentsAbilities` lives: `signsWhenSending`), `lib/features/documents/domain/mark.dart` (`MarkKind.sendSigned`: a body with the confirmation alone)
- Test: `test/features/documents/document_requests_test.dart`, the abilities and mark tests

**Interfaces:**
- Produces: `toCreateBody(form, {MarkConfirmation? confirmation})`, which adds `sign_first`, `confirmed_by` and `password` when `form.signFirst`; `createProblems` lets `approvers` be empty only when `signFirst`.

- [ ] **Step 1: Write the failing tests** (the fields above; the abilities parse, with a missing key read as false).
- [ ] **Step 2: Run** `flutter test test/features/documents`. Expected: FAIL.
- [ ] **Step 3: Implement.** Every exhaustive `switch` on `MarkKind` gets `sendSigned`; its sheet title is «التوقيع والإرسال».
- [ ] **Step 4: Run** the tests. Expected: PASS.
- [ ] **Step 5: Commit proposal.**

### Task 6: App — the switch, the sheet, the pad

**Files:**
- Modify: `lib/features/documents/presentation/widgets/approver_list_field.dart` (the fixed row), `lib/features/documents/presentation/screens/create_document_screen.dart` (the switch, shown only when `signsWhenSending`), `lib/features/documents/presentation/providers/document_submit_controller.dart` / `create_document_controller.dart` (submit with a confirmation through `sendWithSignature`)
- Test: `test/features/documents/create_document_screen_test.dart`, `create_document_controller_test.dart`

- [ ] **Step 1: Write the failing tests:**
  - the switch is hidden without `signsWhenSending`;
  - on: the fixed row reads «1. أنت — توقيعك عند الإرسال», the others are numbered from 2, and «إرسال للاعتماد» with no other approver is allowed;
  - send opens «التوقيع والإرسال»; a password confirmation sends `sign_first`, `confirmed_by` 2 and `password`;
  - a 422 on `password` stays in the sheet, emptied;
  - a 428 opens the pad; saving resends once, with the same confirmation, with no second prompt;
  - a lost answer after the upload began gives the existing uncertain message.
- [ ] **Step 2: Run** them. Expected: FAIL.
- [ ] **Step 3: Implement**, reusing `showMarkSheet` and `sendWithSignature` as the mark flow does.
- [ ] **Step 4: Run** `flutter test` (whole suite, to a log) and `flutter analyze`. Expected: green, with analyze at the 5 existing issues.
- [ ] **Step 5: Commit proposal.**

### Task 7: Scenarios and the record

**Files:**
- Modify: `alraqi-erp-app/docs/manual-test-scenarios/documents-app.md` (DOC-NEW-03: sign first with a fingerprint on a real phone, then the next approver; DOC-NEW-04: sign first alone, with no signature yet → the pad), `alraqi-erp-system/docs/EMPLOYEE_APP_V1_WORK_ORDER.md` (a dated entry)
- [ ] **Step 1: Write them.** Arabic copy as in Global Constraints.
- [ ] **Step 2: Commit proposals** for both repositories.
