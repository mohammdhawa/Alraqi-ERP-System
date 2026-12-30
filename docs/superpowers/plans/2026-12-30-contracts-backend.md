# Contracts, part 1 — backend — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** HR records, renews and corrects employees' contracts through the API; who ends soon, has ended or has none is readable; the manager gives an opinion; the employee reads their own; and each is reminded in time.

**Architecture:** One new table, `employee_contracts`. A pure class, `ContractHistory`, takes one person's contracts and answers when each really ends and what state the person is in; nothing derived is stored. `EmployeeContracts` is the only writer, `ContractStatusList` the only list over many people, `ContractRenewals` the manager's part, `ContractReminders` the morning. The signed copy is an ordinary paper written by `EmployeePapers`.

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2026-12-30-contracts-design.md` (approved 2026-12-30), all but §11 and §12 step 4. Base: `origin/main` at `adf684d`; work on a new branch `contracts`.

**Commits:** the owner decides them. No task commits; each ends with its tests green and Pint clean.

## Global Constraints

- "Nothing here disables an account, changes a status or stops attendance." (§1.3)
- "Two are never in force on the same day … a contract also ends the day before the next one starts." The signed date is always kept; the shorter one is worked out, never stored. (§4.1)
- "A contract is valid **through** its last day and has ended from the next day", in company dates: `AttendanceCalendar::today()`. (§4)
- Kinds: قصير 1 (last day required, 3 months proposed), طويل 2 (required, 12), نقل 3 (optional), مفتوح 4 (none). (§4)
- "Ends soon" is 60 days left or less; the manager and the employee are told at 30 or less. (§5, §6)
- "**Nobody records, corrects or removes their own contract,** the administrator included." (§8) And nobody, the administrator included, is shown the opinion or the note on their own. (§7)
- The signed copy reads through `hr.employees.viewSalary`; attaching one needs it too. (§4.3)
- A file: PDF, JPG or PNG, up to 10 MB, by `PaperRules::file()`; a failed save leaves no file and no paper.
- `API_BUILD_STANDARD.md`: thin controllers with `ApiRespond`, services, form requests, resources, Arabic messages, `audit` middleware, `permission:` before `can:`, a key left out means "you may not see this", fixed query counts on lists, Pint clean.
- Never run `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` or `schema:dump`; the owner's `raqi_erp` is not touched. Never open or repeat the values of the Postman collection's variables.

## Decisions this plan makes (K1–K10)

- **K1 — The own-contract rule lives in the service,** as `EmployeePapers::refuseOwn` does: `Gate::before` lets the administrator past every policy.
- **K2 — Shortening is confirmed by a field.** A write that brings a contract's real last day forward by more than one day, or gives an open contract one, answers **422** on `confirm_shortening` with the sentence to show; the same request with `confirm_shortening: true` goes through. For an open contract the sentence ends «بدل أن يبقى مفتوحاً». One day is the ordinary renewal of §4.1.
- **K3 — «متعاقد» needs a last day** is checked on the person's **latest** contract only, so an old open contract can still be entered.
- **K4 — The note, the opinion and its note are redacted in the audit trail** (`hr_note`, `advice`, `advice_note`): it says who changed them and when, not what they said. The trail has no notion of whose record a row is, so gating by permission would show a holder their own. *Cost if wrong:* an earlier opinion cannot be recovered once it is changed.
- **K5 — The link to a copy moves with the copy.** Replacing the linked paper points the contract at the new one; removing it points back at the one it had replaced; with none, `copy` is null.
- **K6 — عقد العمل takes no expiry date:** `EmployeeDocumentType::hasExpiry()`, served as `has_expiry`. A date already stored on one is ignored by reminders and states, not deleted.
- **K7 — The list is computed in memory, then paged,** as `paper-status`: about 250 people, no stored state.
- **K8 — The three reminder columns are written past the audit trail and before the message,** as the papers' are.
- **K9 — A manager's list is worked out live** from `ManagementChain`; nothing stores who was asked. After a renewal, an answer is refused with **409**.
- **K10 — An unknown employment type needs a contract** but may be open or dated.

## Review Focus

- **An HR employee reading their manager's opinion of themselves**, through the record, the page, `/api/me/contracts` or the audit trail. Expected: the keys are absent. Task 4 `test_own_note_and_opinion_are_hidden`, Task 5 `test_own_row_hides_the_opinion`, Task 2 `test_the_trail_never_holds_the_opinion`.
- **A wrong year typed for a renewal**, which silently cuts a contract short. Expected: 422 naming both dates. Task 4 `test_shortening_is_confirmed`.
- **An employee moved to another unit, or a new manager appointed, while an opinion is awaited.** Expected: today's manager sees it, the old one gets 404. Task 6 `test_the_opinion_follows_todays_manager`.
- **Contracts typed in bulk after they ended,** on the first day. Expected: HR gets one message and no employee or manager any. Task 7 `test_a_backlog_is_one_message`.
- **The scan replaced or removed on the papers' side.** Expected: the contract follows, or says it has no copy; never an error. Task 3 `test_a_contract_follows_its_copy`.

## File structure

| File (`app/Modules/HR/…` unless said) | Responsibility |
|---|---|
| `Enums/ContractKind.php`, `ContractState.php`, `RenewalAdvice.php` | the kinds and what each asks; a person's state; the opinion |
| `Support/ContractHistory.php` | one person's contracts: real last days, state, what a change shortens. Pure |
| `Support/ContractDetails.php` | what is said of a contract |
| `Models/EmployeeContract.php` | the row |
| `Exceptions/ContractException.php` | 422, 403, 409, as `PaperException` |
| `Services/EmployeeContracts.php` | record, correct, remove, attach |
| `Services/ContractStatusList.php` | the page's rows and counts |
| `Services/ContractRenewals.php` | what waits for a manager's opinion; the answer |
| `Services/ContractReminders.php`, `ContractNotifier.php` | the morning; the messages |
| `Controllers/EmployeeContractController.php`, `ContractController.php` | the record; the page |
| `app/Modules/Me/Controllers/MyContractsController.php`, `MyContractRenewalsController.php` | the employee's; the manager's |

---

### Task 1: The kinds, and one person's history

**Files:**
- Create: the three enums, `Support/ContractHistory.php`, `Models/EmployeeContract.php` (attributes and casts only; Task 2 completes it)
- Test: `tests/Unit/HR/ContractHistoryTest.php`, `tests/Unit/HR/ContractKindTest.php`

**Interfaces — Produces:**
- `ContractKind: int { Short = 1; Long = 2; Transfer = 3; Open = 4 }`: `label()` قصير، طويل، نقل، مفتوح; `endsOn(): string` `'required' | 'optional' | 'none'`; `proposedMonths(): ?int` 3, 12, null, null; `toArray(): {value, label}`; `describe(): {value, label, ends_on, proposed_months}`.
- `ContractState: string { Active = 'active'; Ending = 'ending'; Ended = 'ended'; Upcoming = 'upcoming'; Missing = 'missing' }`: labels سارٍ، ينتهي قريباً، عقده منتهٍ، لم يبدأ بعد، بلا عقد; `toArray()`.
- `RenewalAdvice: int { Renew = 1; DoNotRenew = 2 }`: labels أنصح بالتجديد، لا أنصح بالتجديد.
- `final class ContractHistory(iterable<EmployeeContract> $contracts)`, in any order:
  - `const ENDING_DAYS = 60`, `const OPINION_DAYS = 30`
  - `all(): list<EmployeeContract>` oldest first; `last(): ?EmployeeContract`
  - `endOf(EmployeeContract): ?string` the real last day
  - `inForceOn(string $day): ?EmployeeContract`
  - `stateOn(string $today, ?EmploymentType $type): ?ContractState`; null when none is needed and there is none
  - `lacksEndFor(?EmploymentType $type): bool` متعاقد whose last contract has no last day
  - `shortenedFrom(self $before): list<array{contract: EmployeeContract, from: ?string, to: string}>` (K2). For a contract not in `$before`, `from` is its own signed last day.

- [ ] **Step 1: Write the failing tests**

```php
private function contract(string $from, ?string $to, int $id = 0): EmployeeContract
{
    return (new EmployeeContract)->forceFill(['id' => $id ?: crc32($from), 'kind' => $to === null ? 4 : 1, 'starts_on' => $from, 'ends_on' => $to]);
}

