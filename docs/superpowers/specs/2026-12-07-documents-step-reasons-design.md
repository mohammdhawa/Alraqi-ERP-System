# Documents: a skipped step says why — design (short)

Owner's rulings of 2026-12-07, after the creator-signs-first browser walk.

## Intent

A document's skipped steps **show their reason** on the document screens,
instead of the bare «لم تُطلب», so the route reads truthfully.

## How we got here

1. The owner first ruled that when a named manager rejects a document المدير
   العام created, his last step should end "closed by rejection".
2. On a document that rejection does not end anything (D30.2): only the
   decisive step decides, and on his own document there is none left, so the
   rejection card is recorded and the document ends **approved** once his
   managers have acted (`DecideDocumentTest::test_the_gm_s_own_document_is_approved_once_his_managers_sign`).
   "Closed by rejection" would be false.
3. Owner, 2026-12-07: **keep D30.2.** His last step keeps its true reason,
   «المعتمد هو مقدِّم الطلب», now shown on screen.
4. The «قررتُ فيه» box ruling needs nothing: no such box exists, and a document
   signed first is already in the creator's الواردة box (their step is on the
   route). The progress ledger's note saying otherwise was corrected.

## Today

`DocumentResource` sends each step's `status {value, label}` and `skip_reason`
as a bare number. The dashboard (`DocumentSteps.jsx`) and the app
(`document_steps_card.dart`) draw only `status.label`, so every skipped step
reads «لم تُطلب».

## Approaches

- **A. The label in `DocumentResource` (picked).** A skipped step's
  `status.label` becomes its reason's label. The clients need no change: they
  draw the server's label.
- B. Send a separate reason label and teach both clients to draw it. Rejected:
  three repositories for what one server change does.

## Design

In `DocumentResource`'s `steps`, for a step reported `Skipped`:
`status` = `{value: 4, label: $step->skip_reason->label()}`, falling back to
`StepStatus::Skipped->label()` («لم تُطلب») when it has no reason.

- المدير العام's own decisive step: «المعتمد هو مقدِّم الطلب»;
- behind the administrator's closing (§7.8): «أُغلقت بقرار مدير النظام»;
- any other reason the engine records gets its own label the same way. (On a
  document, «أُغلقت برفض الطلب» does not occur: only the decisive step, always
  last, ends a route by rejecting.)

Unchanged: `status.value`, `skip_reason`; the creator's first signature still
reported «موافقة»; the engine and its own view (`GET /api/approvals/{id}`);
leave and swaps.

## Tests and record

- Feature tests through `GET /api/documents/{id}`: المدير العام's own document
  (decisive step «المعتمد هو مقدِّم الطلب», also after a named manager's
  rejection, the document approved); the administrator's closing
  («أُغلقت بقرار مدير النظام»).
- `docs/API_DOCUMENTATION.md` (the document's `steps`),
  `2026-11-22-documents-design.md` (§16), `DECISION_ROUND_DOCUMENTS.md`
  (2026-12-07: D30.2 kept; skipped steps show their reason).
