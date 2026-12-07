# Technical debt ledger

Known shortcomings that were found, judged and **deliberately left** for later:
each is small enough not to block a release, and each has a known fix. One line
of what is wrong, where, what a person meets, and what fixing it takes.

Add an entry when a review or a walk defers a finding; remove it in the change
that fixes it. Decisions that need the owner are marked **(owner)**.

This replaces the stale "Existing Known Technical Debt" section of
`AI_AGENT_BASE_PROMPT.md` (see `START_HERE.md`).

---

## Documents (pieces 1–6) — recorded 2026-12-01

From the two whole-branch reviews of piece 6 (2026-11-30 and 2026-12-01) and
the browser walk with the owner (2026-12-01). Repository: `erp-dashboard`
unless it says the backend.

### Behaviour

| # | Where | What a person meets | Fix |
|---|---|---|---|
| D-1 | `sections/approvals/ApprovalRequest.jsx`, `sections/leave/LeaveRequest.jsx` (reassign) | A reassign refused because the request moved on (403/404/409) keeps the dialog open with the message inside, while the page reloads; the documents screens close it in that case | Close the dialog on 403/404/409 there too, with `refreshAfterRefusal` |
| D-2 | `main.jsx`, `utils/tokenStore.js` (`afterSignInElsewhere`) | A sign-in in another tab reloads this tab **without a warning**, so a half-filled «إنشاء مستند» or «إرسال إعلان» form is lost (the template editor alone warns before leaving). A tab still starting up is told to resume, which runs a second session bootstrap beside the first | A short toast before the reload; skip "resume" while the bootstrap is in flight |
| D-3 | `sections/documents/CreateDocument.jsx`, `SendToEmployee.jsx` | A صادر number taken by someone else is recognised by **matching the server's message text** («رقم الصادر»); a reworded message would no longer reach the number field. `SendToEmployee` neither focuses the field nor shows the description's error | Read `errors.export_number` instead of the message |
| D-4 | `sections/documents/SignaturePadModal.jsx` | On a 409 (a signature already saved, from the app say) the pad continues without saying so; a failed `canvas.toBlob` has no retry | Toast the 409's message; retry `toBlob` once |
| D-5 | `sections/documents/DocumentFilterBar.jsx` | The «المنشئ» filter label shows to a caller without `hr.employees.view`, whose picker renders nothing | Hide the column with the picker |
| D-6 | `sections/documents/ExportRegister.jsx` | A `documents.view` holder without `departments.view` reads a client-worded refusal that misleads about who may read registers | Show the server's own refusal |
| D-7 | `sections/documents/TemplatePicker.jsx` | The picker shows the first 50 templates, with no paging | Page it, or search on the server |
| D-8 | ability-gated screens; `refreshCurrentUser` | When `/me/documents-abilities` fails, the gated screens offer no retry; `refreshCurrentUser` does not re-read the abilities | A retry on the gate; re-read with the user |
| D-9 | `sections/announcements/AnnouncementView.jsx`, `sections/documents/Letterhead.jsx` | An announcement image that fails to load disappears silently; a failed letterhead image leaves a spinner beside the error | Show the failure in place |
| D-10 | number fields of the template form | The client refuses ".5" and "1e3", which the server accepts | Match the server's numeric rule |
| D-11 | `sections/documents/DocumentBoxes.jsx` | Switching boxes from the menu sends one wasted request with the old filters (the result stays correct). The box also reads its URL only when it mounts, so a link to the same box with other filters, followed from that box, does not re-filter | Derive the filters from the URL on every change |
| D-12 | `sections/documents/DocumentPage.jsx` | The signature pad opens on top of the confirmation dialog; the look was not reviewed on narrow screens | Check on a phone width; close or dim the dialog under it |
| D-13 | `ExportRegisterRowResource` (backend) and `ExportRegister.jsx` | **(owner)** سجل الصادر rows do not open their document: the row carries no document id | Add the id to the row (a backend change) |

### Portability (backend)

| # | Where | What | Fix |
|---|---|---|---|
| D-14 | `Documents/Controllers/DocumentController.php`, `Documents/Services/DocumentStatistics.php` | `'Asia/Damascus'` is written in the code rather than read from `config('app.timezone')`; the statistics group months with `substr(created_at, 1, 7)`, which works on MySQL and SQLite but not on PostgreSQL | Read the time zone from config; group with the driver's date function |

### Owner checks