public function test_a_contract_ends_on_its_date_or_the_day_before_the_next(): void
{
    $history = new ContractHistory([
        $second = $this->contract('2027-05-11', '2027-08-11'),
        $first = $this->contract('2027-02-11', '2027-05-11'),
        $open = $this->contract('2027-07-01', null),
    ]);

    $this->assertSame([$first, $second, $open], $history->all());
    $this->assertSame(['2027-05-10', '2027-06-30', null], array_map($history->endOf(...), $history->all()));
    $this->assertSame($second, $history->inForceOn('2027-05-11'));
    $this->assertNull($history->inForceOn('2027-02-10'));
}

#[DataProvider('states')]
public function test_the_state(array $contracts, ?EmploymentType $type, ?ContractState $expected): void
{
    $history = new ContractHistory(array_map(fn (array $c) => $this->contract(...$c), $contracts));

    $this->assertSame($expected, $history->stateOn('2027-06-01', $type));
}

public static function states(): array
{
    $contracted = EmploymentType::Contracted;

    return [
        'none, contracted'            => [[], $contracted, ContractState::Missing],
        'none, tenured'               => [[], EmploymentType::Tenured, ContractState::Missing],
        'none, unknown type'          => [[], null, ContractState::Missing],
        'none, awaiting'              => [[], EmploymentType::AwaitingTenure, null],
        'none, collective'            => [[], EmploymentType::Collective, null],
        '61 days left'                => [[['2027-01-01', '2027-08-01']], $contracted, ContractState::Active],
        '60 days left'                => [[['2027-01-01', '2027-07-31']], $contracted, ContractState::Ending],
        'its last day'                => [[['2027-01-01', '2027-06-01']], $contracted, ContractState::Ending],
        'the day after'               => [[['2027-01-01', '2027-05-31']], $contracted, ContractState::Ended],
        'ended, renewal starts later' => [[['2027-01-01', '2027-05-31'], ['2027-06-10', '2027-12-10']], $contracted, ContractState::Upcoming],
        'ending, renewal recorded'    => [[['2027-01-01', '2027-06-15'], ['2027-06-15', '2027-12-15']], $contracted, ContractState::Active],
        'only one, not started'       => [[['2027-07-01', '2027-12-01']], $contracted, ContractState::Upcoming],
        'open, tenured'               => [[['2020-01-01', null]], EmploymentType::Tenured, ContractState::Active],
        'open, contracted'            => [[['2020-01-01', null]], $contracted, ContractState::Missing],
        'ended, collective'           => [[['2027-01-01', '2027-05-31']], EmploymentType::Collective, ContractState::Ended],
    ];
}

