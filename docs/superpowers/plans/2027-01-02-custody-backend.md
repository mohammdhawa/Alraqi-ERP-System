# Custody (العهد), the backend — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Finance records what each employee holds, the employee signs for it, returns and losses are on record, and no deduction is approved without المدير العام.

**Architecture:** A new module, `app/Modules/Custody` (routes under `/api/custody`), with four tables: items, handovers, incidents, deductions. Each act is one service method that locks the item's row, checks, writes and then tells. `CustodyReach` alone says who reads and writes what; `CustodyPrivacy` hides a deduction that is not approved from the person it is about. A deduction is an approvals subject with one step, المدير العام, as the end of service is.

**Tech Stack:** Laravel 12, PHP 8.2, PHPUnit on SQLite `:memory:`, Pint.

**Spec:** `docs/superpowers/specs/2027-01-02-custody-design.md` (approved 2027-01-02), all of it but §12 (the dashboard's and the app's screens have their own plans). Base: `origin/main` at `e92237f`; work on a new local branch `custody`.

**Commits:** the owner decides them. No task commits; each ends with its tests green and Pint clean.

## Global Constraints

- "An item already with someone is refused (409, naming them): it is returned first." (§5.1)
- "The employee must be نشط." A موقوف person is handed nothing and reminded of nothing; an item is taken back from them, or recorded lost or damaged, as from anyone. (§5.1, §6)
- "What they signed is kept as it read then." "After signing nothing in it changes: it ends only by a return or a loss." (§5.2, §5.3)
- "Nobody records anything on their own custody, the administrator included." (§9)
- "No deduction can be proposed for something the employee did not sign for." An amount is "up to the value". "Nothing is proposed here against المدير العام." (§7)
- "A deduction not yet approved is hidden from the employee it is about, in the app, the dashboard and the audit log, whatever permissions they hold." (§9)
- Finance is told of a leaving with "the name, the last day and how many items, not the reason". (§8)
- The sentence above the signature: «استلمت ما يلي، وهو في عهدتي حتى أعيده.»
- Types: حاسوب 1، هاتف 2، خط 3، سيارة 4، مفاتيح 5، عدّة 6، أخرى 7. Conditions: جديد 1، جيد 2، فيه عيوب 3، تالف 4; the first three at handing over, the last three at return.
- Permissions, given to no role: `custody.manage` «إدارة العهد», company-wide only; `custody.view` «عرض العهد», row-scoped through the employee's current unit.
- Money is USD, `decimal(12, 2)`, more than 0. Days are company days, `AttendanceCalendar::today()`.
- Lock order: the approval, then the employee, then items by id. Nullable timestamps only, but the framework's own.
- `API_BUILD_STANDARD.md`: thin controllers with `ApiRespond`, services, form requests, resources, Arabic messages, `audit` middleware, fixed query counts on lists, Pint clean.
- Never run `migrate:fresh`, `migrate:reset`, `migrate:rollback`, `db:wipe` or `schema:dump`; the owner's `raqi_erp` is not touched. Never open or repeat the values of the Postman collection's variables.

## Decisions this plan makes (K1–K14)

Those marked ★ add to the design or settle something it left open; the owner should know them.

- **K1 — The item's state is a stored column,** written only by the services under the item's lock, so that the tabs count it with one query.
- **K2 ★ — Correcting a card corrects what is unsigned.** When an item's type, name or number changes while its handover is unsigned, it is treated as correcting the handover: an objection is cleared, the person is told, and the reminders start again. Otherwise an objection to a wrong serial number could not be settled.
- **K3 ★ — The wrong person or the wrong item is cancelled and entered again.** The design lets Finance correct everything before signing (§5.3); here a correction changes the day, the condition, the defects and what comes with it, and K2 covers the card. Moving a handover to someone else would leave the first person with a message about nothing and no record why.
- **K4 — The client proves what the person saw:** each waiting item carries a `version`, and signing sends it back. A version that no longer matches: **409** «تغيّرت التفاصيل. راجعها ثم وقّع.», and nothing is signed.
- **K5 — Objecting asks for a reason and no fingerprint.** It binds the person to nothing.
- **K6 ★ — A loss is recorded first, and its deduction is settled by a second request:** proposing an amount, or «بلا حسم». If المدير العام's post is empty the loss still stands. One not yet settled, never or after a refusal or cancellation, is shown under «حسومات» as «لم يُبَتّ فيه», so it cannot be forgotten.
- **K7 ★ — المدير العام can open what they are deciding.** The design gives them the line in «الموافقات» alone. `GET /api/custody/deductions/{deduction}` answers whoever holds its step, with what happened, the value and what the person signed; the approval's summary carries what happened too, for the app.
- **K8 ★ — A reader over some units sees an item, but not who had it in other units.** Those handovers are left out of its page, and it says that there are others.
- **K9 ★ — A tab for what is out of use,** `retired`, beside the design's six: it could not be brought back otherwise.
- **K10 ★ — Finance is told when an approved leaving is cancelled,** if it was told of it: it may be collecting the laptop.
- **K11 — A person's own incidents and unapproved deductions are left out of their audit log,** with the deductions' approvals and steps. The reason for «بلا حسم» is never shown to them anywhere.
- **K12 — A reminder is one message for all of a person's unsigned items due that morning.** After missed mornings, one goes and not two.
- **K13 — `to_settle` counts custody too,** so HR's reminders 7 days and 1 day before a last day say it without any change.
- **K14 — The card of something one holds, or lost, is not one's own to edit, restore or retire:** its value is what a deduction is measured against.

## Review Focus

