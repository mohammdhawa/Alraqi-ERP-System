# Custody (العهد) — design

> **Status: approved by the owner (2027-01-02); the backend is built** (API §25; §16 below says what
> its plan settled). The dashboard's screens and the app's are not.
> Piece 8 of the HR module's ten, and the sixth to be built by the approved order (H4).
> Source of the decisions: [`DECISION_ROUND_HR.md`](../../DECISION_ROUND_HR.md) (H3, H16,
> H28, H29, H30), and the owner's two choices of 2027-01-02: employees sign for what they
> already have (§10), and one card for each item (§3).
> Points marked ⚙️ are the designer's calls, not the owner's answers; §15 lists the ones
> worth checking.

---

## 1. Intent

**What it is for.** To know who has what, with their own signature to say so, and to get it
back when they leave. This is the designer's reading; the round does not state it.

**Who it is for.** Finance, which records it; every employee, who signs; المدير العام, who
decides any deduction; HR, which reads it.

### 1.1 Goals

1. For any item, one answer to: who has it, since when, and did they sign.
2. For any employee, one list of what is in their hands, on their record and in their app.
3. What someone who is leaving still holds is known before their last day (H16).
4. What was lost or damaged is on record with its value, and no money is taken without
   المدير العام (H30).
5. Who had an item before, and in what condition it went out and came back.

### 1.2 Non-goals

- An assets module (H28): buying, depreciation, maintenance, warranties, stock counts,
  locations. An item nobody was ever given needs no card.
- **عهدة نقدية**, money handed to someone to spend. H28 is about items.
- Taking the deduction from a salary: payroll does that (piece 10). Until then Finance
  takes it by hand and records that it did (§7).
- An employee asking for an item: a type of request HR can add today without a developer.
- ⚙️ Importing a list from Excel. None was found. If Finance has one, it is added on its
  own (§10).
- ⚙️ Photos of items, barcodes, and a printed receipt (§15).

### 1.3 Anti-goals

- **An item that shows as being with two people, or with someone who returned it.**
- **Someone made to pay for what they never signed for.**
- **A signed receipt whose words changed after it was signed.**
- **Someone recording their own custody as returned.**

---

## 2. What exists today

- Nothing about custody: no table, no screen, no list in HR's workbook.
- Each employee has one saved signature, drawn once, encrypted. It is printed
  on what they sign, and the drawing itself is shown to nobody else. The app already has the pad, and confirms with a fingerprint or the password.
- The approvals engine sends a request to المدير العام alone, as the end of service does,
  and the app shows a request of a kind it does not know with its title, its summary,
  موافقة and رفض.
- The handover list at the end of service counts tasks, approvals, documents and
  evaluations. It warns and never stops. Its design left the line for عهد to this piece.
- The account is disabled after the last day, so **nobody can sign once they have left.**
- Someone موقوف cannot sign in until they are back on duty.
- All money in the system is in dollars.
- The structure has قسم الأصول الثابتة under الإدارة المالية. No role is given by unit: a
  permission is granted to people.

---

## 3. Approaches

| | | |
|---|---|---|
| **1 — chosen** | **One card for each item, with its handovers** | an item is with one person at most, and its history is in one place. A little more to build |
| 2 | One record for each handover | least to build, but the same laptop is typed again for each person, and can show as being with two |
| 3 | A signed document from a template for each handover | signing and printing exist, but it gives papers, not an answer to "who has what" |

---

## 4. The item

| Field | |
|---|---|
| Type «النوع» | required: حاسوب، هاتف، خط، سيارة، مفاتيح، عدّة، أخرى |
| Name «الاسم» | required, such as «Dell Latitude 5420». ⚙️ For أخرى it says what it is |
| Number «الرقم» | ⚙️ optional: the serial number, the line's number or the plate, by type. Two items of one type cannot share one (**409**, naming the first) |
| Value «القيمة» | optional, in dollars |
| Note | optional; the employee does not see it |

**Its states:**