public function test_what_a_change_shortens(): void
{
    $running = $this->contract('2027-01-01', '2027-06-30', 1);
    $before = new ContractHistory([$running]);

    $renewed = new ContractHistory([$running, $this->contract('2027-06-30', '2027-12-30', 2)]);
    $this->assertSame([], $renewed->shortenedFrom($before));   // one day: an ordinary renewal

    $early = new ContractHistory([$running, $this->contract('2027-03-15', null, 2)]);
    $this->assertSame([['contract' => $running, 'from' => '2027-06-30', 'to' => '2027-03-14']], $early->shortenedFrom($before));

    $older = $this->contract('2026-06-01', '2027-02-01', 3);   // entered late, runs into the next
    $this->assertSame([['contract' => $older, 'from' => '2027-02-01', 'to' => '2026-12-31']], (new ContractHistory([$older, $running]))->shortenedFrom($before));
}
```

`ContractKindTest`: `describe()` of the four, exactly as above.

- [ ] **Step 2: Run them.** `php vendor/bin/phpunit tests/Unit/HR` — Expected: FAIL (class not found).
- [ ] **Step 3: Implement.** Dates compare as `Y-m-d` strings. The state, in order: no last contract → Missing or null; `lacksEndFor` → Missing; last contract not started → Active if another is in force, else Upcoming; last one ended → Ended; within 60 days → Ending; else Active.
- [ ] **Step 4: Run again.** Expected: PASS.

---

### Task 2: The table, the model and the permission

**Files:**
- Create: `database/migrations/HR/2026_12_30_100000_create_employee_contracts_table.php`
- Modify: `EmployeeContract.php`, `Employee.php`, `app/Providers/AppServiceProvider.php` (morph map), `app/Modules/Auth/Resources/AuditTargetStub.php`, `AuditLogDetailResource.php`, `app/Modules/Auth/Support/PermissionReach.php`, `app/Shared/Services/AuditLogService.php`, `database/seeders/PermissionSeeder.php`, `Policies/EmployeePolicy.php`
- Test: `tests/Feature/HR/Contracts/ContractTablesTest.php`, `ContractFixtures.php` (trait), `tests/Feature/Auth/PermissionSeederTest.php`

**Interfaces — Produces:**
- Columns, design §9 with K4's names: `employee_id` (cascade), `kind` unsigned tiny, `starts_on` date, `ends_on` date null, `employee_document_id` null (null on delete), `hr_note` string 1000 null, `recorded_by` → users null, `advice` unsigned tiny null, `advice_note` string 1000 null, `advised_by` → employees null, `advised_at` null, `hr_60_notified_at`, `notified_30_at`, `ended_notified_at` null, `removal_reason` string 1000 null, `timestamps()`, `softDeletes()`. Indexes `(employee_id, starts_on)`, `ends_on`.
- `EmployeeContract` (`HasAuditLog`, `SoftDeletes`): `employee()`, `copy()` (BelongsTo `EmployeeDocument`; a removed paper reads as null), `adviser()`.
- `Employee::contracts(): HasMany`.
- Morph alias `employee_contract` («عقد عمل»); audit values need `['hr.contracts.manage']`; `sanitize()` redacts `hr_note`, `advice`, `advice_note`.
- Permission `hr.contracts.manage`, «إدارة عقود الموظفين», in `ROW_SCOPED`, given to no role. `EmployeePolicy::manageContracts(User, Employee): Response`.
- Fixtures, on top of `PaperFixtures` (`use PaperFixtures;`): `contractsUser(array $extra = [], ScopeType $scope = ScopeType::Company, ?int $unitId = null, ?Employee $employee = null): User` holding `hr.employees.view` and `hr.contracts.manage`; `contractOf(Employee, string $from, ?string $to, array $extra = []): EmployeeContract` (kind مفتوح when `$to` is null, else قصير); `contracted(array $with = []): Employee` with employment type متعاقد; `managed(): array{0: Department, 1: Employee, 2: User, 3: Employee}` a unit, its manager with an account, and an employee in it.

- [ ] **Step 1: Write the failing tests.** `PermissionSeederTest`: `TOTAL = 60`, `'hr.contracts.manage'` in its sorted place, and a docblock line. `ContractTablesTest`:

```php
public function test_the_trail_never_holds_the_opinion(): void
{
    $contract = $this->contractOf($this->contracted(), $this->day(-300), $this->day(20), ['hr_note' => 'سر أول']);
    $contract->update(['advice' => RenewalAdvice::DoNotRenew, 'advice_note' => 'سر ثانٍ']);

    $rows = DB::table('audit_logs')->where('auditable_type', 'employee_contract')->get();
    $this->assertCount(2, $rows);
    $this->assertSame('***REDACTED***', json_decode($rows[0]->new_values, true)['hr_note']);
    $changed = json_decode($rows[1]->new_values, true);
    $this->assertSame(['***REDACTED***', '***REDACTED***'], [$changed['advice'], $changed['advice_note']]);
}