- **Two at once:** two people hand over one item; the employee signs while Finance corrects it; المدير العام approves while Finance cancels. Expected: one wins, the other is told, nothing is half done. Task 3 `test_an_item_is_with_one_person`, Task 4 `test_nobody_signs_what_they_did_not_see`, Task 7 `test_a_cancelled_deduction_cannot_be_approved`, and Task 11 on MySQL with two connections.
- **The person concerned works in Finance or HR,** or is the administrator, and looks for their own pending deduction. Expected: nothing, anywhere. Task 8 `test_nothing_tells_them_before_it_is_approved`.
- **They leave, are suspended or return to work while holding things.** Expected: taken back as usual, never signed after leaving, reminded only on duty, and the old items still theirs after a return. Task 5 `test_whoever_holds_it_now`, Task 9, Task 10 `test_who_is_not_reminded`.
- **The same number typed differently** («7xk 12», «7XK12», with spaces around it). Expected: spaces and letter case do not make a second item. Task 2 `test_one_number_one_item`.
- **Dates that cannot be:** returned before it was handed over, handed over before the last return, «قبل النظام» with a day, tomorrow. Expected: 422 on the field, in words. Task 3 and Task 5, their date rows.

## File structure

| File (`app/Modules/Custody/…` unless said) | Responsibility |
|---|---|
| `Enums/ItemType.php`, `ItemState.php`, `ItemCondition.php`, `HandoverStatus.php`, `IncidentKind.php`, `DeductionStatus.php` | |
| `Models/CustodyItem.php`, `CustodyHandover.php`, `CustodyIncident.php`, `CustodyDeduction.php` | the rows; the last is the approval's subject |
| `Support/CustodyReach.php` | who reads and writes; nobody's own |
| `Support/CustodyPrivacy.php` | what the person concerned is not shown |
| `Support/SignedText.php` | what is signed, and its version |
| `Services/CustodyItems.php` | the cards: adding, editing, retiring, finding, deleting |
| `Services/CustodyHandovers.php` | handing over, correcting, cancelling, returning |
| `Services/CustodyAnswers.php` | the employee signs or objects |
| `Services/CustodyIncidents.php` | lost and damaged |
| `Services/CustodyDeductions.php`, `DeductionOutcome.php` | proposing, waiving, cancelling, taken; approved and refused |
| `Services/CustodyPage.php`, `Exports/CustodyExport.php` | the tabs, their counts, the file |
| `Services/CustodyNotifier.php`, `CustodyReminders.php` | every message |
| `Exceptions/CustodyException.php` | 422, 403, 409, as `SeparationException` |
| `Controllers/`: `CustodyController` (page, file, options, people), `ItemController`, `HandoverController`, `IncidentController`, `DeductionController`, `EmployeeCustodyController` | |
| `Requests/`, `Resources/`, `routes.php` | |
| `app/Modules/Me/Controllers/MyCustodyController.php` | one's own |
| `app/Console/Commands/SendCustodyReminders.php` | |

Tests go in `tests/Feature/Custody/`, on a trait `CustodyFixtures` that uses `SeparationFixtures`.

---

### Task 1: The tables, the models and the permissions

**Files:**
- Create: the six enums, the four models, `CustodyReach.php`, `CustodyException.php`, `database/migrations/Custody/2027_01_02_100000_create_custody_tables.php`
- Modify: `app/Providers/AppServiceProvider.php` (morph map), `app/Modules/Auth/Resources/AuditTargetStub.php`, `AuditLogDetailResource.php`, `app/Modules/Auth/Support/PermissionReach.php`, `database/seeders/PermissionSeeder.php`
- Test: `CustodyFixtures.php`, `CustodyTablesTest.php`, `tests/Feature/Auth/PermissionSeederTest.php`

**Interfaces — Produces:**
- `ItemState: int`: `WithEmployee`, `Available`, `Lost`, `Retired` = 1…4: مع موظف، متاح، مفقود، خارج الاستعمال.
- `HandoverStatus: int`: `Awaiting`, `Objected`, `Signed`, `Returned`, `Lost`, `Cancelled` = 1…6, the design's words (§5.3); `isOpen()` for the first three, `open(): array`, `isUnsigned()` for the first two.
- `IncidentKind: int`: `Lost`, `Damaged` = 1, 2: مفقودة، تالفة.
- `DeductionStatus: int`: `Waiting`, `Approved`, `Rejected`, `Cancelled`, `Taken` = 1…5: بانتظار المدير العام، معتمد، مرفوض، ملغى، نُفّذ; `isLive()` for waiting, approved and taken.
- `ItemCondition::handingOver(): array`, `returning(): array`, `needsWords(): bool` (3 and 4).
- Every enum has `label()` and `toArray()` as `RequestStatus`.

| Table | Columns |
|---|---|
| `custody_items` | `type` tiny, `name` 150, `number` 100 null, `value` decimal null, `note` 1000 null, `state` tiny, `retire_reason` 500 null, `created_by` → users null on delete, `timestamps()`. Unique `(type, number)`; index `(state, id)` |
| `custody_handovers` | `item_id` → items restrict, `employee_id` → employees restrict, `handed_on` date null, `condition` tiny, `defects` 500 null, `extras` 500 null, `status` tiny, `asked_at` null, `signed_at` null, `signature_id` → employee_signatures restrict null, `confirmed_by` tiny null, `signed_text` json null, `objection` 500 null, `objected_at` null, `returned_on` date null, `return_condition` tiny null, `return_defects` 500 null, `return_note` 1000 null, `cancel_reason` 500 null, `recorded_by`, `returned_by`, `cancelled_by` → users null on delete, `reminded_3_at`, `reminded_7_at` null, `timestamps()`. Indexes `(item_id, status)`, `(employee_id, status)`, `(status, asked_at)` |
| `custody_incidents` | `handover_id` → handovers restrict, `kind` tiny, `happened_on` date, `details` 1000, `value` decimal, `no_deduction_reason` 500 null, `recorded_by`, `timestamps()` |
| `custody_deductions` | `incident_id` → incidents restrict, `amount` decimal, `status` tiny, `approved_at` null, `taken_on` date null, `cancel_reason` 500 null, `recorded_by`, `cancelled_by`, `taken_by`, `timestamps()`. Index `(status, id)` |