| State | Meaning |
|---|---|
| مع موظف | in someone's hands, signed for or not |
| متاح | with Finance, ready to be handed over |
| مفقود | recorded as lost (§7). ⚙️ «وُجد» makes it متاح again |
| خارج الاستعمال | ⚙️ Finance retired it, with a reason; it is not offered. It can be brought back |

- The state follows from the handovers and is never typed in. Only خارج الاستعمال is chosen,
  and only for an item nobody holds.
- ⚙️ A card is deleted only if it was never handed to anyone. Otherwise it is retired.
- Editing a card never changes what someone has already signed (§5.2).

---

## 5. Handing over

### 5.1 What Finance records

- The employee, the day (today or earlier), and one or more items. An item is an available
  one, or ⚙️ a new one whose card is filled in the same form.
- For each item: its condition «جديد، جيد، فيه عيوب» (عيوب are described), and
  optionally what comes with it, such as «الشاحن وحقيبة».
- The employee must be نشط. Nothing is handed to someone موقوف (the owner's rule of
  2026-10-20: nothing new is recorded on them, and they cannot sign in) or to someone who
  has left. ⚙️ The day is not before they were hired.
- **An item already with someone is refused** (**409**, naming them): it is returned first.
  ⚙️ The day is not before the item's last return either.

### 5.2 The employee's answer

They are told once for all the items handed over together. In the app, for each item:

| Answer | What follows |
|---|---|
| **«استلمتها»** | signed with their saved signature, after a fingerprint or the password. ⚙️ Several items may be ticked and confirmed once |
| **«لم أستلمها» or the details are wrong** | with a reason. Finance is told, and corrects it or cancels it |

- Above the button: «استلمت ما يلي، وهو في عهدتي حتى أعيده.» ⚙️ The words are the owner's
  to change before it is built.
- **What they signed is kept as it read then:** the type, name, number, condition and what
  came with it, with the version of the signature. A later change to the card is not in it.
- ⚙️ If Finance changed something while the screen was open, signing is refused and the new
  details are shown. Nobody signs what they did not see.
- Someone who has no signature yet draws it there, as with documents.

### 5.3 The states of a handover

| State | Meaning |
|---|---|
| بانتظار التوقيع | recorded; the item counts as with them, marked «لم يوقّع» |
| معترض عليها | they said no; the item still counts as with them until Finance settles it |
| موقّعة | signed |
| أُعيدت | returned (§6) |
| فُقدت | lost (§7) |
| ملغاة | ⚙️ entered by mistake: cancelled before signing, with a reason. The item is free again |

- Before signing, Finance may correct everything in it. After an objection, correcting it
  asks for their signature again. **After signing nothing in it changes:** it ends only by a
  return or a loss.
- ⚙️ The employee is reminded 3 and 7 days after it was recorded, or last corrected. After
  that it stays on Finance's page under «لم يوقّع». Nobody is reminded while موقوف.

---

## 6. Returning

Finance records the day, the condition «جيد، فيه عيوب، تالف» (the last two are described)
and a note. The item becomes متاح, ⚙️ or خارج الاستعمال if Finance ticks it.

- The employee is told what was returned and in what condition. That is their proof, and it
  stays in their app. ⚙️ They do not sign for a return.
- An unsigned handover can be returned too: the item did come back.
- It works the same after someone has left, ⚙️ and while someone is موقوف: taking a laptop back
  is often the first thing a suspension needs.
- The day is not before the handover, nor after today. The same holds in §7.
- ⚙️ A return recorded by mistake is put right by handing the item over again, which asks
  for a signature again. Its condition and note may be corrected until then; the employee
  is told.
- ⚙️ Passing an item from one person to another is a return, then a handover.

---

## 7. Lost or damaged

**What Finance records** on the handover: lost or damaged, the day, what happened, and the
value «القيمة», required and filled from the card when it has one. For damage, it is the
value of the damage.

- A loss ends the handover. Damage does not: the item may stay with them or be returned.
  ⚙️ Damage noticed after the return is recorded on the handover that ended.
- The employee is told what was recorded, without any mention of a deduction.
- ⚙️ It may be corrected until a deduction is waiting or approved; the audit log keeps both.

**Then one of two,** chosen by Finance:

| | |
|---|---|
| **«بلا حسم»** | with a reason. ⚙️ المدير العام is told of it, and has nothing to approve |
| **«اقتراح حسم»** | an amount, up to the value. It goes to المدير العام in «الموافقات» |

- المدير العام approves **that amount**, or refuses with a reason. ⚙️ For another amount they
  refuse and say which, and Finance proposes again. So their screen in the app works as it is.
- ⚙️ **No deduction can be proposed for something the employee did not sign for.**
- «بلا حسم» may become a proposal later, and a refused one may be proposed again. One at a
  time.
- The step cannot be reassigned to anyone else. When المدير العام records it themself, it is
  approved as it is recorded. ⚙️ Nothing is proposed here against المدير العام.
- With the post empty, or its holder without an account, sending is refused with the reason.
  The loss stays recorded, and the amount is proposed later.
- The employee is told of a deduction once it is approved, not before.
- **«نُفّذ»:** Finance records the day it was taken. Until payroll exists (piece 10) this is
  done by hand, and the page keeps the ones not yet taken in view. Payroll will read them
  from here.
- ⚙️ Finance can cancel one that is waiting, or approved and not yet taken, with a reason,
  for example when the item is found; «وُجد» does not do it by itself. If it was approved,
  المدير العام and the employee are told. One already taken is not undone here.

---

## 8. Someone who is leaving

- **The handover list gains a line, «عُهد»:** how many, and their names, with «لم يوقّع» where
  it applies. They are counted in what is still open, and written on the record at closing.
  It warns and never stops (H16). As with the other lines, HR sees it without the custody
  permission.
- ⚙️ **Finance is told when the leaving is approved,** if the person holds anything: the name,
  the last day and how many items, **not the reason**. The direct manager is told the same
  way today. It is told again at closing if something is still out.
- After closing, what they still hold stays with them, under «مع من ترك العمل», until it is
  returned or recorded as lost.
- What is still unsigned at closing can no longer be signed. It is still returned as any
  other.
- ⚙️ An employee who holds something cannot be deleted.

---

## 9. Who sees and does what

| | Permission | Who |
|---|---|---|
| Record everything above | `custody.manage` «إدارة العهد» | Finance. ⚙️ For the whole company only, since an item moves between units |
| Read it | `custody.view` «عرض العهد» | HR, and anyone it is given to. ⚙️ It follows the units of the grant: what is with their people, now or before |
| Sign, object, read one's own | none | every employee, for themself |
| Decide a deduction | none | المدير العام, by the post |

- Neither is given to any role automatically.
- ⚙️ **Nobody records anything on their own custody,** the administrator included. So
  `custody.manage` needs at least two holders. Anyone may read their own.
- Whoever proposes a deduction must be linked to an employee, since an approval has a
  requester.
- ⚙️ Finance needs no permission over employees: to choose someone it finds them by name or
  number, and sees the unit and nothing else.
- A deduction not yet approved is hidden from the employee it is about, in the app, the
  dashboard and the audit log, whatever permissions they hold.
- ⚙️ `approvals.view` alone does not show these approvals.

---

## 10. What people already have