public function test_a_removed_paper_is_no_copy(): void
{
    $employee = $this->contracted();
    $paper = $this->paper($employee, EmployeeDocumentType::Contract);
    $contract = $this->contractOf($employee, $this->day(-10), $this->day(300), ['employee_document_id' => $paper->id]);
    $paper->delete();

    $this->assertNull($contract->fresh()->copy);
}
```

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/HR/Contracts tests/Feature/Auth`. Expected: PASS, `MorphMapTest` and `AuditTargetStubTest` included.

---

### Task 3: The papers' side

**Files:**
- Modify: `Enums/EmployeeDocumentType.php`, `Requests/PaperRules.php`, `Support/PaperDetails.php`, `Models/EmployeeDocument.php`, `Services/EmployeePapers.php`, `Services/PaperStatusList.php`, `Services/PaperReminders.php`
- Test: `tests/Feature/HR/Contracts/ContractPapersTest.php`, `tests/Unit/HR/EmployeeDocumentTypeTest.php`, and the two tests that pin a type's shape

**Interfaces — Produces:**
- `EmployeeDocumentType::hasExpiry(): bool`, false for `Contract` alone; `has_expiry` in `describe()`.
- `EmployeeDocument::scopeExpiring(Builder)`: types that have an expiry; used by `PaperStatusList::datedFor()` and `PaperReminders::due()`. `expiryOn()` is null for the others.

- [ ] **Step 1: Write the failing tests**

```php
public function test_a_contract_follows_its_copy(): void
{
    $employee = $this->contracted();
    $by = $this->papersUser(['hr.employees.viewSalary']);
    $papers = app(EmployeePapers::class);
    $details = new PaperDetails(EmployeeDocumentType::Contract, null, null, null, null);
    $first = $papers->add($employee, $details, $this->pdf(), $by);
    $contract = $this->contractOf($employee, $this->day(-10), $this->day(300), ['employee_document_id' => $first->id]);

    $second = $papers->add($employee, $details, $this->pdf(), $by, $first->id);
    $this->assertSame($second->id, $contract->fresh()->copy->id);
    $papers->remove($second, 'أُضيفت بالخطأ', $by);
    $this->assertSame($first->id, $contract->fresh()->copy->id);
    $papers->remove($first->fresh(), 'أُضيفت بالخطأ', $by);
    $this->assertNull($contract->fresh()->copy);
}
```

| Test | Asserts |
|---|---|
| `test_a_contract_paper_takes_no_expiry_date` | POST type 7 with `expires_at`: 422 «تاريخ نهاية العقد يُسجَّل في العقود، لا على الورقة.»; without it 201 |
| `test_a_paper_corrected_to_a_contract_loses_its_date` | PATCH a dated type 8 to 7 without sending `expires_at`: 200, `expires_at` null; the same when accepting an upload |
| `test_an_old_date_on_a_contract_paper_is_ignored` | a stored type 7 row with yesterday's date: `expiry` null, not in `paper-status`, no reminder, and the required type 7 is present |
| `test_a_linked_papers_type_stays` | PATCH type 7 → 9 while linked: 422 on `type` «هذه نسخة عقد مسجَّل. غيّر نسخة العقد أولاً.» |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The link moves inside `file()` and `remove()`, under the lock they already take.
- [ ] **Step 4: Run** `tests/Feature/HR tests/Unit/HR tests/Feature/Documents`. Expected: PASS.