- All four models use `HasAuditLog`. `CustodyItem`: `handovers(): HasMany`, `current(): HasOne` (the open one), `scopeInState`. `CustodyHandover`: `item()`, `employee()` with trashed, `incidents()`, scope `open()`, `wasSigned(): bool` (`signed_at` set). `CustodyIncident`: `handover()`, `deductions()`, `liveDeduction(): HasOne`. `CustodyDeduction`: `incident()`, `recorder()`, `approval(): MorphOne`.
- `CustodyReach::MANAGE`, `VIEW`; `scope(User): RowScope` (everything for `custody.manage`, else the reach of `custody.view`); `reads(User): bool` (either); `readsEmployee(User, Employee): bool`; `isOwn(User, ?int $employeeId): bool`; `refuseOwn(User, int $employeeId): void`, 403 «عهدتك يسجّلها شخص آخر.»
- Morph aliases `custody_item` «غرض في العهدة», `custody_handover` «تسليم عهدة», `custody_incident` «فقدان أو تلف عهدة», `custody_deduction` «حسم عهدة»; audit values for all four `['custody.view']`.
- `custody.view` in `PermissionReach::ROW_SCOPED`; `custody.manage` not.
- Fixtures: `finance(array $extra = [], ?Employee $employee = null): User` acting, with `custody.manage` company-wide and an employee of its own; `viewer(ScopeType $scope = ScopeType::Company, ?int $unitId = null, array $extra = []): User` acting, with `custody.view`; `item(array $with = []): CustodyItem` available; `handed(Employee $to, array $with = [], ?CustodyItem $item = null): CustodyHandover` awaiting, its item `WithEmployee`; `drawnSignature(Employee): EmployeeSignature`; `signed(Employee $to, array $with = [], ?CustodyItem $item = null): CustodyHandover` the same, signed with one; `incident(CustodyHandover, array $with = []): CustodyIncident`; `custodyTold(User): array` of `[type, body]`, as `told()`.

- [ ] **Step 1: Write the failing tests.** `PermissionSeederTest`: `TOTAL = 65`, the two in their sorted places. `CustodyTablesTest`: two items of one type and number refused by the database, two with no number accepted; `custody.manage` granted over one unit counts for nothing (`hasPermission` false); `scope()` for each of: manage, view company-wide, view over a unit, neither.
- [ ] **Step 2: Run them.** `php vendor/bin/phpunit tests/Feature/Custody tests/Feature/Auth` — Expected: FAIL (class not found, 63 is not 65).
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run again, with** `tests/Feature/Shared/MorphMapTest.php`. Expected: PASS, `AuditTargetStubTest` included.

---

### Task 2: The cards

**Files:**
- Create: `Services/CustodyItems.php`, `Controllers/ItemController.php`, `Controllers/CustodyController.php` (`options` alone), `Requests/SaveItemRequest.php`, `Resources/ItemResource.php`, `routes.php`
- Test: `CustodyItemsTest.php`

**Interfaces — Produces:**
- `GET /api/custody/options` (view or manage): `{types: [{value, label, number_label}], handing_conditions, return_conditions, kinds, statement}`. `number_label`: خط «رقم الخط», سيارة «رقم اللوحة», others «الرقم التسلسلي».
- `POST /api/custody/items` 201, `PATCH /items/{item}`, `DELETE /items/{item}`, `POST /items/{item}/retire` `{reason}`, `POST /items/{item}/restore` (from lost or retired): `permission:custody.manage`.
- `CustodyItems::add(array $fields, User $by): CustodyItem`, `edit(CustodyItem, array $changes, User $by): void`, `delete`, `retire(CustodyItem, string $reason, User)`, `restore(CustodyItem, User)`; `lock(int ...$ids): Collection`, items by id, `lockForUpdate`.
- `CustodyItems::normal(?string $number): ?string`: no spaces, upper case, blank to null. Stored so.

