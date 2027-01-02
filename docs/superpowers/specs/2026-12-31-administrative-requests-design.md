# Administrative requests (الطلبات الإدارية) — design

> **Status: approved by the owner (2026-12-31).** ⚙️ The backend's part 1 is built and
> merged (pull request 38: the requests, تعديل بيانات, طلب عام and HR's own types; §14),
> and the dashboard's screens for it are built and merged (its pull request 18; §15). The app's
> part for the two types that work is built, not merged (§16). The certificate, the resignation
> and their screens are not built.
> Piece 4 of the HR module's ten. Source of the decisions:
> [`DECISION_ROUND_HR.md`](../../DECISION_ROUND_HR.md) (H15, H18, H19, H20), and the
> owner's two choices of 2026-12-31: the certificate carries HR's stamp and
> signature on approval (§6), and the HR manager approves data changes too (§4).
> Points marked ⚙️ are the designer's calls, not the owner's answers; §13 lists
> the ones worth checking.

---

## 1. Intent

**What it is for.** What an employee asks HR for in person today is asked in the
app, reaches whoever decides it, and is answered there; and approving it does the
work it asked for. This is the designer's reading; the round does not state it.

**Who it is for.** Every employee, who asks; the direct manager and the HR
manager, who decide; HR, who manages the list of types.

### 1.1 Goals

1. An employee gets a work certificate they can hand to a bank, without coming to
   HR for it.
2. An approved change of phone, address or family reaches the record by itself.
3. A resignation starts in the app and ends in the end-of-service record (H15).
4. HR adds a type without a developer (H19).
5. The employee always sees where their request stands, and why it was refused.

### 1.2 Non-goals

- شهادة راتب: with payroll, piece 10. طلب السلفة: with السلف, piece 9. Neither is
  shown before then.
- Leave and shift swaps: they stay as they are.
- A type HR adds does not issue a document or change the record. It is a decision
  and an answer.
- ⚙️ HR filing a request for someone who does not use the app, and certificates
  for people who have left: on paper, as today.
- ⚙️ A code or QR on the certificate for others to check it (D20.2: none in this
  release).

### 1.3 Anti-goals

- **A certificate with HR's stamp that nobody in HR approved.**
- **An approved change that never reached the record.**
- **An employee who learns from a refused request that HR is ending their
  service.**

---

## 2. What exists today

- The app has two requests: leave and shift swap.
- The approvals engine finds the direct manager and the manager of a named unit,
  skips a step that would be the requester's own, and refuses a request nobody can
  decide. So **today the HR manager could not ask for a certificate:** the only
  step would be their own.
- A document HR sends an employee carries only the employee's signature (D25).
  Stamps and signatures are printed only on documents between managers, when each
  one approves and confirms with a fingerprint or a password.
- A template for employees prints their name, title, unit and number. It has no
  hire date, which a work certificate needs.
- The end-of-service record exists (piece 3), with المدير العام's approval.
- The app shows an approver a request of an unknown kind with its title, its
  summary, موافقة and رفض, and nothing more.

---

## 3. Approaches

| | | |
|---|---|---|
| **1 — chosen** | **One request, with a list of types;** a built-in type does its own work when approved | HR adds types; one place to ask, to decide and to follow. The built-in types need their own code behind the same form |
| 2 | A separate request for each type, as leave is | Each fits its type exactly, but HR cannot add one without a developer (against H19) |
| 3 | A request that is only approved, and HR does the work by hand | Least to build, but an approved change can be forgotten |

---

## 4. The types and who decides

| Type | Who decides | What approval does |
|---|---|---|
| شهادة عمل | the HR manager | issues the certificate (§6) |
| تعديل بيانات | the HR manager | writes the change to the record (§5) |
| استقالة | the direct manager, then the HR manager | opens the end-of-service record, which goes to المدير العام (§7) |
| طلب عام | the direct manager, then the HR manager | nothing further: the answer is the result |
| Types HR adds | as HR sets (§8) | nothing further |

- A refusal at any step ends the request. ⚙️ It must say why.
- **When the only one left to decide is the requester, it goes to المدير العام.**
  In practice: the HR manager's own certificate or data change.
- ⚙️ المدير العام's own requests go to the HR manager. A type whose only step is the
  direct manager is not offered to them. Neither is استقالة: the end of service
  cannot be recorded for whoever holds that post.
- With the HR manager's post empty, or its holder without an account, sending is
  refused with the reason, as for leave.
- ⚙️ The HR manager's step can be reassigned only to whoever manages HR now, or to
  المدير العام, since it prints a stamp and writes to records. The direct
  manager's is reassigned as any other.
- The approver may write a note, which the employee reads.

**The employee** must be نشط. They may withdraw a request until the first decision
on it, as with leave. ⚙️ One undecided request at a time for a certificate, a data
change and a resignation; any number of the others.

---

## 5. Changing one's data

**What may be asked for:** phone, second phone, governorate of residence, address,
marital status, and the number of wives, sons and daughters. ⚙️ The personal email
is left out, since H18 does not name it.

- The form opens with today's values. Only what the employee changes is sent, and
  at least one thing must change.
- A file may be attached, such as the family record. ⚙️ It is optional: the HR
  manager refuses with a reason if one is needed.
- Wives are counted only for someone married, as in the employee form: another
  marital status sets them to none, and the approver sees that too.
- **The approver sees each field before and after:** «الهاتف: 0933… ← 0944…».
- On approval, only those fields are written, by the same rules as the employee
  form. The record's audit log names the approver.
- ⚙️ If HR changed one of the fields meanwhile, the approver sees today's value and
  a line saying that it changed since the request.
- ⚙️ The approval is enough by itself: it does not need the permission to edit
  employees.
- ⚙️ The file stays with the request. If it is an official paper, HR adds it to
  «أوراقي» as any other.

---

## 6. The work certificate

**The employee asks** and says whom it is for, such as «بنك …» or «سفارة …».
⚙️ Left empty, it reads «إلى من يهمه الأمر».

**The HR manager** opens the request, may preview the certificate, and approves it
with a fingerprint or a password, as managers sign documents today. In one step,
all of it or none:

1. The page is printed from the template, with the next صادر number of HR's
   register and a reference.
2. **HR's stamp and the HR manager's signature are printed on it.**
3. It is filed on the employee's papers as شهادة عمل.
4. The employee is told, and opens, saves or shares it from the request or from
   «أوراقي». They do not sign it.

- With no stamp uploaded for HR, or no signature for the approver, approval is
  refused with the reason and the request keeps waiting, as for documents today.
- ⚙️ When المدير العام approves the HR manager's own, it carries **their** stamp and
  signature. The number still comes from HR's register.
- ⚙️ If HR's register has no number yet, the first approval asks for the starting
  one, as the first document does today. That is done on the dashboard.
- **It cannot be approved any other way:** the general approve button is refused
  for this type, or a stamp could be printed without confirming who pressed it.
- ⚙️ Everything on it is as of the day it is approved, not the day it was asked for.
- ⚙️ An issued certificate is not withdrawn or edited. A mistake is put right with a
  new one, with its own number.

**The template** is HR's, made in the templates screen, and chosen on the type.
Until one is chosen, شهادة عمل is not offered to employees.

- ⚙️ Templates for employees gain two values: the hire date, and whom it is for.
- ⚙️ Only an active template for employees with no required field of its own can be
  chosen, since nobody fills one in here.
- ⚙️ A template that is in use for this cannot be deleted or switched off until
  another is chosen.

This leaves D25 as it stands for what HR **sends**: those still carry only the
employee's signature. The certificate is different because it is asked for and
approved.

---

## 7. Resignation

**The employee gives** the last day they want, today or later, and may add a
reason and a file. ⚙️ The form asks them to confirm, since it goes to their manager
at once.

**The direct manager** approves or refuses. **The HR manager** then does the same.
⚙️ If the employee manages a unit, the HR manager's approval also asks for the next
manager or «يبقى شاغراً», because the end-of-service record is not accepted without
it (H16).

**That approval opens the end-of-service record** with the reason استقالة and the
day asked for, recorded in the approver's name. From there it is an ordinary one:
المدير العام approves it (H14), and it closes after the last day.

- ⚙️ **When المدير العام is the last to decide the resignation itself,** as for the HR
  manager's, the record is approved as it opens, by the rule that exists today.
- ⚙️ **They are not asked twice.** A division manager's direct manager is المدير العام;
  having approved the resignation as that, they do not approve the record again, and it
  is approved as it opens.
- ⚙️ The day is not changed by the approver. If another was agreed, they refuse with
  the reason, and the employee sends a new request.
- ⚙️ If the day passes before a decision, approval still works, and the service then
  closes at once, as with any late approval.
- ⚙️ If HR already has an open end-of-service record for them, the HR manager's
  approval is refused and says so **to the approver only**. The employee's form
  and messages never say it.

**What the employee sees.** The end of service tells the employee nothing by
itself. ⚙️ A resignation is the exception, because they asked for it: their request
goes on to say «بانتظار المدير العام», then «اعتُمدت» or «لم تُعتمد», or «أُلغيت» if HR
cancels the record. They see the day they asked for, and never HR's notes or the
handover list. After the HR manager's approval, someone who changes their mind
speaks to HR, who can cancel the record until it closes.

---

## 8. The types HR manages

**«أنواع الطلبات»**, for whoever holds its permission. A new type has:

| Field | |
|---|---|
| Name | required, not already used |
| Explanation | optional; the employee reads it above the form |
| Who approves | one to three, in order: المدير المباشر, or the manager of a chosen unit |
| Attachment | none, optional or required |
| Active | whether employees see it |

- Every added type has a text the employee writes, and it is required. طلب عام is the
  same, with an optional file.
- A change applies to requests sent after it. Those already sent keep their name
  and their approvers.
- ⚙️ A type that has been used is switched off, never deleted.
- ⚙️ A type whose unit was dissolved or has no manager is marked in the list. Sending
  it is refused with the reason.
- ⚙️ For the four built-in types, HR may change only the explanation, whether the type
  is active and, for the certificate, its template. Their names and approvers are
  the owner's (H20).

---

## 9. Who sees what

**Two new permissions,** given to no role automatically:

- **`hr.requests.view` — «عرض الطلبات الإدارية»:** every request within the units they
  cover, on the dashboard's page.
- **`hr.requests.types.manage` — «إدارة أنواع الطلبات»:** §8.

Beyond them, a request is read by the person who sent it and by whoever holds a step
on it. ⚙️ The general permission to view approvals does not show these, because they
hold phones, families and resignations. Deciding needs no permission: it is the
step's.

- ⚙️ Whoever holds `hr.requests.view` does not find **their own** end-of-service state
  there beyond what §7 shows every employee.
- The certificate is also in HR's صادر register, with the documents.

| Told | When |
|---|---|
| Each approver | it reaches them, by the approvals' own notifications |
| The employee | approved or refused, with the note; the certificate is ready; what المدير العام decided on their resignation |

⚙️ The employee is not told of the direct manager's approval while the HR manager's is
still to come; the request shows it.

**When someone leaves,** their undecided requests are closed with their leave and
swaps, and are counted in the handover list. The same holds for a resignation still
undecided when HR ends their service another way.

---

## 10. Screens

**The app, the employee.** «طلب جديد» gains «طلب إداري», which lists the types:

```
طلب إداري
  شهادة عمل          تصدر مختومة بعد موافقة الموارد البشرية   ›
  تعديل بيانات       الهاتف، العنوان، الحالة الاجتماعية، الأولاد ›
  استقالة                                                    ›
  طلب عام                                                    ›
  (الأنواع التي تضيفها الموارد)                                ›
```

«طلباتي» gains «إدارية» beside leave, swaps and documents. A request shows its details,
its steps and what became of it, with «عرض الشهادة» once there is one.

**The app, the approver.** The request opens on its own screen with everything in it:
the fields before and after, the files, the certificate's preview. The approval asks
for the fingerprint or password, or for the next manager, where §6 and §7 need them.
An app that has not been updated can still decide the types that need neither; for the
others it is told to update. ⚙️

**The dashboard,** under الموارد البشرية:

```
الطلبات الإدارية   [ قيد الاعتماد 7 ] [ معتمدة 52 ] [ مرفوضة 4 ] [ مسحوبة 2 ]

الموظف      النوع          التفصيل                     عند من              أُرسل
أحمد …      شهادة عمل      بنك …                       مدير الموارد        اليوم     [عرض]
سعاد …      تعديل بيانات   الهاتف، العنوان              مدير الموارد        أمس       [عرض]
```

with filters for the type, the state, the unit and a name or number. Beside it,
«أنواع الطلبات». The approver opens a request from «الموافقات» and decides it on its
page. ⚙️ Employees ask from the app only; the dashboard has no form for it.

---

## 11. Data and endpoints

A module of its own, `Requests`, which uses approvals, documents and HR.

- **`administrative_request_types`:** `key` (built-in ones only), `name`,
  `description`, `route` (JSON), `attachment` (none, optional, required),
  `template_id`, `is_active`. The migration adds the four built-in types; شهادة عمل
  starts with no template.
- **`administrative_requests`:** `employee_id`, `type_id`, `type_name` (as sent),
  `details` (JSON: the addressee, the changes with their values before, or the last
  day), `text`, `status`, `decided_at`, `document_id`, `separation_id`. Files use the
  shared attachments.
- The certificate is a row in `documents`, of a new kind «صادر للموظف», already approved
  and with its mark, so the register, the numbering and the printing are the ones that
  exist. It is not among what waits for the employee's signature.
- What approval does runs inside the decision's transaction: if it fails, nothing is
  decided. A file printed by a decision that failed is removed.
- One undecided request of a kind, and a change to the record, are guarded by a lock on
  the employee; the approval is locked before it, as elsewhere.

| | Endpoint | Who |
|---|---|---|
| GET | `/api/me/requests/types` | the types they may ask for, with what each form needs |
| GET, POST | `/api/me/requests` | their own; sending one |
| GET | `/api/requests` | `hr.requests.view`; the page, with the count of each state |
| GET | `/api/requests/{request}` | §9 |
| GET | `/api/requests/{request}/preview` | whoever decides it; the certificate before it is issued, with no number |
| POST | `/api/requests/{request}/approve` | whoever decides it; with the confirmation or the next manager |
| GET | `/api/requests/{request}/attachments/{attachment}` | §9 |
| GET, POST, PATCH, DELETE | `/api/requests/types` | `hr.requests.types.manage` |

Refusing and withdrawing use the approvals' own endpoints. The general approve endpoint
works for the types that need nothing more, and is refused for a certificate and for the
resignation of a unit's manager.

---

## 12. Order and tests

Each part has its own plan:

1. **Backend, the requests:** the types and their page, sending, deciding, data changes,
   general and added types, permissions, leaving.
2. **Backend, the certificate and the resignation.**
3. **Dashboard:** the page, the request with its decision, the types, the template's
   choice and its two new values.
4. **The app:** asking, following, deciding.

⚙️ Part 3 was built before part 2, for the types that exist: part 2 waits for HR's
wording of the certificate. The certificate's and the resignation's screens come with it.

What the tests must prove, beyond the ordinary paths:

- No certificate exists without the HR manager's or المدير العام's confirmed approval:
  not by the general endpoint, a reassigned step, or a wrong password.
- A failure while printing leaves the request waiting, no number used, no file behind.
- Two approvals of one request at once issue one certificate.
- The HR manager's own request reaches المدير العام and carries their stamp; المدير العام's
  own reaches the HR manager.
- Only the fields asked for are written, and one that HR changed meanwhile is shown.
- An approved resignation opens one end-of-service record, and المدير العام is asked
  about it once, a division manager's included; with one already open, the
  approver is told and the employee is not, in any answer the server gives them.
- A unit manager's resignation is not accepted without the choice about the unit.
- A type edited, switched off or left with an empty post does not change what was
  already sent.
- Phones, families and resignations are not read through the general approvals list or
  the audit log by someone without `hr.requests.view`.
- The migration also runs on MySQL 8 and MariaDB before anything is merged.

---

## 13. Calls worth checking

1. **A general request reaches the direct manager first** (H20), so a complaint about
   that manager cannot go this way. HR can add a type, such as «شكوى», that goes to the
   HR manager alone.
2. **The HR manager's own certificate and data change go to المدير العام** (§4), whose
   stamp and signature the certificate then carries.
3. **A resignation still needs المدير العام** after the manager and HR accept it (§7),
   as H14 says for every resignation.
4. **The employee sees what المدير العام decided on their resignation** (§7), although
   the end of service otherwise tells them nothing.
5. **The approver cannot change the last day** (§7); they refuse, and the employee asks
   again.
6. **Employees without the app keep asking on paper** (§1.2).

**Still needed from HR.** None of it holds up the building:

- **the wording of the work certificate,** and whether it must state anything the system
  does not print yet, such as the identity number or the father's name. Until it is made,
  شهادة عمل is not offered;
- HR's stamp uploaded, and the HR manager's signature drawn;
- whether a resignation needs a notice period. The form can say so in its explanation;
  it does not enforce one;
- who holds the two permissions;
- the first types to add.

---

## 14. Settled while building part 1 (2026-12-31)

The plan's readings, then the builder's. ★ marks what the design did not say.

- **R1.** Part 1's migration adds two types; شهادة عمل and الاستقالة come with part 2's,
  with what they do. Nothing half-built is offered.
- **R2.** A unit in a route is named by its id, since most units have no code
  (`StepResolver::ManagerOf`). HR's step keeps the leave module's setting.
- **R3 ★** Whoever holds `hr.requests.view` company-wide beside `approvals.view` also
  sees these requests in the general approvals list, and may reassign with
  `approvals.reassign`. Over some units alone, no.
- **R4.** HR's step is limited to HR's manager or المدير العام in the built-in types only;
  a type HR added is reassigned as any other request.
- **R5 ★** A data change is checked again at approval. If the record has moved so that
  the result would contradict it, approving is refused and nothing is decided.
- **R6 ★** A type HR adds asks at most three people.
- **R7.** Reading the page gives no right to decide.
- **R8 ★** The audit trail's rows of a request, its approval and its files need
  `hr.requests.view` too.
- **From the review:** when HR's step of a built-in type is skipped or never asked (the HR
  manager's own request, or one from somebody they manage directly), the step that is
  left decides in its place and has R4's limit too. Otherwise the HR manager could have
  chosen who approves a change to their own record.
- **From the review:** an address is at most 255 characters, the column's length, in the
  employee form too. A longer one was taken and then failed at approval.

## 15. Settled while building the dashboard (2026-12-31)

★ marks what the design did not say.

- **D1 ★** A request has one page, `hr/requests/{id}`, for HR, the approver and whoever
  sent it. Whoever sent it opens it from the notification of the answer, and may
  withdraw it there while nobody has decided, as with leave. The dashboard still has no
  form to send one.
- **D2 ★** «عند من» is shown for what still waits; the other tabs show when it ended.
- **D3 ★** When the record refuses a data change at approval (R5), the server's sentence
  stays on the page until a decision is taken: the approver needs it to write the
  reason or to have the record corrected.
- **D4 ★** A type that was used, or is built in, has no delete button; it is switched
  off in its form.
- **D5 ★** Editing a type sends only what changed, so one whose unit was dissolved can
  still be renamed. What was sent before keeps its approvers, and the form says so.
- **D6 ★** The handover list at the end of a service has a line for administrative
  requests nobody has decided.
- **From the review:** pressing a notification about the request already open reads it
  again, and a reassignment refused because the request has just ended says so on the page.
- **Known, not fixed:** the server's `can_reassign` follows `approvals.reassign` alone, so
  someone who reads these requests over some units (R3) is offered «إعادة إسناد» and then
  refused. The flag should follow the policy; it is a change in the approvals' resource.

## 16. Settled while building the app's part (2027-01-02)

★ marks what the design did not say.

- **A1 ★** «إدارية» is always on «طلباتي», before a first request too, and «طلب إداري» is
  always in «طلب جديد».
- **A2 ★** A change of data sends only the fields the employee touched, compared with the
  values the form opened with. A change HR makes meanwhile is not asked to be undone.
- **A3 ★** When the answer to a send is lost, the form keeps what was typed and points to
  «طلباتي» before a second press: a general request may be sent any number of times.
- **A4 ★** A type whose `form` the installed version does not know stays in the list with
  «يتطلب هذا الطلب تحديث التطبيق.». Part 2's two types will show so on phones not yet
  updated.
- **A5 ★** A request has one page in the app too, for whoever sent it and whoever decides
  it. The employee sees who decides each step by name, as with leave.
- **A6 ★** Files open in the app and cannot be shared from it, as with «أوراقي».
- **A7** An approved change reaches «حسابي» with its notification, or when the app is
  opened again, without a restart.
- **From the review:** the list opened after a lost answer always shows every state and is
  read again on opening, or says it could not be; and with three approvers, the first is
  no longer told that the second decides last.