---

### Task 4: HR records, corrects, removes and attaches

**Files:**
- Create: `Support/ContractDetails.php`, `Exceptions/ContractException.php`, `Services/EmployeeContracts.php`, `Controllers/EmployeeContractController.php`, `Requests/ContractRules.php`, `StoreContractRequest.php`, `UpdateContractRequest.php`, `ContractCopyRequest.php`, `Resources/ContractResource.php`
- Modify: `app/Modules/HR/routes.php`
- Test: `tests/Feature/HR/Contracts/RecordContractsTest.php`, `ContractCopyTest.php`

**Interfaces:**
- Consumes: `ContractHistory`; `EmployeePapers::lock()`, `file()`, `refuseHidden()`; `PaperFiles::store()`, `delete()`; `PaperReasonRequest`.
- Produces:
  - `final readonly class ContractDetails(ContractKind $kind, string $startsOn, ?string $endsOn, ?string $note)`
  - `EmployeeContracts::PERMISSION = 'hr.contracts.manage'`
  - `record(Employee, ContractDetails, User $by, ?UploadedFile $file = null, ?int $paperId = null, bool $confirmed = false): EmployeeContract`
  - `correct(EmployeeContract, ContractDetails, User $by, bool $confirmed = false): EmployeeContract`
  - `remove(EmployeeContract, string $reason, User $by): void`
  - `attach(EmployeeContract, User $by, ?UploadedFile $file, ?int $paperId): EmployeeContract`
  - `linkable(Employee): Builder<EmployeeDocument>` current papers of type عقد العمل, on no other contract, not refused by the employee
  - `ContractResource::for(EmployeeContract $contract, ContractHistory $history, User $reader): array` → `id, kind, starts_on, ends_on, counts_until, in_force, recorded_at, has_copy`; `copy {id, original_name, mime_type}` only with `viewSalary` over the employee; `note` and `opinion {advice, note, by, at}` only for a manager of contracts whose own it is not

**Routes** under `employees/{employee}/contracts`, scoped bindings, `whereNumber('contract')`:

| | Gate | Answer |
|---|---|---|
| `GET /` | `permission:hr.employees.view`, `can:view,employee` | `{ contracts (newest first), state, lacks_end, manageable, kinds, copies }`; `copies` (what may be linked) only for a manager of contracts who reads them; `manageable` false on one's own |
| `POST /` | `permission:hr.contracts.manage`, `can:manageContracts,employee` | 201 «تم تسجيل العقد.» |
| `PATCH /{contract}` | the same | «تم حفظ التعديل.» |
| `DELETE /{contract}` with `reason` | the same | «أُزيل العقد.» |
| `POST /{contract}/copy` | the same | «أُرفقت نسخة العقد.» |

Fields: `kind`, `starts_on`, `ends_on` (`Y-m-d`), `note` (≤ 1000), `file` **or** `employee_document_id` (both: 422), `confirm_shortening`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_hr_records_and_renews(): void
{
    $employee = $this->contracted();
    $this->contractsUser();
    $url = "/api/hr/employees/{$employee->id}/contracts";

    $this->postJson($url, ['kind' => 1, 'starts_on' => $this->day(-60), 'ends_on' => $this->day(30)])->assertCreated()
        ->assertJsonPath('data.has_copy', false);
    $this->postJson($url, ['kind' => 2, 'starts_on' => $this->day(30), 'ends_on' => $this->day(395)])->assertCreated();

    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.state.value', 'active')
        ->assertJsonPath('data.contracts.0.kind.label', 'طويل')
        ->assertJsonPath('data.contracts.1.ends_on', $this->day(30))
        ->assertJsonPath('data.contracts.1.counts_until', $this->day(29));
}