| Refused | With |
|---|---|
| a number another item of its type has | 409 «هذا الرقم مسجّل لـ«{name}».» |
| retiring one that is not متاح | 409 «هذا الغرض مع {full_name}. سجّل إعادته أولاً.», or for a lost one «هذا الغرض مسجّل مفقوداً.» |
| restoring one متاح or with someone | 409 «هذا الغرض ليس مفقوداً ولا خارج الاستعمال.» |
| deleting one ever handed over | 409 «سُلّم هذا الغرض من قبل، فلا يُحذف. أخرجه من الاستعمال.» |

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_adding_one` | 201, متاح; `type` or `name` missing, `value` 0 or with three decimals, `number` over 100: 422 on each |
| `test_one_number_one_item` | « 7xk 12 » after «7XK12»: 409 naming the first; the same number on another type: 201; two with none: 201; editing into another's number: 409 |
| `test_retiring_and_bringing_back` | the table, and متاح → خارج الاستعمال → متاح with the reason kept in the audit log and cleared on the row |
| `test_deleting` | never handed: gone; handed once, even if that was cancelled: 409 |
| `test_who_may` | each endpoint with `custody.view` alone: 403; `options` with either: 200, with neither: 403 |
| `test_not_ones_own` | K14: editing the card of what one holds, and restoring what one lost: 403, the administrator too; a colleague: 200 |

- [ ] **Step 2: Run them.** Expected: FAIL (404).
- [ ] **Step 3: Implement.** The unique index settles two adding at once: its violation is the same 409.
- [ ] **Step 4: Run** `tests/Feature/Custody`. Expected: PASS.

---

### Task 3: Handing over

**Files:**
- Create: `Services/CustodyHandovers.php` (`handOver`, `correct`, `cancel`), `Support/SignedText.php`, `Services/CustodyNotifier.php`, `Controllers/HandoverController.php`, `Requests/HandOverRequest.php`, `CorrectHandoverRequest.php`, `Resources/HandoverResource.php`
- Modify: `CustodyItems.php` (K2), `CustodyController.php` (`people`), `app/Shared/Support/NotificationEventCatalogue.php`
- Test: `HandOverTest.php`, `CorrectHandoverTest.php`

**Interfaces — Produces:**
- `GET /api/custody/people?search=` (manage), paginated 20: `{id, full_name, employee_number, department: {id, name}}`, نشط only, without the caller.
- `POST /api/custody/handovers` `{employee_id, handed_on | before_system: true, items: [{item_id | item: {type, name, number, value, note}, condition, defects, extras}]}`, 1 to 50 items. 201 with the handovers. All or none.
- `PATCH /api/custody/handovers/{handover}` `{handed_on | before_system, condition, defects, extras}`: back to بانتظار التوقيع, `objection` and both reminders cleared, `asked_at` now. `POST …/cancel` `{reason}`: ملغاة, the item متاح.
- `CustodyHandovers::handOver(Employee $to, ?string $day, array $lines, User $by): Collection`, `correct(CustodyHandover, array $changes, User): void`, `cancel(CustodyHandover, string $reason, User): void`, `askAgain(CustodyHandover): void` (used by K2).
- `SignedText::of(CustodyHandover): array{statement, type, name, number, condition, defects, extras, handed_on}`, labels and not numbers, `handed_on` null for «قبل النظام»; `version(CustodyHandover): string`, sha1 of its JSON.
- Messages, to the employee, after the commit, the first handover as reference:

| Type, title | Body |
|---|---|
| `custody.handed` «عهدة بانتظار توقيعك» | one: «{name}. راجعها ووقّع استلامها.»; several: «{n} أغراض. راجعها ووقّع استلامها.» |
| `custody.corrected` «صُحّحت عهدة بانتظار توقيعك» | «{name}. راجعها ووقّع استلامها.» |

- [ ] **Step 1: Write the failing tests**

```php
public function test_an_item_is_with_one_person(): void
{
    $item = $this->item(['name' => 'Dell 5420']);
    $first = $this->leaver();
    $this->finance();
    $body = fn (Employee $to): array => ['employee_id' => $to->id, 'handed_on' => $this->day(-1), 'items' => [['item_id' => $item->id, 'condition' => 2]]];

    $this->postJson('/api/custody/handovers', $body($first))->assertCreated();
    $this->assertSame(ItemState::WithEmployee, $item->fresh()->state);

    $this->postJson('/api/custody/handovers', $body($this->leaver()))
        ->assertConflict()->assertJsonPath('message', "«Dell 5420» مع {$first->full_name}. سجّل إعادته أولاً.");
    $this->assertSame(1, CustodyHandover::count());
}
```

| Test | Asserts |
|---|---|
| `test_several_at_once` | two available and one new card: three handovers, one card added, one message «3 أغراض. …»; one of them taken: 409, no handover, no card, no message; the same `item_id` twice: 422 |
| `test_to_whom` | موقوف: 422 «هذا الموظف ليس على رأس عمله.»; منتهي الخدمة or deleted: 422; oneself: 403 «عهدتك يسجّلها شخص آخر.»; the administrator for themself: 403 |
| `test_the_day` | tomorrow, before `hire_date`, before the item's last `returned_on`: 422 on `handed_on`; both or neither of it and `before_system`: 422; «قبل النظام»: stored null |
| `test_the_condition` | فيه عيوب with no `defects`: 422; تالف: 422; a lost or retired item: 409 «هذا الغرض غير متاح.» |
| `test_correcting` | an objected one: awaiting again, objection and marks null, `asked_at` moved, told once; a signed, returned or cancelled one: 409 «وقّعها الموظف، فلا تُعدَّل.» / «لم تعد هذه العهدة مفتوحة.» |
| `test_correcting_the_card` | K2: `number` changed while objected: the same as above; `value` or `note` changed: nothing; changed once signed: the handover untouched |
| `test_cancelling` | reason required; the item متاح; a signed one 409 |
| `test_choosing_someone` | found by part of a name and by number; only the four keys; no موقوف, no self; 403 with `custody.view` alone |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** In the transaction: lock the employee, re-read the status, then the items by id. Names in a refusal are safe: the caller is Finance.
- [ ] **Step 4: Run** `tests/Feature/Custody tests/Feature/Auth`. Expected: PASS.

---

### Task 4: The employee's answer

**Files:**
- Create: `Services/CustodyAnswers.php`, `app/Modules/Me/Controllers/MyCustodyController.php`, `Requests/SignCustodyRequest.php` (with `ConfirmsTheCaller`), `ObjectRequest.php`, `Resources/MyCustodyResource.php`
- Modify: `app/Modules/Me/routes.php`, `CustodyNotifier.php`, `NotificationEventCatalogue.php`
- Test: `MyCustodyTest.php`, `SignCustodyTest.php`

**Interfaces — Produces:**
- `GET /api/me/custody`: `{statement, waiting: [], current: [], past: []}`. An entry: `{id, version, state, type, name, number, condition, defects, extras, handed_on, signed_at, objection, returned_on, return_condition, return_defects, incidents: [{kind, happened_on, details, value, deduction: {amount, state, taken_on}|null}]}`. Once signed, its words are `signed_text`'s. `waiting` holds the objected ones too; `past` the returned and lost, newest first; cancelled ones are nowhere. Notes are left out. `deduction` is null unless it was approved (§9).
- `POST /api/me/custody/sign` `{items: [{id, version}], confirmed_by, password}`; `POST /api/me/custody/{handover}/object` `{reason}`.
- `CustodyAnswers::sign(Employee $me, User $by, array $versions, Confirmation $how, ?string $password): void`, `object(Employee $me, CustodyHandover, string $reason): void`.
- `custody.objected` «اعتراض على عهدة», to every holder of `custody.manage` but the person: «{full_name}: {name}. {reason}»

- [ ] **Step 1: Write the failing tests**

```php
public function test_what_was_signed_stays_as_it_read(): void
{
    $me = $this->leaver();
    $this->drawnSignature($me);
    $handover = $this->handed($me, ['condition' => ItemCondition::Good], $this->item(['name' => 'Dell 5420', 'number' => '7XK12']));
    Sanctum::actingAs($me->user);
    $version = $this->getJson('/api/me/custody')->assertOk()->json('data.waiting.0.version');

    $this->postJson('/api/me/custody/sign', ['items' => [['id' => $handover->id, 'version' => $version]], 'confirmed_by' => 1])->assertOk();

    $handover->refresh();
    $this->assertSame(HandoverStatus::Signed, $handover->status);
    $this->assertSame(EmployeeSignature::sole()->id, $handover->signature_id);

    $handover->item->update(['name' => 'Dell 7490']);
    $this->assertSame('Dell 5420', $this->getJson('/api/me/custody')->json('data.current.0.name'));
}
```

| Test | Asserts |
|---|---|
| `test_nobody_signs_what_they_did_not_see` | corrected, or the card renamed, after reading: 409 with K4's text; two sent and one of them changed: 409, neither signed; cancelled or returned meanwhile: 409 «لم تعد هذه العهدة بانتظار توقيعك.» |
| `test_confirming_first` | wrong password 422 before the 428; no signature: 428, nothing changed; then drawn and signed |
| `test_only_ones_own` | another's id, in either endpoint: 404, and nothing signed of a mixed list; the administrator signing another's: 404; an account with no employee: 403 |
| `test_objecting` | reason required, at most 500; معترض عليها, the item still `WithEmployee`, Finance told and the person not, though they hold `custody.manage`; objecting twice or once signed: 409; an objected one cannot be signed until corrected: 409 |
| `test_what_i_see` | the three lists; no `note`, `return_note`, `no_deduction_reason` or `value` of the card anywhere in the body; a waiting, refused or never approved deduction is null |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Order: the rows are mine, still waiting, the confirmation, the signature (428), then the transaction: lock the items by id, re-read the handovers, compare versions, write.
- [ ] **Step 4: Run** `tests/Feature/Custody tests/Feature/Me tests/Feature/Documents`. Expected: PASS.

---

### Task 5: Returning

**Files:**
- Modify: `CustodyHandovers.php` (`takeBack`, `correctReturn`), `HandoverController.php`, `CustodyNotifier.php`, `NotificationEventCatalogue.php`, `app/Modules/HR/Models/Employee.php` (`deleting`)
- Create: `Requests/ReturnRequest.php`
- Test: `ReturnCustodyTest.php`

**Interfaces — Produces:**
- `POST /api/custody/handovers/{handover}/return` `{returned_on, condition, defects, note, retire}`; `PATCH` the same path `{condition, defects, note}`, until the item is handed over again.
- `CustodyHandovers::takeBack(CustodyHandover, array $fields, User): void`: أُعيدت; the item متاح, or خارج الاستعمال with `retire_reason` «أُعيد: {condition}» when `retire`.
- `custody.returned` «سُجّلت إعادة عهدة», to the person: «{name}، الحالة: {condition}.», and after a correction «صُحّحت حالة {name}: {condition}.»
- Deleting an employee with an open handover: 409 «لديه عهدة لم تُعَد. سجّل إعادتها أولاً، ثم احذف السجل.»

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_taking_one_back` | signed → أُعيدت, متاح, told; then handed to another; `retire`: خارج الاستعمال |
| `test_whoever_holds_it_now` | the same for an unsigned one, an objected one, one of someone موقوف, and one of someone who has left; someone who left and came back still has theirs under `current` |
| `test_the_day` | before `handed_on`, or tomorrow: 422 on `returned_on`; any past day for «قبل النظام» |
| `test_the_condition` | جديد: 422; فيه عيوب or تالف with no words: 422 |
| `test_correcting_a_return` | saved and told; once the item is with someone again: 409 «سُلّم الغرض من جديد، فلا تُعدَّل إعادته.» |
| `test_not_ones_own` | return and its correction: 403, the administrator too |
| `test_twice` | 409 «لم تعد هذه العهدة مفتوحة.» |
| `test_who_holds_something_is_not_deleted` | 409 with its text; after the return: deleted |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/Custody tests/Feature/HR/EmployeeTest.php`. Expected: PASS.

---

### Task 6: Lost or damaged

**Files:**
- Create: `Services/CustodyIncidents.php`, `Controllers/IncidentController.php`, `Requests/IncidentRequest.php`, `WaiveRequest.php`, `Resources/IncidentResource.php`
- Modify: `CustodyNotifier.php`, `NotificationEventCatalogue.php`
- Test: `CustodyIncidentTest.php`

**Interfaces — Produces:**
- `POST /api/custody/handovers/{handover}/incidents` `{kind, happened_on, details, value}` 201; `PATCH /api/custody/incidents/{incident}` `{happened_on, details, value}`; `POST /api/custody/incidents/{incident}/waive` `{reason}`.
- `CustodyIncidents::record(CustodyHandover, array, User): CustodyIncident`, `correct(CustodyIncident, array, User): void`, `waive(CustodyIncident, string $reason, User): void`.
- `CustodyIncident::settlement(): string`: `waiting`, `approved`, `taken` from its live deduction; else `waived` when it has a reason; else `undecided`.
- `custody.reported` to the person: «فُقدت عهدة» / «تلف في عهدة» over «{name}، {happened_on}.» `custody.waived` «فقدان أو تلف بلا حسم» to المدير العام, unless they are the person or the one who recorded it: «{full_name}: {name}، القيمة {value}$. {reason}»

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_a_loss` | the handover فُقدت, the item مفقود, told without any word of a deduction; `restore` makes it متاح and leaves the incident |
| `test_damage` | the handover and the item as they were; on a returned handover: accepted; two on one handover: both kept |
| `test_what_is_refused` | `details` or `value` missing, value 0: 422; a day before `handed_on` or tomorrow: 422; a loss on a returned or lost one, anything on a cancelled one: 409; one's own: 403 |
| `test_waiving` | reason required; المدير العام told; waived again: 409 «سُجّل بلا حسم من قبل.» |
| `test_correcting` | day, details and value, `kind` refused 422; with a live deduction: 409 «لهذا الفقدان أو التلف حسم، فلا يُعدَّل.» (deduction made by the fixture `deduction(CustodyIncident, DeductionStatus): CustodyDeduction`) |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** `tests/Feature/Custody`. Expected: PASS.

