# The employee file (الملف الوظيفي) — design

> **Status: approved by the owner (2026-12-29).** The backend and the
> dashboard are built and merged (2026-12-29); the app's part is built on its
> branch `my-papers-app`, not merged. §14 and §15 are what building them settled.
> Piece 1 of the HR module's ten. Source of the decisions:
> [`DECISION_ROUND_HR.md`](../../DECISION_ROUND_HR.md) (cited as H5…H8 and "the
> round §ل"), and the owner's choice of 2026-12-29 that an uploaded paper waits
> in a list of its own (§3). Points marked ⚙️ are the designer's calls, not the
> owner's answers; §13 lists the ones worth checking.

---

## 1. Intent

**What it is for.** Every employee's papers in one place, complete and checked:
HR can put a paper on the record, an employee can send one from the app, and
nobody has to remember which passport expires next month.

**Who it is for.** HR, who keeps the files; every employee, who sees their own
file and sends what is missing.

### 1.1 Goals

1. The record holds only papers HR has put there or accepted.
2. HR can see, in one list, who is missing what and what is expiring.
3. A replaced or removed paper is still there to be found.
4. Nobody sees an identity document or a pay document they could not already
   read as a field.

### 1.2 Non-goals

- Contracts, their dates and their renewal: piece 2. A scanned contract can be
  uploaded here as a paper; nothing reads its dates.
- Separate records of education and work history (H8): these are papers.
- Correcting data (phone, address) from the app: piece 4.
- Moving the legacy system's documents: its own item before release.
- Automatic reminders to employees about a *missing* paper. The app shows them;
  HR can send an announcement.
- Export to Excel: piece 5.

### 1.3 Anti-goals

- **An unchecked paper that looks official.** Nothing waiting or rejected is
  ever a row of `employee_documents`.
- **Everyone's file showing red on the first day.** Nothing is required until HR
  says so (§6).

---

## 2. What exists today

- `employee_documents`, with type, title, file, issue and expiry dates. Its rows
  come from the personal photo and from documents answered in the Documents
  module (`RecordFiling`).
- A read-only tab «وثائق الموظف» on the dashboard's employee record, behind
  `hr.employees.view` and the caller's scope. Contracts, appointment and
  promotion decisions and the Sham Cash photo also need `hr.employees.viewSalary`.
- **A gap:** photos of the identity card need no more than `hr.employees.view`,
  while the identity *number* needs `hr.employees.viewIdentity`. No upload
  creates such a row yet; this piece would, so it closes the gap (§8).
- In the app, «الملف الوظيفي» shows «الشهادات» and «الخبرات السابقة» as «ستتوفر
  قريباً». «مستنداتي» is the Documents module and is not touched.

---

## 3. Approaches

| | | |
|---|---|---|
| **1 — chosen** | **A waiting list of its own.** An employee's upload is a row of `employee_paper_uploads`; accepting it creates the `employee_documents` row | One more table and list. Every existing reader of the record stays correct without a change |
| 2 | A status on `employee_documents` | Less to build, but every reader must skip unaccepted rows, and forgetting once shows an unchecked paper as official |
| 3 | A request through the approvals engine | Its steps resolve to one person: a direct manager, a unit's manager or a named employee. One person would decide every paper of about 185 employees |

---

## 4. The papers

`EmployeeDocumentType` gains three cases (H5): **جواز السفر = 13**, **شهادة خبرة
= 14**, **شهادة دورة = 15**. If HR's answer to H5 names a kind that is not here
(a driving licence, say), its case is added before the piece is finished.

| Type | Employee may send | HR may add | One current copy | Extra permission to read |
|---|---|---|---|---|
| الهوية — الوجه، الظهر | ✓ | ✓ | ✓ | `viewIdentity` (new) |
| جواز السفر | ✓ | ✓ | ✓ | `viewIdentity` |
| الشهادة العلمية | ✓ | ✓ | | |
| شهادة خبرة، شهادة دورة | ✓ | ✓ | | |
| صورة حساب شام كاش | ✓ | ✓ | ✓ | `viewSalary` |
| السيرة الذاتية | ✓ | ✓ | ✓ | |
| أخرى | ✓ | ✓ | | |
| عقد العمل، قرار تعيين، قرار ترقية | | ✓ | | `viewSalary` |
| شهادة عمل، إنذار | | ✓ | | |
| الصورة الشخصية | as today | | ✓ | |

- ⚙️ An employee sends only what they hold themselves; what the company issues,
  HR adds.
- **The personal photo does not change:** the employee replaces it and nobody
  approves it (owner, 2026-10-19).
- **A paper is one file** ⚙️: PDF, JPG or PNG, up to 10 MB, the limits leave
  attachments already use. Several pages are one PDF.
- **Details:** title (required for الشهادة العلمية، شهادة خبرة، شهادة دورة and
  أخرى; otherwise the type's name is used), the issuer «الجهة» (new column),
  issue date and expiry date, all optional but the title. Expiry may not be
  before issue.

### 4.1 Replacing and removing

- For a type with **one current copy**, a new paper replaces the current one.
- For the others, HR may mark a new paper as replacing one of the same type,
  such as a renewed licence filed under أخرى.
- The replaced paper stays on the record as «نسخة سابقة»: hidden from the normal
  view, still openable, and left out of reminders and of §6. ⚙️ If the paper that
  replaced it is removed, it becomes current again.
- HR may correct a paper's type, title, issuer and dates, and may remove one
  added by mistake, giving a reason. Removal is a soft delete and the file is
  kept (the round §ل.6: no permanent deletion). ⚙️ Changing the *file* means
  adding a new paper.
- A paper that came from the Documents module, and the personal photo, cannot be
  edited, replaced or removed here.

---

## 5. Sending and reviewing

```
employee sends ──► waiting ──► accepted ──► on the record
                      │  └────► rejected, with a reason
                      └───────► withdrawn by the employee
```

**The employee** picks a type, takes a photo or chooses a file, and fills in the
details. While it waits they can withdraw it. For a one-copy type, sending
another withdraws the one waiting. ⚙️ At most 20 may wait per person.

**HR** opens the paper beside the employee's details and either:

- **accepts** it, correcting the type, title, issuer or dates first if needed.
  What the employee originally entered stays on the upload; or
- **rejects** it with a required reason, which the employee reads in the app.

Rules:

1. Anyone holding the permission (§8) whose scope covers the employee may
   decide. The first decision stands; a second person gets a 409 saying it has
   already been decided.
2. ⚙️ **Nobody decides their own paper, or adds, edits or removes papers on their
   own record.** HR staff send theirs from the app like everyone else. So the
   permission needs at least two holders.
3. A reviewer who may not read a type (identity, pay) does not see its uploads,
   and cannot add a paper of that type.
   Correcting a paper to a type they may not read is refused.
4. Accepting moves no file: the record's row points at the uploaded file.
5. ⚙️ A withdrawn upload's file is deleted at once; a rejected one's after 30
   days. The row, with its reason, stays.
6. An upload from someone who has since left can still be decided.

---

## 6. Required papers

HR keeps the list of required papers in the dashboard. Each line is a type, and
applies to **everyone** or to **chosen job titles** (a licence for drivers). The
list starts empty, so **nothing is missing for anyone until HR fills it** (this
is H5's open part, and it does not hold up building).

For each employee who has not left, each required type is one of:

| State | When |
|---|---|
| موجودة | a current paper of the type, not expired |
| منتهية | the only current ones have expired |
| قيد المراجعة | none valid, and one is waiting |
| ناقصة | none of these |

A document the employee *refused* to sign is filed on the record but does not
count as having the paper. Front and back of the identity card are two lines.

⚙️ The states are worked out when read, never stored, so changing the list
changes everyone's at once.

---

## 7. Reminders

A paper is valid **through** its expiry date and is «منتهية» from the next day.
Every morning at 08:00 company time, `hr:papers-daily`:

| To | When | Says |
|---|---|---|
| The employee | once, 30 days or less before expiry | which paper, and the date |
| The employee | once, on the expiry date or after | the same |
| HR | the mornings on which any of those was sent | how many papers are expiring and expired |
| HR | the mornings on which papers are waiting | how many |

And at once, to the employee: accepted, or rejected.

- HR here is everyone holding the permission, counting only what they may read.
- A paper added with ten days left is reminded the next morning. Changing an
  expiry date starts its reminders again.
- No reminder for a previous copy, a removed paper or someone who has left.
- ⚙️ A message names the type of paper, never a number, a reason or a file.
- The same command deletes the files of §5 rule 5.

---

## 8. Permissions

**One new permission: `hr.papers.manage` — «إدارة أوراق الموظفين».** It adds,
edits, removes, reviews, and reads the missing-and-expiring list. It is
row-scoped like the employee family. ⚙️ Changing the *required list* also needs
the grant to be company-wide, since that list applies to everyone. It is given
to no role automatically; the owner grants it.

⚠️ It does not stand alone. Its holders also need `hr.employees.view` to open the
record, and **at least one of them needs `viewIdentity` and `viewSalary`**:
otherwise identity cards, passports and Sham Cash photos wait with nobody able to
see them. The page tells a holder without them that some types are not shown.

Reading the record keeps its rule (`hr.employees.view` and scope), with the
closed gap: **the identity card and passport also need `viewIdentity`**, for the
list and for the file. `EmployeeDocument::scopeReadableWithout()` is where that
rule lives, and every new read uses it.

The employee reads **all of their own file**: every current paper, those HR
added included (the round §ل.7). ⚙️ The upload form tells HR so: «ستظهر هذه الورقة
للموظف في التطبيق». Previous copies are HR's only.

Every add, edit, removal, decision and change to the required list is in the
audit log.

---

## 9. Data

**`employee_documents`** gains `issuer` (nullable), `replaced_by_id` (nullable,
the newer row), `removal_reason` (nullable), `expiry_soon_notified_at` and
`expiry_notified_at` (nullable). Existing rows are unchanged and all current.

**`employee_paper_uploads`** (new): `employee_id`, `type`, `title`, `issuer`,
`issued_at`, `expires_at`, `file_path` (null once deleted), `original_name`,
`mime_type`, `size_bytes`, `uploaded_by`, `status` (waiting 1, accepted 2,
rejected 3, withdrawn 4), `decided_by`, `decided_at`, `rejection_reason`,
`employee_document_id` (set on acceptance), timestamps. Indexed on
`(status, created_at)` and `(employee_id, status)`.

**`employee_paper_requirements`** (new): `type` (unique), `for_everyone`; and
**`employee_paper_requirement_job_title`** for the chosen titles. A line that is
not for everyone needs at least one title.

Files are on the private disk under `employee-documents/{employee}`, with names
the server chooses, streamed and never cached, as the photo is today. A failed
save leaves no file behind. Timestamps that are not nullable use `useCurrent()`:
MariaDB otherwise rewrites them.

---

## 10. Endpoints

| | Endpoint | Who |
|---|---|---|
| GET | `/api/me/papers` | self: current papers, uploads (waiting, and rejected in the last 30 days), and the required states |
| POST | `/api/me/papers/uploads` | self |
| POST | `/api/me/papers/uploads/{upload}/withdraw` | self, while waiting |
| GET | `/api/me/papers/uploads/{upload}/file` | self |
| GET | `/api/me/papers/{document}/file` | self, current papers only |
| GET | `/api/hr/employees/{employee}/filed-documents` | as today; gains `?previous=1`, and the new fields |
| POST | `/api/hr/employees/{employee}/filed-documents` | manage |
| PATCH, DELETE | `/api/hr/employees/{employee}/filed-documents/{document}` | manage |
| GET | `/api/hr/employees/{employee}/required-papers` | manage |
| GET | `/api/hr/paper-uploads` and `/{upload}/file` | manage; filters: unit, type, employee |
| POST | `/api/hr/paper-uploads/{upload}/accept`, `/reject` | manage |
| GET | `/api/hr/paper-status` | manage; one row an employee; filters: unit, type, missing / expired / expiring |
| GET, PUT | `/api/hr/paper-requirements` | manage; PUT company-wide |

Another person's paper or upload answers 404 under `/api/me`. An employee
outside the caller's scope answers 403, as on the record today.

---

## 11. Screens

### 11.1 Dashboard

**The record's tab «وثائق الموظف»** gains, for a holder of the permission, the
required papers at the top, «إضافة ورقة», and edit, replace and remove on each
row. «النسخ السابقة» shows replaced papers.

```
المطلوب:  ✓ الهوية   ✗ جواز السفر (ناقصة)   ⚠ شام كاش (قيد المراجعة)     [إضافة ورقة]

النوع          العنوان             الجهة          تنتهي         
جواز السفر      جواز السفر          —              2027-01-20 ⚠   [عرض] [تعديل] [استبدال] [حذف]
شهادة خبرة     مهندس موقع          شركة …         —              [عرض] [تعديل] [استبدال] [حذف]
```

**A new page «أوراق الموظفين»** under الموارد البشرية, with three tabs:

1. **تنتظر المراجعة**, oldest first, the count on the tab. Opening one shows the
   file beside its details, with «قبول» and «رفض», then moves to the next.
2. **ناقصة ومنتهية**: one row an employee, with the missing, expired and expiring
   papers; a click opens their record on the papers tab.
3. **الأوراق المطلوبة**: the list of §6. Read-only without a company-wide grant.

### 11.2 The employee app

In «الملف الوظيفي», one row **«أوراقي»** replaces «الشهادات» and «الخبرات
السابقة»; «العقد» stays «ستتوفر قريباً» until piece 2. The row says when something
needs attention, such as «ورقتان ناقصتان».

```
أوراقي                                   [ + إرسال ورقة ]

المطلوب منك
  جواز السفر            ناقصة                    إرسال ›
قيد المراجعة
  شهادة خبرة            أُرسلت اليوم              سحب
مرفوضة
  الشهادة العلمية       «الصورة غير واضحة»        إرسال من جديد ›
في ملفك
  الهوية — الوجه        تنتهي 2031-04-02          عرض ›
```

Sending needs a connection. Each notification opens «أوراقي».

⚙️ Settled when the app's plan was approved (2026-12-29):

- A photo the phone took while Android closed the app comes back **into the
  form**, with what was typed, and the employee sends it. The profile photo
  uploads by itself; an identity paper does not.
- A paper opens inside the app and is not shared from it, and the copies the
  phone makes on the way are deleted when the form closes.
- The row's line counts the required papers that are missing or expired, not
  the rejected ones, which stay listed for 30 days.
- A required paper the employee cannot send says who adds it: HR, or the
  photo on «حسابي» for the personal photo.

---

## 12. Building order and tests

1. **Backend:** the types and the closed gap; the record's writes; uploads and
   review; required papers; the daily command; API documentation and Postman.
2. **Dashboard:** the record's tab, then the page.
3. **App:** «أوراقي», its sending flow, its notifications.

Each has its own plan. The migrations also run on MySQL 8 and MariaDB before
anything is merged.

What the tests must prove, beyond the ordinary paths:

- An upload that is waiting, rejected or withdrawn never appears on the record,
  and does not count as the employee having the paper.
- Identity and pay papers are absent from the list, and their files refused, for
  a caller without the permission, on the record, in the review list, in the
  status page and in HR's counts.
- A caller scoped to one division cannot list, open, decide or add for another.
- Two decisions at once: one stands, and there is one row on the record.
- Nobody decides, adds, edits or removes for themself.
- A reminder goes once, including after a morning the command did not run.
- Replacing a one-copy paper leaves exactly one current, also when two are
  accepted at the same time.
- A failed save leaves no file, and deleting a rejected file never deletes one
  the record points at.

---

## 13. Calls worth checking

1. **The employee sees everything on their file,** including a scanned warning or
   decision HR adds (§8). HR is told on the form.
2. **Nobody handles their own papers,** so at least two people need the
   permission (§5 rule 2), and between them the identity and salary ones (§8).
3. **A rejected paper's file is deleted after 30 days** (§5 rule 5).
4. **HR may correct an employee's details while accepting,** instead of sending
   the paper back (§5).
5. **One file a paper,** up to 10 MB (§4).
6. **HR's daily message counts what is waiting,** instead of one message an
   upload (§7).

**Still needed from HR (H5):** which papers are required of everyone, and which
of certain job titles only.

---

## 14. What building the backend settled

- **The own-paper rule is in the services,** not in a policy: the administrator
  passes every policy. It holds for them too.
- **Who reads a type is written once** (`PaperReach`), for one paper and for a
  list alike.
- **Replacing.** Removing a paper hands what it had replaced to what replaced it,
  so the newest one left is current and a chain never breaks.
- **A type is corrected** only on a paper outside any chain, and not into a
  one-copy type that already has a current paper: **422**.
- **Previous copies and their files** need `hr.papers.manage` over the employee.
- **A correction changes only what is sent;** `null` clears a detail.
- **An issue date is not in the future; an expiry date may be past,** since HR
  files old papers.
- **An expired required paper with a renewal waiting shows as «قيد المراجعة»:**
  what is left to do is HR's.
- **A paper the employee refused to sign does not count** as the paper required.
- **`paper-status` is worked out in memory, then paged:** no state is stored. It
  lists only employees with something to do.
- **HR's morning count is of everything that stands,** as `paper-status` shows
  it, and goes on a morning when a paper that reader reads was reminded. The
  administrator's bypass is not a grant: they get none.
- **The expiry message is titled «انتهاء صلاحية ورقة»:** it goes on the last
  valid day, when «انتهت» is not yet true.
- **The reminder dates are written past the audit trail, before the message:** a
  failure can lose a reminder but never repeats one every morning.
- **The server serves the types** and what each asks, so a type HR adds (H5)
  reaches the clients without a release.
- **In the audit trail,** the values of a paper, and of what an employee sent,
  need both `viewSalary` and `viewIdentity`: they name its type, dates and file.
- **An upload's file is served to HR only while it waits.** HR may correct its
  type, so once accepted it is read from the record, under the type it has there.
- **A type corrected drops a title that was only the old type's name.**

## 15. What building the dashboard settled

- **The server says what each type asks of HR** (`hr_adds`, `needs` in §8.8's
  `types`), so the dashboard keeps no list of its own.
- **The session says whose account it is** (`employee_id` in the login answer and
  `/auth/me`): without it the dashboard could not tell its reader's own record.
- **Whether HR manages a record is the server's answer** to its required papers:
  a grant goes by unit, and the client does not see its reach.
- **Accepting says what it replaces:** a one-copy type's current paper becomes a
  previous copy; for the others HR may choose the one it renews.
- **After a decision the next waiting paper opens by itself.** One decided by
  someone else meanwhile is told, and the review goes on.
- **A previous copy is viewed and removed,** not corrected or replaced.
- **The required list is saved whole.** Every type is offered there, whatever
  its editor reads: it names no one's paper. A line whose titles were all deleted
  asks for one, or for everyone.
- **The page names the types hidden from its reader** on the first two tabs.