Finance enters each person's items in the handover form with the day they were given, and
the person signs in the app (the owner's choice). It is the same path as a new item, so
there is nothing to remove later.

- ⚙️ The day may be unknown: «قبل النظام» is a choice, and is what they sign.
- One person's items go in one form and reach them as one notification.
- If Finance turns out to have a list in Excel, an import is added that fills the same
  records, unsigned.

---

## 11. Who is told

| To | When |
|---|---|
| The employee | items handed over, or corrected; 3 and 7 days unsigned; returned; lost or damaged recorded; a deduction approved, or cancelled after that |
| Whoever recorded it | المدير العام approved or refused |
| Finance | an objection, with its reason; someone leaving who holds something (§8). ⚙️ Not each signature |
| المدير العام | a deduction waits, by the approvals' own notification; «بلا حسم»; an approved one cancelled |

- Finance here is everyone holding `custody.manage`, but never the person it is about.
- A reminder is marked before it is sent, so that it goes once.

---

## 12. Screens

**Dashboard, a page «العهد»** of its own in the menu, since Finance owns it:

```
العهد                                             [تصدير إلى Excel]  [+ تسليم عهدة]
[ مع الموظفين 212 ] [ لم يوقّع 9 ] [ مع من ترك العمل 3 ] [ متاح 31 ] [ مفقود 4 ] [ حسومات 2 ]

النوع     الاسم                  الرقم      مع              منذ          التوقيع
حاسوب     Dell Latitude 5420     7XK…       أحمد …          2027-01-12   وقّع 01-12
سيارة     Kia Rio                …          سعاد …          قبل النظام   معترض عليها
```

- «مع الموظفين» is everything in someone's hands; «لم يوقّع» and «مع من ترك العمل» are parts of it.
  «لم يوقّع» takes in what was objected to.
- Filters: type, unit with what is under it, name or number of the item or the person.
- «حسومات» holds those waiting for المدير العام and those approved and not yet taken.
- ⚙️ The Excel file is what the page shows, as on the other five lists, in the audit log too.
- **An item's page:** its card, who has it, and every handover with its conditions, signature
  date, losses and damage.
- **On the employee's record,** a section «العهد»: what they have now, and what they had.
- Whoever holds only `custody.view` sees the same without the buttons, ⚙️ and without the
  tab متاح unless they see the whole company.

**The app, «عُهدي»** under the employee's own file: what waits for their signature first,
then what they have, then what they returned. ⚙️ Nothing is built there for managers or
Finance.

---

## 13. Data and endpoints

A module of its own, `app/Modules/Custody`: Finance owns it, and no Finance module exists.

**`custody_items`:** `type`, `name`, `number`, `value`, `note`, `retired_at`,
`retire_reason`, `created_by`, timestamps.

**`custody_handovers`:** `item_id`, `employee_id`, `handed_on` (empty for «قبل النظام»),
`condition`, `defects`, `extras`, `status`, `signed_at`, `signature_id`, `confirmed_by`,
`signed_text` (JSON, as it read), `objection`, `returned_on`, `return_condition`,
`return_note`, `cancel_reason`, who did each, `reminded_3_at`, `reminded_7_at`, timestamps.

**`custody_incidents`:** `handover_id`, `kind`, `happened_on`, `details`, `value`, the no
deduction reason, `recorded_by`, timestamps.

**`custody_deductions`:** `incident_id`, `amount`, `status`, `approved_at`, `taken_on`,
`cancel_reason`, who did each, timestamps. A row for each proposal, so a refused one stays.

- At most one open handover for each item, and one undecided or approved deduction for each
  incident. Both are checked under a lock on the item, ⚙️ which is taken after the
  approval's when there is one, as leave does.
- Nullable timestamps only, but the framework's own. The migrations change no existing row.

| | Endpoint | Who |
|---|---|---|
| GET | `/api/custody` · `/api/custody/export` · `/api/custody/items/{item}` | view or manage |
| POST · PATCH · DELETE | `/api/custody/items` · `/items/{item}` | manage |
| POST | `/api/custody/items/{item}/retire` · `/restore` (also «وُجد») | manage |
| GET | `/api/custody/people?search=` | manage; name, number and unit |
| POST | `/api/custody/handovers` (one person, several items) | manage |
| PATCH | `/api/custody/handovers/{handover}` | manage; before signing |
| POST | `/api/custody/handovers/{handover}/cancel` · `/return` · `/incidents` | manage |
| PATCH | `/api/custody/handovers/{handover}/return` · `/api/custody/incidents/{incident}` | manage; corrections (§6, §7) |
| POST | `/api/custody/incidents/{incident}/deductions` | manage |
| POST | `/api/custody/deductions/{deduction}/taken` · `/cancel` | manage |
| GET | `/api/hr/employees/{employee}/custody` | view over the employee, or manage |
| GET | `/api/me/custody` | the caller's own |
| POST | `/api/me/custody/sign` (several) · `/api/me/custody/{handover}/object` | the caller's own; another's is a 404 |

- Approving, refusing and withdrawing a deduction use the approvals' own endpoints.
- The server serves the types, conditions and the sentence above the signature.
- Signing several is all or nothing.

---

## 14. Order and tests

Three plans: **1. Backend**, with the line at the end of service. **2. Dashboard.** **3. The
app**, on top of its three open pull requests (12, 13 and 14) unless they are merged by then.
The migrations also run on MySQL 8 and MariaDB before anything is merged.

What the tests must prove, beyond the ordinary paths:

- Two people handing over one item at the same moment: one succeeds.
- What was signed reads the same after the card is edited; a change while the screen was open
  refuses the signature; signing several with one of them changed signs none.
- No path signs for someone else, the administrator included.
- Nobody writes on their own custody, by any endpoint.
- No deduction without a signature, above the value, or without المدير العام; a second while
  one is open is refused; the step cannot be reassigned.
- The employee finds no trace of a deduction before it is approved, in their app, the
  dashboard, the approvals, the audit log or a file.
- Someone leaving: the line in the handover list, with and without items; Finance told
  without the reason, and not told when the person holds nothing; a return and a loss
  recorded after closing.
- A holder of `custody.view` over some units sees their people's items and no others, in the
  page, its counts, the file and the record.
- Reminders go once each, and not after signing, cancelling or returning.

---

## 15. Calls worth checking

1. **No printed receipt.** Finance sees that someone signed and when, not the drawing, which
   the system shows only to its owner. The signature's version is kept, so a PDF can be added
   later, even for what was signed before (§5.2).
2. **No deduction for what was not signed for** (§7). Someone who never signs is never
   charged through the system, so Finance should follow up «لم يوقّع».
3. **Finance may record a loss with no deduction by itself.** المدير العام is told, not asked
   (§7).
4. **المدير العام approves or refuses an amount Finance proposes,** and does not type one (§7).
5. **Finance learns that someone is leaving** once it is approved, if they hold something,
   without the reason (§8).
6. **An item can be taken back, or recorded as lost, while its holder is موقوف** (§6), an
   exception to the rule that nothing is recorded on them.
7. **Nobody signs for a return** (§6): the employee is told its condition and can object in
   person.
8. **The types are fixed at seven** (§4). A new one needs a developer; أخرى covers the rest.
9. **The dashboard has no signing:** employees sign in the app only.

**Still needed from Finance.** None of it holds up the building:

- who holds `custody.manage` (two people at least), and who holds `custody.view`;
- whether they keep a list of what is with people today, and in what form.

## 16. What the backend's plan settled

The owner approved these with the plan (2027-01-02). Where one differs from the sections above,
this one holds.

1. **K2:** correcting an item's type, name or number while it is not signed for corrects the
   handover too: an objection is cleared, the person is told and the reminders start again.
2. **K3:** the wrong person or the wrong item is cancelled and entered again. A correction changes
   the day, the condition, the defects and what comes with it.
3. **K4, K5:** signing sends back the `version` the person was shown; objecting asks for a reason
   and no fingerprint.
4. **K6:** a loss is recorded first, and a second request settles it: an amount, or «بلا حسم». One
   not settled stays under «حسومات» as «لم يُبَتّ فيه».
5. **K7:** المدير العام opens what they are deciding, `GET /api/custody/deductions/{deduction}`.
6. **K8:** a reader over some units sees an item without who had it in other units, and that there
   are others.
7. **K9:** a seventh tab, «خارج الاستعمال».
8. **K10:** Finance is told when an approved leaving is cancelled, if the person holds anything.
9. **K11:** the audit log leaves out, for the person concerned, what was recorded of their loss,
   any deduction not approved and the approval of every one. They never see why there was no
   deduction.
10. **K12:** one reminder a person a morning for all that is due.
11. **K13:** `to_settle` of the end of service counts custody.
12. **K14:** the card of what one holds, or lost, is not one's own to edit, restore or retire.

K1 is how an item's state is stored.

The review after it was built added three: المدير العام is told again when the value of something
settled «بلا حسم» is corrected; a deduction answers **404**, not 403, to anyone who may not read it, so
that nobody finds their own by trying numbers; and the audit log leaves out, for the person
concerned, the requests that were made about their loss and its deductions.