---

### Task 7: The deduction

**Files:**
- Create: `Services/CustodyDeductions.php`, `DeductionOutcome.php`, `Controllers/DeductionController.php`, `Requests/DeductionRequest.php`, `Resources/DeductionResource.php`
- Modify: `CustodyDeduction.php` (`Approvable`, `DecidedInPerson`, `RestrictsApprovalVisibility`), `CustodyIncidents.php` (waiving with a live one: 409), `CustodyNotifier.php`, `NotificationEventCatalogue.php`
- Test: `CustodyDeductionTest.php`

**Interfaces — Produces:**
- `POST /api/custody/incidents/{incident}/deductions` `{amount}` 201; `POST /api/custody/deductions/{deduction}/cancel` `{reason}`; `POST …/taken` `{taken_on}` (not before `approved_at`'s day, not after today).
- `GET /api/custody/deductions/{deduction}`: for `custody.manage`, `custody.view` over the person, and whoever holds or held its step (K7): `{id, amount, state, employee, item, incident {kind, happened_on, details, value}, signed: signed_text and signed_at, recorded_by, approval_id, decided_at, refusal_note, cancel_reason, taken_on, can: {decide, cancel, take}}`.
- `CustodyDeductions::propose(CustodyIncident, string $amount, User): CustodyDeduction`, `cancel(CustodyDeduction, string $reason, User): void`, `take(CustodyDeduction, string $day, User): void`.
- `DeductionOutcome::approve`, `reject`, `cancel`, the only writers of `status` but `take`; called by `onApprovalDecided()`. Proposing clears `no_deduction_reason`.
- The approval: one step, `StepDefinition::namedEmployee()` of `UnitManagers::generalManager()`, `RejectionPolicy::Ends`. Summary «حسم عهدة: {full_name}» over «{name} · {kind} {happened_on} · القيمة {value}$ · الحسم {amount}$ · {details}», details cut to 80. Notice «حسم عهدة بانتظار قرارك». `reassignmentRefusal()`: «قرار الحسم للمدير العام وحده.» `canBeApproved()` refuses when المدير العام has changed, as `EmployeeSeparation`: «تغيّر المدير العام. يُلغى هذا الاقتراح ويُسجَّل من جديد.» `mayReadApprovalsWithoutBeingParty()`: false.

| Refused | With |
|---|---|
| the person never signed | 422 «لم يوقّع الموظف استلامها، فلا يُقترح حسم.» |
| more than the value | 422 on `amount` «الحسم أكبر من القيمة المسجّلة.» |
| a live one exists | 409 «لهذا الفقدان أو التلف حسم قائم.» |
| the person is المدير العام | 422 «لا يُقترح حسم على المدير العام من هنا.» |
| no المدير العام | 422 «لا يوجد مدير عام في الهيكل التنظيمي، فلا يمكن إرسال الاقتراح.»; one without an account: the engine's words |
| the caller is linked to no employee | 422 «حسابك غير مرتبط بموظف، فلا يمكنك اقتراح حسم.» |
| cancelling or taking one not waiting or approved (taking: approved only) | 409 «لا يمكن ذلك في حالة الحسم الحالية.» |

| Type, title | To | Body |
|---|---|---|
| `custody.decided` «قرار في حسم عهدة» | recorder; not when approved as recorded | «اعتُمد حسم {amount}$ على {full_name}.» / «رُفض حسم {amount}$ على {full_name}: {note}» |
| `custody.deduction` «حسم على عهدة» | the person, once approved | «{name}: {amount}$.» |
| `custody.deduction_cancelled` «أُلغي حسم عهدة» | the person and المدير العام, of an approved one | «{full_name}، {name}: {amount}$. {reason}»; the person's without the reason |

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_approving_and_refusing` | approved through the approvals' endpoint: معتمد, `approved_at`, both told; refused with no note: 422; with one: مرفوض, the recorder told it, the person nothing; proposed again with another amount: 201, two rows kept |
| `test_what_is_refused` | the first table, row by row; for المدير العام's empty post the incident stays and is `undecided` |
| `test_the_general_manager_records_it` | معتمد at once, no approval, the person told |
| `test_it_goes_to_nobody_else` | `reassign`: 422 with its words; after a new المدير العام: approving 422 with its words; `cancel` by another holder: ملغى and the step closed |
| `test_withdrawing` | by its proposer through the approvals' own endpoint: ملغى with no reason, and another may be proposed |
| `test_after_a_waiver` | «بلا حسم», then proposed: 201, the reason cleared on the row; waiving while one is live: 409 |
| `test_a_cancelled_deduction_cannot_be_approved` | cancelled, then the old step approved: refused by the engine; the status stays ملغى |
| `test_taken` | approved → نُفّذ; waiting: 409; then cancelled: 409; the day tomorrow or before the approval: 422 |
| `test_after_a_signed_return` | damage on a returned, signed handover: proposed and approved; on a returned, unsigned one: 422 |
| `test_who_opens_one` | المدير العام with no permission: 200 with `can.decide` true while waiting, false after; a former one who decided it: 200; `custody.view` over another unit: 403; `approvals.view` alone: 403 here, and absent from `/api/approvals` |
| `test_not_ones_own` | proposing, cancelling and taking on one's own: 403 |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Cancelling a waiting one goes through `ApprovalService::cancel()` with `SkipReason::ClosedByCancellation`, the approval locked first, then the item.
- [ ] **Step 4: Run** `tests/Feature/Custody tests/Feature/Approvals`. Expected: PASS.

---

### Task 8: Reading it, the page and the file

**Files:**
- Create: `Services/CustodyPage.php`, `Exports/CustodyExport.php`, `Support/CustodyPrivacy.php`, `Requests/CustodyIndexRequest.php`, `Controllers/EmployeeCustodyController.php`
- Modify: `CustodyController.php`, `ItemController.php` (`show`), the resources, `routes.php`, `app/Modules/HR/routes.php`, `app/Modules/Auth/Services/AuditTrailService.php`, `AuditLogDetailResource.php`, `app/Modules/Approvals/Models/Approval.php`
- Test: `CustodyPageTest.php`, `ReadCustodyTest.php`, `CustodyPrivacyTest.php`, `tests/Feature/Exports/CustodyExportTest.php`

**Interfaces — Produces:**
- `GET /api/custody`: `tab` (`with_employees` by default, `unsigned`, `left`, `available`, `lost`, `deductions`, `retired`), `type`, `department_id` (with what is under it), `search` (the item's name or number, or the person), `per_page`. `meta.counts` has the seven, under the same filters but `tab`. `unsigned` takes in the objected; `left` is open ones of people منتهي الخدمة; `deductions` is incidents `undecided`, `waiting` or `approved`.
- A row: `{id, type, name, number, value, state, holder: {id, full_name, employee_number, department}|null, handover: {id, status, handed_on, signed_at, objection}|null}`; for `deductions`: `{incident_id, kind, happened_on, value, settlement, employee, item, deduction: {id, amount, state}|null}`. Newest first; `deductions` by day.
- `holder` of a lost item is whoever it was lost with.
- For `custody.view` over units: what is with their people, and under `lost` what was lost with them. `available` and `retired` only company-wide: 403 otherwise, and absent from `counts`.
- `GET /api/custody/items/{item}`: the card, `current`, `handovers` newest first with their incidents and deductions, `others: bool` (K8), `can: {edit, hand_over, take_back, report, retire, restore, delete}`, all false for a reader alone and for the holder's own. 403 when no handover is in reach.
- `GET /api/hr/employees/{employee}/custody`: `{current: [], past: [], can: {manage}}`, by `CustodyReach::readsEmployee()`, or one's own. Route in the HR module, no `permission:` on it.
- `GET /api/custody/export`: the tab, `ExportFile` key `custody`, «العهد، {tab}», file «العهد-{tab}-{day}.xlsx». Columns: النوع، الاسم، الرقم، القيمة، الرقم الوظيفي، الموظف، the unit columns, منذ، الحالة، تاريخ التوقيع; for `deductions`: النوع، الاسم، الموظف، the unit columns، ما حدث، اليوم، القيمة، الحسم، الحالة.
- `CustodyPrivacy::hides(User, CustodyDeduction): bool` (one's own, `approved_at` null); `trail(Builder, ?int $employeeId): Builder` (K11); `isApprovalRow(AuditLog): bool`, which adds `custody.view` to the permissions its values need; `isAbout(Approval, ?int): bool`, used by `Approval::resolveRouteBinding()`.
- One's own in any of these: for a deduction not approved, `settlement` and `deduction` are null; `no_deduction_reason` and the card's `note` are absent. One's own incidents are never in the tab `deductions`, its count or its file.

- [ ] **Step 1: Write the failing tests**

```php
public function test_nothing_tells_them_before_it_is_approved(): void
{
    $extra = ['custody.view', 'approvals.view', 'auth.audit.view', 'auth.audit.viewValues', 'hr.employees.view'];
    $this->gm();
    $me = $this->finance($extra);
    $handover = $this->signed($me->employee);
    $incident = $this->incident($handover, ['value' => '450']);
    $this->finance();   // a colleague
    $id = $this->postJson("/api/custody/incidents/{$incident->id}/deductions", ['amount' => '317.25'])->assertCreated()->json('data.id');
    $approval = Approval::sole();
    Sanctum::actingAs($me);

    foreach (['/api/me/custody', '/api/custody', '/api/custody?tab=deductions', "/api/custody/items/{$handover->item_id}",
        "/api/hr/employees/{$me->employee_id}/custody", '/api/approvals', '/api/auth/audit-logs?per_page=100', '/api/auth/notifications'] as $url) {
        $this->assertStringNotContainsString('317.25', $this->getJson($url)->assertOk()->getContent(), $url);
    }
    $this->assertSame(0, $this->getJson('/api/custody')->json('meta.counts.deductions'));
    $this->getJson("/api/custody/deductions/{$id}")->assertNotFound();
    $this->getJson("/api/approvals/{$approval->id}")->assertNotFound();
}
```

| Test | Asserts |
|---|---|
| `test_the_administrator_is_no_exception` | the same for a super admin linked to the employee, each audit row by its id: 404 |
| `test_once_approved_they_see_it` | in `/api/me/custody`, the record and the audit log; a refused one never |
| `test_the_tabs` | one item in each state, and someone who left: each tab's rows and the seven counts agree, with and without each filter |
| `test_a_reader_of_some_units` | their people's items alone in rows, counts, search and file, a lost one included; `available` and `retired` 403 and uncounted; K8 on an item that passed between two units: one handover, `others` true, no name of the other |
| `test_a_person_transferred` | read by the new unit's reader, with what they had before; no longer by the old one's |
| `test_an_items_page` | everything in order; `can` for Finance, a reader, and Finance on its own |
| `test_ones_own_record` | read with no permission: 200, `can.manage` false; another's: 403 |
| `test_the_queries_do_not_grow` | 5 rows and 15 rows, the same number, for `with_employees` and `deductions` |
| `CustodyExportTest` | the tab's rows and filters in the two sheets, one audit row with the search hidden; one's own pending deduction absent |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** The page and the file read the same builder, as `SeparationPage`.
- [ ] **Step 4: Run** `tests/Feature/Custody tests/Feature/Exports tests/Feature/Auth tests/Feature/Approvals tests/Feature/HR/Separations`. Expected: PASS.

---

### Task 9: When someone leaves

**Files:**
- Modify: `app/Modules/HR/Services/HandoverList.php`, `SeparationOutcome.php`, `SeparationClosing.php`, `CustodyNotifier.php`, `NotificationEventCatalogue.php`
- Test: `tests/Feature/HR/Separations/HandoverListTest.php`, `tests/Feature/Custody/LeavingWithCustodyTest.php`

**Interfaces — Produces:**
- `HandoverList::for()` gains `custody: {count, items: list<{name, signed: bool}>}`, at most 50 names; `countsFor()` gains `custody`, added into `to_settle` (K13). Records closed before this keep their snapshot without it.
- `CustodyNotifier::leaving(EmployeeSeparation)`, `leavingCancelled(EmployeeSeparation)`, `left(EmployeeSeparation)`, each nothing when they hold nothing; to every holder of `custody.manage` but the person. `custody.leaver` «موظف لديه عهد يترك العمل»: «{full_name}، آخر يوم عمل: {day}. لديه {n}.»; «{full_name} يبقى على رأس عمله.»; «انتهت خدمة {full_name} وما زال لديه {n}.» The reference is the person's first open handover, never the separation.

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `HandoverListTest` | `custody` in each of its expectations: one signed and one not, and nobody's; a returned one not counted |
| `test_finance_is_told` | at approval, a death included: once, with the count; no reason, company, explanation or note of the leaving in any title, body or reference; holding nothing: nobody told; a pending leaving: nobody told |
| `test_it_is_cancelled` | told when it was approved; not when it was only pending |
| `test_it_closes` | the snapshot has the names; told again; after one of two was returned the count is 1; the item still `WithEmployee`, under `left` |
| `test_the_leaver_is_in_finance` | not told of their own |
| `test_afterwards` | signing is impossible (their account is disabled); a return and a loss recorded after closing |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Messages go after the commit, inside `rescue()`: a message that fails does not stop a closing.
- [ ] **Step 4: Run** `tests/Feature/HR/Separations tests/Feature/HR/Home tests/Feature/Custody`. Expected: PASS.

---

### Task 10: The reminders

**Files:**
- Create: `Services/CustodyReminders.php`, `app/Console/Commands/SendCustodyReminders.php`
- Modify: `routes/console.php`, `CustodyNotifier.php`, `NotificationEventCatalogue.php`
- Test: `CustodyRemindersTest.php`

**Interfaces — Produces:** `custody:daily`, 08:00 company time; `CustodyReminders::run(string $today): int`, how many people were told. `custody.reminder` «عهدة لم توقّع استلامها»: one: «{name}.»; several: «{n} أغراض بانتظار توقيعك.»

- [ ] **Step 1: Write the failing tests**

| Test | Asserts |
|---|---|
| `test_three_days_and_seven` | mornings 0…10 after `asked_at`: on 3 and on 7 only; no run on 3 and 4: one on 5; no run before 8: one, with both marks set |
| `test_one_message_for_all` | three items due the same morning: one message «3 أغراض …» |
| `test_who_is_not_reminded` | signed, objected, cancelled, returned; موقوف, and once back on duty the next morning they are; منتهي الخدمة |
| `test_corrected_starts_again` | corrected on day 5: on 8 and on 12 |
| `test_a_mark_leaves_no_audit_row` | as the separations' |

- [ ] **Step 2: Run them.** Expected: FAIL.
- [ ] **Step 3: Implement.** Days are company days between `asked_at` and today. Marks are written before sending and past the audit trail.
- [ ] **Step 4: Run** `tests/Feature/Custody`. Expected: PASS.

---

### Task 11: The contract with the clients, the engines, the whole suite

**Files:**
- Modify: `docs/API_DOCUMENTATION.md` (§2 the two permissions; §6 notifications and aliases; §8.10 `custody` in the handover list; the approvals' new subject; the audit log's rows; a new §25 العهد), `postman/Alraqi-ERP.postman_collection.json` (new folder `Custody`; its variables untouched), `docs/START_HERE.md` §2 and §10, the spec (status, and a §16 with K1–K14), `docs/EMPLOYEE_APP_REQUIREMENTS.md` §5.10 and the three notes that point to it (superseded by H3 and this design)

- [ ] **Step 1: Write the documentation.** Each endpoint: who, parameters, a real answer taken from a test, every refusal with its text. ⚠️ Say for the clients: `to_settle` now counts custody, and an older closed record has no `custody`.
- [ ] **Step 2: Check it.** Every route of `php artisan route:list --path=custody` is in the doc and in Postman; the JSON parses; the collection's `variable` block is byte for byte as before.
- [ ] **Step 3: The migration and the new tests on MySQL 8 and MariaDB,** on throwaway databases, never `raqi_erp`. Expected: they run, and `tests/Feature/Custody` passes on both. There too, with two connections: one item handed to two people, one 201 and one 409; signing against a correction, one winning and the signed text agreeing with the row; approving against cancelling, one winning; handing over against the closing of a leaving, no deadlock and no item handed to someone who left.
- [ ] **Step 4: The whole suite,** in parallel parts, and `php vendor/bin/pint --test`. Expected: no failure: the 3,116 earlier tests (1 skipped) and the new ones.
- [ ] **Step 5: One independent review** of the whole change against the spec and the Review Focus, by a fresh reviewer; its findings settled test-first.

---

## Left for later parts

- **The dashboard:** the page, an item's page, the forms, the section on the employee's record, the line in the handover list, and what المدير العام opens (K7). **The app:** «عُهدي». Each has its own plan. Until the app's part is out, nobody can sign, so Finance should not start entering items.
- Payroll reads approved deductions that are not taken, and marks them (piece 10). An Excel import, if Finance has a list.
- Running the migration and the seeder on `raqi_erp`, and granting the two permissions, wait for the owner's word.