public function test_shortening_is_confirmed(): void
{
    $employee = $this->contracted();
    $running = $this->contractOf($employee, $this->day(-60), $this->day(100));
    $this->contractsUser();
    $url = "/api/hr/employees/{$employee->id}/contracts";
    $new = ['kind' => 2, 'starts_on' => $this->day(10), 'ends_on' => $this->day(375)];

    $this->postJson($url, $new)->assertUnprocessable()->assertJsonPath('errors.confirm_shortening.0',
        "سينتهي العقد الذي بدأ في {$this->day(-60)} في {$this->day(9)} بدل {$this->day(100)}. أكّد ذلك للمتابعة.");
    $this->assertSame(1, $employee->contracts()->count());

    $id = $this->postJson($url, [...$new, 'confirm_shortening' => true])->assertCreated()->json('data.id');
    $this->deleteJson("{$url}/{$id}", ['reason' => 'أُدخل بالخطأ'])->assertOk();
    $this->getJson($url)->assertJsonPath('data.contracts.0.counts_until', $this->day(100));   // it has its last day back
}
```

| Test | Asserts |
|---|---|
| `test_the_last_day_by_kind` | قصير or طويل without `ends_on`, مفتوح with one, `ends_on` before `starts_on`: 422 on `ends_on`; نقل with and without: 201 |
| `test_a_contracted_employee_needs_a_last_day` | مفتوح, and نقل without a last day: 422 on `ends_on` «الموظف متعاقد، فلعقده تاريخ نهاية.»; an old open one before a later contract: 201 (K3) |
| `test_no_two_start_on_one_day` | 422 on `starts_on`; a removed contract does not hold its day |
| `test_a_correction_keeps_the_rules` | PATCH only `note`: the rest stays; PATCH `starts_on` onto another's day 422; one that shortens 422 until confirmed |
| `test_a_new_last_day_starts_the_reminders_again` | the three reminder columns cleared when `ends_on` changes, kept when only `note` does |
| `test_nobody_writes_their_own` | store, patch, delete, copy: 403 «عقدك يسجّله شخص آخر.» for a holder **and** an administrator with an employee |
| `test_own_note_and_opinion_are_hidden` | both: `note` and `opinion` absent, `manageable` false; on a colleague's present |
| `test_a_reader_without_the_permission` | `hr.employees.view` alone: dates and kind; no `note`, `opinion`, `copy`, `copies`; the writes 403 |
| `test_another_divisions_employee_is_refused` | a unit-scoped holder: 403 on all five; another employee's contract id: 404 |
| `test_nothing_else_moves` | recording one that has ended: employee's `status`, `employment_type` and the account's `is_active` unchanged |
| `test_a_scan_becomes_a_paper` | POST with `file`: one paper of type 7 on the record, linked, its file on disk |
| `test_a_paper_on_the_record_is_linked` | a signed document's paper: linked; another employee's, another type's, a previous copy, one on another contract, one refused: 422 on `employee_document_id` |
| `test_a_copy_needs_the_salary_reach` | without `viewSalary`: recording without one 201; with a file or an id, and `/copy`: 403, and no contract is left |
| `test_a_failed_save_leaves_nothing` | a `creating` listener on the contract that throws: no file, no paper, no contract |
| `test_removal_keeps_the_reason_and_the_paper` | soft-deleted, `removal_reason` saved, the paper stays and is linkable again |

- [ ] **Step 2: Run them.** Expected: FAIL (404).
- [ ] **Step 3: Implement.** `record()`: `refuseOwn`; `refuseHidden(Contract)` when a copy comes; store the file; in a transaction `lock()` the employee, read their contracts, check the start day, K3 and K2 on the would-be `ContractHistory`, write the paper, write the contract; on any failure delete the file. `correct()` uses the same checks. The writes re-read the contract under the lock: removed meanwhile → 409.
- [ ] **Step 4: Run** `tests/Feature/HR/Contracts`. Expected: PASS.

---

### Task 5: The page

**Files:**
- Create: `Services/ContractStatusList.php`, `Controllers/ContractController.php`, `Requests/ContractsIndexRequest.php`
- Modify: `app/Modules/HR/routes.php`
- Test: `tests/Feature/HR/Contracts/ContractStatusTest.php`

**Interfaces — Produces:**
- `ContractStatusList::rows(User $reader, string $today, array $filters = []): list<array{employee: Employee, history: ContractHistory, state: ContractState}>`; filters `department_id` (with its subtree), `kind`, `state`, `without_copy`, `search`.
- `ContractStatusList::counts(list $rows): array{ending: int, ended: int, missing: int, upcoming: int, active: int, all: int}`
- `GET /api/hr/contracts` (`permission:hr.contracts.manage`), paged; `counts` beside `meta`, over every filter **but** `state`. A row: `employee {id, full_name, employee_number, department, job_title, employment_type}`, `state`, `lacks_end`, `contract` (the last one, `ContractResource`, or null), `days_left` (null when it has no last day; negative once ended), `manager` (a stub or null).
- Order: ending and ended by last day, soonest first; the others by name.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_the_counts_and_the_states` | one employee of each state, one optional with none: counts `ending 1, ended 1, missing 1, upcoming 1, active 1, all 5`; `?state=ending` lists one and the counts stay |
| `test_leavers_are_absent_and_the_suspended_present` | |
| `test_someone_made_contracted_on_an_open_contract` | state `missing`, `lacks_end` true, the contract still shown |
| `test_the_filters` | unit with a sub-unit, kind, `without_copy=1` (a removed copy counts as none), search by name and by number |
| `test_the_list_keeps_to_the_scope` | another division absent from rows and counts |
| `test_own_row_hides_the_opinion` | the reader's own row has no `note` or `opinion`; a colleague's has |
| `test_the_manager_is_named` | the unit's head; for that head, the one above; null at the top |
| `test_the_query_count_is_fixed` | the same for 3 and 20 employees |