| # | What | State |
|---|---|---|
| D-15 | **(owner)** «إرسال مستند إلى موظف» needs `hr.employees.view` for its recipient picker. Every manager of a unit under HR who should send must hold it | Checked on the local data, 2026-12-01: إدارة الموارد البشرية's manager holds it; قسم الاستقطاب والتوظيف's manager has **no user account yet**, so no permission. Check the production data before the release |

## Documents app (piece 7) — recorded 2026-12-03

From the whole-branch review of piece 7. Repository: `alraqi-erp-app`.

| # | Where | What a person meets | Fix |
|---|---|---|---|
| D-17 | `documents/presentation/widgets/mark_sheet.dart` | If the biometric check throws an error the gate does not catch, the sheet's confirm button stays disabled | Treat any error from `available()` as "no biometric" |
| D-18 | `documents/data/document_share.dart` | «مشاركة» fails on an iPad with the generic error: the share sheet needs an anchor there | Pass the button's rect as `sharePositionOrigin` |
| D-19 | the file and photo pickers (documents and leave) | Copies of uploaded files stay in the app's cache after sign-out | `FilePicker.platform.clearTemporaryFiles()` and the photos' folder in the sign-out wipes |
| D-20 | `documents/presentation/screens/document_screen.dart` | After a decision, a later pull-to-refresh may briefly show the decision's answer instead of the newer read; a double tap opens two confirmation sheets | Drop the stand-in once the re-read lands; guard the buttons while a sheet is open |
| D-21 | `documents/presentation/widgets/template_fields_form.dart` | An optional date or select field cannot be emptied once filled | A clear button on both |
| D-22 | `documents/presentation/widgets/document_comments_section.dart` | A comment whose answer was lost may be added twice on retry | Re-read the thread before showing the failure |
| D-23 | create and send in the app | **(owner)** A lost answer after the upload began says the document may exist and sends the person to «المستندات»; it does not find the document itself | An idempotency key on `POST /documents` and `/documents/to-employee` (a backend change) |

### Not exercised in the browser walk

Covered by backend tests, not walked with real data (`erp-dashboard/docs/MANUAL_DASHBOARD_TEST_SCENARIOS.md` §18.2). Every other part of E2E-021–E2E-035 was walked on 2026-12-01.

- E2E-029: the attention list with a really stuck document. It needs المدير العام moved while a document waits on him, which changes the organisation's data; the list's reasons are covered by `DocumentsNeedingAttentionTest`, and reassigning and closing were walked on a pending document's page.
- E2E-033: a new approval card carrying a **replaced** stamp. Replacing a stamp and an older document keeping its old one were walked; the new card needs that unit's manager to approve after the replacement (`UnitStampTest::test_replacing_keeps_the_old_version_readable` and `DocumentPrinterTest::test_a_rebuild_prints_each_marks_own_stamp_version` cover the stamp a card takes).

## Documents: the creator signs first — recorded 2026-12-03

From the whole-branch review of signing first while sending (`docs/superpowers/plans/2026-12-03-documents-creator-signs-first.md`). Repositories: all three.

| # | Where | What a person meets | Fix |
|---|---|---|---|
| D-24 | `erp-dashboard` `CreateDocument.jsx` | A lost answer on a signed send (no connection after the upload, a 5xx) closes the password modal onto the form with the error; the form can be sent again blindly, unlike the app's «تعذّر التأكد من إرسال المستند…» | The app's uncertain line on the dashboard; an idempotency key on `POST /documents` (D-23) |
| D-25 | `alraqi-erp-app` `create_document_screen.dart` | After a signed send succeeds, the screen navigates while the mark sheet may still be closing | Check on a real phone (DOC-NEW-03); await the sheet's close before navigating |
| D-26 | `DocumentResource`, the PDF | When المدير العام signs first, his first card is not drawn as decisive, and he appears twice in the route (first, and his skipped last step) | Owner to decide how his route should read |
| D-27 | `DocumentCreation::signFirst` | The PDF is printed inside the creation transaction, so the register's صادر counter stays locked while it prints | Print after the commit, with a rebuild on failure |
| D-28 | the dashboard and the app | The confirm button reads «توقيع وإرسال» on the dashboard and «تأكيد» in the app | One wording, owner's choice |
| D-29 | `tests/Feature/Documents/CreateFromTemplateTest.php` | The template test signed first does not assert the card's `position` is 1 | Add the assertion |
| D-30 | `erp-dashboard` `ConfirmMarkModal.jsx` | An `errors.confirmed_by` (a client bug only) is kept in the modal but not drawn | Draw it under the password field |
