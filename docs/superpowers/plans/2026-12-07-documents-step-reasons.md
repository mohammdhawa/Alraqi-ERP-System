# Documents: a skipped step says why — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** On a document, a skipped step's `status.label` is its reason
(«المعتمد هو مقدِّم الطلب», «أُغلقت بقرار مدير النظام», …) instead of «لم تُطلب».

**Architecture:** One change in `DocumentResource`'s `steps` mapping. The
dashboard and the app already draw `status.label`, so neither changes. The
approvals engine and its own view are untouched.

**Tech Stack:** Laravel 11 / PHPUnit (`alraqi-erp-system` only).

**Spec:** `docs/superpowers/specs/2026-12-07-documents-step-reasons-design.md`

## Global Constraints

- Never modify `app/Modules/Approvals/**` (the engine).
- D30.2 stays: a named manager's rejection of المدير العام's own document is
  recorded and the document ends approved once his managers act.
- `status.value` (4) and `skip_reason` (the number) are unchanged; only
  `status.label` changes for a skipped step.
- The creator's first signature is still reported `{value: 2, label: «موافقة»}`.
- A skipped step with no reason keeps «لم تُطلب».
- Never commit, stage or push: the owner does. Commit steps append to
  `.superpowers/sdd/2026-12-03-documents-creator-signs-first/commit-proposals.md`.

## Review Focus

1. The creator's signed-first step must not pick up «المعتمد هو مقدِّم الطلب»: it is reported approved, label «موافقة» (already pinned by `CreatorSignsFirstTest::test_the_creator_signs_first_with_the_password`; must stay green).
2. The engine's own `/api/approvals/{id}` keeps its own `skip_reason_label` and status (pinned by `CreatorSignsFirstTest::test_the_engine_still_reads_the_step_as_skipped`; must stay green).
3. The documents list (`GET /api/documents?box=…`) uses the same resource, so its rows change the same way — covered by Task 1's list assertion.

---

### Task 1: The reason as a skipped step's label

**Files:**
- Modify: `app/Modules/Documents/Resources/DocumentResource.php` (the `steps` map, lines 125–141)
- Test: `tests/Feature/Documents/DecideDocumentTest.php`, `tests/Feature/Documents/DocumentClosingTest.php`

**Interfaces:**
- Consumes: `SkipReason::label(): string`, `StepStatus::label(): string` (exist).
- Produces: `steps[].status.label` = the reason's label when `status.value` is 4.

- [ ] **Step 1: Write the failing tests**

In `DecideDocumentTest`, extend `test_the_gm_s_own_document_is_approved_once_his_managers_sign`
(after the existing assertions) and add one test:

```php
// His own decisive step says why it was never asked, even after a1's rejection.
Sanctum::actingAs($this->accounts['gm']);
$this->getJson("/api/documents/{$this->document->id}")
    ->assertOk()
    ->assertJsonPath('data.steps.2.status.value', StepStatus::Skipped->value)
    ->assertJsonPath('data.steps.2.status.label', 'المعتمد هو مقدِّم الطلب')
    ->assertJsonPath('data.steps.2.skip_reason', SkipReason::Requester->value)
    ->assertJsonPath('data.steps.0.status.label', 'رفض');

public function test_the_list_shows_the_reason_too(): void
{
    $this->send('gm', ['a1']);

    Sanctum::actingAs($this->accounts['gm']);
    $this->getJson('/api/documents?box=outgoing')
        ->assertOk()
        ->assertJsonPath('data.0.steps.1.status.label', 'المعتمد هو مقدِّم الطلب');
}
```

(Check the step indexes against `send('gm', ['a1','a2'])`: a1, a2, gm → the
decisive step is index 2; with `['a1']` it is index 1. Adjust the list path to
the resource's paginated shape if it differs from `data.0`.)

In `DocumentClosingTest::test_the_administrator_closes_a_signed_document_as_not_completed`,
after the `foreach` over `['a2', 'gm']`:

```php
$this->getJson("/api/documents/{$document->id}")
    ->assertOk()
    ->assertJsonPath('data.steps.1.status.label', 'أُغلقت بقرار مدير النظام')
    ->assertJsonPath('data.steps.2.status.label', 'أُغلقت بقرار مدير النظام');
```

(acting as the administrator, who is already signed in there for `close()`.)

- [ ] **Step 2: Run them to see them fail**

Run: `php artisan test --filter='DecideDocumentTest|DocumentClosingTest'`
Expected: FAIL — the label is «لم تُطلب».

- [ ] **Step 3: Implement**

In the `steps` map, after `$status` is decided: when `$status === StepStatus::Skipped`,
the label is `$step->skip_reason?->label() ?? $status->label()`; otherwise
`$status->label()`. Update the class docblock line on steps if it describes the label.

- [ ] **Step 4: Run the documents suite**

Run: `php artisan test --filter=Documents`
Expected: PASS, with `CreatorSignsFirstTest` unchanged and green.

- [ ] **Step 5: Commit proposal**

Append to `commit-proposals.md`: files above;
`feat(documents): a skipped step shows its reason`.

### Task 2: The record

**Files:**
- Modify: `docs/API_DOCUMENTATION.md` (the document's `steps` paragraph near line 5032: a skipped step's `status.label` is its reason, e.g. «المعتمد هو مقدِّم الطلب»; `value` stays 4),
  `docs/superpowers/specs/2026-11-22-documents-design.md` (§16, the same line),
  `docs/DECISION_ROUND_DOCUMENTS.md` (a dated entry under «L. Decided after the build»: 2026-12-07 — D30.2 kept for المدير العام's own documents after the walk; a document's skipped steps show their reason; the «قررتُ فيه» note withdrawn, a document signed first is in the creator's الواردة box)

- [ ] **Step 1: Write the three entries** with the exact labels above.
- [ ] **Step 2: Run** `php artisan test` (whole suite, to `.superpowers/sdd/2026-12-03-documents-creator-signs-first/step-reasons-suite.log`) and `vendor/bin/pint --test app/Modules/Documents/Resources/DocumentResource.php`.
  Expected: green (1 skipped: pdftotext, pre-existing).
- [ ] **Step 3: Commit proposal** (`docs(documents): skipped steps show their reason; D30.2 kept`).