- [ ] **Step 2: Run them.** Expected: FAIL (404).
- [ ] **Step 3: Implement.** Managers through one `ManagementChain::attachTo()` on the page's rows only.
- [ ] **Step 4: Run** `tests/Feature/HR/Contracts`. Expected: PASS.

---

### Task 6: The employee's contract, and the manager's opinion

**Files:**
- Create: `Services/ContractRenewals.php`, `Requests/RenewalAdviceRequest.php`, `app/Modules/Me/Controllers/MyContractsController.php`, `MyContractRenewalsController.php`
- Modify: `app/Modules/Me/routes.php`, `app/Modules/Me/Services/MySummary.php`
- Test: `tests/Feature/HR/Contracts/MyContractsTest.php`, `ContractRenewalsTest.php`, `tests/Feature/Me/MySummaryTest.php`

**Interfaces — Produces:**
- `GET /api/me/contracts` → `{ state, contracts: [{ id, kind, starts_on, ends_on, counts_until, standing: 'current'|'upcoming'|'past', copy {id, original_name, mime_type}|null }] }`, newest first. The copy is read by `GET /api/me/papers/{id}/file`.
- `ContractRenewals::openFor(Employee $manager, string $today): Collection<int, EmployeeContract>` — the last contracts of current employees, with a last day 30 days away or less (ended ones included), whose resolved manager is `$manager`; by last day.
- `ContractRenewals::waitingCount(Employee $manager, string $today): int` those with no `advice`; no query beyond the first for someone who manages no unit.
- `ContractRenewals::answer(Employee $manager, int $contractId, RenewalAdvice $advice, ?string $note, string $today): EmployeeContract`
- `GET /api/me/contract-renewals` → rows `{ id, employee {id, full_name, employee_number, department, job_title}, kind, starts_on, ends_on, days_left, opinion: null | {advice, note, by, at} }`.
- `PUT /api/me/contract-renewals/{contract}` with `advice` (1, 2) and `note` (required for 2, ≤ 1000): «تم حفظ رأيك.»
- `summary.contract_renewals: { waiting_count }`.

- [ ] **Step 1: Write the failing tests**

```php
public function test_the_opinion_follows_todays_manager(): void
{
    [$unit, , $account, $employee] = $this->managed();
    $contract = $this->contractOf($employee, $this->day(-60), $this->day(30));
    Sanctum::actingAs($account);
    $url = "/api/me/contract-renewals/{$contract->id}";

    $this->getJson('/api/me/contract-renewals')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.days_left', 30);
    $this->putJson($url, ['advice' => 2])->assertUnprocessable()->assertJsonValidationErrors('note');
    $this->putJson($url, ['advice' => 1])->assertOk();

    $new = User::factory()->create(['employee_id' => Employee::factory()->create()->id, 'must_change_password' => false]);
    $unit->update(['manager_id' => $new->employee_id]);

    $this->putJson($url, ['advice' => 1])->assertNotFound();
    Sanctum::actingAs($new);
    $this->getJson('/api/me/contract-renewals')->assertJsonPath('data.0.opinion.advice.value', 1);
    $this->putJson($url, ['advice' => 2, 'note' => 'لا حاجة للوظيفة'])->assertOk();
    $this->assertSame([RenewalAdvice::DoNotRenew, $new->employee_id], [$contract->fresh()->advice, (int) $contract->fresh()->advised_by]);
}
```

| Test | Asserts |
|---|---|
| `test_what_is_open_for_an_opinion` | 31 days left: absent; 30: present; ended 10 days ago and unrenewed: present; renewed, leaver, open contract, an earlier contract: absent |
| `test_no_opinion_after_a_renewal` | 409 «جُدّد هذا العقد.», the opinion unchanged |
| `test_what_the_manager_reads` | no `note` of HR's, no `copy`, no pay key |
| `test_a_unit_head_is_asked_about_by_the_one_above` | their own contract is not in their list, and is in the next manager's |
| `test_the_employee_reads_their_own` | the three standings; `copy` without any permission, its file 200; no `note`, `opinion` or anything saying one was asked |
| `test_no_contract_yet` | `contracts` `[]`; `state` as the rules give |
| `test_the_summary_counts_what_waits` | 1, then 0 once answered; 0 for someone who manages nothing |
| `test_an_account_without_an_employee` | the module's existing refusal, on the three |

- [ ] **Step 2: Run them.** Expected: FAIL (404).
- [ ] **Step 3: Implement.** `answer()` locks the employee through `EmployeePapers::lock()`, re-reads, then decides: not the resolved manager → 404; no longer the last contract → 409.
- [ ] **Step 4: Run** `tests/Feature/HR/Contracts tests/Feature/Me`. Expected: PASS.

---

### Task 7: The morning, and the renewal's message

**Files:**
- Create: `Services/ContractReminders.php`, `ContractNotifier.php`, `app/Console/Commands/SendContractReminders.php`
- Modify: `EmployeeContracts.php`, `NotificationEventCatalogue.php`, `routes/console.php`
- Test: `tests/Feature/HR/Contracts/ContractRemindersTest.php`

**Interfaces — Produces:**
- `hr:contracts-daily`, daily at 08:00 company time, after `hr:papers-daily`.
- `ContractReminders::run(string $today): array{employees: int, managers: int, hr: int}`

| Event | Title | Body |
|---|---|---|
| `CONTRACT_EXPIRING = 'contract.expiring'` | عقدك يقترب من الانتهاء | «ينتهي عقدك في 2027-06-30.» |
| `CONTRACT_OPINION_WANTED = 'contract.opinion_wanted'` | رأيك في تجديد عقد | «ينتهي عقد أحمد سعيد في 2027-06-30.» |
| `CONTRACT_RENEWED = 'contract.renewed'` | جُدّد عقدك | «يبدأ عقدك الجديد في 2027-06-30.» |
| `CONTRACTS_EXPIRING = 'contracts.expiring'` | عقود موظفين تنتهي | «تنتهي خلال 60 يوماً: 4. انتهت دون تجديد: 2.» |

The first three point at the contract; HR's names nobody and points at nothing.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_each_reminder_goes_once` | for a contract ending on day 0, mornings −61, −60, −59, −30, −29, 0, 1, 2: HR told on −60, −30 and 1; the employee and the manager once each, on −30 |
| `test_a_missed_morning_is_made_up` | first run at −20: HR one message, the employee and the manager one each |
| `test_a_backlog_is_one_message` | five entered already ended: HR one message counting 5; no employee or manager any; the next morning none |
| `test_a_renewal_stops_them` | recorded before −60, and between −60 and −30: nothing after |
| `test_who_is_not_reminded` | leaver, earlier contract, removed contract, open contract; HR's count leaves them out; a suspended employee is reminded |
| `test_hr_counts_its_own_scope` | a unit-scoped holder: their unit only, and no message on a morning when only another unit's is new; the administrator none |
| `test_no_manager_above` | the employee and HR told, no error |
| `test_the_renewal_is_told_only_to_who_was_warned` | renewed after the 30-day reminder: one `contract.renewed`; renewed before it, an older contract entered, a removed one: none |
| `test_the_reminder_leaves_no_audit_row` | K8 |

- [ ] **Step 2: Run them.** Expected: FAIL (class not found).
- [ ] **Step 3: Implement.** Holders are found as `PaperReminders::holders()` finds its own. HR's numbers are `ContractStatusList::counts()` for that holder with this `$today`, so the message and the page always agree. All three marks are set before any message goes. The renewal's message goes after the commit.
- [ ] **Step 4: Run** `tests/Feature/HR/Contracts`. Expected: PASS.

---

### Task 8: The contract with the clients, the engines, the whole suite

**Files:**
- Modify: `docs/API_DOCUMENTATION.md` (§2 permission, §6 notifications and alias, §8.6 and §8.8 `has_expiry`, new §8.9 contracts, §9 the redacted fields, §10 quick reference, §17.3 the summary, new §17.6 my contract and §17.7 renewals), `postman/Alraqi-ERP.postman_collection.json` (new folder `HR - Contracts`; its variables untouched), `docs/START_HERE.md` §2 and §10, the spec (status, and a §14 «What building the backend settled» with K1–K10)
- Load `postman:api-documentation` before the Postman file. Local only; nothing is published.

- [ ] **Step 1: Write the documentation.** Each endpoint: who, parameters, a real response taken from a test, every refusal with its text. State plainly the two changes for clients already built: عقد العمل refuses `expires_at`, and a type has `has_expiry`.
- [ ] **Step 2: Check it.** Every route in `php artisan route:list --path=contract` appears in the doc and in Postman; the JSON parses; the collection's `variable` block is byte for byte as before.
- [ ] **Step 3: The migration and the new tests on MySQL 8 and MariaDB,** on throwaway databases as on 2026-12-29, never `raqi_erp`. Expected: they run, and `tests/Feature/HR/Contracts` and `tests/Feature/HR/Papers` pass on both. There too, two connections record a contract for one person with the same first day at once: the second waits for the first and is refused.
- [ ] **Step 4: The whole suite,** in parallel parts, and `php vendor/bin/pint --test`. Expected: no failure; the 2,725 earlier tests plus the new ones.

---

## Left for later parts

- The dashboard («العقود», the record's tab, the manager's «تجديد العقود») and the app («العقد», «تجديد العقود») each have their own plan, on this API.
- The import's three columns (design §12 step 4) wait for HR's answer to H12.
- Running the migration and the seeder on `raqi_erp`, and granting `hr.contracts.manage` to at least two people, wait for the owner's word.
