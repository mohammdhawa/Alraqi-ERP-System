# Al‑Raqi ERP — API Documentation (Phase 1)

> Reference for frontend implementation. Covers every endpoint shipped in Phase 1:
> **Auth**, **Users**, **Roles & Permissions (RBAC)**, **Notifications**, **Departments**, and **HR / Employees**.
>
> ⚠️ **2026-09-28 — `hire_date` and the posting history agree (GAP-19).**
> Correcting an employee's `hire_date` now moves their opening تعيين posting
> with it; a correction the history cannot follow is a **422 on `hire_date`**,
> and a posting may not start before the hire (**422 on `from_date`** on the
> assignments endpoint). See §8 (employee write) and the assignments section.
>
> ⚠️ **2026-09-28 — you can only hand out what you hold (GAP-16).** Assigning or
> revoking a role, and creating, editing or deleting one, is now a **403** when
> it would make someone gain or lose a permission the caller does not hold
> themselves — over the grant's units for assign/unassign, company-wide for a
> role definition. The message names the missing permissions by their Arabic
> labels. **Only a super admin** grants or revokes `super_admin`. The interim
> **422** that refused a scoped grant of a role carrying `auth.roles.assign`
> (and adding `assign` to a role held narrowly) is **gone**: a scoped assigner
> is legitimate now. See §5.2–§5.6. Nothing to migrate.
>
> ⚠️ **BREAKING, 2026-09-26 — assigning roles needs `auth.roles.assign`.**
> `POST /api/auth/roles/assign` and `/unassign` no longer take
> `auth.roles.update`, which now means editing role *definitions* only. Every
> role that held `auth.roles.update` was given `auth.roles.assign` by migration,
> so nobody lost the ability to assign — but **a client that shows the assign UI on
> `auth.roles.update` must switch to `auth.roles.assign`**. And a grant scoped to
> a unit or «الوحدات التي أديرها» now confers **only** the permissions whose
> scope the server enforces (see §5.4, "What a scoped grant confers"); `/auth/me`
> lists exactly those, so a UI built from it stays truthful.
> **Deploy:** run `php artisan migrate` before the new code takes traffic — the
> migration creates `auth.roles.assign` and hands it out; code live first would
> 403 every role administrator short of a super admin until it runs. It
> **refuses** if a role carrying `auth.roles.update` is granted over a unit
> (that would become a scoped `assign`, which GAP-16 forbids), and it **reports**
> every existing scoped grant that stops conferring a company-only permission.
>
> ⚠️ **BREAKING, 2026-09-24 — `direct_manager_id` and `direct_manager` are
> gone.** Employee payloads carry a single **`manager`**, resolved from the org
> tree; bind "المدير المباشر" to it. `direct_manager_id` is no longer accepted on
> create or update, so **remove any manager picker from the employee form** — a
> manager follows from `department_id` now. See §8.
>
> ⚠️ **ALSO 2026-09-23 — `viewSalary` / `viewIdentity` now gate WRITES.**
> Sending a pay field or `national_id` without the matching permission is a
> **422** naming the field, and `null` is refused like a value. Employee rows in
> the audit trail need `hr.employees.viewSalary` for their `old_values` /
> `new_values`. See §2 (field-level permissions) and §9.
>
> ⚠️ **BREAKING, 2026-09-23 — login takes `login`, not `email`.** Every client
> must change its login call. The identifier is now the employee number, an
> account may have no email at all, and a new **`POST /api/auth/password`**
> exists. While `must_change_password` is `true` the API answers **403** on
> everything except that route, `/auth/logout` and `/auth/me`. Read §3.1 and
> §3.5 before touching the auth code.
>
> ⚠️ **BEHAVIOUR CHANGE, 2026-10-10 — `/auth/logout` ends only the caller's
> session.** It used to sign the user out on every device. That is
> **`POST /auth/logout-all`** now, and each signed-in device is a session the
> user can list and end (§3.6). Login accepts optional `device_name` and
> `platform` to label it.
>
> ⚙️ **Changed 2026-09-23 — `legacy_number` is gone.** The employee payload no
> longer carries it, `search` no longer matches it, and it is rejected on create
> and update. The company keeps **one** staff number — `employee_number` — and a
> hand-typed `M024333` is stored exactly as given, so searching by a number off a
> paper file still works. **If a list column or a profile header shows a separate
> old-number field, remove it**; `FRONTEND_BATCH2_WORK_ORDER.md` asked for one
> and that instruction is withdrawn.

---

## 1. Conventions

### Base URL

```
{APP_URL}/api
```

All routes below are relative to `/api`. Each module is mounted under its own prefix:

| Module        | Prefix               |
| ------------- | -------------------- |
| Auth / RBAC   | `/api/auth`          |
| Notifications | `/api/auth/notifications` |
| Departments   | `/api/departments`   |
| HR            | `/api/hr`            |

### Content type

- Send `Content-Type: application/json` and `Accept: application/json` on every request.
- Always send `Accept: application/json` — it is what the API is written for. ⚙️ Since 2026-09-28 (GAP-17) it is no longer what stands between you and a broken error: every `/api/*` error comes back as the JSON envelope whatever the header says, and an unauthenticated request is a **401**, never a redirect. Before that date, a request to a protected route **without** it got a **500** (Laravel tried to redirect to a login page that does not exist) — curl, a browser tab, a webhook or a health check all saw it.

### Authentication

Authentication uses **Laravel Sanctum bearer tokens** with a custom refresh‑token rotation layer.

- Send the access token on every protected request:

  ```
  Authorization: Bearer {access_token}
  ```

- **Access token** lifetime: **15 minutes** by default (`expires_in: 900` seconds).
  Read `expires_in` from the login/refresh response rather than hardcoding 900 —
  it is derived from server config (`SANCTUM_TOKEN_EXPIRATION`) and is `null` if
  access tokens are configured never to expire.
- **Refresh token** lifetime: **30 days**, single‑use (rotated on every refresh).
- On `401 Unauthorized`, call `POST /api/auth/refresh` with the refresh token to obtain a new pair, then retry the original request.
- Tokens are per‑session: each sign‑in starts a **session** (§3.6) with its own access and refresh token, so a user holds one active access token per signed‑in device. Logging in leaves the user's other sessions untouched; refreshing **deletes only that session's previous access token**.

**Recommended client storage**

| Token         | SPA (browser)                        | Mobile             |
| ------------- | ------------------------------------ | ------------------ |
| access_token  | in‑memory                            | secure storage     |
| refresh_token | JS‑readable store (see note)         | secure storage     |

> ⚠️ **Not an httpOnly cookie (Phase 1).** `POST /api/auth/refresh` reads the refresh token from the **JSON request body** — there is no cookie-reading path on the server. An httpOnly cookie can't be read by JS to put it in the body, so it won't work. Store the refresh token where your SPA code can read it (e.g. memory + a `localStorage`/`sessionStorage` fallback to survive reloads), accepting the usual XSS trade‑off. Keeping it out of the body would require a backend change.

### Standard response envelope

Almost every endpoint returns the **same envelope**, so you can write a single parser.

> ✅ **There are now NO exceptions. Every response carries `success`** — success and error, application-generated and framework-generated, in every environment.
>
> **This changed on 2026-09-08, and it changed in your favour.** The previous
> version of this section listed `401` and `429` as the only two bare responses.
> That was wrong, and wrong in the direction that costs you: `422` validation —
> the most common error any client handles — also arrived with **no `success`
> key**, as did `404`, `405` and `5xx`. The `404` from a bad id additionally
> leaked the internal model class name into `message`. All of it now goes
> through one mapper.
>
> **What this means for your code**
>
> - You can now read `success` on **every** response, including `401` and `429`.
> - **Keep triggering your refresh interceptor on the HTTP `401` status**, not on
>   `success === false`. That advice has not changed and is still correct — a
>   `403` also carries `success: false` and must never trigger a refresh.
> - `401` and `429` messages are now Arabic and display-ready like everything
>   else. If you were special-casing the English `"Unauthenticated."` or
>   `"Too Many Requests"` strings, delete that branch.
> - `429` still carries `Retry-After` (seconds) and `X-RateLimit-*` headers, and
>   `405` still carries `Allow`. Those are unchanged.
> - `message` on a `404` is now a generic Arabic string. Do not parse it — a
>   missing row and an unknown route deliberately return the same text, so that a
>   `404` never reveals which rows exist.
>
> 🆕 **`X-Request-Id` on every response.** Each response carries a correlation id,
> and it is recorded on the matching audit rows. If you send your own
> `X-Request-Id` (up to 64 chars of `A-Za-z0-9._-`) it is honoured and echoed
> back; anything else is replaced. Send one per user action and log it, and a bug
> report becomes traceable to the exact server-side rows that handled it.

**Success**

```json
{
  "success": true,
  "message": "تمت العملية بنجاح.",
  "data": { }
}
```

- `data` is omitted entirely when there is nothing to return (e.g. logout, delete).
- `data` may be an object or an array depending on the endpoint.
- `message` is a human‑readable Arabic string suitable for display (toast/snackbar).

**Error**

```json
{
  "success": false,
  "message": "فشل التحقق من البيانات المُدخلة.",
  "errors": {
    "email": ["يوجد مستخدم مسجّل بهذا البريد الإلكتروني بالفعل."]
  }
}
```

- `errors` is present only on validation failures (HTTP 422) and mirrors Laravel's field‑keyed error bag.
- For non‑validation errors (401/403/404/422 business rules), only `message` is returned.

### HTTP status codes

| Code | Meaning                          | When                                                            |
| ---- | -------------------------------- | --------------------------------------------------------------- |
| 200  | OK                               | Successful read/update/delete/action                            |
| 201  | Created                          | Successful `POST` that creates a resource                       |
| 401  | Unauthorized                     | Missing/expired/invalid access token; bad login credentials; refresh-token failures |
| 403  | Forbidden                        | Authenticated but missing the required permission; **disabled account on login** |
| 404  | Not Found                        | Resource id does not exist (or is not owned, for notifications) |
| 422  | Unprocessable Entity             | Validation failed, or a business rule blocked the action        |
| 429  | Too Many Requests                | Rate limit hit (login/refresh)                                  |
| 500  | Server Error                     | Unhandled error                                                 |

### Validation messages language

Most validation/business messages are returned in **Arabic**. Display `message` directly; use `errors` for per‑field highlighting.

### Timestamps ⚠️ (applies to every endpoint, not just one)

**Every timestamp this API returns is ISO‑8601 carrying the `+03:00` offset.**

```json
"created_at": "2026-06-21T10:00:00+03:00"
```

The app timezone is **Asia/Damascus**, and every resource serialises datetimes
with Carbon's `toIso8601String()`, which preserves the instance's zone. So
`created_at`, `updated_at`, `last_login_at`, `email_verified_at` and every other
`_at` field carry `+03:00` — on Auth, Users, Roles, Notifications, Departments,
HR and the audit log alike. There is no endpoint that returns UTC.

**Parse the offset the server sent. Do not re‑zone it, and do not strip it.** A
client that treats these as UTC renders the entire system three hours early —
and it is a *plausible* three hours, which is what makes it dangerous: the dates
stay right, nothing looks broken, and an evening event reads as afternoon.

**The one exception, and it is not a serialised field.** Inside the audit log's
`old_values` / `new_values` (§9.2), a timestamp appears as the raw stored
column — `"updated_at": "2026-09-20 11:24:23"` — in DB format, Damascus local,
with **no offset and no `T`**. Those blobs are a verbatim copy of the audited
row, not a rendered resource, and putting an offset on them at read time would
mean rewriting history on an append-only table. **Read a bare timestamp as
Damascus local**; that is what the server means by one, and it is the only place
you will meet it.

> ⚠️ **Corrected 2026‑09‑20.** Every JSON example in this document below §1 used
> to show `+00:00`. That was wrong for all of them — seventeen examples across
> six sections — and nothing in the API ever behaved that way. The rule was
> stated only in §9.6, where it read as a quirk of the audit log rather than as
> what it is: a property of every response. `TimestampContractTest` now sweeps
> every `_at` key of every shipped endpoint, at any depth, so an example and the
> wire cannot drift apart again without failing the build.

### Embedded objects (an FK and the thing it points at)

Where a resource carries a foreign key you would otherwise resolve yourself, it
ships the id **and** the referenced record beside it, under the same name
without the `_id`:

```json
"manager_id": 12,
"manager": { "id": 12, "full_name": "سامر خليل", "employee_number": "E-0012" }
```

- **The `*_id` is unchanged and is the write contract.** It is what you `POST` /
  `PUT` back, and what permission fallbacks and client-side rules read. The
  embedded object is read‑only decoration beside it — never send it back.
- **The object is `null`, never missing, when there is nobody to name** — the FK
  is null, or it points at a soft‑deleted row you could not fetch either way.
- ⚠️ **A missing key means something else entirely: "you may not see this
  field."** That is how field‑level gating is expressed (`national_id`, the pay
  block — see [§8.1](#81-employee-object)). Never treat an absent key and a
  `null` as the same thing.
- **A person is always `{ id, full_name, employee_number }`**, wherever they are
  embedded. `employee_number` is in there because الاسم الثلاثي is *not* unique
  at this headcount — two people genuinely share one, and the staff number is
  what tells them apart on screen.
- **Embedded people are not permission‑gated.** Whoever may read the owning
  record may see who the referenced person is; neither `full_name` nor
  `employee_number` sits behind `viewIdentity` / `viewSalary`.

Every embed below is resolved server‑side with a single query per page — reading
a list never costs you a request per row.

| Resource | FK | Embedded object |
| --- | --- | --- |
| Department | `manager_id` | `manager` — the employee who runs the unit |
| User | `employee_id` | `employee` — the person the account belongs to |
| Employee | `department_id` · `job_title_id` | `department` (`{id, name, level}`) · `job_title` (`{id, name}`) · `manager` — **resolved from the org tree, not an FK on this row** |
| Employee warning | `issued_by` | `issuer` — who issued it |
| Posting (assignment) | `department_id` · `job_title_id` | `department` · `job_title` |

### Pagination ⚠️ (important for list endpoints)

**Every list endpoint in this API is paginated, and they all page identically** —
`departments.index`, `hr/employees.index`, `notifications.index`,
`auth/users.index` and `auth/roles.index`. Write one pager; it works on all five.

- Request a page with the query string: `?page=2`.
- Request a page size with `?per_page=50`. **Default 15, clamped to 1–100.**
  Out-of-range values are clamped rather than rejected, so `?per_page=1000000`
  returns 100 and `?per_page=0` returns 1 — neither is an error. A non-numeric
  value falls back to 15. `meta.per_page` always reports the size actually
  applied, so read it back rather than assuming your request was honoured.
- An out-of-range `?page=99` is a **`200`** with `"data": []` and correct `meta`,
  never a `404`.
- `data` is a **flat array of items**, and pagination metadata is returned alongside it under a sibling **`meta`** key:

```json
{
  "success": true,
  "message": "تم جلب الوحدات التنظيمية.",
  "data": [ { "...item..." } ],
  "meta": {
    "current_page": 1,
    "last_page": 4,
    "per_page": 15,
    "total": 52,
    "from": 1,
    "to": 15
  }
}
```

| `meta` field   | Meaning                                          |
| -------------- | ------------------------------------------------ |
| `current_page` | the page returned                                |
| `last_page`    | total number of pages (build pager from this)    |
| `per_page`     | items per page actually applied (after clamping) |
| `total`        | total item count across all pages                |
| `from` / `to`  | 1‑based index range of items on this page (`null` when the page is empty) |

These six keys are the **whole** contract — there is no `links` or `path`, and
`meta` is a sibling of `data`, never nested inside it. `data` is **always an
array**, never an object keyed by id and never `null`; an empty page is `[]` with
`from`/`to` set to `null`. `last_page` is `1` when there are no results, never `0`.

> ⚠️ **Changed 2026-09-08 — action needed if you consume roles or users.**
> `/api/auth/roles` and `/api/auth/users` previously returned the **full
> collection** with no `meta`. They are now paginated like everything else, so
> they return **15 items by default instead of all of them**. If you were relying
> on receiving every row in one response — populating a role dropdown, for
> instance — page through with `?per_page=100` or read `meta.last_page`. This is
> the one breaking change in this revision, and `users` is about to grow past 242
> rows in Batch 4, so the old behaviour was not survivable.
>
> Also changed: `POST /api/auth/roles/assign` and `/unassign` now return the
> updated user (with their resulting `roles`) in `data`, where they previously
> returned a message only. Purely additive — existing `message`-only clients are
> unaffected — but it saves you a follow-up request to refresh what you changed.

---

## 2. RBAC model (permissions)

Protected write/read routes are guarded by **permission middleware**. A user gets permissions through the **roles** assigned to them.

**The built‑in `super_admin` role** (seeded, `is_system: true`, label `مدير النظام`) holds **no explicit permissions** — its holders **bypass every permission check** at the gate level. New permissions added in later phases are instantly available to super admins with no re‑seed. In the login/`me` payload a super admin's `permissions` array is expanded to the **entire catalogue**, so a permission‑gated UI works unchanged for them. System roles cannot be renamed or deleted (see [5.6](#56-delete-role)).

Roles and permissions both carry an Arabic **`label`** for display; `name` is the stable machine identifier.

Permission string format: `{module}.{resource}.{action}`.

**Permission catalogue — 30 rows** (27 route-level + 3 field-level)

| Module            | Permissions                                                                                  |
| ----------------- | -------------------------------------------------------------------------------------------- |
| Departments       | `departments.view`, `departments.create`, `departments.update`, `departments.delete`         |
| HR – Employees    | `hr.employees.view`, `hr.employees.create`, `hr.employees.update`, `hr.employees.delete`     |
| HR – fields       | `hr.employees.viewSalary`, `hr.employees.viewIdentity` — **field-level**, see below           |
| HR – Job titles   | `hr.job_titles.view`, `hr.job_titles.create`, `hr.job_titles.update`, `hr.job_titles.delete` |
| HR – Assignments  | `hr.assignments.view`, `hr.assignments.create` — **no update or delete**, see [§8.3](#83-posting-history--سجل-التعيين) |
| HR – Warnings     | `hr.warnings.view`, `hr.warnings.create`, `hr.warnings.update`, `hr.warnings.delete`; `hr.warning_types.manage` — ⚙️ 2026-12-16, **company-only**, HR's list of types ([§8.4](#84-warnings--الإنذارات)) |
| HR – Papers       | `hr.papers.manage` — ⚙️ 2026-12-29, **row-scoped**, no seeded role: add, correct and remove an employee's papers, review what employees send, the required papers and who is missing what ([§8.6–§8.8](#86-filed-documents--وثائق-الموظف)) |
| HR – Contracts    | `hr.contracts.manage` — ⚙️ 2026-12-30, **row-scoped**, no seeded role: record, correct and remove an employee's contracts, and read where everyone stands ([§8.9](#89-contracts--عقود-الموظفين)). Nobody writes their own, so give it to two people at least, with `hr.employees.view` |
| HR – End of service | `hr.separations.manage` — ⚙️ 2026-12-31, **row-scoped**, no seeded role: record, cancel and correct the end of an employee's service, and read why ([§8.10](#810-end-of-service--إنهاء-الخدمة)). Nobody records or reads their own, so give it to two people at least, with `hr.employees.view` |
| HR – Requests     | `hr.requests.view` — ⚙️ 2026-12-31, **row-scoped**: the administrative requests of the units it covers; `hr.requests.types.manage` — **company-only**: the types HR adds ([§24](#24-administrative-requests--الطلبات-الإدارية)). No seeded role. Deciding a request is not a permission but its step's |
| Custody           | `custody.manage` — ⚙️ 2027-01-02, **company-only**, Finance's: recording what is handed to employees, lost and taken; `custody.view` — **row-scoped**: reading it over the units it covers ([§25](#25-custody--العهد)). No seeded role. Nobody records their own, so give `custody.manage` to two people at least. Signing, and deciding a deduction, need no permission |
| Auth – Users      | `auth.users.view`, `auth.users.create`, `auth.users.update`, `auth.users.delete`             |
| Auth – Roles      | `auth.roles.view`, `auth.roles.create`, `auth.roles.update`, `auth.roles.delete`, `auth.roles.assign` — **`update` edits a role's definition; `assign` grants roles to users** (split 2026-09-26) |
| Auth – Audit      | `auth.audit.view` — **no create/update/delete**, see [§9](#9-audit-log--سجل-التدقيق); `auth.audit.viewValues` — **field-level**, see below |
| Scheduling        | `scheduling.view`, `scheduling.manage` — ⚙️ 2026-11-09, **company-only**, HR's work shifts ([§19](#19-work-shifts--الورديات-والجداول)) |
| Documents         | `documents.view`, `documents.templates.manage` — ⚙️ 2026-11-22, **company-only**, no seeded role ([§20](#20-documents--foundations-المستندات)). Uploading a unit's stamp and deleting a signature are **not permissions**: the system administrator's alone |
| Performance       | `performance.cycles.manage`, `performance.templates.manage` — ⚙️ 2026-12-16, **company-only**, no seeded role; `performance.evaluations.score`, `performance.evaluations.view` — ⚙️ 2026-12-17, scopable, no seeded role; `performance.reports.view` — ⚙️ 2026-12-18, scopable, no seeded role ([§23](#23-performance--تقييم-الأداء)) |

> `hr.assignments` has no `update` or `delete` **by design**, not by omission:
> سجل التعيين is append-only, because editing a historical posting changes what
> a payslip was computed against with no trace of the original.
>
> `auth.audit` has no write action at all, for the same reason taken further:
> `audit_logs` is append-only by design and in production the DB user should
> hold INSERT and SELECT only. There is no permission to grant, because there is
> no such power to hold.

### Field-level permissions (new, 2026-09-08)

These three guard **fields inside a payload**, not routes. No endpoint requires
them; they decide whether certain keys appear in a response:

| Permission | Unlocks |
| --- | --- |
| `hr.employees.viewSalary` | `salary_mode(_label)`, `agreed_salary`, `sham_cash_account`, `payroll_location`, and **every classification axis** — `activity_type(_label)`, `organizational_grade`, `experience_level`, `engineering_rank(_label)`, `industrial_experience_years`, `has_hazard_pay`, `has_scarcity_pay`, `has_dual_role_pay`, `distinction_grade` |
| `hr.employees.viewIdentity` | `national_id`; ⚙️ 2026-12-29 the identity papers too — the two ID images and the passport (§8.6) |
| `auth.audit.viewValues` | `old_values` and `new_values` on `GET /api/auth/audit-logs/{id}` — see [§9](#9-audit-log--سجل-التدقيق) |

**Without the permission the key is ABSENT, not `null`.** Do not read
`employee.salary === null` as "this employee has no salary" — check whether the
key exists, or gate your UI on the permission array you already receive from
login and `/me`. A `null` would be a claim about the employee; an absent key is a
statement about the reader.

> ⚙️ **2026-10-19 — your own record is the exception, on `/api/me` only.**
> `GET /api/me/profile` shows the caller **their own** pay block and national
> id without either permission (§17.1). Nothing is granted: on
> `/api/hr/employees/*` every row — the caller's own included — is still
> decided by the permissions above.

They are separate on purpose: payroll needs pay and not identity documents, HR
administration often needs the reverse. Previously both fields were visible to
anyone holding plain `hr.employees.view`.

Batch 2 extends `viewSalary` to `agreed_salary`, `sham_cash_account` and the
classification axes (`activity_type`, `organizational_grade`, …) — the axes are
the inputs the salary is computed from, so hiding the result while exposing them
would be theatre.

> ⚠️ **NEW 2026-09-23 — these permissions now gate WRITES too: من لا يرى لا
> يكتُب.** Sending any field in the table above on `POST /api/hr/employees` or
> `PUT/PATCH /api/hr/employees/{id}` **without the matching permission is a
> 422**, with the error on that field:
>
> ```json
> { "errors": { "agreed_salary": ["لا تملك صلاحية تعديل حقول الرواتب ومعاييرها."] } }
> ```
>
> **The field must be ABSENT, not `null`.** Sending `"agreed_salary": null` is
> refused exactly like sending a value — otherwise a caller who cannot read a
> salary could clear one. This is the server half of the rule your UI already
> follows: *don't render, don't send*. A payload that reaches the API carrying a
> gated field is a client bug, and the 422 names which field it was.

A missing permission yields:

```json
{ "success": false, "message": "ليس لديك الصلاحيات الكافية لتنفيذ هذا الإجراء." }
```
HTTP `403`.

> **Frontend tip:** both the **login** response and `GET /api/auth/me` include the current user's `roles` (names) **and a flattened `permissions` array** — the full set of permission strings granted across all their roles, de‑duplicated. Cache `permissions` and gate your UI on it directly (e.g. `can('hr.employees.create')`). This works for **every** user, not just admins — you do **not** need `auth.roles.view` to discover your own permissions. Hide/disable actions the user can't perform to avoid 403s.
>
> The admin Roles/Users endpoints (§5, §4) are for **managing** other accounts' RBAC, not for discovering your own.

---

## 3. Auth endpoints

### 3.1 Login

```
POST /api/auth/login
```
**Public.** Rate limited to **5 requests/minute per IP + identifier**.

> ⚠️ **BREAKING, 2026-09-23 — the field is `login`, not `email`.** Sending
> `email` is now a 422. The identifier is the **employee number** — since
> 2026-10-24 the person's **Kobo id** (`582974643`) — because most site staff have no email address and every
> employee needs an account: attendance is recorded through the app. An account
> with no employee — the technical department, `super_admin` — still signs in
> with its email, through the same field. **One field, either value; the server
> works out which.**

**Request body**

| Field      | Type   | Rules                                                     |
| ---------- | ------ | --------------------------------------------------------- |
| `login`    | string | required, max 255 — an employee number **or** an email      |
| `password` | string | required, 8–128 chars                                       |
| `device_name` | string | optional, max 100 — labels this session in §3.6 (`Galaxy A54`) |
| `platform` | string | optional — `android`, `ios` or `web`; anything else is a 422 |

```json
{ "login": "582974643", "password": "secret123" }
```

**200 Response**

```json
{
  "success": true,
  "message": "تم تسجيل الدخول بنجاح.",
  "data": {
    "user": {
      "id": 1,
      "name": "Test User",
      "employee_id": 12,
      "email": "admin@example.com",
      "is_active": true,
      "must_change_password": false,
      "roles": ["super_admin"],
      "permissions": [
        "auth.users.view", "auth.users.create", "auth.users.update", "auth.users.delete",
        "auth.roles.view", "auth.roles.create", "auth.roles.update", "auth.roles.delete",
        "departments.view", "departments.create", "departments.update", "departments.delete",
        "hr.employees.view", "hr.employees.create", "hr.employees.update", "hr.employees.delete"
      ],
      "last_login_at": "2026-06-21T09:59:00+03:00",
      "email_verified_at": null,
      "created_at": "2026-06-21T10:00:00+03:00"
    },
    "access_token": "1|xxxxxxxxxxxxxxxxxxxxxxxx",
    "refresh_token": "64-character-random-string",
    "token_type": "Bearer",
    "expires_in": 900
  }
}
```

- `name` is **not stored on the account** — it is the name of the **linked HR employee** (`employee_id`). An account with no employee link has `name: null`.
- A super admin's `permissions` is the full catalogue (their bypass grants everything); other users get the union of their roles' permissions.
- `last_login_at` is the previous successful login (`null` on the very first).

**Errors**

- `401` — invalid credentials: `{ "message": "بيانات الاعتماد غير صحيحة." }` (generic on purpose — does not reveal whether the email exists).
- `403` — disabled account (`is_active = false`): `{ "message": "تم تعطيل هذا الحساب." }`. Note this is **403, not 401** — do **not** route it through the token-refresh flow; show an "account disabled" state.
- `403` — ⚙️ **2026-10-20** — the account's employee is **suspended** (موقوف): `{ "message": "لا يمكن تسجيل الدخول: الموظف موقوف عن العمل." }`. The account stays enabled, and signs in again once the employee is back on duty. Suspending an employee also ends every session they had open (parity audit C-3). A terminated employee's account is disabled, as before.
- `422` — validation failure (e.g. `email` / `password` missing or malformed). Per‑field Arabic messages in `errors`.
- `429` — too many attempts (5/min/IP). Read the `Retry-After` header.

---

### 3.2 Refresh tokens

```
POST /api/auth/refresh
```
**Public.** Rate limited to **10 requests/minute per IP** (`429` returns `{ "message": "Too Many Requests" }` + `Retry-After` header).

**Request body**

| Field           | Type   | Rules                  |
| --------------- | ------ | ---------------------- |
| `refresh_token` | string | required, exactly 64 chars (`422` `صيغة رمز التحديث غير صحيحة.` if malformed) |

**200 Response** (a brand‑new pair; the old refresh token is now revoked)

```json
{
  "success": true,
  "message": "تم تحديث الرموز بنجاح.",
  "data": {
    "access_token": "2|yyyyyyyyyyyyyyyyyyyy",
    "refresh_token": "new-64-character-random-string",
    "token_type": "Bearer",
    "expires_in": 900
  }
}
```

**Errors (all `401`)** — `message` varies:

- `رمز التحديث غير صالح.` — token not found.
- `انتهت صلاحية رمز التحديث.` — expired.
- `الحساب غير مُفعّل.` — account disabled.
- `لا يمكن تسجيل الدخول: الموظف موقوف عن العمل.` — ⚙️ 2026-10-20: the employee is suspended (parity audit C-3).
- `تم إبطال هذا الرمز. تم إنهاء جميع الجلسات حفاظًا على الأمان.` — **token reuse detected**. The refresh token was already used once; the server treats this as theft and **revokes all of the user's sessions**. The client must force a full re‑login.

> **Single‑use rule:** never retry `/refresh` with the same refresh token. Always store the new refresh token returned by each call.

---

### 3.3 Logout

```
POST /api/auth/logout
```
**Protected** (`Authorization: Bearer`). Ends **the caller's session only** — this device's access and refresh token. Other devices stay signed in.

> ⚙️ **Changed 2026-10-10.** This used to sign the user out everywhere. To do that now, call `POST /api/auth/logout-all`.

**200 Response**

```json
{ "success": true, "message": "تم تسجيل الخروج بنجاح." }
```

```
POST /api/auth/logout-all
```
**Protected.** Ends **every** session the user has, on every device. Reachable while `must_change_password` is set.

```json
{ "success": true, "message": "تم تسجيل الخروج من جميع الأجهزة." }
```

---

### 3.4 Current user (me)

```
GET /api/auth/me
```
**Protected.** Returns the authenticated user's profile **including their `roles` and flattened `permissions`**. Use it to verify a session on app boot and to (re)hydrate the permission set you gate the UI on. Same shape as the `user` object in the login response.

**200 Response**

```json
{
  "success": true,
  "message": "تم جلب بيانات المستخدم الحالي.",
  "data": {
    "id": 1,
    "name": "Test User",
    "employee_id": 12,
    "email": "admin@example.com",
    "is_active": true,
    "must_change_password": false,
    "roles": ["super_admin"],
    "permissions": ["auth.users.view", "auth.roles.view", "hr.employees.view", "..."],
    "last_login_at": "2026-06-21T09:59:00+03:00",
    "email_verified_at": null,
    "created_at": "2026-06-21T10:00:00+03:00"
  }
}
```

- `name` is the **linked employee's** name (`null` when the account has no employee link).
- `employee_id` (new 2026-12-29) is that employee, or `null`: it tells a client which record is its reader's own.
- `email` **may be `null`** since 2026-09-23. It is a contact field, not the identity — see §3.1.
- `permissions` is the **union** of every permission across the user's roles, de‑duplicated. A user with no roles gets `[]`. A **super admin** gets the **entire catalogue**.
- `roles` is an array of role names.
- ⚠️ `must_change_password` — when `true`, **open the change-password screen, not the dashboard.** Every other endpoint answers 403 until it is cleared. See §3.5.

---

### 3.5 Change your own password

```
POST /api/auth/password
```
**Protected. Self-scoped — no permission required**, because it acts only on the caller's own credential.

> **Why this exists.** The first password of every account is issued by HR, so it is a secret more than one person knows. The account carries `must_change_password` until it is replaced, and while that flag is set **the API refuses every route except this one, `/auth/logout`, `/auth/logout-all` and `/auth/me`** with a **403**.
>
> **403, not 401 — do not refresh the token and do not bounce to login.** The session is valid; the *action* is refused. Treating it as an auth failure produces an infinite loop, because re-authenticating changes nothing.

**Request body**

| Field                   | Type   | Rules                                                        |
| ----------------------- | ------ | ------------------------------------------------------------ |
| `current_password`      | string | required                                                      |
| `password`              | string | required, 8–128, **confirmed**, must differ from the current   |
| `password_confirmation` | string | required, must match `password`                               |

**200 Response** — a **fresh token pair**, because a successful change revokes every session including the caller's:

```json
{
  "success": true,
  "message": "تم تغيير كلمة المرور بنجاح. تم إنهاء الجلسات الأخرى.",
  "data": {
    "access_token": "3|xxxxxxxxxxxxxxxxxxxxxxxx",
    "refresh_token": "64-character-random-string",
    "token_type": "Bearer",
    "expires_in": 900
  }
}
```

⚠️ **Replace your stored tokens with these.** Every previously issued token for this account — including the one that made this request — is dead by the time the response arrives. That is deliberate: if somebody else had signed in with the temporary password, a change that spared their session would have locked nobody out.

**Failures**

| Status | When |
| ------ | ---- |
| **401** | `current_password` is wrong (`كلمة المرور الحالية غير صحيحة.`) |
| **422** | The new password is too short, unconfirmed, or identical to the current one |

---

### 3.6 Sessions — the caller's signed-in devices

A **session** is one sign-in on one device. Login starts it; every `/refresh` continues it (same `id`); it ends at logout, at `DELETE` below, at a password change (every session except the caller's), or when the account is disabled. **Self-scoped — no permission required**: these act on the caller's own sessions only.

```
GET /api/auth/sessions
```

**200 Response** — newest sign-in first.

```json
{
  "success": true,
  "message": "تم جلب الجلسات.",
  "data": [
    {
      "id": "3f1c2a9e-8b7d-4e21-9a55-2c4f0d6b7e10",
      "device_name": "Galaxy A54",
      "platform": "android",
      "signed_in_at": "2026-10-10T08:02:11+03:00",
      "last_used_at": "2026-10-10T11:47:03+03:00",
      "is_current": true
    }
  ]
}
```

| Field | Meaning |
|---|---|
| `id` | The session's UUID — stable across refreshes |
| `device_name`, `platform` | As sent at login; `null` when the client sent none |
| `signed_in_at` | When this device signed in |
| `last_used_at` | The last request made with this session's access token |
| `is_current` | `true` for the session making this request |

```
DELETE /api/auth/sessions/{id}
```

Ends that session: the device's next request is a **401** and its refresh token is refused. Ending your own (`is_current`) is the same as logout.

- **404** — the id is not one of **your** live sessions (another account's, or already ended). Deliberately not 403.

> **Client note — an ended session is not a stolen one.** A device whose session was ended elsewhere gets a plain **401** from `/refresh` and should go to login. That refresh does **not** trip replay detection (§3.2): only a *rotated* token presented twice does.

```json
{ "success": true, "message": "تم إنهاء الجلسة." }
```

---

## 4. Users (admin)

All routes are **protected** and guarded by `auth.users.*` permissions. Base path `/api/auth/users`.

> Role grants are **not** handled here — use the dedicated [assign/unassign endpoints](#54-assign-role-to-user). This keeps a single source of truth for RBAC changes.

**User object shape**

```json
{
  "id": 5,
  "name": "Jane Doe",
  "email": "jane@example.com",
  "is_active": true,
  "employee_id": 3,
  "employee": { "id": 3, "full_name": "Jane Doe", "employee_number": "E-0003" },
  "roles": ["manager"],
  "last_login_at": "2026-06-21T09:59:00+03:00",
  "email_verified_at": null,
  "created_at": "2026-06-21T10:00:00+03:00"
}
```

- **An account stores no name of its own.** `name` is the name of the **linked HR employee** (`employee_id` → employees); it is `null` for an unlinked account. To "rename" a user you rename the employee (HR endpoints) or re‑link `employee_id`.
- 🆕 `employee` is that same person as an object — `{ id, full_name, employee_number }` — so a user list can show **who** each account belongs to without a lookup per row. It is **`null`, never absent**, for an unlinked account (or one whose employee was deleted); see [Embedded objects](#embedded-objects-an-fk-and-the-thing-it-points-at). `name` is unchanged and still the account's display name.
- `employee_id` is **required on create** and unique — at most **one account per employee**. It remains the write contract: send `employee_id`, never `employee`.
- `roles` is an array of **role names**, included only when the relation is loaded (it is loaded on all Users endpoints). Grant/revoke roles via the [assign/unassign endpoints](#54-assign-role-to-user) — not here.
- `last_login_at` is the last successful login (`null` if the account never logged in).

### 4.1 List users

```
GET /api/auth/users          (permission: auth.users.view)
```
Paginated (15/page, `?page=N`, `?per_page=N`) — `data` is an array of user objects with the six `meta` keys beside it. Message: `تم جلب المستخدمين.`

### 4.2 Create user

```
POST /api/auth/users         (permission: auth.users.create)
```

| Field         | Type    | Rules                                                                       |
| ------------- | ------- | --------------------------------------------------------------------------- |
| `employee_id` | integer | **required**; must be an existing, non‑deleted employee; must not already have an account |
| `email`       | string  | **optional, nullable** since 2026-09-23, email, max 255, unique when present |
| `password`    | string  | required, min 8                                                             |
| `is_active`   | boolean | optional (defaults to `true`)                                               |

**201 Response** → `{ data: <user object>, message: "تم إنشاء المستخدم." }`
**422** — `employee_id.required`: `يجب ربط الحساب بموظف.` · `employee_id.exists`: `الموظف المحدد غير موجود.` · `employee_id.unique`: `هذا الموظف مرتبط بحساب مستخدم بالفعل.` · `email.unique`: `يوجد مستخدم مسجّل بهذا البريد الإلكتروني بالفعل.`

### 4.3 Update user

```
PUT|PATCH /api/auth/users/{user}   (permission: auth.users.update)
```
Partial update — all fields optional.

| Field         | Type    | Rules                                                                        |
| ------------- | ------- | ---------------------------------------------------------------------------- |
| `employee_id` | integer | optional; re‑links the account to another existing, non‑deleted employee not already linked elsewhere |
| `email`       | string  | optional, **nullable**, email, max 255, unique (ignores this user)           |
| `password`    | string  | optional, nullable, min 8 (re‑hashed when sent)                              |
| `is_active`   | boolean | optional                                                                     |

There is **no `name` field** — the display name always tracks the linked employee.

⚠️ **Two updates sign the account out everywhere** (GAP-20, 2026-10-16):
setting `is_active` to `false`, and sending a `password` (a reset — it also sets
`must_change_password`). Every session of that account ends at once, on every
device: its next request is a 401 and its refresh fails. Re-enabling an account
does not restore them; the person signs in again. **An administrator resetting
their own password this way is signed out too** — say so before they confirm.

**200 Response** → `{ data: <user object>, message: "تم تحديث المستخدم." }`

### 4.4 Delete user

```
DELETE /api/auth/users/{user}      (permission: auth.users.delete)
```
**200 Response** → `{ message: "تم حذف المستخدم." }`
**422** — you cannot delete your own account: `لا يمكنك حذف حسابك الخاص.`

---

## 5. Roles & Permissions (RBAC)

All routes **protected**, base path `/api/auth/roles`, guarded by `auth.roles.*`.

**Role object shape**

```json
{
  "id": 2,
  "name": "manager",
  "label": "مدير قسم",
  "description": "Department managers",
  "is_system": false,
  "permissions": ["hr.employees.view", "hr.employees.update"],
  "created_at": "2026-06-21T10:00:00+03:00"
}
```

- `permissions` is an array of **permission names**, included only when loaded.
- `label` is the Arabic display name; `name` is the stable machine identifier.
- `is_system: true` marks a built‑in role (`super_admin`) that **cannot be renamed or deleted** (`409`). It is set by the system only — the API never accepts it.

### 5.1 List roles

```
GET /api/auth/roles          (permission: auth.roles.view)
```
Full collection in `data`. Message: `تم جلب الأدوار.`

### 5.2 Create role

```
POST /api/auth/roles         (permission: auth.roles.create)
```

| Field           | Type     | Rules                                                       |
| --------------- | -------- | ----------------------------------------------------------- |
| `name`          | string   | required, max 255, **unique**                               |
| `label`         | string   | optional, nullable, max 255 (Arabic display name)           |
| `description`   | string   | optional, nullable, max 255                                 |
| `permissions`   | string[] | optional; each must be an **existing permission name**      |

```json
{
  "name": "hr_clerk",
  "label": "موظف إدخال بيانات",
  "description": "HR data entry",
  "permissions": ["hr.employees.view", "hr.employees.create"]
}
```

**201 Response** → `{ data: <role object>, message: "تم إنشاء الدور." }`
**422** — `name.unique`: `يوجد دور بهذا الاسم بالفعل.` / unknown permission: `واحدة أو أكثر من الصلاحيات المحددة غير موجودة.`
**403** — a permission the caller does not hold **company-wide** (GAP-16; a super admin holds everything). The message lists them:
`لا يُنشأ دور يحمل صلاحية لا تملكها أنت على مستوى «الشركة كاملة». لا تملك: «عرض رواتب الموظفين».`

### 5.3 Update role

```
PUT|PATCH /api/auth/roles/{role}   (permission: auth.roles.update)
```
Partial update.

| Field         | Type     | Rules                                                              |
| ------------- | -------- | ------------------------------------------------------------------ |
| `name`        | string   | optional, max 255, unique (ignores this role)                      |
| `label`       | string   | optional, nullable, max 255                                        |
| `description` | string   | optional, nullable, max 255                                        |
| `permissions` | string[] | optional — **replaces** the role's entire permission set (sync)    |

> Sending `permissions` **overwrites** the existing set (sync). Omit the field to leave permissions unchanged. ⚠️ Sending `"permissions": []` (an empty array) **removes all permissions** from the role — it is not the same as omitting the field.

**200 Response** → `{ data: <role object>, message: "تم تحديث الدور." }`
**409** — system role (`is_system`, e.g. `super_admin`): `لا يمكن تعديل أو حذف دور نظام.`
**403** — every permission **added or removed** must be one the caller holds
**company-wide** (GAP-16). Editing a role changes what everyone holding it may
do — the caller included — so without this, adding a permission to your own
role would be a way to acquire it. Permissions left unchanged are not checked.
The message lists what is missing:
`لا تُضاف صلاحية إلى دور ولا تُزال منه ما لم تكن تملكها أنت على مستوى «الشركة كاملة»، لأن تعديل الدور يغيّر ما يملكه كل من أُسند إليه. لا تملك: «…».`

~~422 on `permissions` for adding `auth.roles.assign` to a role held over a
unit~~ — removed 2026-09-28 with the GAP-16 fix.

### 5.4 Assign role to user

```
POST /api/auth/roles/assign        (permission: auth.roles.assign)
```

| Field                 | Type    | Rules                                                                 |
| --------------------- | ------- | --------------------------------------------------------------------- |
| `user_id`             | integer | required, must exist in users                                         |
| `role_id`             | integer | required, must exist in roles                                         |
| `scope_type`          | integer | optional — `1` الشركة كاملة · `2` وحدة محددة · `3` الوحدات التي أديرها. **Omitted = `1`** |
| `scope_department_id` | integer | **required when `scope_type` is `2`**, and must be **absent** otherwise (even `null` is refused). A live department |

⚙️ **Scoped grants (GAP-3, 2026-09-24).** A grant is now a role **plus how far it
reaches**. `1` reads every row — what every grant meant before scopes existed,
and what all existing grants were migrated to. `2` reaches the named unit and
everything beneath it. `3` reaches the subtree of every unit whose manager is the
user's linked employee — nothing is stored about *which* units, so moving a
manager in the org tree moves their reach with them. The same role may be granted
over several units; each is its own grant. Assigning an identical grant twice is
a no-op.

**200 Response** → `{ data: <user object>, message: "تم إسناد الدور إلى المستخدم." }` — the
user object now carries `grants`:

```json
"roles":  ["supervisor"],
"grants": [
  { "id": 7, "role": "supervisor", "scope_type": 2, "scope_label": "وحدة محددة",
    "department": { "id": 12, "name": "قسم الصيانة" } },
  { "id": 8, "role": "supervisor", "scope_type": 2, "scope_label": "وحدة محددة",
    "department": { "id": 14, "name": "قسم التشغيل" } }
]
```

`roles` stays a de-duplicated list of names; `grants` is where the scopes are.
`department` is `null` for scope types `1` and `3`.

**`super_admin` is company-wide only.** Its power is a bypass, and a bypass has no
scope, so `scope_type` `2` or `3` with the `super_admin` role is a **422** on
`scope_type`.

**You can only grant what you reach.** The grant may not reach further than the
caller's own `auth.roles.assign` grant. A company-wide caller may grant anything;
a caller holding `auth.roles.assign` over a unit may grant `2` inside that unit,
or `3` to someone whose managed units are all inside it — and **never** `1`, not
even to themselves. Anything else is a **403**:
`لا يمكنك منح أو سحب صلاحية تتجاوز نطاق صلاحياتك.`

A scoped caller may not give `3` to someone who **manages nothing** — nor revoke
one: its reach would be set by whatever unit that person is appointed to next,
beyond the caller's. **403**:
`نطاق «الوحدات التي أديرها» لمستخدم لا يدير حالياً أي وحدة لا يمنحه ولا يسحبه إلا من يملك صلاحية الإسناد على مستوى الشركة كاملة.`

**You can only grant what you hold (GAP-16, 2026-09-28).** Every permission the
grant would **confer**, the caller must hold themselves **over the same units**
— company-wide for a `1` grant, over the named unit for `2`, over every unit the
grantee manages today for `3` (company-wide if they manage none). "Confer" is
exact: over a unit, the role's company-only permissions confer nothing (table
below), so they are not asked of the caller either. This binds **every caller
but a super admin**, company-wide assigners included — an administrator who
cannot see pay cannot hand out a payroll role, to themselves or to anyone.
**403**, naming what is missing:
`لا يُمنح دور ولا يُسحب إلا ممن يملك كل ما يمنحه هذا الدور على النطاق نفسه. لا تملك: «عرض رواتب الموظفين».`

**`super_admin` is granted and revoked by a super admin only** — it carries no
permission rows, so the rule above would pass it for anyone. **403**:
`دور مدير النظام لا يمنحه ولا يسحبه إلا مدير نظام.`

A role carrying `auth.roles.assign` **may** be granted over a unit or
«الوحدات التي أديرها» since 2026-09-28: its holder is bound by the same two rules.
(From 2026-09-26 until then it was a 422, while this was open.)

**422 on `scope_type`** when a grant over a unit or «الوحدات التي أديرها» would
confer **nothing** — every permission in the role works company-wide only (see
below). A role that is only *partly* company-only is accepted, and so is a role
with no permissions at all (it confers nothing at any scope):
`لن يمنح هذا الإسناد أي صلاحية على هذا النطاق: كل صلاحيات هذا الدور لا تعمل إلا بإسناد على مستوى «الشركة كاملة». اختر دوراً آخر لهذا النطاق.`

**422** — unknown user/role: `المستخدم المحدد غير موجود.` / `الدور المحدد غير موجود.`;
a malformed scope names the field (`scope_type` or `scope_department_id`).

#### What a scoped grant confers (GAP-15, 2026-09-26)

A grant over a unit or «الوحدات التي أديرها» confers **only** the permissions
whose scope the server actually enforces. Everything else in its role counts
only from a **company-wide** grant — held over a unit, it is simply not held:
absent from `/auth/me`, and a route requiring it answers the ordinary **403**.

| From any grant (scope applied where it means something) | Only from a company-wide grant |
| --- | --- |
| `hr.employees.*` (incl. `viewSalary` / `viewIdentity`), `hr.assignments.*`, `hr.warnings.*`, `hr.papers.manage`, `hr.contracts.manage`, `hr.separations.manage`, `hr.requests.view`, `custody.view` — **row-scoped** (§8.1) | `departments.create` / `update` / `delete` |
| `auth.roles.assign` — **bounded by the assigner's reach and by what they hold** (above) | `hr.job_titles.create` / `update` / `delete`, `hr.requests.types.manage`, `custody.manage` |
| `departments.view`, `hr.job_titles.view`, `auth.roles.view` — **company catalogues**, readable from any grant so a scoped user's pickers work | `auth.users.*`, `auth.roles.create` / `update` / `delete`, `auth.audit.view` / `viewValues` |

Why: those routes check the permission by name and nothing else, and three of
them edit what scope is computed from — who manages which unit, which account is
which employee, what a role carries — so a scoped grant holding them could widen
its own reach. A permission added in future is company-only until the server
enforces its scope. **For an admin UI:** a role assigned over a unit keeps its
company-only permissions on paper, but they do nothing there — worth a warning
when assigning.

### 5.5 Unassign role from user

```
POST /api/auth/roles/unassign      (permission: auth.roles.assign)
```
Same body as assign. **With** `scope_type` (and `scope_department_id` for a unit)
only that one grant is revoked; **without** it, **every** grant of the role is
revoked — the pre-GAP-3 meaning of "take this role away". Takes effect on the
user's next request. **200 Response** → `{ data: <user object>, message: "تم سحب الدور من المستخدم." }`

Differences from assign: `scope_department_id` **may name a soft-deleted unit**
(a grant on a unit deleted afterwards keeps working, so it has to stay revocable
on its own). Every grant being revoked must pass **the same rules as assign** —
within the caller's reach, carrying nothing the caller does not hold there, and
`super_admin` only by a super admin; if any one does not, **nothing** is revoked
and the answer is **403**. Nobody takes away what they could not have given.

### 5.6 Delete role

```
DELETE /api/auth/roles/{role}      (permission: auth.roles.delete)
```
**200 Response** → `{ message: "تم حذف الدور." }`
**409** — system role (`is_system`, e.g. `super_admin`) — the RBAC bootstrap is protected on **every** path, not just this endpoint: `لا يمكن تعديل أو حذف دور نظام.`
**403** — the role carries a permission the caller does not hold **company-wide** (GAP-16): deleting it revokes that permission from every holder.
`لا يُحذف دور يحمل صلاحية لا تملكها أنت على مستوى «الشركة كاملة»، لأن حذفه يسحبها من كل من أُسند إليه. لا تملك: «…».`

> Assigning/unassigning a system role to users **is** allowed — only mutating the role itself is blocked. For `super_admin`, only a **super admin** may assign or unassign it (§5.4).

---

## 6. Notifications

Base path `/api/auth/notifications`. **Protected** (auth only — no permission needed; every operation is scoped to the **authenticated user's own** notifications). These endpoints are designed for frequent polling.

**Notification object shape**

```json
{
  "id": 12,
  "title": "New employee added",
  "body": "Jane Doe joined Engineering.",
  "type": "leave.approved",
  "type_label": "تمت الموافقة على الإجازة",
  "reference": { "type": "employee", "id": 5 },
  "is_read": false,
  "created_at": "2026-06-21T10:00:00+03:00"
}
```

- `reference` is `null` when the notification isn't linked to a record; otherwise a `{ type, id }` pair you can use to deep‑link.
- `type` / `body` may be `null`.
- `type_label` (added 2026-10-10) is the Arabic name of `type`, to show verbatim. It is **`null` for a type the server does not catalogue** — show the raw `type` then, never guess. The v1 types are `leave.submitted`, `leave.approved`, `leave.rejected`, `leave.cancelled`, `leave.excuse_filed`, `leave.excuse_cancelled`, `approval.step_pending`, `approval.step_assigned`, `leave.returned_to_work`, `attendance.checkout_reminder`, `attendance.missing_checkout`, `attendance.record_rejected`, `attendance.record_unrejected`; ⚙️ since 2026-11-10 (work shifts piece 2, §19.6–§19.8) `shift.change_recorded`, `shift.change_removed`, `shift_swap.submitted`, `shift_swap.requested`, `shift_swap.approved`, `shift_swap.rejected`, `shift_swap.withdrawn`, `shift_swap.cancelled`; ⚙️ since 2026-11-22 the documents' (§20.13) `document.approved`, `document.rejected`, `document.rejected_by_manager`, `document.stamp_missing`, `document.not_completed`, and since 2026-11-26 (§20.17) `document.awaiting_signature`, `document.signed`, `document.refused`, and since 2026-11-28 the announcements' (§21.5) `announcement.sent`, and since 2026-12-15 the tasks' (§22.9) `task.*`. Route a tap by the prefix (`leave.*` → the leave screen) and open the `reference`.
- **Push.** Every notification is also pushed to each device the recipient registered (§6.5), after the action that caused it commits. The push's data payload carries `type`, `reference_type` and `reference_id` as strings. ⚙️ **Since 2026-11-21 Android gets a data-only push:** no FCM `notification`, `title` and `body` in the data, `android.priority` `high`; **the app draws it** (in its own group, under its own summary). iOS gets the same data with an APNs `alert`, which the system draws. A client that shows only a push's `notification` shows nothing on Android.

**What a tap opens** (decided 2026-10-14). A notification opens **where its recipient acts on it**, chosen by `type` first and `reference` second. The server never sends a URL: each client maps the pair to its own screen. When a type has no destination, the client shows the notification's full text instead.

| `type` | Sent to | `reference` | Dashboard opens | App opens |
|---|---|---|---|---|
| `approval.step_pending` | the approver whose step is now current | the request being approved (a leave request in v1; ⚙️ or a `shift_swap`) | the approval screen for that request | the same, under الطلبات — ⚙️ for a `shift_swap` (2026-11-14) the app opens «بانتظار قراري»: the reference is the exchange, which the approver cannot read, so the approval cannot be found from it (the dashboard does the same) |
| `approval.step_assigned` | someone a **later** step was reassigned to — on the chain, not yet their turn (2026-10-16) | the request being approved | the approval screen for that request | the same |
| `leave.submitted`, `leave.approved`, `leave.rejected`, `leave.cancelled` | the requester | their leave request | that leave request | that leave request |
| `leave.excuse_filed`, `leave.excuse_cancelled`, `leave.returned_to_work` | the employee | the excuse / the leave | the full text | the employee's leave history |
| `attendance.checkout_reminder` | the employee | — | the full text | the check-in/out screen |
| `attendance.missing_checkout`, `attendance.record_rejected`, `attendance.record_unrejected` | the employee | the attendance record | the full text | that day in the attendance history |
| `shift.change_recorded`, `shift.change_removed` (2026-11-10) | the employee whose shift HR changed, for today or later | the change (`shift_change`) / the employee | the full text | "my days" on that date — ⚙️ the app (2026-11-14) opens its دوامي on the current month: the date is only in the text, and the reference leads to none |
| `shift_swap.*` (2026-11-10) | the requester and the partner (§19.7, who is told what) | the exchange (`shift_swap`) | the exchange, read-only | the exchange (`GET /api/me/shift-swaps/{swap}`) |
| `document.awaiting_signature` (2026-11-26) | the employee a document was sent to (§20.17) | the document | the document | the document, in the `mine` box, with its sign and refuse buttons |
| `document.signed`, `document.refused` (2026-11-26) | the sender (§20.17) | the document | the document | the document, in the outgoing box |
| `document.approved`, `document.rejected`, `document.rejected_by_manager`, `document.not_completed` (§20.13) | the creator | the document | the document | the document, in the outgoing box |
| `document.stamp_missing` (§20.13) | the system administrators | **the unit** (`department`), not a document | ⚙️ 2026-11-30 the units' stamps, filtered to those without one (§20.3) | the full text |
| `announcement.sent` (2026-11-28) | every recipient of an announcement (§21) | the announcement (`announcement`) | ⚙️ 2026-11-30 the announcement, under «إعلاناتي» (`GET /api/me/announcements/{id}`) | the announcement (`GET /api/me/announcements/{id}`) |
| `task.*` (2026-12-15; `task.series_stopped` 2026-12-16) | the parties of a task (§22.9, who is told what); a series' assigner for `task.series_stopped` | the task (`task`); **none** for `task.overdue_digest` | the task | the task (`GET /api/tasks/{id}`); the digest opens «مهامي» (`view=mine`) |
| `performance.*` (2026-12-17) | entry's: evaluators, HR's scorers and HR's manager (§23.10); the route's (§23.17): submitters, whoever decides, the employee, and their manager | the cycle (`performance_cycle`) for entry's; **none** for `performance.awaiting_decision`; the plan (`performance_improvement_plan`) for `performance.plan_opened`; the evaluation (`performance_evaluation`) for the rest | what §23.10 and §23.17 name | the same; the employee's two open `GET /api/me/evaluations/{id}`, and المدير العام's batches are dashboard work |
| `paper.accepted`, `paper.rejected` (2026-12-29) | the employee who sent the paper (§8.7) | what they sent (`employee_paper_upload`) | the full text | «أوراقي» (`GET /api/me/papers`, §17.5); a rejected one is there with its reason |
| `paper.expiring`, `paper.expired` (2026-12-29) | the employee whose paper it is, each once (§8.8) | the paper (`employee_document`) | the full text | «أوراقي» |
| `papers.expiring` (2026-12-29) | holders of `hr.papers.manage`, on a morning something they read was reminded | — | who is missing what (`GET /api/hr/paper-status`, §8.8) | the full text |
| `papers.waiting` (2026-12-29) | holders of `hr.papers.manage`, every morning papers wait for them | — | the review list (`GET /api/hr/paper-uploads`, §8.7) | the full text |
| `contract.expiring`, `contract.renewed` (2026-12-30) | the employee: once at 30 days, and when it is renewed after that (§8.9) | their contract, the new one for a renewal (`employee_contract`) | the full text | «العقد» (`GET /api/me/contracts`, §17.6) |
| `contract.opinion_wanted` (2026-12-30) | the employee's direct manager, once at 30 days | the contract (`employee_contract`) | «تجديد العقود» (`GET /api/me/contract-renewals`, §17.7) | the same; it is no longer there once renewed |
| `contracts.expiring` (2026-12-30) | holders of `hr.contracts.manage`, on the mornings one in their scope comes to 60 or 30 days or has just ended | — | the contracts page (`GET /api/hr/contracts`, §8.9) | the full text |
| `separation.decided` (2026-12-31) | whoever recorded the end of a service, once المدير العام has decided (§8.10) | the record (`employee_separation`) | the record | the full text |
| `separation.approved` (2026-12-31) | the direct manager of whoever is leaving, unless they approved or recorded it: the name and the last day, never the reason | **none**: they may not read the record | the full text | the same |
| `separation.cancelled` (2026-12-31) | المدير العام and the direct manager, when one already approved is cancelled; never whoever cancelled it | the record, for who decided it; otherwise **none** | the record, or the full text | the full text |
| `separations.attention` (2026-12-31) | holders of `hr.separations.manage` over the employee: a week and a day before the last day; when it passes with no decision; when the service is closed, or could not be | the record (`employee_separation`) | the record | the full text |
| `unit.manager_assigned` (2026-12-31) | the new manager of a unit whose manager has left | **none** | the full text | the same |
| `request.approved`, `request.rejected` (2026-12-31) | whoever sent an administrative request, once it is decided: the type, and the note or the reason (§24) | the request (`administrative_request`) | its page (`hr/requests/{id}`) | the request (`GET /api/requests/{id}`, §24.4) |
| `custody.handed`, `custody.corrected`, `custody.reminder` (2027-01-02) | the employee: something was handed to them, was corrected, or still waits for their signature after 3 and 7 days (§25) | the handover (`custody_handover`), the first of several | the full text | «عُهدي» (`GET /api/me/custody`, §25.8) |
| `custody.returned`, `custody.reported` (2027-01-02) | the employee: a return was recorded or corrected; a loss or damage was recorded | the handover | the full text | «عُهدي» |
| `custody.deduction`, `custody.deduction_cancelled` (2027-01-02) | the employee: المدير العام approved a deduction; one that was approved is cancelled. المدير العام too, for the second | the employee: the handover. المدير العام: the deduction (`custody_deduction`) if they decided it, otherwise **none** | the deduction (`GET /api/custody/deductions/{id}`, §25.7), or the full text | «عُهدي», or the full text |
| `custody.objected` (2027-01-02) | holders of `custody.manage`: an employee says what they were handed is not so, in their words | the handover | the item, or the employee's custody | the full text |
| `custody.leaver` (2027-01-02) | holders of `custody.manage`: someone with custody is leaving, stays after all, or has left with something still out. Never why | the handover, the first of theirs | the employee's custody (`GET /api/hr/employees/{id}/custody`) | the full text |
| `custody.decided` (2027-01-02) | whoever proposed a deduction, once المدير العام has decided | the deduction | the deduction | the full text |
| `custody.waived` (2027-01-02) | المدير العام: a loss or damage was settled with no deduction, and why | **none** | the full text | the same |

⚙️ **Sent today (2026-10-16):** `attendance.checkout_reminder` (⚙️ since
2026-11-09 at each check-in's shift end, once — the shift clock, §12; it was
17:00 for everyone) and `attendance.record_rejected` (§13.4).
**Catalogued but not sent:** `attendance.missing_checkout` and
`attendance.record_unrejected` — legacy notifies nobody when the day closes or
a refusal is undone, and the ERP keeps that until the project owner decides
otherwise (`ATTENDANCE_BUILD.md` §4). A client should still handle them.
| any other type | — | any | by `reference` alone (an `employee` opens their profile); otherwise the full text | the same |

- The leave, approval and attendance screens arrive with those modules (work order §4.5–§4.7); until a screen exists, its rows fall back to the full text.
- **Never act from the notification itself.** By the time it is opened, the request may be decided, cancelled or reassigned. The destination screen shows the request's current state, and that is where approve / reject live.
- A reference the reader can no longer open (deleted, or now out of their scope) gets a **404 / 403** from the API. Show a plain message, not a broken page.

> ⚠️ **Changed 2026-09-08 — `reference.type` is now a short alias.** It
> previously returned the PHP class name (`App\Modules\HR\Models\Employee`), and
> this document published that as the contract. It now returns a stable
> lower-case alias, and the set is closed:
>
> | `reference.type` | Record |
> | --- | --- |
> | `employee` | an HR employee |
> | `department` | an organizational unit |
> | `user` | a login account |
> | `role` | an RBAC role |
> | `permission` | a permission |
> | `employee_document` | a paper on an employee's record (2026-12-29) |
> | `employee_paper_upload` | a paper an employee sent (2026-12-29) |
> | `employee_contract` | an employee's contract (2026-12-30) |
> | `employee_separation` | the end of an employee's service (2026-12-31) |
> | `administrative_request` | an administrative request (2026-12-31) |
> | `custody_handover` | one item in one employee's hands (2027-01-02) |
> | `custody_deduction` | an amount proposed for a loss or damage (2027-01-02) |
>
> **If you were switching on the class name, switch on the alias instead.** The
> aliases are deliberately decoupled from PHP namespaces, so a model moving
> between modules — which the legacy merge will do — no longer changes what you
> receive. Any new type will be added to this table, never as a raw class name.

### 6.1 List my notifications

```
GET /api/auth/notifications
```
Paginated (15/page, newest first). `data` is an array (see [pagination note](#pagination-️-important-for-list-endpoints)). Message: `تم جلب الإشعارات.`

### 6.2 Unread count

```
GET /api/auth/notifications/unread-count
```
**200 Response**

```json
{
  "success": true,
  "message": "تم جلب عدد الإشعارات غير المقروءة.",
  "data": { "unread_count": 3 }
}
```
Ideal for a navbar badge poll.

### 6.3 Mark as read

```
POST /api/auth/notifications/{notification}/read
```
Idempotent — marking an already‑read notification is a no‑op. Returns the updated notification object. Message: `تم وضع علامة "مقروء" على الإشعار.`
**404** — id doesn't exist **or** belongs to another user (the two are indistinguishable by design).

### 6.4 Mark all as read

```
POST /api/auth/notifications/read-all
```
Marks every one of the caller's unread notifications read. Audited.

```json
{ "success": true, "message": "تم وضع علامة \"مقروء\" على جميع الإشعارات.", "data": { "marked": 3 } }
```

`marked` is how many changed, so the badge can drop to zero without another request.

### 6.5 Register a device for push

```
POST   /api/me/device-tokens
DELETE /api/me/device-tokens
```
**Protected. Self-scoped.** The token goes in the **body** (FCM tokens are long and not URL-safe).

| Field | Type | Rules |
|---|---|---|
| `token` | string | required, max 512 — the device's FCM registration token |
| `platform` | string | required to register — `android`, `ios` or `web`; ignored on DELETE |

- Register on **every app start** and whenever FCM rotates the token. Re-registering the same token only refreshes it — no duplicates.
- **One row per device**, not per user: a person's phone and tablet both receive pushes.
- A token registered by another account (the phone changed hands) **moves to the caller**.
- The token belongs to the **session** it was registered from. When that session ends — logout, `logout-all`, `DELETE /auth/sessions/{id}`, a password change elsewhere, the account disabled — the device stops receiving pushes. Register again after signing in.
- `DELETE` is idempotent and answers 200 whether or not the token was the caller's.
- While `must_change_password` is set this route is refused with 403 like every other — register after the password change.

```json
{ "success": true, "message": "تم تسجيل الجهاز للإشعارات." }
```

---

## 7. Departments

Base path `/api/departments`. **Protected**, guarded by `departments.*` permissions.

A "department" is an **organizational unit at any tier** of the company tree — the API calls it a `الوحدة التنظيمية` (organizational unit), not `قسم`. The tree is:

| `level` | Tier                     | `level_label`     | Rule                                          |
| ------- | ------------------------ | ----------------- | --------------------------------------------- |
| `1`     | General administration   | `الإدارة العامة`  | The **single root** — exactly one, no parent  |
| `2`     | Division                 | `إدارة`           | Always directly under the root                |
| `3`     | Section                  | `قسم`             | Always directly under a division              |
| `4`     | Office                   | `مكتب`            | Directly under a section **or** a division (deepest tier) |

**Hierarchy rules** (enforced on every write; violations are `422` field errors):

- A unit **without** `parent_id` must be level 1, and only **one** root may exist.
- A unit **with** a parent must sit **one level below it** — except an office (4), which may also sit directly under a division (2). ⚙️ 2026-12-08: an office no longer needs a section above it (a technical office under the technical division). Levels do not change: an office is level 4 wherever it hangs. Nothing may sit under level 4, and the root holds divisions only.
- The parent must exist and not be soft‑deleted.
- On update: a unit cannot be its own parent, or be moved under one of its own descendants; and a level change must still fit every unit under it (⚙️ 2026-12-08 — a section under a division may become an office only once no office sits under it).
- `sector` may only be stored on a **level‑2** unit. See [الجهة](#الجهة--sector) below.

### الجهة — `sector`

Which of the company's two groupings a unit belongs to.

| `sector` | `sector_label`      |
| -------- | ------------------- |
| `1`      | `المكاتب الإدارية`  |
| `2`      | `الأجسام الإدارية`  |

**It is stored on divisions only.** The root, the governance units
(`مجلس الإدارة`, `مكتب المدير العام`), and every section and office store `NULL`
and **inherit** their sector from the nearest ancestor that has one.

The API therefore returns a **resolved** value: a section reads back
`"sector": 1` even though its own row is `NULL`. Two consequences for clients:

- **Read it, do not re‑post it.** Sending a non‑null `sector` for a unit whose
  `level` is not 2 is rejected with `422` — including when the value is simply
  echoed back from a `GET`. Send `sector` only when you are editing a division.
  A `PATCH` that omits the field is always safe.
- **Moving a unit changes its sector automatically.** Re‑parent a section into a
  division in the other grouping and the section — and everything beneath it —
  reports the new sector on the next read. No second call is needed, and none is
  possible.

**Department object shape**

```json
{
  "id": 3,
  "name": "قسم النقدية",
  "code": "FIN-CASH",
  "description": null,
  "is_active": true,
  "parent_id": 2,
  "level": 3,
  "level_label": "قسم",
  "sector": 1,
  "sector_label": "المكاتب الإدارية",
  "manager_id": 4,
  "manager": { "id": 4, "full_name": "سامر خليل", "employee_number": "E-0012" },
  "employees_count": 7,
  "created_at": "2026-06-21T10:00:00+03:00",
  "updated_at": "2026-06-21T10:00:00+03:00"
}
```

- ⚙️ 2026-12-08 `employees_count` — current staff (status `1` نشط or `2` موقوف) assigned **directly** to this unit, not its subtree; sum a branch from the list's own rows. Returned by `GET /api/departments` and `GET /api/departments/{id}` only; **absent** (not `0`) from create/update responses.
- 🆕 `manager` is the employee `manager_id` points at — `{ id, full_name, employee_number }` — embedded so rendering "who runs this unit" costs no extra request. It is **`null`, never absent**, when the unit has no manager (or the recorded one has been deleted); see [Embedded objects](#embedded-objects-an-fk-and-the-thing-it-points-at). `manager_id` is unchanged and is still what you send on create/update.
- `level` is the machine‑readable tier to filter on; `level_label` is the Arabic display name (resolved server‑side — do **not** hardcode a tier map in the frontend). `sector` / `sector_label` work the same way, with the addition that the value is **inherited** — see [الجهة](#الجهة--sector).
- `code` is a stable short identifier derived from the unit's path through the tree (`FIN` → `FIN-CASH` → `FIN-CASH-VAULT`). Prefer it over `name` when matching units against an external system: names repeat across the company — `الحسابات` and `أمانة الصندوق` each occur under three different divisions.

| Method & path                          | Permission             | Notes                                   |
| -------------------------------------- | ---------------------- | --------------------------------------- |
| `GET /api/departments`                 | `departments.view`     | Paginated list (15/page). `?page=N`     |
| `POST /api/departments`                | `departments.create`   | 201 on success                          |
| `GET /api/departments/{department}`    | `departments.view`     | Single resource                         |
| `PUT\|PATCH /api/departments/{department}` | `departments.update` | Partial update                          |
| `DELETE /api/departments/{department}` | `departments.delete`   | 200 on success (**soft** delete)        |

**Request body (create / update)**

| Field         | Type    | Rules                                                                   |
| ------------- | ------- | ----------------------------------------------------------------------- |
| `name`        | string  | required on create, optional on update, max 255                         |
| `code`        | string  | optional, nullable, max 50, **unique** among live units                 |
| `description` | string  | optional, nullable, max 1000                                            |
| `is_active`   | boolean | optional (defaults to `true`)                                           |
| `parent_id`   | integer | nullable; must be an existing, **non‑deleted** unit; `null` = the root  |
| `level`       | integer | required on create; must be a defined tier (1–4) obeying the rules above |
| `sector`      | integer | optional, nullable; `1` or `2`; **only accepted when `level` is 2** — every other unit inherits it |
| `manager_id`  | integer | optional, nullable; must be an existing, **non‑deleted employee**       |

**Messages:** index `تم جلب الوحدات التنظيمية.` · show `تم جلب الوحدة التنظيمية.` · create `تم إنشاء الوحدة التنظيمية.` · update `تم تحديث الوحدة التنظيمية.` · delete `تم حذف الوحدة التنظيمية.`

**Errors**

- `422` — field/hierarchy violations, e.g. missing name `اسم الوحدة التنظيمية مطلوب.` · second root `يوجد بالفعل وحدة جذر (الإدارة العامة) في هيكل الشركة، ولا يمكن إنشاء أكثر من جذر واحد.` · wrong child tier `الوحدة التابعة لـ… يجب أن تكون … (المستوى …).` (under a division both allowed tiers are named: `… قسم (المستوى 3) أو مكتب (المستوى 4).`) · ⚙️ 2026-12-08, a level change that strands the units under it `لا يمكن تغيير مستوى الوحدة إلى … لأن تحتها وحدات من مستوى …، ولا تتبع هذه الوحداتُ ….` · nothing under the deepest tier `لا يمكن إضافة وحدات فرعية تحت مكتب لأنها أدنى مستوى في هيكل الشركة.` · sector on a non‑division `الجهة تُحدَّد على مستوى إدارة (المستوى 2) فقط؛ الوحدات الأدنى ترث جهتها من الوحدة الأعلى.` · deleted/missing parent `الوحدة التنظيمية الأصل غير موجودة أو تم حذفها.` · cycle `لا يمكن نقل الوحدة التنظيمية لتصبح تابعة لإحدى الوحدات الفرعية التابعة لها.` · unknown manager `المدير المحدد غير موجود.` · ⚙️ 2026-11-22, **one unit per manager** (documents round D27.1): naming as manager someone who already manages another unit, active or not, `هذا الموظف مدير لوحدة «…» بالفعل، ولا يدير الموظف أكثر من وحدة واحدة.` (the unit they manage is named). Only a naming is checked: a unit already breaking the rule, from before it, saves its other edits. `php artisan departments:managers-of-several` lists such people
- `409` — deleting the **root**: `لا يمكن حذف الإدارة العامة، فهي الوحدة الجذر لهيكل الشركة.`
- `409` — deleting a unit that still has live children: `لا يمكن حذف وحدة تنظيمية تحتوي على وحدات فرعية. الرجاء نقل أو حذف الوحدات الفرعية أولًا.`
- `422` on `manager_id` ⚙️ 2026-12-31 — an employee whose service is ending: `لا يمكن تعيين هذا الموظف مديراً لوحدة الآن. راجع الموارد البشرية.` It never says why; show it as it is. And one who has left: `انتهت خدمة هذا الموظف، فلا يُعيَّن مديراً لوحدة.` A deleted unit restored after its manager left comes back with none.

> Deletes are **soft**: the unit disappears from all lists but its row (and audit history) survives. A soft‑deleted unit cannot be a parent, cannot be assigned to employees, and its `code` is freed for reuse.

---

## 8. HR

Base path `/api/hr`. **Protected.** Four resources: employees, the job-title
catalogue, posting history, and warnings.

### ⚠️ 8.0 Breaking changes — Batch 2 (2026-09-13)

**Every client that reads an employee must be updated.** The employees table was
restructured before the company's real staff are imported — the last release in
which that was a migration rather than a data migration.

| Was | Is now | Why |
| --- | --- | --- |
| `name` | `first_name`, `middle_name`, `last_name` + read-only `full_name` | The company records الاسم الثلاثي. Storing parts *and* a joined string is two columns for one fact |
| `job_title` (string) | `job_title_id` (FK) + embedded `job_title` object | Titles are a governed, company-wide catalogue |
| `salary` | **removed** | For most staff pay is *computed* from criteria, not stored. The negotiated track uses `agreed_salary` |
| `status: "active"` | `status: 1` + `status_label: "نشط"` | Matches `level` / `level_label` on departments. `inactive` is now **`موقوف` (suspended)** |

**Migration notes for the frontend**

1. Replace any `employee.name` read with `employee.full_name`; use the three
   parts in forms.
2. `POST` and `PUT` now require `first_name`, `middle_name`, `last_name` and
   `gender` on create.
3. Every enum field ships as `{field}` (int) plus `{field}_label` (Arabic).
   Render the label, filter on the int, and never keep your own copy of the
   mapping.
4. `GET /api/auth/me` and `/api/auth/users` still return `name` — that key is an
   *account's* display name and is unchanged. Only the employee resource split.

### 8.1 Employees

**Employee object** (a requester holding **both** field-level permissions)

```json
{
  "id": 1,
  "employee_number": "582974643",

  "first_name": "سامر",
  "middle_name": "خالد",
  "last_name": "الحلبي",
  "mother_name": "فاطمة",
  "nickname": "أبو عبد الرحمن",
  "full_name": "سامر خالد الحلبي",
  "national_id": "1098765432",

  "gender": 1,
  "gender_label": "ذكر",
  "birth_date": "1990-04-12",
  "birth_place": "حلب",
  "origin_governorate": 3,
  "origin_governorate_label": "حلب",
  "residence_governorate": 3,
  "residence_governorate_label": "حلب",
  "nationality": "سوري",
  "second_nationality": null,

  "marital_status": 2,
  "marital_status_label": "متزوج",
  "wives_count": 1,
  "sons_count": 2,
  "daughters_count": 1,
  "children_count": 3,

  "phone": "+963900000000",
  "phone_secondary": null,
  "email": "samer@example.com",
  "address": "حلب - الفرقان",

  "did_military_service": true,
  "military_discharge_date": "2014-06-01",

  "education_level": 11,
  "education_level_label": "كلية",
  "qualification": "كلية هندسة مدنية",
  "specialization": "إنشاءات",
  "is_graduated": true,
  "graduation_date": "2013-07-01",

  "department_id": 2,
  "department": { "id": 2, "name": "الإدارة الهندسية", "level": 2 },
  "job_title_id": 7,
  "job_title": { "id": 7, "name": "مهندس مدني" },
  "manager": { "id": 12, "full_name": "سامر خليل", "employee_number": "E-0012" },
  "employment_type": 1,
  "employment_type_label": "متعاقد",
  "workplace": "مجبل الإسفلت",
  "hire_date": "2026-01-15",
  "termination_date": null,
  "status": 1,
  "status_label": "نشط",

  "activity_type": 1,
  "activity_type_label": "هندسي",
  "organizational_grade": 3,
  "experience_level": 2,
  "engineering_rank": 6,
  "engineering_rank_label": "ممارس",
  "industrial_experience_years": null,
  "has_hazard_pay": true,
  "has_scarcity_pay": false,
  "has_dual_role_pay": false,
  "distinction_grade": null,
  "salary_mode": 1,
  "salary_mode_label": "نظام رواتب",
  "agreed_salary": null,
  "sham_cash_account": "1234567890123456",
  "payroll_location": "مكتب رئيسي - هندسي",

  "created_at": "2026-09-13T10:00:00+03:00",
  "updated_at": "2026-09-13T10:00:00+03:00"
}
```

🆕 **`manager` is the employee's manager, and there is no other.** Same
`{ id, full_name, employee_number }` shape as the other embeds, and **`null`,
never absent** — null means the top of the tree (المدير العام reports to nobody)
or an employee with no unit, not a missing value. Bind "المدير المباشر" to this.

**It is resolved, not stored.** The server walks the org tree on every read: the
employee's own unit's `manager_id`, then up past any vacant post, stopping at
المدير العام. So it changes by itself when a unit gets a new head or an employee
is moved — there is nothing to keep in step and nothing to write.

> ⚠️ **REMOVED 2026-09-24: `direct_manager_id` and `direct_manager`.** They
> existed to record an employee reporting outside their unit head, and the
> company has no such case — so the pair is gone from the payload, and
> `direct_manager_id` is **no longer accepted** on create or update. If your
> edit form has a manager picker, **delete it**: a manager is not a property of
> a person here, it is a consequence of which unit they are in. Move someone by
> changing `department_id`; change who runs a unit through
> `PUT /api/departments/{id}` and its `manager_id`.

**Field-level gating.** Gated keys are **absent entirely**, never `null` — an
absent key says "you may not see this", a null would say "this employee has no
national id". The embedded `department`, `job_title` and `manager` objects are
the mirror image: always present, `null` when there is nothing to name, and never
gated — a name and a staff number are not sensitive fields.

| Permission | Gates |
| --- | --- |
| `hr.employees.viewIdentity` | `national_id` |
| `hr.employees.viewSalary` | `salary_mode(_label)`, `agreed_salary`, `sham_cash_account`, `payroll_location`, **and every classification axis**: `activity_type(_label)`, `organizational_grade`, `experience_level`, `engineering_rank(_label)`, `industrial_experience_years`, `has_hazard_pay`, `has_scarcity_pay`, `has_dual_role_pay`, `distinction_grade` |

> **Why the axes are gated with the amount:** they are the inputs the salary is
> computed from. Publishing them while hiding the result would let anyone with
> the rate table reconstruct the pay to within a rounding error.

Both gates behave identically on the list and single endpoints.

| Method & path | Permission | Notes |
| --- | --- | --- |
| `GET /api/hr/employees` | `hr.employees.view` | Paginated. Filters + sort below |
| `POST /api/hr/employees` | `hr.employees.create` | 201 on success — **also creates the employee's account** and returns its temporary password once (below) |
| `GET /api/hr/employees/export` | `hr.employees.view` | ⚙️ *2027-01-02:* the same list in Excel (§8.12) |
| `GET /api/hr/employees/{employee}` | `hr.employees.view` | Single resource |
| `PUT\|PATCH /api/hr/employees/{employee}` | `hr.employees.update` | Partial update |
| `DELETE /api/hr/employees/{employee}` | `hr.employees.delete` | 200 (**soft** delete; frees the `employee_number`, which becomes `<number>-deleted-<id>`, so a wrong one can be re-added — K2) |

⚙️ **Row scope (GAP-3, 2026-09-24).** Holding the permission is no longer the
whole answer: each grant carries a scope (§5.4), and the scope of the grant that
carries **that** permission decides which employees it reaches.

- **The list is filtered, not refused.** A division head sees their subtree, and
  `meta.total` counts only what they can page through.
- **A single employee outside the caller's scope answers `403`** —
  `هذا الموظف خارج نطاق صلاحياتك.` This is deliberately 403 and not 404
  (START_HERE §9, decision 19). The same applies to update, delete, and the
  nested `assignments` and `warnings` routes; a warning is in scope when its
  employee is (`هذا الإنذار يخص موظفًا خارج نطاق صلاحياتك.`).
- **Where a person is put must be in scope too.** Creating an employee, or
  changing `department_id` through update or a recorded posting, into a unit
  outside the caller's scope answers `403` —
  `لا يمكنك إسناد موظف إلى وحدة تنظيمية خارج نطاق صلاحياتك.`
- **An employee with no unit is visible only to a company-wide grant.**
- **Pay and identity are gated per row too.** The pay block and `national_id`
  appear only on rows the caller's `viewSalary` / `viewIdentity` grant reaches —
  a company-wide `view` beside a section-scoped `viewSalary` lists everyone and
  shows pay for that section only. Writing those fields follows the same rule
  (422 naming the field), and a transfer must stay inside the grant on both
  ends.
- **The audit trail's before/after values** for a record type need that type's
  permissions held **company-wide**, because the trail itself is not scoped.
- The `manager` embed is **not** scoped: a section head still sees who their
  own manager is, even though that person sits outside their subtree.
- `super_admin` is unaffected.

**List query parameters**

| Param | Type | Notes |
| --- | --- | --- |
| `status` | int | `1` نشط · `2` موقوف · `3` منتهي الخدمة |
| `department_id` | int | must exist and not be deleted |
| `job_title_id` | int | must exist and not be deleted |
| `activity_type` | int | 1–5. ⚙️ **Gated by `hr.employees.viewSalary` (2026-09-26)** — it is a pay input, and a filter reads it. Without the permission: **422** on `activity_type` (`لا تملك صلاحية التصفية حسب حقول الرواتب ومعاييرها.`). With it over some units only: the rows are limited to those units, as with every other scoped read (see Row scope below) |
| `with_sub_units` | boolean | ⚙️ *2027-01-02:* with `department_id`, the units under it too. Off when not sent: the pickers ask for one unit |
| `employed` | boolean | ⚙️ *2027-01-02:* `1` the current employees, نشط and موقوف; `0` is no filter |
| `employment_type` | int | ⚙️ *2027-01-02:* 1–4 (§8.5) |
| `hired_from` / `hired_to` | date | ⚙️ *2027-01-02:* `YYYY-MM-DD`, both ends included; one alone is accepted. For someone who came back it is the day they returned |
| `search` | string | matches any name part or `employee_number` |
| `has_account` | boolean | ⚙️ *2026-12-01:* `1` only employees with an **active**, not deleted, user account (who can sign in); `0` only those without one (none, disabled, or deleted). Used by the dashboard's pickers for a document's recipient and a reassigned approver, since the server refuses anyone who cannot act. Any other value → 422 «قيمة تصفية الحساب غير صحيحة.» |
| `sort` | string | `employee_number`, `first_name`, `last_name`, `hire_date`, `created_at`; prefix `-` for descending |

⚠️ An unknown `sort` or an invalid filter is a **422**, not a silent fallback —
quietly ignoring one returns a correct-looking page of the wrong rows.
(`per_page` is the exception: it is clamped to 1–100 rather than rejected.)

**Request body (create / update).** Fields are `sometimes` unless marked
required; required applies on create only.

| Field | Type | Rules |
| --- | --- | --- |
| `first_name` / `middle_name` / `last_name` | string | **required on create**, max 255 |
| `gender` | int | **required on create**, `1` ذكر · `2` أنثى |
| `employee_number` | string | ⚙️ *2026-10-24:* **the person's Kobo id** — required on create, digits with no leading zero (1–20), unique (deleted employees included): «رقم كوبو مطلوب.» · «رقم كوبو يتكوّن من أرقام فقط.» · «رقم كوبو مستخدم لموظف آخر.». **Never changes**: on update, a different value → 422 «لا يمكن تغيير الرقم الوظيفي بعد إنشائه.»; the same value is accepted. Nothing generates it any more |
| `national_id` | string | optional, nullable, max 50, unique |
| `mother_name` | string | optional, nullable, max 255 |
| `nickname` | string | optional, nullable, max 100 — اللقب, the kunya (`أبو عبد الرحمن`). Added 2026-10-14; not gated |
| `birth_date` | date | optional, nullable, must be before today |
| `birth_place` | string | optional, nullable, max 255 |
| `origin_governorate` / `residence_governorate` | int | optional, nullable, 1–14 |
| `nationality` / `second_nationality` | string | optional, max 60 (`nationality` defaults to `سوري`) |
| `marital_status` | int | optional, nullable, `1` عازب · `2` متزوج · `3` مطلق · `4` أرمل |
| `wives_count` | int | optional, 0–4 — **only for a married employee** |
| `sons_count` / `daughters_count` | int | optional, 0–50. `children_count` is derived and read-only |
| `phone` / `phone_secondary` | string | optional, nullable, max 50 |
| `email` | string | optional, nullable, email, max 255 |
| `address` | string | optional, nullable, max 255 (⚙️ 2026-12-31: it said 1000, which the column never held, so a longer one was a **500**) |
| `did_military_service` | bool | optional, nullable |
| `military_discharge_date` | date | optional, nullable |
| `education_level` | int | optional, nullable, 1–13 (see §8.5) |
| `qualification` / `specialization` | string | optional, nullable, max 255 |
| `is_graduated` | bool | optional, nullable |
| `graduation_date` | date | optional, nullable |
| `activity_type` | int | optional, nullable, 1–5 |
| `organizational_grade` | int | optional, nullable, **1–5** |
| `experience_level` | int | optional, nullable, **1–5** |
| `engineering_rank` | int | optional, nullable, one of the values in §8.5 (1–8, 10–13) — **only when `activity_type` = 1 (هندسي)** |
| `industrial_experience_years` | int | optional, nullable, 0–60 — **only when `activity_type` = 2 (صناعي)** |
| `has_hazard_pay` / `has_scarcity_pay` / `has_dual_role_pay` | bool | optional |
| `distinction_grade` | int | optional, nullable, 0–255 |
| `department_id` | int | optional, nullable, existing **non-deleted** department |
| `job_title_id` | int | optional, nullable, existing **non-deleted** title |
| `employment_type` | int | optional, nullable, `1` متعاقد · `2` يحتاج تثبيت · `3` جماعة · `4` مثبت |
| `workplace` | string | optional, nullable, max 255 |
| `hire_date` | date | optional, nullable. **Correcting it moves the opening تعيين posting with it** (see below) |
| `termination_date` | date | ⚙️ **2026-12-31, read here and written under §8.10.** Its present value is accepted, so a client may send the whole record back; any other is a **422** (see below) |
| `status` | int | optional, 1–3. ⚙️ 2026-12-31: on update neither to nor from `3` منتهي الخدمة (see below); on create `3` is still accepted, for an old employee |
| `sham_cash_account` | string | optional, nullable, **exactly 16 digits**, unique |
| `payroll_location` | string | optional, nullable, max 150 — مكان الراتب, the payroll cost centre (`الآليات الثقيلة`, `مكتب رئيسي - هندسي`, a project site). Added 2026-10-14. **Read and write need `hr.employees.viewSalary`** |
| `salary_mode` | int | optional, `1` نظام رواتب (default) · `2` إتفاق |
| `agreed_salary` | numeric | **required when `salary_mode` = 2, must be absent/null when = 1** |

⚠️ **⚙️ Changed 2026-12-31: a service no longer ends from this form** (§8.10). A
client that offers `3` منتهي الخدمة among the statuses, or lets the last day be
edited, must stop doing so. What it gets otherwise:

| Sent | **422** |
| --- | --- |
| `status: 3` for someone who has not left | `status`: `تُنهى الخدمة من «إنهاء الخدمة».` |
| `status` `1` or `2` for someone who has | `status`: `يُعاد الموظف إلى العمل من «إعادة إلى العمل» في سجله.` (§8.10) |
| another `termination_date`, on create too | `termination_date`: `يُسجَّل آخر يوم عمل من «إنهاء الخدمة».` |

One exception: `termination_date: null` clears a last day the old form left on
someone who is still employed, unless an approved end of service wrote it.

⚠️ **`termination_date` is absent from one's own record**, here and in
`GET /api/me/profile`, for everyone and the administrator too. Read a missing key
as «not shown», not as `null`; and leave it out when saving, since on one's own
record any value but `null` is refused.

⚙️ **`DELETE` on one's own record is 403** «لا يمكنك حذف سجلك.» (2026-12-31), and
**409** «أُلغِ إنهاء خدمته أولاً، ثم احذف السجل.» on someone whose service is ending, and ⚙️ (2027-01-02)
**409** «لديه عهدة لم تُعَد. سجّل إعادتها أولاً، ثم احذف السجل.» on someone who still has custody (§25).

**`hire_date` and the posting history (2026-09-28, GAP-19).** The opening
تعيين posting is dated from the hire, so a corrected `hire_date` **moves that
posting's `from_date` with it** — earlier or later, open or already closed. The
move is audited on the posting. It is a **422 on `hire_date`** when the history
cannot follow:

- the new date is after the opening posting's own end (the person has been
  transferred since) — a correction that deep is made on the assignments
  history: `لا يمكن نقل تاريخ التعيين إلى ما بعد نهاية التعيين الأول (…)…`
- the first posting is not a تعيين (hired with no unit, placed later) and the
  new date falls after it: `لا يمكن أن يكون تاريخ التعيين بعد بداية أول تعيين مسجّل للموظف (…).`

⚙️ **After a return to work (§8.10) `hire_date` is the return date**, and the
posting that follows it is the return's; the first period no longer changes from
here. It stays after that period's last day — `تاريخ التعيين يجب أن يكون بعد آخر يوم من فترة العمل السابقة (2026-03-31).`
— and may not be emptied: `تاريخ العودة إلى العمل مطلوب.` The first hire date is
`first_hired_on` of `GET …/periods`. For someone who has left, a corrected
`hire_date` moves the `starts_on` of the record that closed their service.

**Cross-field rules (422).** These are enforced for every writer, not just HTTP:

- `الرتبة الهندسية تُحدَّد للموظفين ذوي النشاط الهندسي فقط.`
- `سنوات الخبرة الصناعية تُحدَّد للموظفين ذوي النشاط الصناعي فقط.`
- `الراتب المتفق عليه مطلوب عندما يكون نظام الراتب «إتفاق».`
- `لا يجوز تحديد راتب متفق عليه ضمن «نظام الرواتب»؛ الراتب يُحتسب من المعايير.`
- `عدد الزوجات يُحدَّد للموظف المتزوج فقط.`
- `تاريخ انتهاء العمل لا يمكن أن يسبق تاريخ التعيين.`
- `رقم الشام كاش يجب أن يتكون من 16 رقماً.`

⚙️ **Every employee added here gets an account (2026-10-24,
`EMPLOYEE_ACCOUNT_ON_CREATE_DESIGN.md`).** The create makes the account in the
same transaction — linked to the employee, no email, no role,
`must_change_password: true` — and the `201` carries it beside `data`:

```json
"account": { "user_id": 98, "login": "582974643", "temporary_password": "k7mq2xbr9t" }
```

`temporary_password` is 10 characters from `abcdefghjkmnpqrstuvwxyz23456789` and
**this response is the only place it ever appears** — stored as a hash, never
logged or audited. Lost → an administrator sets a new one (`PUT
/api/auth/users/{user}`). An employee created as منتهي الخدمة (`status: 3`) gets
a **disabled** account and `temporary_password: null`.

**Messages:** index `تم جلب الموظفين.` · show `تم جلب بيانات الموظف.` · create `تم إنشاء الموظف وحساب دخوله.` · update `تم تحديث بيانات الموظف.` · delete `تم حذف الموظف.`

> Deletes are **soft**: identity, history and audit trail survive. A linked user
> account keeps its `employee_id`, but the account's `name` resolves to `null`
> while the employee is deleted.

### 8.2 Job titles — دليل المسميات الوظيفية

**One shared, company-wide catalogue.** `name` is unique on its own and there is
**no `department_id`**: `محاسب` is a single row with a single job description
whichever divisions employ accountants. "Which divisions use this title?" is
answered by filtering employees on `job_title_id`.

```json
{
  "id": 7,
  "name": "مهندس مدني",
  "default_organizational_grade": 3,
  "default_activity_type": 1,
  "default_activity_type_label": "هندسي",
  "is_described": false,
  "description": null,
  "is_active": true,
  "created_at": "2026-09-13T10:00:00+03:00",
  "updated_at": "2026-09-13T10:00:00+03:00"
}
```

The two `default_*` values are **suggestions** that pre-fill the employee form,
not constraints: a section head and a division head can hold one title at
different grades, so the employee's own columns remain the fact.

| Method & path | Permission | Notes |
| --- | --- | --- |
| `GET /api/hr/job-titles` | `hr.job_titles.view` | Paginated, ordered by name. `?search=`, `?is_described=`, `?is_active=`, `?sort=name\|-name\|created_at\|-created_at` |
| `POST /api/hr/job-titles` | `hr.job_titles.create` | 201 |
| `GET /api/hr/job-titles/{jobTitle}` | `hr.job_titles.view` | |
| `PUT\|PATCH /api/hr/job-titles/{jobTitle}` | `hr.job_titles.update` | |
| `DELETE /api/hr/job-titles/{jobTitle}` | `hr.job_titles.delete` | 200, **soft** delete — **409** if held |

The boolean filters accept `1`/`0`, `true`/`false`, `yes`/`no`, `on`/`off`, in
any case. Anything else is a **422** — as is an unknown `sort` — never a silent
fallback: a filter that is quietly ignored returns a correct-looking page of the
wrong rows.

⚠️ **`409 Conflict`** — `لا يمكن حذف المسمى الوظيفي لأنه مرتبط بموظفين أو بسجلات تعيين.`
A title is undeletable while anyone holds it **or ever held it**, because a
historical posting that cannot resolve its title cannot explain the payslip
computed from it.

⚠️ **A deleted title keeps its name reserved.** The unique index counts
soft-deleted rows, so `محاسب` cannot be recreated until the old row is
force-deleted. Same trade-off as `users.email`.

`?is_described=0` is قسم التحليل والتوصيف's worklist: the titles still awaiting
a job description.

### 8.3 Posting history — سجل التعيين

One employee's placements over time. The row with `to_date: null` is the current
one; the earliest row is their initial posting.

```json
{
  "id": 12,
  "employee_id": 1,
  "department_id": 2,
  "department": { "id": 2, "name": "الإدارة الهندسية" },
  "job_title_id": 7,
  "job_title": { "id": 7, "name": "مهندس مدني" },
  "organizational_grade": 3,
  "from_date": "2026-06-01",
  "to_date": null,
  "is_current": true,
  "reason": 3,
  "reason_label": "ترقية",
  "legacy_workplace": null,
  "legacy_manager_name": null,
  "legacy_job_title": null,
  "notes": "قرار رقم 41",
  "created_at": "2026-09-13T10:00:00+03:00"
}
```

| Method & path | Permission | Notes |
| --- | --- | --- |
| `GET /api/hr/employees/{employee}/assignments` | `hr.assignments.view` | Paginated, newest first |
| `POST /api/hr/employees/{employee}/assignments` | `hr.assignments.create` | 201 — records a transfer |

⚠️ **There is no update and no delete, and no permission that could reach one.**
The history is append-only: a posting recorded wrongly is corrected by recording
the correction, the way a ledger is. Editing last year's posting would change
what a payslip was computed against, with no trace of the original.

**Request body**

| Field | Type | Rules |
| --- | --- | --- |
| `from_date` | date | **required**, may be back-dated, **may not be in the future**, **nor before the employee's `hire_date`** (422 `تاريخ بدء التعيين لا يمكن أن يسبق تاريخ تعيين الموظف (…).`, 2026-09-28) |
| `reason` | int | **required, no default** — `1` تعيين · `2` نقل داخلي · `3` ترقية · `4` تعديل مسمى وظيفي · `5` إعادة هيكلة · `6` إنهاء عمل |
| `department_id` | int | optional, nullable, existing non-deleted — **omit to carry forward** |
| `job_title_id` | int | optional, nullable, existing non-deleted — **omit to carry forward** |
| `organizational_grade` | int | optional, nullable, 1–5 — **omit to carry forward**. **Must be absent** unless the caller's `hr.employees.viewSalary` reaches the employee's unit, and the new unit too if `department_id` is sent (422 `لا تملك صلاحية تعديل حقول الرواتب ومعاييرها.`) |
| `notes` | string | optional, nullable, max 2000 |

⚠️ **An omitted field carries forward; an explicit `null` clears it.** These are
different instructions and they behave differently. A promotion states only the
new grade and a تعديل مسمى only the new title — neither restates the department,
and neither should un-assign the person from it. Send `"department_id": null`
only when you actually mean "no unit".

**What recording a posting does**, in one transaction: closes the current posting
**the day before** the new one starts (so "which unit were they in on date D?"
has exactly one answer), opens the new one, and updates the employee's
`department_id` / `job_title_id` / `organizational_grade` to match. A posting
dated on or before the current one's start is treated as an **amendment** and
updates it in place rather than stacking a zero-length row in front of it.

> The reverse also holds: changing `department_id`, `job_title_id` or
> `organizational_grade` through `PUT /api/hr/employees/{employee}` records the
> transfer automatically, with `reason: 2 (نقل داخلي)`, closing the outgoing
> posting the day before in exactly the same way. Use this endpoint when you
> know the real reason or the real date.

**Messages:** index `تم جلب سجل التعيين.` · create `تم تسجيل التعيين.`

### 8.4 Warnings — الإنذارات

```json
{
  "id": 4,
  "employee_id": 1,
  "type": "تأخر متكرر",
  "warning_type_id": 1,
  "warning_type": { "id": 1, "name": "تأخر متكرر", "criterion": 1, "criterion_label": "الدوام" },
  "number": "W-2026-14",
  "issued_on": "2026-04-01",
  "sequence": 2,
  "issued_by": 9,
  "issuer": { "id": 9, "full_name": "سامر خالد الحلبي", "employee_number": "E-0009" },
  "notes": "إنذار ثانٍ.",
  "created_at": "2026-09-13T10:00:00+03:00",
  "updated_at": "2026-09-13T10:00:00+03:00"
}
```

🆕 `issuer` now carries `employee_number` as well as `{ id, full_name }`, so an
embedded person has the same three keys here as everywhere else
([Embedded objects](#embedded-objects-an-fk-and-the-thing-it-points-at)).
Purely additive — nothing was removed or renamed. It is `null` when no issuer is
recorded.

`sequence` is **computed, not stored** — it is this warning's position in the
employee's sequence, counted from the live rows. Withdrawing warning #2 of 3
renumbers the third to #2; filing a back-dated one puts it in its rightful place.
Do not send it.

| Method & path | Permission | Notes |
| --- | --- | --- |
| `GET /api/hr/employees/{employee}/warnings` | `hr.warnings.view` | Paginated, newest first |
| `POST /api/hr/employees/{employee}/warnings` | `hr.warnings.create` | 201 |
| `PUT\|PATCH /api/hr/warnings/{warning}` | `hr.warnings.update` | **Not** nested — the row's employee is fixed by its FK |
| `DELETE /api/hr/warnings/{warning}` | `hr.warnings.delete` | 200, **soft** delete (withdrawn ≠ never happened) |

| Field | Type | Rules |
| --- | --- | --- |
| `warning_type_id` | int | **required on create** — an active type of HR's list, below |
| `type` | string | **refused on create** («يُختار نوع الإنذار من القائمة.»): the type's name fills it. On update, max 255 |
| `issued_on` | date | **required on create**, **may not be in the future** |
| `number` | string | optional, nullable, max 50 — رقم كتاب الإنذار |
| `issued_by` | int | optional, nullable — an **employee** id (a manager may have no login) |
| `notes` | string | optional, nullable, max 5000 |

**Messages:** index `تم جلب الإنذارات.` · create `تم تسجيل الإنذار.` · update `تم تحديث الإنذار.` · delete `تم حذف الإنذار.`

#### Warning types — أنواع الإنذارات

⚙️ **New 2026-12-16** (evaluation piece 1). HR's list, each type tied to the one
evaluation criterion it is evidence for: `criterion` `1` الدوام · `2` السلوك ·
`3` السلامة.

| Method & path | Permission | Notes |
| --- | --- | --- |
| `GET /api/hr/warning-types` | any signed-in user | A bare list; `?active=1` for the form |
| `POST /api/hr/warning-types` | `hr.warning_types.manage` | `name` (max 100, unique), `criterion` — 201 «تم إنشاء نوع الإنذار.» |
| `PATCH /api/hr/warning-types/{id}` | `hr.warning_types.manage` | `name`, `criterion`, `is_active` — «تم تعديل نوع الإنذار.» |
| `DELETE /api/hr/warning-types/{id}` | `hr.warning_types.manage` | «تم حذف نوع الإنذار.», or — once a warning was issued under it — retired: «نوع الإنذار مستخدم، فتم إيقافه بدلاً من حذفه.» |

A row: `{ "id", "name", "criterion", "criterion_label", "is_active" }`.

- **With `warning_type_id`**, the warning's `type` is filled with the type's name
  that day, and keeps it if HR renames the type later.
- ⚙️ **Compulsory since 2026-12-18** (the dashboard's form has the list). Before
  then a warning could be issued with free text alone; those stay
  **unclassified** (`warning_type: null`), may still be edited so, and a cycle's
  readiness (§23.2) lists them. Classify one by `PATCH`ing `warning_type_id`; its
  text stays. Changing a type already chosen changes `type` with it.
- A retired type cannot be chosen anew: **422** «نوع الإنذار موقوف.»; a warning
  already carrying it may be edited.

### 8.5 Enum reference

Every enum below ships as an int with a matching `_label`. Render the label,
filter on the int.

| Enum | Values |
| --- | --- |
| `gender` | 1 ذكر · 2 أنثى |
| `marital_status` | 1 عازب · 2 متزوج · 3 مطلق · 4 أرمل |
| `status` | 1 نشط · 2 موقوف · 3 منتهي الخدمة |
| `employment_type` | 1 متعاقد · 2 يحتاج تثبيت · 3 جماعة · 4 مثبت |
| `salary_mode` | 1 نظام رواتب · 2 إتفاق |
| `activity_type` | 1 هندسي · 2 صناعي · 3 إداري · 4 مالي · 5 أمني |
| `education_level` | 1 لا يوجد · 2 ابتدائي · 3 تاسع · 4 بكالوريا · 5 سنة 1 · 6 سنة 2 · 7 معهد · 8 سنة 3 · 9 سنة 4 · 10 سنة 5 · 11 كلية · 12 ماجستير · 13 دكتوراه |
| `engineering_rank` | **in pay order:** 1 لا يوجد · 2 متدرب · 3 مراقب فني · 4 مساعد مهندس · 5 مشارك · 10 مشارك1 · 11 مشارك2 · 12 مشارك3 · 13 مشارك4 · 6 ممارس · 7 رأي · 8 استشاري |
| `governorate` | 1 دمشق · 2 ريف دمشق · 3 حلب · 4 حمص · 5 حماة · 6 اللاذقية · 7 طرطوس · 8 إدلب · 9 درعا · 10 السويداء · 11 القنيطرة · 12 دير الزور · 13 الرقة · 14 الحسكة |
| `reason` (assignments) | 1 تعيين · 2 نقل داخلي · 3 ترقية · 4 تعديل مسمى وظيفي · 5 إعادة هيكلة · 6 إنهاء عمل |

`education_level` is an **ordered scale** — the int ascends with attainment,
so `>=` comparisons are meaningful. ⚠️ The int is an ORDER, not an amount: سنة 4،
سنة 5 and كلية are three distinct rungs carrying one identical pay value. Never
compute pay from a case number.

⚠️ **`engineering_rank` is NOT ordered by its int since 2026-10-14.** مشارك1–4
were approved and added as 10–13, between مشارك (5) and ممارس (6); ركن (9) was
retired. Every other rank kept its number, so the int is an identity only: show
the ranks in the order listed above (the server's options list is in that
order), and never compare them with `>` / `<`. 9 is never reused — an old audit
row holding it reads as unknown.

### 8.6 Filed documents — وثائق الموظف

⚙️ **New 2026-11-26** (documents piece 4); **2026-12-29** (the employee file)
HR adds, corrects and removes papers here, and identity papers have their own
gate. The files on an employee's record: what the intake form and the import
put there, every document sent to the employee once they answer (§20.17) — a
signed one files its **printed copy**, a refused one the **copy as sent** —
what HR adds, and what the employee sends once HR accepts it (§8.7).

```
GET    /api/hr/employees/{employee}/filed-documents?page=&per_page=&previous=
GET    /api/hr/employees/{employee}/filed-documents/{document}/file
POST   /api/hr/employees/{employee}/filed-documents               multipart/form-data
PATCH  /api/hr/employees/{employee}/filed-documents/{document}
DELETE /api/hr/employees/{employee}/filed-documents/{document}
```

**Reading** needs `hr.employees.view` and the caller's row scope over the
employee (`can:view,employee`): outside it **403** «هذا الموظف خارج نطاق
صلاحياتك.» The list is **newest first** (`issued_at`, then id), paginated like
every list, and shows the **current** papers. `?previous=1` shows instead the
ones they replaced; that, and the file of a previous copy, needs
`hr.papers.manage` over the employee, else **403**.

```json
{
  "id": 88,
  "type": { "value": 13, "label": "جواز السفر" },
  "title": "جواز السفر", "issuer": "الهجرة والجوازات",
  "issued_at": "2026-11-25", "expires_at": "2027-01-10",
  "expiry": "expiring", "previous": false, "manageable": true,
  "original_name": "passport.pdf", "mime_type": "application/pdf", "size_bytes": 48211,
  "document": null, "refused_label": null
}
```

| Key | |
|---|---|
| `issuer`, `issued_at`, `expires_at` | may be `null` |
| `expiry` | `expired` from the day **after** `expires_at` (a paper is valid through it) · `expiring` for the 30 days up to and including it · else `null`. Always `null` on a previous copy. Company date |
| `previous` | whether another paper replaced it |
| `manageable` | whether `PATCH` and `DELETE` apply: `false` for what the documents module filed and for the personal photo. It says nothing of the caller's permission |
| `document` | the sent document it files, `{ id, status, refused, refusal_reason }`, or `null`. `refusal_reason` only on a refused one |
| `refused_label` | «مرفوض» on a refused row, else `null` |

The path on disk is never shown. **200** message «تم جلب وثائق الموظف.»

**Who reads which type.** Seven types read only for a caller whose grant
**reaches that employee's unit**:

| Needs | Types |
|---|---|
| `hr.employees.viewSalary` | `4` صورة حساب الشام كاش, `7` عقد العمل, `9` قرار تعيين, `10` قرار ترقية |
| `hr.employees.viewIdentity` | `1`, `2` صورة الهوية, `13` جواز السفر |

> ⚠️ **Changed 2026-12-29.** The two ID images used to read for anyone who read
> the record. They now need `viewIdentity`, as `national_id` does. A user
> without it sees a shorter list; that is not an error.

For anyone else **the list leaves those rows out** (before paging, so totals do
not leak them) and their file answers **403** «لا تملك صلاحية الاطلاع على هذه
الوثيقة.», whatever id is guessed. The system administrator reads all. Another
employee's row, or a removed one, is **404**.

`GET …/file` streams the file **inline**, `Content-Type` from the row,
`Cache-Control: private, no-store`; **404** when the file is gone.

**Types** (`type.value`): `1` صورة الهوية - الوجه · `2` صورة الهوية - الظهر ·
`3` الشهادة العلمية · `4` صورة حساب الشام كاش · `5` الصورة الشخصية · `6`
السيرة الذاتية · `7` عقد العمل · `8` أخرى · `9` قرار تعيين · `10` قرار ترقية ·
`11` شهادة عمل · `12` إنذار · `13` جواز السفر · `14` شهادة خبرة · `15` شهادة
دورة (`13`–`15` new 2026-12-29). `GET /api/hr/paper-requirements` (§8.8) serves
them with what each asks; read them there rather than listing them in the client.

**Writing** needs `hr.papers.manage` over the employee, and the same reach as
reading for the paper's type.

| Field | Rule |
|---|---|
| `file` | `POST` only, required: PDF, JPG or PNG, at most 10 MB |
| `type` | required; any but `5`, the personal photo |
| `title` | at most 255; **required** for `3`, `8`, `14`, `15`, otherwise the type's name is used |
| `issuer` | optional, at most 255 |
| `issued_at` | optional, `YYYY-MM-DD`, not in the future |
| `expires_at` | optional, `YYYY-MM-DD`, not before `issued_at`; a past one is accepted. ⚙️ 2026-12-30 **refused for `7`** عقد العمل (`has_expiry: false`, §8.8): when a contract ends is said in §8.9 |
| `replaces_id` | `POST` only, optional: a current paper of the same type and employee that this one renews. Ignored for the types below |

- **One current copy** for `1`, `2`, `4`, `6`, `13`: a new paper replaces the
  current one by itself. The replaced one becomes a previous copy.
- **`PATCH`** changes only the keys sent; `null` clears one. The file is never
  changed: add the right one and remove the wrong one. When `type` changes, a
  title that is only the old type's name counts as not given, and a date the new
  type does not take is cleared unless sent. A new `expires_at` starts its
  reminders again (§8.8).
- **`DELETE`** takes `reason` (5–1000 characters). The paper leaves the record,
  its file is kept, and the paper it had replaced is current again.

**201** «تمت إضافة الورقة.» · **200** «تم حفظ التعديل.» — both with the row — ·
**200** «أُزيلت الورقة من الملف.»

| Refusal | |
|---|---|
| **403** «أوراقك ترسلها من تطبيق الموظف، ويراجعها شخص آخر.» | the caller's own record, **the administrator's own included** |
| **403** «لا تملك صلاحية على هذا النوع من الأوراق.» | a type the caller does not read, the current or the new one |
| **422** «لا تُعدَّل هذه الورقة من هنا.» | not `manageable` |
| **422** on `type` | «لا تُضاف ورقة من هذا النوع هنا.» · «لا يُغيَّر نوع ورقة لها نسخ سابقة أو أحدث.» · «في الملف ورقة حالية من هذا النوع. أزلها أولاً.» · «هذه نسخة عقد مسجَّل. غيّر نسخة العقد أولاً.» |
| **422** on `expires_at` | «تاريخ نهاية العقد يُسجَّل في العقود، لا على الورقة.» |
| **422** on `title`, `replaces_id` | «اكتب عنواناً يبيّن ما هي الورقة.» · «الورقة المستبدلة يجب أن تكون ورقة حالية من النوع نفسه في ملف الموظف.» |
| **409** «أُزيلت هذه الورقة من الملف.» | someone removed it meanwhile |
| **500** «تعذّر حفظ الملف. حاول مرة أخرى.» | the server could not write the file; nothing changed. §17.5's send too |

### 8.7 Papers employees send — الأوراق المرسلة

⚙️ **New 2026-12-29.** What an employee sends (§17.5) waits here and is **not
on the record** until HR accepts it. All need `hr.papers.manage`.

```
GET  /api/hr/paper-uploads?department_id=&type=&employee_id=&page=&per_page=
GET  /api/hr/paper-uploads/{upload}/file
POST /api/hr/paper-uploads/{upload}/accept
POST /api/hr/paper-uploads/{upload}/reject
```

The list is what **waits**, oldest first: in the caller's scope by the
employee's unit **today**, of the types they read (§8.6), and never their own.
`department_id` includes the units under it.

```json
{
  "id": 31,
  "type": { "value": 14, "label": "شهادة خبرة" },
  "title": "مهندس", "issuer": "شركة", "issued_at": "2020-01-01", "expires_at": null,
  "status": { "value": 1, "label": "بانتظار المراجعة" }, "rejection_reason": null,
  "original_name": "خبرة.pdf", "mime_type": "application/pdf", "size_bytes": 48211,
  "has_file": true, "sent_at": "2026-12-29T09:00:00+03:00",
  "employee": { "id": 5, "employee_number": "1042", "full_name": "…", "department": { "id": 3, "name": "إدارة أ" } }
}
```

**`status`:** `1` بانتظار المراجعة · `2` مقبولة · `3` مرفوضة · `4` مسحوبة.

**Accept** takes §8.6's `type`, `title`, `issuer`, `issued_at`, `expires_at` and
`replaces_id`, **all optional**: what is not sent is as the employee wrote it.
The paper goes on the record over the same file; a one-copy type replaces the
current paper. **200** «قُبلت الورقة وأُضيفت إلى الملف.» with §8.6's row.
**Reject** takes `reason` (5–1000 characters), which the employee reads. **200**
«رُفضت الورقة.» Its file is deleted after 30 days; the row and the reason stay.
Either tells the employee at once.

| Refusal | |
|---|---|
| **409** «سبق البت في هذه الورقة.» | accepted, rejected or withdrawn meanwhile: the first act stands. Read the list again |
| **403** «أوراقك ترسلها من تطبيق الموظف، ويراجعها شخص آخر.» | the caller's own, the administrator's included |
| **403** «لا تملك صلاحية على هذا النوع من الأوراق.» | a type the caller does not read, or a correction to one |
| **403** «هذا الموظف خارج نطاق صلاحياتك.» | the employee is out of scope today |
| **404** | no such upload, its file is gone, or its employee was deleted |

The **file** is served only while the upload waits, **409** after: an accepted
paper is read from the record (§8.6), under the type HR gave it.

### 8.8 Required papers, and who is missing what — الأوراق المطلوبة

⚙️ **New 2026-12-29.** HR says which papers everyone, or some job titles, must
have. Nothing is required until they do.

```
GET /api/hr/paper-requirements
PUT /api/hr/paper-requirements
GET /api/hr/employees/{employee}/required-papers
GET /api/hr/paper-status?department_id=&type=&state=&page=&per_page=
```

All need `hr.papers.manage`. **`PUT` needs it over the whole company**, since
the list is everyone's: **403** «تعديل الأوراق المطلوبة يحتاج صلاحية على الشركة
كلها.» `editable` in the `GET` says whether the caller may.

```json
{
  "requirements": [
    { "type": { "value": 8, "label": "أخرى" }, "for_everyone": false, "job_titles": [{ "id": 4, "name": "سائق" }] },
    { "type": { "value": 13, "label": "جواز السفر" }, "for_everyone": true, "job_titles": [] }
  ],
  "types": [{ "value": 1, "label": "صورة الهوية - الوجه", "needs_title": false, "one_copy": true, "has_expiry": true, "hr_adds": true, "needs": "hr.employees.viewIdentity" }],
  "editable": true
}
```

`types` is every type there is. `needs_title`, `one_copy` and ⚙️ `has_expiry`
(2026-12-30: false for one that takes no `expires_at`) are §8.6's rules;
`hr_adds` is false for one HR never adds or accepts (the personal photo);
`needs` is the permission that reads the type besides this one, or `null`. It is
for the form: which rows and types a caller reaches is still decided per row.

**`PUT` replaces the whole list**: a type left out is no longer required, and an
empty list clears it. The body is
`{"requirements": [{"type": 8, "for_everyone": false, "job_title_ids": [4]}]}`,
each type once; `job_title_ids` is required unless `for_everyone`, and ignored
with it. **200** «تم حفظ الأوراق المطلوبة.» with the same object as the `GET`.
**422** «كل نوع يرد مرة واحدة في القائمة.» · «اختر مسمى وظيفياً واحداً على
الأقل، أو اجعلها للجميع.» · «المسمى الوظيفي المحدد غير موجود أو تم حذفه.»

**One employee's** (`can:managePapers,employee`) is a list of what is required
of them by today's title and rules, by type, without the types the caller does
not read. It is empty for someone who has left:

```json
[{ "type": { "value": 13, "label": "جواز السفر" }, "state": { "value": "missing", "label": "ناقصة" } }]
```

| `state` | |
|---|---|
| `present` موجودة | a current paper of the type, not expired and not refused by the employee |
| `waiting` قيد المراجعة | none valid, and one waits for review — a renewal of an expired one included |
| `expired` منتهية | what there is has expired |
| `missing` ناقصة | nothing |

**`paper-status`** is one row an employee, by name, in the caller's scope, and
**only those with something in one of the four lists**. `missing` and `waiting`
come from the required list; `expired` and `expiring` from every current paper,
required or not. `state` is one of the four and `type` a paper type; both leave
out the employees with nothing left to show, and `state` does not empty the
other three lists.

```json
{
  "employee": { "id": 5, "employee_number": "1042", "full_name": "…", "department": { "id": 3, "name": "إدارة أ" } },
  "missing": [{ "value": 6, "label": "السيرة الذاتية" }],
  "waiting": [],
  "expired": [{ "id": 88, "type": { "value": 13, "label": "جواز السفر" }, "title": "جواز السفر", "expires_at": "2026-12-01" }],
  "expiring": []
}
```

**The morning** (`hr:papers-daily`, 08:00 company time). The employee is told
once when 30 days or less are left (`paper.expiring`) and once when the date
comes (`paper.expired`); a missed morning is made up the next. HR is told on the
mornings one of those concerned a paper they read, with the count of **all**
that stands as `paper-status` shows it (`papers.expiring`), and every morning
papers wait for them (`papers.waiting`). Nobody is reminded of a previous copy, a
removed paper, or someone who has left. No message names a number or a file.

### 8.9 Contracts — عقود الموظفين

⚙️ **New 2026-12-30.** HR records each contract; who ends soon, has ended or has
none is worked out from them when read. **Nothing here stops anyone's work:** a
contract that ends changes no status, no account and no attendance.

```
GET    /api/hr/employees/{employee}/contracts
POST   /api/hr/employees/{employee}/contracts
PATCH  /api/hr/employees/{employee}/contracts/{contract}
DELETE /api/hr/employees/{employee}/contracts/{contract}
POST   /api/hr/employees/{employee}/contracts/{contract}/copy
GET    /api/hr/contracts?state=&department_id=&kind=&without_copy=&search=&page=&per_page=
```

The first needs `hr.employees.view` over the employee; the rest need
`hr.contracts.manage`, over the employee or within its scope.

**One employee's**, newest first and not paginated:

```json
{
  "contracts": [{
    "id": 2, "kind": { "value": 1, "label": "قصير" },
    "starts_on": "2026-10-20", "ends_on": "2027-01-20", "counts_until": "2027-01-20",
    "in_force": true, "recorded_at": "2026-12-30T10:00:00+03:00", "has_copy": true,
    "copy": { "id": 1, "original_name": "عقد.pdf", "mime_type": "application/pdf" },
    "note": "نسخة موقعة لدى المالية",
    "opinion": { "advice": { "value": 2, "label": "لا أنصح بالتجديد" }, "note": "انتهى المشروع",
                 "by": { "id": 1, "full_name": "…", "employee_number": "1001" }, "at": "2026-12-30T10:00:00+03:00" }
  }],
  "state": { "value": "ending", "label": "ينتهي قريباً" }, "lacks_end": false, "manageable": true,
  "kinds": [{ "value": 1, "label": "قصير", "ends_on": "required", "proposed_months": 3 }],
  "hire_date": "2024-03-01",
  "copies": [{ "id": 4, "title": "عقد العمل", "issued_at": null, "original_name": "قديم.pdf" }]
}
```

- `ends_on` is the date signed, `null` when open. **`counts_until` is the day it
  really ends**: `ends_on`, or the day before the next contract starts, whichever
  is sooner. Two are never in force on one day. ⚙️ **A contract also ends with the
  service**: on the last day of the period of work it began in (§8.10), whatever
  it was signed for.
- ⚙️ After a return to work only contracts begun since that last day count: with
  none, `state` is `missing` for whoever needs one, `null` for the rest, and the
  old one brings no reminder and no question to the manager. A renewal recorded
  **before** the service was closed is of the old period too, though it was to
  begin later: it never counted, and its `counts_until` is that last day, which is
  before its own `starts_on`.
- `copy` is `null` with no signed copy, and **absent** for a caller without
  `hr.employees.viewSalary` over the employee, who still reads `has_copy`. Its
  file is §8.6's `…/filed-documents/{id}/file`.
- `note` (HR's) and `opinion` (the direct manager's, §17.7; `null` before one)
  are **absent** without `hr.contracts.manage`, and always **on the caller's own
  contracts**, the administrator's included.
- `manageable` says whether the caller may write here: never on their own.
- `kinds` is every kind and what it asks of `ends_on`: `required`, `optional` or
  `none`. `proposed_months` is what a form proposes, or `null`. Build the form
  from it.
- `copies` are the papers that may be linked: the employee's current papers of
  type `7` on no contract, but one they refused to sign. **Absent** when the
  caller may not attach.
- `state` is `null` for someone who has left, or who needs no contract and has
  none. `lacks_end` is «عقده بلا تاريخ نهاية ونوع توظيفه متعاقد».

| `state` | |
|---|---|
| `active` سارٍ | in force |
| `ending` ينتهي قريباً | in force, 60 days or less to its last day, and none after it |
| `ended` عقده منتهٍ | the last has ended |
| `upcoming` لم يبدأ بعد | none is in force and the next has not started |
| `missing` بلا عقد | needed and none: `متعاقد`, `مثبت`, or no employment type recorded. Also a `متعاقد` whose contract has no last day (`lacks_end`) |

**Record** — JSON, or `multipart/form-data` with a file:

| Field | Rule |
|---|---|
| `kind` | required, one of `kinds` |
| `starts_on` | required, `YYYY-MM-DD`; one contract a day for a person |
| `ends_on` | by the kind; not before `starts_on`. A `متعاقد` needs one on their **latest** contract, whatever the kind |
| `note` | optional, at most 1000, for HR alone |
| `file` **or** `employee_document_id` | optional: a scan (PDF, JPG or PNG, at most 10 MB), which becomes a paper of type `7` on the record, or one of `copies` |
| `confirm_shortening` | `true` (`1` in a form) once HR has agreed, below |

**A renewal is the next contract**: record it with the old last day as its first
day. **201** «تم تسجيل العقد.» with the contract.

⚠️ **When a contract would end another sooner by more than one day**, or give an
open one an end, the answer is **422** on `confirm_shortening`, and nothing is
saved: «سينتهي العقد الذي بدأ في 2027-01-01 في 2027-03-14 بدل 2027-06-30. أكّد
ذلك للمتابعة.» Show it, and send the same request again with
`confirm_shortening`, which in a form is `1`: the text `true` is refused on the
same key. Removing the newer contract gives the older its last day back.

⚠️ **Only the form can catch a date that is too late.** A gap between two
contracts, and a start before the employee's hire date, are both accepted: say so
before sending, or a renewal typed 2037 for 2027 is saved as it is.

**`PATCH`** changes only the keys sent, by the same rules (no file), but that
making it مفتوح clears `ends_on`: **200** «تم حفظ التعديل.» A new `ends_on` starts its reminders again. **`DELETE`** takes
`reason` (5–1000 characters): **200** «أُزيل العقد.» Its paper stays on the
record. **`POST …/copy`** takes `file` or `employee_document_id` and replaces the
link, never the paper: **200** «أُرفقت نسخة العقد.»

| Refusal | |
|---|---|
| **403** «عقدك يسجّله شخص آخر.» | the caller's own, **the administrator's included** |
| **403** «لا تملك صلاحية على هذا النوع من الأوراق.» | a copy, without `viewSalary` over the employee. The dates alone may still be recorded |
| **403** «هذا الموظف خارج نطاق صلاحياتك.» | out of scope |
| **422** on `ends_on` | «آخر يوم في العقد مطلوب لهذا النوع.» · «العقد المفتوح بلا تاريخ نهاية.» · «آخر يوم في العقد لا يمكن أن يسبق أوله.» · «الموظف متعاقد، فلعقده تاريخ نهاية.» |
| **422** on `starts_on` | «لهذا الموظف عقد آخر يبدأ في هذا اليوم.» |
| **422** on `employee_document_id` | «اختر عقد عمل حالياً في ملف الموظف، غير مرتبط بعقد آخر.» · «اختر ملفاً أو ورقة من ملف الموظف، لا الاثنين.» |
| **409** «أُزيل هذا العقد.» | someone removed it meanwhile |
| **404** | no such contract, or another employee's |

**The page** is one row a current employee in the caller's scope, the suspended
included, but those with no `state`. Those ending and ended come first, by last
day; the rest by name.

```json
{
  "data": [{
    "employee": { "id": 5, "full_name": "…", "employee_number": "1042", "department": { "id": 3, "name": "إدارة المشاريع" },
                  "job_title": null, "employment_type": { "value": 1, "label": "متعاقد" } },
    "state": { "value": "ending", "label": "ينتهي قريباً" }, "lacks_end": false,
    "contract": { "id": 2, "…": "as above, the employee's last, or null" },
    "days_left": 21,
    "manager": { "id": 1, "full_name": "…", "employee_number": "1001" }
  }],
  "meta": { "…": "…" },
  "counts": { "ending": 4, "ended": 2, "missing": 9, "upcoming": 0, "active": 61, "all": 76 },
  "kinds": [{ "value": 1, "label": "قصير", "ends_on": "required", "proposed_months": 3 }]
}
```

`counts` obeys every filter **but `state`**, for tabs; `kinds` is the record's list. `days_left` is `0` on the
last day, negative once ended, `null` with no last day. `manager` is who is asked
for an opinion, `null` for whoever has nobody above them. `without_copy=1` leaves
those whose last contract has no signed copy; `kind` is the last contract's;
`department_id` includes the units under it; `search` reads names and the number.

**The morning** (`hr:contracts-daily`, 08:00 company time), over each current
employee's last contract once it has started. HR (`contracts.expiring`) on the
mornings one in their scope comes to 60 days, to 30, or has just ended, with what
the page counts. The employee (`contract.expiring`) and their direct manager
(`contract.opinion_wanted`) once each, at 30 days or less. A missed morning is
made up; one entered after it ended is told to HR alone. A renewal stops them,
and tells an employee who had been warned (`contract.renewed`).

---

### 8.10 End of service — إنهاء الخدمة

⚙️ **New 2026-12-31.** HR records why and when someone leaves; المدير العام
approves; the system closes the service once the last day is over: the status, the
account, the posting, the unit they managed and what they had asked for, all
together. **Before approval nothing changes for the employee, and the system tells
them nothing at any point.**

```
GET    /api/hr/employees/{employee}/separations?last_day=
POST   /api/hr/employees/{employee}/separations
POST   /api/hr/employees/{employee}/return
GET    /api/hr/employees/{employee}/periods
GET    /api/hr/separations?state=&reason=&department_id=&from=&to=&search=&page=&per_page=
GET    /api/hr/separations/{separation}
PATCH  /api/hr/separations/{separation}
POST   /api/hr/separations/{separation}/cancel
```

All need `hr.separations.manage` over the employee, or within its scope for the
page, but two: **`GET /api/hr/separations/{separation}` is also open to whoever
its approval was sent to**, before and after deciding, with no permission; and
`GET …/periods` needs `hr.employees.view`.

⚠️ **One's own is hidden, from the administrator too.** The page and its counts
leave it out; the record, its approval and its endpoints are **404**, and
recording one is **403** «إنهاء خدمتك يسجّله شخص آخر.» Nor does anyone return
themself: **403** «إعادتك إلى العمل يسجّلها شخص آخر.»

| `state` | | |
|---|---|---|
| `1` بانتظار الاعتماد | with المدير العام | `pending` |
| `2` معتمد | the last day is not over | `approved` |
| `3` مغلق | the service has ended | `closed` |
| `4` مرفوض | nothing changed | `rejected` |
| `5` ملغى | nothing changed, or put back as it was | `cancelled` |

The last column is what the page's `state` filter takes.

**Before the form is sent**, `GET …/employees/{employee}/separations`:

```json
{
  "reasons": [
    { "value": 1, "label": "استقالة", "asks": null, "needs_approval": true },
    { "value": 4, "label": "نقل إلى شركة شقيقة", "asks": "company", "needs_approval": false },
    { "value": 7, "label": "أخرى", "asks": "explanation", "needs_approval": true }
  ],
  "unit": { "id": 3, "name": "إدارة المشاريع" },
  "handover": {
    "tasks": { "count": 2, "titles": ["تسليم مخططات الموقع", "جرد المستودع"] },
    "series": 1, "approvals": 1, "documents": 0, "evaluations": 3,
    "own_requests": { "leaves": 1, "swaps": 0, "requests": 2 },
    "leave_after": [{ "from": "2027-02-03", "to": "2027-02-05" }],
    "leave_left": 9, "custody": { "count": 2, "items": [{ "name": "Dell 5420", "signed": true }, { "name": "مفاتيح المستودع", "signed": false }] },
    "to_settle": 8
  },
  "current": null,
  "records": [],
  "completes": false,
  "return": null
}
```

- `reasons` is every reason (seven; `2` إنهاء من الشركة, `3` انتهاء عقد,
  `5` تقاعد and `6` وفاة too), what field it `asks` for, and whether المدير العام
  is asked. Build the form from it.
- `unit` is the unit they manage, or `null`. With one, the form must ask who
  takes it (below).
- `handover` is what is still open, as it is now. `titles` are the first 50.
  `approvals` and `documents` are steps waiting for them; `evaluations`, those
  they have not submitted as an evaluator. ⚙️ `custody` (2027-01-02) is what they
  have of the company's, the first 50 by name, signed for or not (§25); a record
  closed before has no such key. `to_settle` is those four and the
  tasks: what somebody has to see to. The rest settles itself: `series` stops,
  `own_requests` are closed (⚙️ `requests`, the administrative ones of §24, since
  2026-12-31; a record closed before has no such key). `leave_after` is approved leave after `last_day`,
  and is empty until one is sent; `leave_left` is the days left that year.
  **It informs, and stops nothing.**
- `current` is the open record or `null`, and `records` all of them, newest first,
  both as below.
- `completes`: they are منتهي الخدمة with no reason on record (below).
- `return`: what «إعادة إلى العمل» starts from (below); `null` unless they may be
  returned.

**Record** — `POST …/employees/{employee}/separations`:

| Field | Rule |
|---|---|
| `reason` | required, one of `reasons` |
| `last_day` | required, `YYYY-MM-DD`; not before `hire_date`. It may be past |
| `company` | required when the reason asks for it; at most 150 |
| `explanation` | required when the reason asks for it; at most 500 |
| `note` | optional, at most 1000: for whoever may read the record |
| `next_manager_id` **or** `leave_vacant: true` | exactly one when they manage a unit, and neither when they do not. The unit changes hands at closing |

**201** «سُجّل إنهاء الخدمة.» with `{ "id": 7, "state": { "value": 1, "label": "…" } }`
alone: read the record for the rest. `state` is `1`, or `2` at once for a death, a
transfer, or when المدير العام records it, and `3` when the last day is over as
well.

**The record** — `GET /api/hr/separations/{separation}`:

```json
{
  "id": 7,
  "employee": { "id": 42, "full_name": "…", "employee_number": "1042",
                "department": { "id": 3, "name": "إدارة المشاريع" }, "job_title": { "id": 7, "name": "مهندس مدني" } },
  "state": { "value": 1, "label": "بانتظار الاعتماد" },
  "reason": { "value": 1, "label": "استقالة" }, "company": null,
  "last_day": "2027-01-31", "returned_on": null, "days_left": 31,
  "open": { "tasks": 2, "approvals": 1, "documents": 0, "evaluations": 3, "custody": 2, "to_settle": 8 },
  "explanation": null, "note": "قدّم استقالته في 2026-12-28", "starts_on": null,
  "unit": { "id": 3, "name": "إدارة المشاريع",
            "next_manager": { "id": 9, "full_name": "…", "employee_number": "1009" }, "leave_vacant": false },
  "recorded_by": { "id": 5, "full_name": "…", "employee_number": "1005" }, "recorded_at": "2026-12-31T10:00:00+03:00",
  "approval_id": 88, "decided_by": null, "refusal_note": null,
  "approved_at": null, "closed_at": null, "cancelled_by": null, "cancel_reason": null,
  "handover": { "…": "as above" },
  "can": { "decide": false, "cancel": true, "change_unit": true, "correct": false }
}
```

- `days_left` is `0` on the last day, negative after it, and `null` once it is not
  open.
- `handover` is live while the record is open. **At closing it is written once and
  never changes**, with `unit` added: `{ id, name, manager_id, manager_name,
  vacant, unavailable }`, where `unavailable` means the manager chosen could no
  longer take it, so the post is empty. It is `null` on one refused, cancelled, or
  completed for someone who had already left.
- `starts_on` is the first day of the period that ended, written at closing.
- `returned_on` is the day they came back to work after it, or `null`.
- `can` is the caller's: draw the buttons from it. **Approving and refusing are the
  approval's own endpoints** (§15.4) on `approval_id`; **a refusal needs a
  `note`**. Withdrawing (§15.6) is for whoever recorded it.

**`PATCH`** takes two different things, and any other key is **422** «لا يُعدَّل هذا
الحقل هنا.»:

- while it is open (`can.change_unit`): `next_manager_id` or `leave_vacant`, the
  choice as a whole. The approval stands. **200** «حُفظ خيار الوحدة.»
- once it is closed (`can.correct`): any of `reason`, `company`, `explanation`,
  `last_day` and `note`; what is not sent stays. The employee's last day and the
  posting it ended follow. The status and the account do not change. After a
  return only that period changes, and its last day stays before the return: **422**
  on `last_day` «آخر يوم عمل يجب أن يسبق العودة إلى العمل (2026-05-10).» **200**
  «حُفظ التصحيح.»

**`POST …/cancel`** takes `reason` (3–500 characters), until it is closed, from
any holder: the employee stays, and the last day is cleared. **200** «أُلغي إنهاء
الخدمة.»

**Someone who left before this** has no reason on record: they are the page's
`unrecorded`. The same `POST` completes it: «سُجّل سبب انتهاء الخدمة.», `state` `3` at
once, with no approval and no message, but to a manager given their unit. The
status and the account stay as they are. `last_day` may not be in the future.
Until it is completed they cannot be returned to work.

**Someone who left is back** — `POST …/employees/{employee}/return`, «إعادة إلى
العمل». The same record, with a second period of work: no approval, and nothing
of the first period changes. They are نشط, `hire_date` is the return date, the last
day is cleared, and a new تعيين posting opens. If the leaving was approved late, a
posting that ran past the last day is ended on it, and one that began after it is
removed: neither was worked.

| Field | Rule |
|---|---|
| `returns_on` | required, `YYYY-MM-DD`; after the last day, and not in the future |
| `department_id` | required: a unit within the caller's scope |
| `job_title_id` | optional; left out, it stays as it was |
| `organizational_grade` | optional, `1`–`5`; left out, it stays. **Needs `hr.employees.viewSalary`** over both units, else **422** «لا تملك صلاحية تعديل حقول الرواتب ومعاييرها.» |
| `employment_type` | optional (§8.5); left out, it stays |

**200** «أُعيد الموظف إلى العمل.»:

```json
{ "employee_id": 42, "hire_date": "2026-05-10", "account": { "id": 57, "is_active": false } }
```

⚠️ **The account stays disabled** until someone who may manage accounts enables it
(§4.3): say so, and link there. `account` is `null` when they have none. Nobody is
notified. They do not get their old unit back. What was theirs and nobody moved is
theirs again: the work schedule, open tasks, and approved leave after the return.
A date in the past counts from that day: a scheduled day with no check-in is an
absence until it is excused.

The form starts from `return` of `GET …/employees/{employee}/separations`:

```json
"return": {
  "earliest": "2026-04-01",
  "department": { "id": 3, "name": "إدارة المشاريع" }, "job_title": { "id": 7, "name": "مهندس مدني" },
  "employment_type": 4, "organizational_grade": 3,
  "schedule": { "id": 2, "name": "دوام الحراسة" },
  "account": { "id": 57, "is_active": false }
}
```

`earliest` is the first day `returns_on` may be. `department` is `null` when the
unit has been dissolved: ask for one. `schedule` is the one they would come back
to; `null` is the company's default. `organizational_grade` is **absent** without
`hr.employees.viewSalary`.

| Refusal of a return | |
|---|---|
| **422** on `returns_on` | «تاريخ العودة يجب أن يكون بعد 2026-03-31.» · «تاريخ العودة لا يكون في المستقبل.» |
| **409** «هذا الموظف على رأس عمله.» | they have not left, or someone returned them first |
| **409** «أكمِل سبب انتهاء خدمته وآخر يوم عمل أولاً.» | no reason on record (above) |
| **403** «إعادتك إلى العمل يسجّلها شخص آخر.» | one's own |
| **403** «لا يمكنك إسناد موظف إلى وحدة تنظيمية خارج نطاق صلاحياتك.» | the new unit |

**Periods of work** — `GET …/employees/{employee}/periods`, «فترات العمل», oldest
first:

```json
{
  "first_hired_on": "2020-01-01",
  "periods": [
    { "from": "2020-01-01", "to": "2020-01-10", "days": 10, "current": false,
      "separation_id": 7, "reason": { "value": 1, "label": "استقالة" } },
    { "from": "2024-02-01", "to": null, "days": null, "current": true, "separation_id": null, "reason": null }
  ]
}
```

`days` counts both ends, and is `null` while the period goes on or when one of the
dates is not known. `separation_id` and `reason` are **absent** without
`hr.separations.manage` over the employee, and always of one's own, where a last
day still to come is not shown either.

⚙️ **The days between two periods are not employment, everywhere:** attendance
shows them as `7` عطلة, neither expected nor absent (§14); a task that fell due on
one counts for nobody (§22.12); and an evaluation or a monthly board that has days
of both periods is one, over the days worked (§23.3, §23.19).

| Refusal | |
|---|---|
| **422** «لا يوجد مدير عام في الهيكل التنظيمي، فلا يمكن إرسال الطلب.» | nobody manages the top unit |
| **422** «عيّن المدير العام الجديد أولاً.» | the employee is المدير العام |
| **422** «حسابك غير مرتبط بموظف، فلا يمكنك تسجيل إنهاء خدمة.» | the caller's account has no employee |
| **422** on `last_day` | «آخر يوم عمل لا يمكن أن يسبق تاريخ التعيين (…).» · «انتهت الخدمة، فلا يكون آخر يوم عمل في المستقبل.» (completing or correcting) |
| **422** on `next_manager_id` | «يدير وحدة «…». اختر مديرها الجديد أو أن تبقى شاغرة.» · «هذا الموظف لا يدير وحدة.» · «اختر مديراً غير الموظف نفسه.» · «المدير الجديد ليس على رأس عمله.» · «المدير الجديد يدير وحدة «…»، ولا يدير الموظف أكثر من وحدة واحدة.» · §7's, when the new manager is leaving too |
| **409** «لهذا الموظف إنهاء خدمة مفتوح.» | one at a time |
| **409** «انتهت خدمة هذا الموظف.» | already left, with the reason on record |
| **409** «لم يعد إنهاء الخدمة مفتوحاً: ….» | cancelling or changing one closed, refused or cancelled meanwhile |
| **403** «هذا السجل خارج نطاق صلاحياتك.» | out of scope |

**The page** — `state` is `pending` when not sent, or `unrecorded` besides the five
above. Open ones come by last day, the soonest first; the others newest first;
`unrecorded` by name.

```json
{
  "data": [{ "id": 7, "employee": { "…": "as above" }, "state": { "value": 2, "label": "معتمد" },
             "reason": { "value": 1, "label": "استقالة" }, "company": null, "last_day": "2027-01-31",
             "returned_on": null, "days_left": 31, "open": { "tasks": 4, "approvals": 2, "documents": 0, "evaluations": 0, "custody": 1, "to_settle": 7 } }],
  "meta": { "…": "…" },
  "counts": { "pending": 2, "approved": 3, "closed": 41, "rejected": 1, "cancelled": 0, "unrecorded": 6 },
  "reasons": [{ "value": 1, "label": "استقالة", "asks": null, "needs_approval": true }]
}
```

`counts` obeys every filter **but `state`**, for tabs. `from` and `to` are the last
day's; `department_id` includes the units under it; `search` reads names and the
number. An `unrecorded` row has `null` for `id`, `state`, `reason`, `returned_on`,
`days_left` and `open`, and `last_day` as stored, which may be `null`: complete it from the
employee. A closed row's `open` is what was open at closing; its
`custody` is `null` when it was closed before 2027-01-02.

**At closing** (`hr:separations-close`, hourly), once the last day is over in
company time, and after the night shift that began on it: the employee becomes
منتهي الخدمة, their account is disabled and signed out, their posting ends on the
last day, their unit goes to the manager chosen, and their own undecided leave and
exchanges are closed («أُغلقت بانتهاء خدمة مقدِّم الطلب»). All of it or none; one
that fails is tried again the next hour. **A last day that passes with no decision
closes nothing**, and the account goes on working: HR is told once.

### 8.11 HR's home — لوحة الموارد البشرية

⚙️ **New 2027-01-02.** The numbers HR starts the day from, in one request.

```
GET /api/hr/home        any of: hr.employees.view · hr.papers.manage · hr.contracts.manage
                                · hr.separations.manage · hr.requests.view
```

**403** without all five; `attendance.records.view` or `approvals.view` alone do not open
it, since every manager holds them. No parameters: it is always today, and the month to date.

```json
{
  "as_of": "2027-01-02T10:04:11+03:00", "date": "2027-01-02", "month_from": "2027-01-01",
  "employees": {
    "whole_company": true, "total": 246, "suspended": 3, "joined": 4,
    "table": {
      "types": [{ "value": 1, "label": "متعاقد" }, { "value": 2, "label": "يحتاج تثبيت" }, { "value": 3, "label": "جماعة" }, { "value": 4, "label": "مثبت" }],
      "rows": [{ "unit": { "id": 2, "name": "إدارة المشاريع" }, "with_sub_units": true, "linked": true, "counts": [30, 4, 0, 12], "total": 46 }],
      "totals": { "counts": [140, 20, 6, 80], "total": 246 }
    },
    "left": 1, "left_unrecorded": 0
  },
  "attendance": { "whole_company": true, "present": 188, "not_yet": 21, "on_leave": 9, "absent": 0,
                  "last_working_day": { "date": "2026-12-31", "absent": 7 } },
  "contracts": { "whole_company": true, "ending": 5, "ended": 2, "missing": 11 },
  "papers": { "whole_company": true, "required_set": true, "missing": 34, "expired": 2, "expiring": 6 },
  "waiting": { "whole_company": true, "papers": 3, "hr_manager": true, "requests": 2, "leave": 1 }
}
```

**A number the reader may not see is absent, never 0.** Each needs the permission of the
page it opens, and counts only the units that permission covers; a card with no line is
absent too. `whole_company` is `false` when any of a card's permissions covers some units
alone: say so, or a part reads as the whole.

| Key | Needs | The list it equals |
|---|---|---|
| `employees.total` | `hr.employees.view` | `/api/hr/employees?employed=1` |
| `employees.suspended` | 〃 | `…?status=2` |
| `employees.joined` | 〃 | `…?hired_from={month_from}&hired_to={date}` |
| a row of `table` | 〃 | `…?employed=1&department_id={unit.id}`, with `&with_sub_units=1` when `with_sub_units` |
| a cell of it | 〃 | the same with `&employment_type={types[i].value}` |
| `employees.left` | `hr.separations.manage` | `/api/hr/separations?state=closed&from={month_from}&to={date}` |
| `employees.left_unrecorded` | 〃 | the same with `state=unrecorded` |
| `attendance.present` | `attendance.records.view` | the daily board's `summary.present` (§14.1) |
| `attendance.not_yet` | 〃 | `/api/attendance/absent-today?state=not_yet` |
| `attendance.on_leave` | 〃 | `/api/leave/on-leave` |
| `attendance.absent` | 〃 | `/api/attendance/absent-today` |
| `attendance.last_working_day.absent` | 〃 | the same with `date` |
| `contracts.*` | `hr.contracts.manage` | `/api/hr/contracts?state=…` |
| `papers.*` | `hr.papers.manage` | `/api/hr/paper-status` (§8.8); people, not papers |
| `waiting.papers` | 〃 | the papers employees sent (§8.7) |
| `waiting.requests` | `hr.requests.view` | `/api/requests?with_hr=1` (§24.5) |
| `waiting.leave` | `approvals.view` | `/api/approvals?subject_type=leave_request&with_hr=1` (§15.7) |

- `table`: one row a division, the unit just under الإدارة العامة. Then the people directly
  in الإدارة العامة, then those with no unit (`unit: null`). `counts` follows `types`, which
  gains `{ "value": null, "label": "غير محدد" }` when someone's type is not recorded: that
  column opens nothing. `linked: false` is a dissolved unit, which the lists refuse.
- `last_working_day` is the last before today on which the office schedule worked, holidays
  left out; `null` when the month before had none.
- `papers.missing` is `null` while no paper is required (`required_set: false`).
- `waiting.hr_manager: false` is a vacant post: `requests` and `leave` are then `null`.

### 8.12 The Excel files

⚙️ **New 2027-01-02.** Six lists as `.xlsx`. Each takes **the query of its list, as it
is**, and answers every page of it in the same order; `page` and `per_page` are ignored.
Whoever may read the list may export it, over the same units.

| | Permission | The file |
|---|---|---|
| `GET /api/hr/employees/export` | `hr.employees.view` | `الموظفون-2027-01-02.xlsx` |
| `GET /api/hr/contracts/export` | `hr.contracts.manage` | `العقود-…`, or `العقود-ينتهي-قريباً-…` with `state` |
| `GET /api/hr/separations/export` | `hr.separations.manage` | `المغادرون-…` for `state=closed`; otherwise `إنهاء-الخدمة-معتمد-…` and the like. `pending` when not sent, as the page |
| `GET /api/attendance/report/monthly/export` | `attendance.records.view` | `الدوام-الشهري-{from}-{to}.xlsx` |
| `GET /api/leave/requests/export` | `leave.requests.view` | `الإجازات-{from}-{to}.xlsx` |
| `GET /api/custody/export` | `custody.manage` or `custody.view` | `العهد-مع-الموظفين-2027-01-02.xlsx`, by the `tab` (§25.2) |

The answer is the file: `200`, `Content-Disposition: attachment`, `Cache-Control: private,
no-store`. Its name in Arabic is in `filename*`. ⚙️ **A browser on another origin may read that
header** (`Access-Control-Expose-Headers: Content-Disposition`, on every answer since
2027-01-02). Save under the name of an `attachment` only: a file sent `inline`, as a document
is, carries its name in storage (`original.pdf`).
**An error is the usual JSON** (§1): `422`
with the list's own messages, `403`. So read the body as a blob, and on an error parse that
blob. Two sheets, right to left, A4 sideways and one page wide
(the 49-column employees file prints on up to three pages side by side, with the number and
the name repeated on each):

- **الملخص**: what it is, its period or the moment it was made, the filters in words, who
  exported it, the totals. «ضمن الوحدات المسموحة لمُصدِّر الملف.» when that is not the whole
  company.
- **The table**: the headings repeat on each printed page, with Excel's filter on them. Dates
  are dates and numbers are numbers; staff, phone and ID numbers are text. No cell is ever a
  formula.

**Pay and identity are in the employees file alone.** The `national_id` column needs
`hr.employees.viewIdentity` and the pay columns `hr.employees.viewSalary`; without them the
columns are not there. Over some units alone, the other rows say «غير متاح لك». The leave
file never holds the reason the employee wrote. What a list hides of the reader's own is
hidden here too.

Each file is on the audit trail (§9.5), **before** it is sent: `hr_report_exported`, with
`report` (`employees`, `contracts`, `separations`, `attendance_monthly`, `leave`), `filters`,
`rows`, `with_salary` and `with_identity`. ⚠️ The row is open to whoever reads the audit log's
values, so it names nobody: `search`, `employee_id` and `employee_ids` are `true` when they
were used, never what was asked for, and `separations` has no `rows`.

**An employee filtered by id is named on الملخص only within the reader's units.** For any
other id, one that does not exist included, it says «غير متاح لك».

---

## 9. Audit log — سجل التدقيق

Read-only access to `audit_logs`: who changed what, when, and from where.

```
GET /api/auth/audit-logs        → paginated list   (auth.audit.view)
GET /api/auth/audit-logs/{id}   → one row in full  (auth.audit.view)
```

**There is no write endpoint and there will not be one.** The table is
append-only by design — no create, no update, no delete, no restore, no purge,
and no permission that could authorize one. Render zero mutation affordances: a
destructive-looking control on an audit trail advertises a power that does not
exist.

> ⚠️ **Reading it writes to it.** `AuditLogMiddleware` records every
> authenticated request, so each page of this screen appends one `api_request`
> row to the table it is showing. That is deliberate — "who read the audit
> trail" is itself worth recording. **Do not poll this endpoint**, do not
> auto-refresh it, and do not refetch it on window focus. One explicit refresh
> control, and nothing else.

### 9.1 List

| Param | Type | Notes |
| --- | --- | --- |
| `page`, `per_page` | int | Standard: default 15, clamped 1–100 (§1) |
| `user_id` | int | The actor |
| `actor_type` | `user` \| `system` | `system` selects rows with no authenticated actor — a seeder, console command or queued job. Composes with `user_id` rather than replacing it |
| `event` | CSV of event keys | `created,updated,deleted`. An unknown key is a **422**, and so is an empty list |
| `event_group` | CSV of `model` \| `auth` \| `request` | `request` is the `api_request` firehose. Same empty-list rule as `event` |
| `auditable_type` | short key | `employee` · `employee_assignment` · `employee_document` · `employee_paper_upload` · `employee_paper_requirement` · `employee_contract` · `employee_separation` · `employee_warning` · `administrative_request` · `administrative_request_type` · `custody_item` · `custody_handover` · `custody_incident` · `custody_deduction` · `job_title` · `department` · `user` · `role` · `permission`. **Never a PHP class name** |
| `auditable_id` | int | Requires `auditable_type` — **422** without it |
| `request_id` | string (≤64) | The correlation drill-down; the column is indexed, so this is cheap |
| `ip_address` | string (≤45) | |
| `date_from` / `date_to` | `YYYY-MM-DD` | Inclusive **to the end of** `date_to`'s day, Asia/Damascus |
| `search` | string | Matches `description` only |
| `sort` | `created_at` \| `-created_at` | Default `-created_at`. **Nothing else is sortable** — anything else is a **422**, because only `created_at` is indexed and this is the one table that grows without bound |

`event` and `event_group` **intersect**: `?event=created&event_group=auth` asks
for a created event in the auth group, of which there are none, and correctly
returns an empty page.

> **Omit a filter you are not using; do not send it empty.** `?event=` and
> `?event=,,,` are **422**s, not "no filter". A discarded filter would return a
> correct-looking page answering a different question, and on `event_group` —
> the parameter that hides the `api_request` firehose — the page you would get
> back is the firehose. Build query strings by omitting empty values.

**List item**

```json
{
  "id": 88412,
  "event": "updated",
  "event_label": "تعديل",
  "event_group": "model",
  "description": null,
  "actor_type": "user",
  "user_id": 7,
  "user": { "id": 7, "name": "سامر خليل", "email": "samer@example.com" },
  "auditable_type": "employee",
  "auditable_label": "موظف",
  "auditable_id": 42,
  "auditable": { "id": 42, "label": "أحمد خالد الحمصي (582974642)" },
  "changed_fields": ["department_id", "organizational_grade"],
  "ip_address": "10.0.0.14",
  "request_id": "8f3c…",
  "created_at": "2026-09-16T14:03:11+03:00"
}
```

The list deliberately **does not** carry `old_values` / `new_values` — a
`deleted` employee row holds around fifty keys, and a hundred of those per page
is a response nobody asked for. They are on the detail endpoint only.

### 9.2 Detail

`GET /api/auth/audit-logs/{id}` returns everything above plus `user_agent` and,
**for a caller permitted to read them**, `old_values` and `new_values`.

Two permissions are needed for the values, not one:

1. `auth.audit.viewValues` — the field-level grant, on every row.
2. **The view permission of the module the row is about**: `hr.employees.view`
   for an `employee` row, `auth.users.view` for a `user` row, `departments.view`
   for a `department` row, and so on. An audit row is a copy of someone else's
   record, and permission to read audit rows is not permission to read that
   record — without this, `viewValues` alone reconstructed every audited table
   in the system from `new_values`. Rows with **no target** (`login`,
   `api_request`) need only the first: their blobs hold request and auth
   metadata, which is nobody else's data.

⚠️ **An `employee` row needs a THIRD permission since 2026-09-23:
`hr.employees.viewSalary`.** The classification axes are stored in the trail in
cleartext — they are ordinary integers, so the redaction list never covered them
— and they are the inputs pay is computed from. Without this, a caller holding
`hr.employees.view` + `viewValues` read a grade out of history that the same
caller is refused on the employee itself. The axes are **not** redacted instead,
on purpose: redaction on an append-only table is permanent, and it would erase
*who changed this person's grade, and to what*. `changed_fields` still arrives
either way, so "someone changed this employee's grade at 14:03" stays answerable
without reading the grade.

⚙️ **An `employee_document` or `employee_paper_upload` row needs both field-level
permissions since 2026-12-29:** `hr.employees.viewSalary` **and**
`hr.employees.viewIdentity`. Its values name the paper's type, dates and file,
and any of them may be of an identity or a pay paper (§8.6).

⚙️ **An `employee_contract` row (2026-12-30) needs `hr.employees.view`.** HR's
note (`hr_note`) is redacted before storage. The manager's opinion (`advice`,
`advice_note`) is not in the trail at all, not even in `changed_fields`: an
opinion given shows as `advised_by` and `advised_at`. The reader may be the
employee it is about (§8.9).

⚙️ **An `employee_separation` row (2026-12-31) needs `hr.separations.manage`**, and
so do the `approval` and `approval_step` rows of one, beside `approvals.view`. It
is also the only row here that depends on who reads it: rows about the end of the
reader's **own** service, and about its approval, are in neither the list nor its
total, and **404** by id, for the administrator too (§8.10). The last day written
on the employee at approval has no `employee` row of its own; the record's row
holds it.

⚙️ **An `administrative_request` row (2026-12-31) needs `hr.requests.view`**, and so
do the `approval`, `approval_step`, `approval_reassignment` and `attachment` rows of
one, beside what those need by themselves (§24).

⚙️ **The `custody_…` rows (2027-01-02) need `custody.view`**, and so do the `approval` and
`approval_step` rows of a deduction, beside `approvals.view`. They too depend on who reads
them: what was recorded of the reader's **own** loss or damage, a deduction from them that
was not approved, and the approval of any, are in neither the list nor its total, and
**404** by id, for the administrator too (§25.7).

⚙️ **Since 2026-09-24 (GAP-3), the module permissions must be held
COMPANY-WIDE.** A role grant now carries a scope (§5.4), and the trail is not
scoped — it holds every employee's history. So the permissions in point 2 (and
`hr.employees.viewSalary` for an `employee` row) count here only when granted
over **the whole company**; a grant over one unit or «الوحدات التي أديرها» does
not unlock values, even for rows about people inside that unit. Without this, a
section-scoped `viewSalary` read the whole company's pay history. This applies
to every record type. `auth.audit.viewValues` itself has no row scope to check.

**So the same caller can get the values on one row and not the next.** Decide
per row from what the payload actually contains; never from a remembered
"may I see values" flag.

```json
{
  "old_values": { "workplace": "دمشق" },
  "new_values": { "workplace": "حلب" },
  "user_agent": "Mozilla/5.0 …"
}
```

**Three states, three meanings — do not collapse them:**

| What you see | What it means |
| --- | --- |
| key **absent** | You may not read this. You lack `auth.audit.viewValues`, or a **company-wide** grant of the view permission for this row's target |
| key **`null`** | There is nothing to read. `created` has no old values; `deleted` has no new ones |
| value `"***REDACTED***"` | The field was redacted **before storage**. The real value was never written to this table and cannot be recovered |

Reading an absent key as "nothing changed" will report an edit as an empty diff.
This is the §1 embedded-objects rule applied to a payload: absent ≠ null.

### 9.3 The three kinds of actor

| `actor_type` | `user` | Means |
| --- | --- | --- |
| `system` | `null` | A seeder, console command or queued job — nobody was authenticated |
| `user` | object | That account |
| `user` | `null` | **The account has been deleted.** `user_id` still names them |

The third is the case an audit is most often opened to answer, so say it
explicitly — "مستخدم محذوف #7", not "غير معروف".

⚙️ **Sign-in events carry their account (2026-09-28, GAP-18).**
`user_logged_in`, `tokens_refreshed`, `refresh_token_replay_detected` and
`all_tokens_revoked` are written before anyone is authenticated, and until this
date came back as `system` with `user: null`. They now name the account signing
in, or whose credential was presented — so filtering by `user_id` finds a
person's sign-ins, and a replay (a possible token theft) is found by filtering on
the victim. Rows written earlier keep `user_id` null; their `description` still
names the account. Where an authenticated caller triggers one of these (an
administrator revoking someone's tokens), the caller is the actor.

`?actor_type=system` is how you ask for the first row of that table. `user_id`
matches an id and no value of it expresses "no actor", so before this filter
existed the only way to that question was paging the whole table.

### 9.4 The target

`auditable` is `null` for action-level events (login, `role_assigned`,
`api_request`) and for a target that has been soft-deleted. In both cases
`auditable_label` and `auditable_id` are still there, so render
`{auditable_label} #{auditable_id}` unlinked rather than nothing.

`auditable_type` is a **stable alias, never a class name** — the same alias
notifications publish as `reference.type`. An unrecognised alias serialises with
`auditable_label: null`; render the raw key and do not guess a route for it.

`auditable_type` itself is **`null`** on one further case: a row written before
the morph map was enforced (2026-09-08) whose class has since been renamed or
removed. There is no honest public name left for it and a class name must never
reach you (C12), so the row arrives with the type `null` and `auditable_id`
intact. Render it as an unresolvable target; do not treat `auditable_type: null`
with a non-null `auditable_id` as "no target".

> ⚠️ **Amended from the frontend work order.** That document proposed
> `assignment` and `warning` as the short keys. The real values are
> **`employee_assignment`** and **`employee_warning`**, because those are the
> aliases the enforced morph map stores in the column and already publishes on
> notifications. One type cannot have two public names depending on which
> endpoint you ask.

`changed_fields` names **which** fields moved and is **not** gated — it ships to
anyone holding `auth.audit.view`. What they moved from and to needs
`auth.audit.viewValues`. Non-model events (`api_request`, the auth vocabulary)
have `changed_fields: []`: the metadata in their `new_values` is not a record
edit and is not presented as one.

### 9.5 Event vocabulary

`event_label` is the Arabic name to display. An event key the server does not
recognise returns `event_label: null` **and** `event_group: null` — render the
raw key rather than inventing a label, so a new backend event looks unfamiliar
instead of looking like something else.

| Group | Events |
| --- | --- |
| `model` | `created`, `updated`, `deleted` |
| `auth` | `user_logged_in`, `user_logged_out`, `tokens_refreshed`, `all_tokens_revoked`, `refresh_token_replay_detected`, `user_created`, `user_updated`, `user_deleted`, `role_created`, `role_updated`, `role_deleted`, `role_assigned`, `role_unassigned` |
| `request` | `api_request` |
| `hr` | HR's own, among them ⚙️ `hr_report_exported` (2027-01-02, §8.12): «تصدير تقرير إلى Excel» |

`refresh_token_replay_detected` is a **security signal**, not routine traffic: a
rotated refresh token was presented twice, which is either a bug or a stolen
token. Treat it louder than an ordinary destructive event.

**`api_request` is roughly 99% of this table** — every authenticated request
writes one. Defaulting the list to `event_group=model,auth` is the sane
behaviour, but say so on screen: a filter that hides data invisibly is not
acceptable on an audit tool.

### 9.6 Timestamps

`created_at` is ISO-8601 **carrying the `+03:00` offset**, like every other
timestamp in this API — see §1 Timestamps, which is where the rule lives. It is
repeated here only because on this screen the consequence is sharpest: an audit
row read three hours early puts an event in the wrong part of someone's working
day, which is the question the screen exists to answer.

Note that timestamps *inside* `old_values` / `new_values` are the raw stored
columns and carry no offset at all (§1). Read those as Damascus local.

`date_from` / `date_to` are inclusive of the whole end day, so
`date_from=date_to=2026-09-16` returns that day including its last hour.

---

## 10. Endpoint quick reference

| # | Method      | Path                                         | Auth     | Permission             |
| - | ----------- | -------------------------------------------- | -------- | ---------------------- |
| 1 | POST        | `/api/auth/login`                            | public   | — (5/min)              |
| 2 | POST        | `/api/auth/refresh`                          | public   | — (10/min)             |
| 3 | POST        | `/api/auth/logout`                           | bearer   | — (this session)       |
| 3a| POST        | `/api/auth/logout-all`                       | bearer   | — (every session)      |
| 3b| GET         | `/api/auth/sessions`                         | bearer   | — (self-scoped)        |
| 3c| DELETE      | `/api/auth/sessions/{id}`                    | bearer   | — (self-scoped)        |
| 4 | GET         | `/api/auth/me`                               | bearer   | —                      |
| 5 | POST        | `/api/auth/password`                         | bearer   | — (self-scoped)        |
| 6 | GET         | `/api/auth/users`                            | bearer   | `auth.users.view`      |
| 7 | POST        | `/api/auth/users`                            | bearer   | `auth.users.create`    |
| 8 | PUT/PATCH   | `/api/auth/users/{user}`                     | bearer   | `auth.users.update`    |
| 9 | DELETE      | `/api/auth/users/{user}`                     | bearer   | `auth.users.delete`    |
| 10| GET         | `/api/auth/roles`                            | bearer   | `auth.roles.view`      |
| 11| POST        | `/api/auth/roles`                            | bearer   | `auth.roles.create`    |
| 12| PUT/PATCH   | `/api/auth/roles/{role}`                     | bearer   | `auth.roles.update`    |
| 13| DELETE      | `/api/auth/roles/{role}`                     | bearer   | `auth.roles.delete`    |
| 14| POST        | `/api/auth/roles/assign`                     | bearer   | `auth.roles.assign`    |
| 15| POST        | `/api/auth/roles/unassign`                   | bearer   | `auth.roles.assign`    |
| 16| GET         | `/api/auth/notifications`                    | bearer   | — (owner‑scoped)       |
| 17| GET         | `/api/auth/notifications/unread-count`       | bearer   | — (owner‑scoped)       |
| 18| POST        | `/api/auth/notifications/{notification}/read`| bearer   | — (owner‑scoped)       |
| 18a| POST       | `/api/auth/notifications/read-all`           | bearer   | — (owner‑scoped)       |
| 18b| POST/DELETE| `/api/me/device-tokens`                      | bearer   | — (self-scoped)        |
| 18c| GET        | `/api/me/attendance`                         | bearer   | — (self-scoped, §12)   |
| 18d| POST       | `/api/me/attendance`                         | bearer   | — (self-scoped, §12)   |
| 18e| POST       | `/api/me/attendance/sync`                    | bearer   | — (self-scoped, §12)   |
| 18f| GET        | `/api/me/attendance/{record}/selfie`         | bearer   | — (self-scoped, §12.4) |
| 18g| GET        | `/api/attendance/records`                    | bearer   | `attendance.records.view` (§13) |
| 18h| GET        | `/api/attendance/records/{record}/selfie`    | bearer   | `attendance.records.view` |
| 18i| PATCH      | `/api/attendance/records/{record}/checkout`  | bearer   | `attendance.records.correct` |
| 18j| PATCH/DELETE| `/api/attendance/records/{record}/reject`   | bearer   | `attendance.records.reject` |
| 18k| GET        | `/api/attendance/report`                     | bearer   | `attendance.records.view` (§14) |
| 18l| GET        | `/api/attendance/report/monthly`             | bearer   | `attendance.records.view` |
| 18m| GET        | `/api/attendance/report/employee`            | bearer   | `attendance.records.view` |
| 18n| GET        | `/api/attendance/absent-today`               | bearer   | `attendance.records.view` |
| 18o| GET        | `/api/me/approvals`                          | bearer   | — (self-scoped, §15.2) |
| 18p| GET        | `/api/approvals/{approval}`                  | bearer   | — (on the chain, or `approvals.view`; §15.3) |
| 18q| POST       | `/api/approvals/{approval}/steps/{step}/approve` | bearer | — (the step's approver; §15.4) |
| 18r| POST       | `/api/approvals/{approval}/steps/{step}/reject`  | bearer | — (the step's approver; §15.4) |
| 18s| PATCH      | `/api/approvals/{approval}/steps/{step}/assignee` | bearer | `approvals.reassign` (§15.5) |
| 18t| POST       | `/api/approvals/{approval}/withdraw`         | bearer   | — (the requester; §15.6) |
| 18u| GET        | `/api/leave/types`                           | bearer   | — (any account; §16.1) |
| 18v| POST       | `/api/leave/types`                           | bearer   | `leave.types.create` |
| 18w| PATCH/DELETE| `/api/leave/types/{type}`                   | bearer   | `leave.types.update` / `.delete` |
| 18x| GET        | `/api/me/leave-balance`                      | bearer   | — (self-scoped, §16.2) |
| 18y| GET        | `/api/leave/balances`                        | bearer   | `leave.balances.view` |
| 18z| PUT        | `/api/leave/balances/{employee}/{year}`      | bearer   | `leave.balances.update` |
| 18za| GET/POST  | `/api/me/leave-requests`                     | bearer   | — (self-scoped, §16.3) |
| 18zb| POST      | `/api/me/leave-requests/{id}/cancel`         | bearer   | — (self-scoped, §16.3) |
| 18zc| GET       | `/api/leave/requests/{leaveRequest}`         | bearer   | — (the employee, the chain) or `leave.requests.view` (§16.4) |
| 18zd| GET       | `/api/leave/requests/{leaveRequest}/attachments/{attachment}` | bearer | as 18zc |
| 18ze| POST      | `/api/leave/excuses`                         | bearer   | `leave.excuses.create` (§16.5) |
| 18zf| DELETE    | `/api/leave/excuses/{leaveRequest}`          | bearer   | `leave.excuses.delete` (§16.6) |
| 18zg| POST      | `/api/leave/requests/{leaveRequest}/return-to-work` | bearer | `leave.requests.returnToWork` (§16.7) |
| 18zh| GET       | `/api/leave/requests`                        | bearer   | `leave.requests.view` (§16.8) |
| 18zi| GET       | `/api/me/profile`                            | bearer   | — (self-scoped, §17.1) |
| 18zj| POST/GET  | `/api/me/photo`                              | bearer   | — (self-scoped, §17.2) |
| 18zk| GET       | `/api/me/summary`                            | bearer   | — (self-scoped, §17.3) |
| 18zl| GET       | `/api/me/attendance/days`                    | bearer   | — (self-scoped, §17.4) |
| 18zm| POST      | `/api/hr/employee-imports`                   | bearer   | `hr.employees.import` (§18) |
| 18zn| GET       | `/api/hr/employee-imports/{run}`             | bearer   | `hr.employees.import` (§18) |
| 18zo| GET       | `/api/hr/employee-imports/{run}/report`      | bearer   | `hr.employees.import` (§18) |
| 18zp| POST      | `/api/hr/employee-imports/{run}/execute`     | bearer   | `hr.employees.import` (§18) |
| 18zq| PUT       | `/api/hr/employee-imports/{run}/exclusions`  | bearer   | `hr.employees.import` (§18) |
| 18zr| GET       | `/api/approvals`                             | bearer   | `approvals.view` (§15.7) |
| 18zs| GET       | `/api/leave/on-leave`                        | bearer   | `attendance.records.view` (§16.9) |
| 18zt| GET       | `/api/me/attendance/{record}`                | bearer   | — (self-scoped, §12.5) |
| 18zu| GET/POST  | `/api/scheduling/shifts`                     | bearer   | `scheduling.view` / `.manage` (§19.1) |
| 18zv| GET/PATCH/DELETE | `/api/scheduling/shifts/{shift}`      | bearer   | `scheduling.view` / `.manage` (§19.1) |
| 18zw| GET/POST  | `/api/scheduling/schedules`                  | bearer   | `scheduling.view` / `.manage` (§19.2) |
| 18zx| GET/PATCH/DELETE | `/api/scheduling/schedules/{schedule}` | bearer  | `scheduling.view` / `.manage` (§19.2) |
| 18zy| GET/POST  | `/api/hr/employees/{employee}/work-schedules` | bearer  | `scheduling.view` / `.manage` (§19.3) |
| 18zz| PATCH/DELETE | `/api/hr/employees/{employee}/work-schedules/{assignment}` | bearer | `scheduling.manage` (§19.3) |
| 18zza| POST     | `/api/scheduling/assignments/bulk`           | bearer   | `scheduling.manage` (§19.4) |
| 18zzb| GET      | `/api/scheduling/calendar`                   | bearer   | `scheduling.view` (§19.5) |
| 18zzc| GET/POST | `/api/hr/employees/{employee}/shift-changes` | bearer   | `scheduling.view` / `.manage` (§19.6) |
| 18zzd| DELETE   | `/api/hr/employees/{employee}/shift-changes/{change}` | bearer | `scheduling.manage` (§19.6) |
| 18zze| GET      | `/api/me/shift-swaps/options`                | bearer   | — (self-scoped, §19.7) |
| 18zzf| GET/POST | `/api/me/shift-swaps`                        | bearer   | — (self-scoped, §19.7) |
| 18zzg| GET      | `/api/me/shift-swaps/{swap}`                 | bearer   | — (self-scoped, §19.7) |
| 18zzh| POST     | `/api/me/shift-swaps/{swap}/cancel`          | bearer   | — (self-scoped, §19.7) |
| 18zzi| GET      | `/api/scheduling/swaps`                      | bearer   | `scheduling.view` (§19.8) |
| 18zzj| GET      | `/api/scheduling/swaps/{swap}`               | bearer   | `scheduling.view` (§19.8) |
| 18zzk| POST     | `/api/scheduling/swaps/{swap}/cancel`        | bearer   | `scheduling.manage` (§19.8) |
| 18zzl| POST     | `/api/me/signature`                          | bearer   | — (self-scoped, §20.1) |
| 18zzm| GET      | `/api/me/signature`                          | bearer   | — (self-scoped, §20.1) |
| 18zzn| GET      | `/api/hr/employees/{employee}/signature`     | bearer   | the system administrator (§20.2) |
| 18zzo| DELETE   | `/api/hr/employees/{employee}/signature`     | bearer   | the system administrator (§20.2) |
| 18zzp| GET      | `/api/documents/stamps`                      | bearer   | the system administrator (§20.3) |
| 18zzq| POST     | `/api/documents/stamps/{department}`         | bearer   | the system administrator (§20.3) |
| 18zzr| GET      | `/api/documents/stamps/{department}/image`   | bearer   | the system administrator (§20.3) |
| 18zzs| GET      | `/api/documents/letterhead`                  | bearer   | `documents.templates.manage` (§20.4) |
| 18zzt| POST     | `/api/documents/letterhead/{part}`           | bearer   | `documents.templates.manage` (§20.4) |
| 18zzu| GET      | `/api/documents/letterhead/{part}/image`     | bearer   | `documents.templates.manage` (§20.4) |
| 18zzv| DELETE   | `/api/documents/letterhead/{part}`           | bearer   | `documents.templates.manage` (§20.4) |
| 18zzw| POST     | `/api/documents`                             | bearer   | a unit's manager (§20.6) |
| 18zzx| GET      | `/api/documents`                             | bearer   | own boxes; `all` needs `documents.view` (§20.7) |
| 18zzy| GET      | `/api/documents/{document}`                  | bearer   | creator, step holder or `documents.view` (§20.8) |
| 18zzz| GET      | `/api/documents/{document}/file`             | bearer   | creator, step holder or `documents.view` (§20.8) |
| 18zzza| POST     | `/api/documents/{document}/decision`         | bearer   | the caller's own step (§20.9) |
| 18zzzb| GET      | `/api/documents/{document}/comments`         | bearer   | creator, step holder or `documents.view` (§20.10) |
| 18zzzc| POST     | `/api/documents/{document}/comments`         | bearer   | creator, step holder or `documents.view` (§20.10) |
| 18zzzd| GET      | `/api/documents/{document}/attachments/{attachment}` | bearer   | creator, step holder or `documents.view` (§20.11) |
| 18zzze| DELETE   | `/api/documents/{document}`                  | bearer   | creator or the system administrator (§20.12) |
| 18zzzf| POST     | `/api/documents/{document}/close`            | bearer   | the system administrator alone (§20.14) |
| 18zzzg| GET      | `/api/documents/attention`                   | bearer   | the system administrator alone (§20.14) |
| 18zzzh| GET      | `/api/documents/template-categories`         | bearer   | any signed-in account (§20.15) |
| 18zzzi| POST     | `/api/documents/template-categories`         | bearer   | `documents.templates.manage` (§20.15) |
| 18zzzj| PUT      | `/api/documents/template-categories/{category}` | bearer   | `documents.templates.manage` (§20.15) |
| 18zzzk| DELETE   | `/api/documents/template-categories/{category}` | bearer   | `documents.templates.manage` (§20.15) |
| 18zzzl| GET      | `/api/documents/templates`                   | bearer   | any signed-in account; inactive ones and the page for `documents.templates.manage` (§20.15) |
| 18zzzm| GET      | `/api/documents/templates/{template}`        | bearer   | any signed-in account; inactive ones and the page for `documents.templates.manage` (§20.15) |
| 18zzzn| POST     | `/api/documents/templates`                   | bearer   | `documents.templates.manage` (§20.15) |
| 18zzzo| POST     | `/api/documents/templates/preview`           | bearer   | `documents.templates.manage` (§20.15) |
| 18zzzp| PUT      | `/api/documents/templates/{template}`        | bearer   | `documents.templates.manage` (§20.15) |
| 18zzzq| DELETE   | `/api/documents/templates/{template}`        | bearer   | `documents.templates.manage` (§20.15) |
| 18zzzr| GET      | `/api/documents/numbers/next`                | bearer   | a unit's manager (§20.16) |
| 18zzzs| GET      | `/api/documents/registers/{department}`      | bearer   | the إدارة's own manager or `documents.view` (§20.16) |
| 18zzzt| POST     | `/api/documents/to-employee`                 | bearer   | the manager of HR or a unit under it (§20.17) |
| 18zzzu| POST     | `/api/documents/{document}/sign`             | bearer   | the recipient alone (§20.17) |
| 18zzzv| POST     | `/api/documents/{document}/refuse`           | bearer   | the recipient alone (§20.17) |
| 18zzzw| GET      | `/api/hr/employees/{employee}/filed-documents` | bearer | `hr.employees.view` + row scope; salary types need `hr.employees.viewSalary`, identity types `hr.employees.viewIdentity` (§8.6) |
| 18zzzx| GET      | `/api/hr/employees/{employee}/filed-documents/{document}/file` | bearer | the same (§8.6) |
| 18zzzxa| POST     | `/api/hr/employees/{employee}/filed-documents` | bearer | `hr.papers.manage` + row scope (§8.6) |
| 18zzzxb| PATCH    | `/api/hr/employees/{employee}/filed-documents/{document}` | bearer | the same (§8.6) |
| 18zzzxc| DELETE   | `/api/hr/employees/{employee}/filed-documents/{document}` | bearer | the same; a reason (§8.6) |
| 18zzzxd| GET      | `/api/hr/paper-uploads` | bearer | `hr.papers.manage`; own scope, never one's own (§8.7) |
| 18zzzxe| GET      | `/api/hr/paper-uploads/{upload}/file` | bearer | the same (§8.7) |
| 18zzzxf| POST     | `/api/hr/paper-uploads/{upload}/accept` | bearer | the same (§8.7) |
| 18zzzxg| POST     | `/api/hr/paper-uploads/{upload}/reject` | bearer | the same; a reason (§8.7) |
| 18zzzxh| GET      | `/api/hr/paper-requirements` | bearer | `hr.papers.manage` (§8.8) |
| 18zzzxi| PUT      | `/api/hr/paper-requirements` | bearer | `hr.papers.manage` over the whole company (§8.8) |
| 18zzzxj| GET      | `/api/hr/employees/{employee}/required-papers` | bearer | `hr.papers.manage` + row scope (§8.8) |
| 18zzzxk| GET      | `/api/hr/paper-status` | bearer | `hr.papers.manage`; own scope (§8.8) |
| 18zzzxl| GET      | `/api/me/papers` | bearer | — (self-scoped, §17.5) |
| 18zzzxm| GET      | `/api/me/papers/{document}/file` | bearer | — (self-scoped, §17.5) |
| 18zzzxn| POST     | `/api/me/papers/uploads` | bearer | — (self-scoped, §17.5) |
| 18zzzxo| GET      | `/api/me/papers/uploads/{upload}/file` | bearer | — (self-scoped, §17.5) |
| 18zzzxp| POST     | `/api/me/papers/uploads/{upload}/withdraw` | bearer | — (self-scoped, §17.5) |
| 18zzzxq| GET      | `/api/hr/employees/{employee}/contracts` | bearer | `hr.employees.view` + row scope (§8.9) |
| 18zzzxr| POST     | `/api/hr/employees/{employee}/contracts` | bearer | `hr.contracts.manage` + row scope (§8.9) |
| 18zzzxs| PATCH    | `/api/hr/employees/{employee}/contracts/{contract}` | bearer | `hr.contracts.manage` + row scope (§8.9) |
| 18zzzxt| DELETE   | `/api/hr/employees/{employee}/contracts/{contract}` | bearer | `hr.contracts.manage` + row scope (§8.9) |
| 18zzzxu| POST     | `/api/hr/employees/{employee}/contracts/{contract}/copy` | bearer | `hr.contracts.manage` + row scope, and `hr.employees.viewSalary` (§8.9) |
| 18zzzxv| GET      | `/api/hr/contracts` | bearer | `hr.contracts.manage`; own scope (§8.9) |
| 18zzzxv1| GET     | `/api/hr/employees/{employee}/separations` | bearer | `hr.separations.manage` + row scope (§8.10) |
| 18zzzxv2| POST    | `/api/hr/employees/{employee}/separations` | bearer | `hr.separations.manage` + row scope (§8.10) |
| 18zzzxv3| GET     | `/api/hr/separations` | bearer | `hr.separations.manage`; own scope (§8.10) |
| 18zzzxv4| GET     | `/api/hr/separations/{separation}` | bearer | `hr.separations.manage` over the employee, or a step of its approval (§8.10) |
| 18zzzxv5| PATCH   | `/api/hr/separations/{separation}` | bearer | `hr.separations.manage` over the employee (§8.10) |
| 18zzzxv6| POST    | `/api/hr/separations/{separation}/cancel` | bearer | `hr.separations.manage` over the employee (§8.10) |
| 18zzzxv7| POST    | `/api/hr/employees/{employee}/return` | bearer | `hr.separations.manage` + row scope (§8.10) |
| 18zzzxv8| GET     | `/api/hr/home` | bearer | any of five; each number its own (§8.11) |
| 18zzzxv9| GET     | `/api/hr/employees/export` | bearer | `hr.employees.view`; own scope (§8.12) |
| 18zzzxv10| GET    | `/api/hr/contracts/export` | bearer | `hr.contracts.manage`; own scope (§8.12) |
| 18zzzxv11| GET    | `/api/hr/separations/export` | bearer | `hr.separations.manage`; own scope (§8.12) |
| 18zzzxv12| GET    | `/api/attendance/report/monthly/export` | bearer | `attendance.records.view`; own scope (§8.12) |
| 18zzzxv13| GET    | `/api/leave/requests/export` | bearer | `leave.requests.view`; own scope (§8.12) |
| 18zzzxw1| GET     | `/api/me/requests` | bearer | any account with an employee (§24.3) |
| 18zzzxw2| GET     | `/api/me/requests/types` | bearer | the same (§24.1) |
| 18zzzxw3| POST    | `/api/me/requests` | bearer | the same (§24.2) |
| 18zzzxw4| GET     | `/api/requests` | bearer | `hr.requests.view`; own scope (§24.5) |
| 18zzzxw5| GET     | `/api/requests/{administrativeRequest}` | bearer | its sender, its approvers, or `hr.requests.view` over the employee (§24.4) |
| 18zzzxw6| GET     | `/api/requests/{administrativeRequest}/attachments/{attachment}` | bearer | the same (§24.4) |
| 18zzzxw7| GET     | `/api/requests/types` | bearer | `hr.requests.types.manage` (§24.6) |
| 18zzzxw8| POST    | `/api/requests/types` | bearer | `hr.requests.types.manage` (§24.6) |
| 18zzzxw9| PATCH   | `/api/requests/types/{administrativeRequestType}` | bearer | `hr.requests.types.manage` (§24.6) |
| 18zzzxw10| DELETE  | `/api/requests/types/{administrativeRequestType}` | bearer | `hr.requests.types.manage` (§24.6) |
| 18zzzxx1| GET     | `/api/custody` | bearer | `custody.manage`, or `custody.view` in its scope (§25.2) |
| 18zzzxx2| GET     | `/api/custody/export` | bearer | the same (§25.2) |
| 18zzzxx3| GET     | `/api/custody/options` | bearer | the same (§25.1) |
| 18zzzxx4| GET     | `/api/custody/people` | bearer | `custody.manage` (§25.1) |
| 18zzzxx5| POST    | `/api/custody/items` | bearer | `custody.manage` (§25.3) |
| 18zzzxx6| GET     | `/api/custody/items/{item}` | bearer | `custody.manage`, or `custody.view` over someone who has or had it (§25.4) |
| 18zzzxx7| PATCH   | `/api/custody/items/{item}` | bearer | `custody.manage` (§25.3) |
| 18zzzxx8| DELETE  | `/api/custody/items/{item}` | bearer | `custody.manage` (§25.3) |
| 18zzzxx9| POST    | `/api/custody/items/{item}/retire` | bearer | `custody.manage` (§25.3) |
| 18zzzxx10| POST    | `/api/custody/items/{item}/restore` | bearer | `custody.manage` (§25.3) |
| 18zzzxx11| POST    | `/api/custody/handovers` | bearer | `custody.manage` (§25.5) |
| 18zzzxx12| PATCH   | `/api/custody/handovers/{handover}` | bearer | `custody.manage` (§25.5) |
| 18zzzxx13| POST    | `/api/custody/handovers/{handover}/cancel` | bearer | `custody.manage` (§25.5) |
| 18zzzxx14| POST    | `/api/custody/handovers/{handover}/return` | bearer | `custody.manage` (§25.6) |
| 18zzzxx15| PATCH   | `/api/custody/handovers/{handover}/return` | bearer | `custody.manage` (§25.6) |
| 18zzzxx16| POST    | `/api/custody/handovers/{handover}/incidents` | bearer | `custody.manage` (§25.6) |
| 18zzzxx17| PATCH   | `/api/custody/incidents/{incident}` | bearer | `custody.manage` (§25.6) |
| 18zzzxx18| POST    | `/api/custody/incidents/{incident}/waive` | bearer | `custody.manage` (§25.6) |
| 18zzzxx19| POST    | `/api/custody/incidents/{incident}/deductions` | bearer | `custody.manage` (§25.7) |
| 18zzzxx20| GET     | `/api/custody/deductions/{deduction}` | bearer | whoever reads that custody, or its step is or was with (§25.7) |
| 18zzzxx21| POST    | `/api/custody/deductions/{deduction}/cancel` | bearer | `custody.manage` (§25.7) |
| 18zzzxx22| POST    | `/api/custody/deductions/{deduction}/taken` | bearer | `custody.manage` (§25.7) |
| 18zzzxx23| GET     | `/api/hr/employees/{employee}/custody` | bearer | whoever reads that custody, or the employee themself (§25.4) |
| 18zzzxx24| GET     | `/api/me/custody` | bearer | any account with an employee (§25.8) |
| 18zzzxx25| POST    | `/api/me/custody/sign` | bearer | the same (§25.8) |
| 18zzzxx26| POST    | `/api/me/custody/{handover}/object` | bearer | the same (§25.8) |
| 18zzzxv8| GET     | `/api/hr/employees/{employee}/periods` | bearer | `hr.employees.view` + row scope (§8.10) |
| 18zzzxw| GET      | `/api/me/contracts` | bearer | — (self-scoped, §17.6) |
| 18zzzxx| GET      | `/api/me/contract-renewals` | bearer | — (self-scoped, §17.7) |
| 18zzzxy| PUT      | `/api/me/contract-renewals/{contract}` | bearer | — (the employee's direct manager, §17.7) |
| 18zzzy| POST     | `/api/announcements`                         | bearer   | the system administrator or the HR manager (§21.1) |
| 18zzzz| GET      | `/api/announcements`                         | bearer   | the same; own, or all for the administrator (§21.2) |
| 18zzzza| GET     | `/api/announcements/{announcement}`          | bearer   | its sender or the administrator (§21.2) |
| 18zzzzb| GET     | `/api/announcements/{announcement}/attachments/{attachment}` | bearer | the same (§21.2) |
| 18zzzzc| DELETE  | `/api/announcements/{announcement}`          | bearer   | its sender or the administrator (§21.4) |
| 18zzzzd| GET     | `/api/me/announcements`                      | bearer   | — (self-scoped, §21.3) |
| 18zzzze| GET     | `/api/me/announcements/{announcement}`       | bearer   | a recipient (§21.3) |
| 18zzzzf| GET     | `/api/me/announcements/{announcement}/attachments/{attachment}` | bearer | a recipient (§21.3) |
| 18zzzzg| GET     | `/api/me/documents-abilities`                | bearer   | — (self-scoped, §20.18) |
| 18zzzzh| GET     | `/api/documents/approvers`                   | bearer   | a unit's manager (§20.18) |
| 18zzzzi| GET     | `/api/documents/statistics`                  | bearer   | `documents.view` (§20.18) |
| 18zzzzj| GET/POST | `/api/tasks`                                | bearer   | what the caller sees / a unit's manager (§22.2–§22.3) |
| 18zzzzk| GET     | `/api/tasks/assignable`                      | bearer   | a unit's manager (§22.2) |
| 18zzzzk2| GET    | `/api/tasks/collaborators/search`            | bearer   | a unit's manager (§22.2) |
| 18zzzzl| GET/PATCH/DELETE | `/api/tasks/{task}`                 | bearer   | who sees it / the assigner (§22.4–§22.5) |
| 18zzzzm| POST    | `/api/tasks/{task}/cancel`                   | bearer   | the assigner or المدير العام (§22.5) |
| 18zzzzn| POST/DELETE | `/api/tasks/{task}/collaborators[/{employee}]` | bearer | the assigner (§22.5) |
| 18zzzzo| POST    | `/api/tasks/{task}/start`, `/submissions`    | bearer   | the assignee (§22.6) |
| 18zzzzp| POST    | `/api/tasks/{task}/submissions/{submission}/accept`, `/return` | bearer | the reviewer (§22.6) |
| 18zzzzq| POST    | `/api/tasks/{task}/extensions`               | bearer   | the assignee (§22.7) |
| 18zzzzr| POST    | `/api/tasks/{task}/extensions/{extension}/approve`, `/reject` | bearer | the reviewer (§22.7) |
| 18zzzzs| GET/POST | `/api/tasks/{task}/comments`                | bearer   | who sees it / its parties (§22.8) |
| 18zzzzt| GET     | `/api/tasks/{task}/attachments/{attachment}` | bearer   | who sees it (§22.8) |
| 18zzzzu| GET/POST | `/api/tasks/series`                         | bearer   | who sees it / a unit's manager (§22.11) |
| 18zzzzv| GET/PATCH | `/api/tasks/series/{series}`               | bearer   | who sees it / its assigner (§22.11) |
| 18zzzzw| POST    | `/api/tasks/series/{series}/stop`            | bearer   | its assigner or المدير العام (§22.11) |
| 18zzzzx| POST/DELETE/GET | `/api/tasks/series/{series}/attachments[/{attachment}]` | bearer | its assigner / who sees it (§22.11) |
| 18zzzzy| GET     | `/api/tasks/statistics`                      | bearer   | `tasks.statistics.view` (§22.12) |
| 18zzzzz| GET/POST/PATCH/DELETE | `/api/performance/cycles[/{cycle}]` and `/readiness`, `/start`, `/extensions` | bearer | `performance.cycles.manage` (§23.1–§23.3) |
| 18zzzzz2| GET/POST/PATCH/DELETE | `/api/performance/templates…`, `/api/performance/rules…` | bearer | `performance.templates.manage` (§23.4, §23.5) |
| 18zzzzz3| GET    | `/api/performance/evaluations?view=`         | bearer   | any account; its own lists (§23.8) |
| 18zzzzz4| GET/PUT | `/api/performance/evaluations/{evaluation}/parts/{part}` | bearer | by position / `performance.evaluations.score` (§23.6, §23.7) |
| 18zzzzz5| POST   | `/api/performance/evaluations/{evaluation}/parts/{part}/submit` | bearer | the same (§23.7) |
| 18zzzzz6| POST   | `/api/performance/evaluations/submit-hr`     | bearer   | `performance.evaluations.score` (§23.7) |
| 18zzzzz7| GET/POST | `/api/performance/notes`                   | bearer   | a manager over the employee (§23.9) |
| 18zzzzz8| GET    | `/api/performance/notes/{note}/attachments/{attachment}` | bearer | who reads the note (§23.9) |
| 18zzzzz9| GET    | `/api/performance/evaluations/{evaluation}`  | bearer   | by position / `performance.evaluations.view` (§23.12) |
| 18zzzzz10| POST  | `/api/performance/evaluations/{evaluation}/pass`, `/return` | bearer | whoever holds the step (§23.11) |
| 18zzzzz11| POST  | `/api/performance/evaluations/{evaluation}/reopen` | bearer | HR's manager (§23.16) |
| 18zzzzz12| GET/POST | `/api/performance/batches`, `/api/performance/cycles/{cycle}/batches/{division}[/approve]` | bearer | المدير العام (§23.13) |
| 18zzzzz13| POST  | `/api/performance/evaluations/{evaluation}/review-request/decide`, `/confirm`, `/send-back` | bearer | whoever holds the request (§23.15) |
| 18zzzzz14| GET/POST | `/api/performance/plans[/{plan}]`, `/api/performance/plans/{plan}/tasks` | bearer | by position / `performance.evaluations.view` (§23.14) |
| 18zzzzz15| GET/POST | `/api/me/evaluations[/{evaluation}]`, `/acknowledge`, `/review-request` | bearer | — (self-scoped, §23.15) |
| 18zzzzz16| GET    | `/api/performance/reports/{report}`          | bearer   | by position / `performance.reports.view` (§23.18) |
| 18zzzzz17| GET    | `/api/performance/monthly?month=`            | bearer   | by position / `performance.reports.view` (§23.19) |
| 18zzzzz18| GET    | `/api/performance/reports/filters`, `/api/performance/monthly/filters` | bearer | the same as what they narrow (§23.18, §23.19) |
| 19| GET         | `/api/auth/audit-logs`                       | bearer   | `auth.audit.view`      |
| 20| GET         | `/api/auth/audit-logs/{auditLog}`            | bearer   | `auth.audit.view`      |
| 21| GET         | `/api/departments`                           | bearer   | `departments.view`     |
| 22| POST        | `/api/departments`                           | bearer   | `departments.create`   |
| 23| GET         | `/api/departments/{department}`              | bearer   | `departments.view`     |
| 24| PUT/PATCH   | `/api/departments/{department}`              | bearer   | `departments.update`   |
| 25| DELETE      | `/api/departments/{department}`              | bearer   | `departments.delete`   |
| 26| GET         | `/api/hr/employees`                          | bearer   | `hr.employees.view`    |
| 27| POST        | `/api/hr/employees`                          | bearer   | `hr.employees.create`  |
| 28| GET         | `/api/hr/employees/{employee}`               | bearer   | `hr.employees.view`    |
| 29| PUT/PATCH   | `/api/hr/employees/{employee}`               | bearer   | `hr.employees.update`  |
| 30| DELETE      | `/api/hr/employees/{employee}`               | bearer   | `hr.employees.delete`  |
| 31| GET         | `/api/hr/job-titles`                         | bearer   | `hr.job_titles.view`   |
| 32| POST        | `/api/hr/job-titles`                         | bearer   | `hr.job_titles.create` |
| 33| GET         | `/api/hr/job-titles/{jobTitle}`              | bearer   | `hr.job_titles.view`   |
| 34| PUT/PATCH   | `/api/hr/job-titles/{jobTitle}`              | bearer   | `hr.job_titles.update` |
| 35| DELETE      | `/api/hr/job-titles/{jobTitle}`              | bearer   | `hr.job_titles.delete` |
| 36| GET         | `/api/hr/employees/{employee}/assignments`   | bearer   | `hr.assignments.view`  |
| 37| POST        | `/api/hr/employees/{employee}/assignments`   | bearer   | `hr.assignments.create`|
| 38| GET         | `/api/hr/employees/{employee}/warnings`      | bearer   | `hr.warnings.view`     |
| 39| POST        | `/api/hr/employees/{employee}/warnings`      | bearer   | `hr.warnings.create`   |
| 40| PUT/PATCH   | `/api/hr/warnings/{warning}`                 | bearer   | `hr.warnings.update`   |
| 41| DELETE      | `/api/hr/warnings/{warning}`                 | bearer   | `hr.warnings.delete`   |

⚙️ **88 routes** under `/api` in `route:list` (2026-10-20): the 41 above, the
sessions and device-token routes of work order §4.3 (3a–3c, 18a, 18b — six
routes), thirteen attendance routes (18c–18n), six approvals routes (18o–18t),
sixteen leave routes (18u–18zh), the four `/api/me` routes of §17, and —
2026-10-20, from the parity audit — `GET /api/approvals` (18zr, §15.7) and
`GET /api/leave/on-leave` (18zs, §16.9). The count below is the one from before
them. ⚙️ **111** today (`route:list`, 2026-11-09): those 88, the five import routes
of §18 (18zm–18zq), `GET /api/me/attendance/days` (18zl, §17.4),
`GET /api/me/attendance/{record}` (18zt, §12.5, 2026-11-08), and the sixteen work
shifts routes of §19 (18zu–18zzb, 2026-11-09). ⚙️ **122** since 2026-11-10: those
111 and the eleven of work shifts piece 2 (18zzc–18zzk, §19.6–§19.8; the table's
rows with two methods are two routes each).

**40 endpoints.** Batch 2 added eleven — the job-title catalogue (5), posting
history (2, read and append only), and warnings (4). سجل التدقيق added the two
above, both reads: there is no third, because the table is append-only.

---

## 11. Frontend integration checklist

1. **HTTP client:** set base URL `{APP_URL}/api`, default headers `Accept: application/json` + `Content-Type: application/json`.
2. **Auth interceptor:** attach `Authorization: Bearer {access_token}` on every request.
3. **Refresh flow:** trigger on the HTTP **`401` status** — still the status, not the body, even though `401` now carries the envelope like everything else. Call `/api/auth/refresh` once with the stored refresh token, swap in the new pair, and retry the failed request. If refresh fails (any `401`), clear tokens and route to login. Do **not** refresh on `403` (that's a permission denial or a disabled account, not an expired token) — and note that `403` also has `success: false`, which is exactly why the trigger is the status code.
4. **Single‑use refresh:** persist the new `refresh_token` returned by **both** login and refresh; never reuse an old one. Store it where your JS can read it — it is sent in the request body, not a cookie.
5. **Session bootstrap:** on app start, if a token exists, call `/api/auth/me` to validate it and (re)load the user **and their `permissions`**.
6. **Error handling:** read `success` on **every** response — there are no longer any exceptions. On `false`, show `message` (always Arabic and display-ready) and, if `errors` exists, map field errors to inputs. Still route `401` (→ refresh) and `429` (→ back off via `Retry-After`) by **status code**, because what you do about them depends on the status, not on `success`.
7. **Permission‑aware UI:** gate actions on the `permissions` array from login/`me` (e.g. `permissions.includes('hr.employees.create')`); hide/disable what the user can't do to avoid `403`s. No extra request needed — it works for non‑admins too.
8. **Notification badge:** poll `/api/auth/notifications/unread-count` on an interval. It is one of exactly **two** endpoints meant to be polled — the other is the notification list itself, and both are excluded from the audit trail for that reason. **Never poll anything else**, and least of all `/api/auth/audit-logs`, which records every read of itself (§9).
9. **Lists:** **all twelve** list endpoints are paginated — the three attendance reports (§14) are computed objects, not lists, and are not and page identically — items in `data`, a sibling `meta` block of exactly six keys. Use `?page=N` and `?per_page=N` (default 15, clamped 1–100), and build the pager from `meta.last_page`. Read `meta.per_page` back rather than assuming your requested size was applied. Roles and users were unpaginated before 2026-09-08 and are not any more.
10. **Correlation:** send an `X-Request-Id` per user action and log the one that comes back on every response — it is recorded server-side on the matching audit rows, which turns a vague bug report into an exact lookup.

---

## 12. Attendance — الحضور (self-service)

⚙️ **New 2026-10-16** (work order §4.5, slice 1). The employee's own
attendance, ported from legacy's `/api/attendance/record`, `/sync` and
`/my-records` with legacy's rules and Arabic messages. Build notes:
[`ATTENDANCE_BUILD.md`](ATTENDANCE_BUILD.md). The employee's month of day
states, for the app's calendar, is §17.4 (2026-10-26).

**Who may call them:** any authenticated account **linked to an employee**. No
permission — the routes are self-scoped and always act on the caller's own
employee. An account with no employee gets **403**. Recording also needs the
employee to be **active**: a suspended employee gets **422** on record and
sync, but can still read their history.

**Differences from legacy a client must know:**

- `type` is an **int**: `1` حضور (check-in), `2` انصراف (check-out) — not the
  strings `check_in` / `check_out`. Every enum ships as `{field}` +
  `{field}_label`.
- Responses use the standard envelope.
- **There is no selfie URL.** Selfies are private; `has_selfie` says whether one
  exists. (An authorised endpoint to view one comes with the HR side.)
- **`client_uuid`** — optional, a UUID the phone generates per record. Send it:
  a retry of a submission that did save comes back as **success with the saved
  record** instead of "already checked in". Without it, behaviour is legacy's.

⚙️ **Work shifts — 2026-11-09** (§19; decision round 2026-11-09). A record
belongs to a **shift**, not to the calendar date it was tapped on:

- Everyone has a schedule — their own (§19.3) or the default `OFFICE`,
  09:00–16:00, Saturday to Thursday.
- A check-in is for the first **duty** whose window — from **60 minutes before
  its start to its end** — holds the moment and has no check-in yet. ⚙️
  2026-11-11: the 60 minutes, the 4-hour close below and the graces of §14 are
  **each shift's own rules** (§19.1, `rules`), those values being the
  defaults; a duty opens by its first shift's rules and closes by its last's. Its
  `shift_date` is the duty's start date: a night shift's records carry the
  evening it began, a guard's 72-hour duty its first day.
- A check-in that fits no window — a day off, before the window opens, after
  the shift ended — is **accepted and flagged**, `outside_schedule: true`, and
  dated by the moment.
- A check-out closes the latest open check-in whose duty has not **closed** —
  its end plus **4 hours** (an outside-schedule check-in: the end of its date).
  It is judged on the moment it was **tapped**: an offline check-out tapped
  before the close lands whenever it syncs (S-2 still holds).
- The reminder goes at the duty's end, once; at the close an open check-in
  becomes a missing check-out (the shift clock, every five minutes).

### 12.1 Record a check-in or check-out

```
POST /api/me/attendance        multipart/form-data
```

| Field | Rules |
|---|---|
| `type` | required, `1` (check-in) or `2` (check-out) |
| `latitude` | required, number, −90…90 |
| `longitude` | required, number, −180…180 |
| `selfie` | required, image, ≤ 10 MB |
| `recorded_at` | required, date-time — the moment on the phone; an offset is honoured and normalised to Asia/Damascus. ⚙️ 2026-10-20: at most **10 minutes** ahead of the server's clock (`ATTENDANCE_MAX_CLOCK_AHEAD`) |
| `client_uuid` | optional, UUID |

**201** → `{ success, message: "تم تسجيل الحضور بنجاح.", data: <record> }`.
**200** → `{ success, message: "هذا السجل محفوظ مسبقاً.", data: <the saved record> }`
when that `client_uuid` was already saved.

**422 — the business rules** (legacy's, unchanged; `message` is display-ready):

| Rule | `message` |
|---|---|
| ⚙️ 2026-11-09 — a check-in while another is still open | لديك تسجيل حضور قائم؛ يجب تسجيل الانصراف أولاً. |
| ⚙️ 2026-11-09 — a second check-in for the same shift, even after checking out | لديك تسجيل حضور قائم بالفعل لهذه الوردية. |
| a second check-in outside the schedule on one date | لديك تسجيل حضور قائم بالفعل لهذا اليوم. |
| check-in on approved leave over the shift the moment falls in | لا يمكن تسجيل الحضور أثناء إجازة معتمدة لهذا اليوم. |
| ⚙️ 2026-11-09 — check-out with no open check-in: none, already checked out, or tapped after its shift closed | لا يمكن تسجيل الانصراف بدون تسجيل حضور قائم. |
| check-out at or before the check-in | وقت الانصراف يجب أن يكون بعد وقت الحضور. |
| check-out within 60 minutes of the check-in | لا يمكن تسجيل الانصراف قبل مرور 60 دقيقة على الحضور. |
| a suspended employee | لا يمكن تسجيل الحضور لموظف ليس على رأس عمله. |
| ⚙️ 2026-10-20 — `recorded_at` more than 10 minutes in the future (parity audit S-6; legacy accepted it) | وقت التسجيل لا يمكن أن يكون في المستقبل. |

A refused event stores no selfie. ⚙️ **2026-11-09:** a check-in on a day off or
outside its shift's window is **not** refused — it is saved with
`outside_schedule: true` (S10).

⚙️ **2026-10-20 (parity audit S-2):** a check-out for a day that already
closed — an offline queue synced the next morning — clears the check-in's
missing-check-out flag (`status` back to `null`), so every report agrees the
day was completed. Legacy left the flag.

**The record object:**

```json
{
  "id": 41,
  "employee_id": 7,
  "type": 2,
  "type_label": "انصراف",
  "status": null,
  "status_label": null,
  "source": 1,
  "source_label": "تسجيل مباشر",
  "recorded_at": "2026-06-21T16:00:00+03:00",
  "shift_date": "2026-06-21",
  "outside_schedule": false,
  "work_hours": 8,
  "work_hours_formatted": "8h 0m",
  "latitude": 33.5,
  "longitude": 36.3,
  "has_selfie": true,
  "client_uuid": "7d0f6f2e-3b1a-4c5e-9a8b-1f2e3d4c5b6a",
  "is_corrected": false,
  "corrected_at": null,
  "correction_note": null,
  "is_rejected": false,
  "rejected_at": null,
  "rejection_reason": null,
  "rejection_reason_label": null,
  "rejection_note": null,
  "created_at": "2026-06-21T16:00:02+03:00"
}
```

- `work_hours` is on the **check-out** row only; `null` on a check-in. It is
  the actual time between the two; how a guard's 72 hours spread over three
  shifts is §14.3's.
- ⚙️ 2026-11-09: `shift_date` — the date of the shift the record belongs to
  (a check-out carries its check-in's); `outside_schedule` — no shift's window
  fitted the check-in.
- `status` is `1` («انصراف مفقود») on a check-in the day closed on without a
  check-out, `null` otherwise.
- `source`: `1` تسجيل مباشر · `2` مزامنة بعد انقطاع · `3` تصحيح من الموارد البشرية.
- A **rejected** row (`is_rejected: true`) was refused by HR: it no longer
  counts, and the employee may record that day again.

### 12.2 Sync the offline queue

```
POST /api/me/attendance/sync   multipart/form-data
```

`records[]` — each with `type`, `latitude`, `longitude`, `recorded_at` and
optional `client_uuid`, as above — and `selfies[]`, matched to `records[]` **by
index**.

Each entry is recorded **on its own**: one refusal does not stop the others.

**200** →

```json
{
  "success": true,
  "message": "تمت مزامنة السجلات.",
  "data": {
    "succeeded": [ <record>, ... ],
    "failed": [ { "index": 1, "entry": { ...as sent... }, "error": "لديك تسجيل حضور قائم؛ يجب تسجيل الانصراف أولاً." } ]
  }
}
```

- A missing selfie fails **that entry** with «الصورة الشخصية مطلوبة لكل سجل.».
- An entry whose `client_uuid` is already saved is in `succeeded`, as the saved
  record — so a queue re-sent after a dropped connection empties cleanly.
- `error` is display-ready. An unexpected server failure reads «تعذر حفظ هذا
  السجل، يرجى المحاولة لاحقاً.» and is logged server-side; nothing about the
  server leaks into it.
- A malformed request (a missing field in an entry) is a **422** for the whole
  request, naming the field as `records.N.field`.

### 12.3 My records

```
GET /api/me/attendance
```

Paginated (the standard `meta`). **Without a date filter it lists today**, as
legacy does.

| Query | |
|---|---|
| `date` | one day, `Y-m-d` |
| `from`, `to` | a range (`to` ≥ `from`) |
| `month` (+ `year`) | a month; `year` defaults to this year |
| `year` | a year |
| `type` | `1` or `2` |
| `missing_checkout`, `is_corrected`, `rejected` | `0`/`1`/`true`/`false` |
| `work_hours_min`, `work_hours_max` | an hours range (max ≥ min) |
| `sort` | `recorded_at`, `date`, `type`, `status`, `work_hours`, `created_at`, `rejected_at`, `id`; `-` prefix for descending. Default newest first. An unknown key is a **422** |

Date filters apply in that order of precedence: `date`, then `from`/`to`, then
`month`, then `year`.

### 12.4 My selfie

```
GET /api/me/attendance/{record}/selfie
```

Streams the image of one of the caller's **own** records (`Cache-Control:
private, no-store`). A colleague's record id is a **404** — whether it exists
is not the caller's to learn. **404** «لا توجد صورة لهذا السجل.» when the record
has no selfie (an HR-corrected check-out) or its file was deleted after three
months.

### 12.5 One of my records

⚙️ **New 2026-11-07 (app slice 6).**

```
GET /api/me/attendance/{record}
```

**200** → `{ data: <the record object of §12.1> }`, refused records included.

A notification about a record carries only its id (§6: `reference` /
`reference_id`), and this is how a client finds the day it is about. Self-scoped:
a colleague's record, an unknown id and an account with no employee are all the
same **404**, so whether a record exists is not the caller's to learn.

---

## 13. Attendance — oversight (HR and managers)

⚙️ **New 2026-10-16** (work order §4.5, slice 2a). Legacy's `/attendance/records`,
`/records/{record}/checkout`, `/records/{record}/reject`.

**Scope.** Every route is row-scoped through the employee's **current** unit
(GAP-3, decision D6): a company-wide grant reaches everyone, a unit grant that
unit and everything under it, a «الوحدات التي أديرها» grant the units its holder
manages. After a transfer the new unit's reach covers the person's whole
history and the old unit's none of it. An out-of-reach record is **403**
`out_of_scope`, before any body is read; an unknown id is **404**.

⚙️ **2026-10-20 (parity audit C-3):** correcting, refusing and un-refusing a
record of an employee who is **not on duty** — suspended or terminated — is
**422** «لا يمكن تنفيذ هذا الإجراء: الموظف ليس على رأس عمله.». Their records
stay readable.

| Permission | Allows |
|---|---|
| `attendance.records.view` | the list and the selfie |
| `attendance.records.correct` | recording a forgotten check-out |
| `attendance.records.reject` | refusing a record and undoing a refusal |

Rows are the record object of §12.1, plus:

```json
"employee": { "id": 7, "full_name": "نور أحمد الشامي", "employee_number": "582974607" },
"corrected_by": null,
"rejected_by": { "id": 4, "name": "سامر خالد الحلبي" }
```

`corrected_by` / `rejected_by` are the **accounts** that acted — `name` is their
employee's name, or the account's email for an account with no employee.

### 13.1 The records list

```
GET /api/attendance/records        (attendance.records.view)
```

Paginated (15 by default, as everywhere in this API — legacy paged by 25).
**Without a date filter it lists today.** Every filter of §12.3, plus:

| Query | |
|---|---|
| `employee_id`, `employee_ids` | one or several employees (`employee_ids=3,7` or an array) |
| `department_id`, `department_ids` | one or several units — **each with every unit under it**, as legacy's department filter covered its sections |
| `search` | a name part or the staff number; `%` and `_` match themselves |
| `rejection_reason` | `1` location · `2` selfie · `3` other |
| `created_from`, `created_to` | when the server received the record |
| `sort` | §12.3's keys plus `employee_name`, `employee_number` |

A filter naming a unit outside the caller's reach returns nothing — it never
widens the reach.

### 13.2 A record's selfie

```
GET /api/attendance/records/{record}/selfie        (attendance.records.view)
```

As §12.4, for a record in reach.

### 13.3 Record a forgotten check-out

```
PATCH /api/attendance/records/{record}/checkout    (attendance.records.correct)
```

| Field | Rules |
|---|---|
| `checked_out_at` | required, date-time |
| `note` | optional, ≤ 500 |

`{record}` is the day's **check-in**. A check-out row is written — `source: 3`,
`is_corrected: true`, the corrector, the note, no selfie, the day's hours — and
the check-in's missing-check-out flag is cleared. The 60-minute guard does not
apply.

**200** → `{ data: { check_in: <record>, check_out: <record> }, message: "تم تصحيح الانصراف بنجاح." }`

**422:** «يجب اختيار سجل دخول لتصحيح الانصراف.» (not a check-in) · «هذا السجل لا
يحتاج إلى تصحيح انصراف.» (the day has its check-out, or the check-in was
refused) · «وقت الانصراف يجب أن يكون بعد وقت الحضور.» · ⚙️ 2026-10-20 (parity
audit S-3; ⚙️ 2026-11-09 its shift's close): «وقت الانصراف يجب أن يكون قبل
انتهاء مهلة الوردية.» (after the shift's end plus 4 hours — a guard's missing
check-out can be corrected to 08:00 on the fourth day) · «وقت الانصراف يجب أن
يكون في يوم الحضور نفسه.» (after the end of the day, for a check-in outside the
schedule) ·
«وقت الانصراف لا يمكن أن يكون في المستقبل.»

### 13.4 Refuse a record

```
PATCH /api/attendance/records/{record}/reject      (attendance.records.reject)
```

| Field | Rules |
|---|---|
| `reason` | required: `1` الموقع المسجَّل لا يطابق موقع العمل · `2` الصورة الشخصية غير صحيحة أو غير واضحة · `3` مخالفة تعليمات تسجيل الحضور |
| `note` | ≤ 500; **required** with reason `3` |

The record is kept as evidence and stops counting everywhere; the employee may
record the day again. **Refusing a check-in refuses that day's check-out with
it** — one decision. The employee is notified (`attendance.record_rejected`,
referencing the record): «لم يتم قبول تسجيل حضورك بتاريخ …: <the reason>.», plus
the note.

**200** → `{ data: { record: <record>, rejected_records: [<record>, ...] }, message: "تم رفض التسجيل وإشعار الموظف." }`
— every row the decision took down, so the day can be redrawn.

**422** «تم رفض هذا السجل مسبقاً.»

### 13.5 Undo a refusal

```
DELETE /api/attendance/records/{record}/reject     (attendance.records.reject)
```

Brings back **the whole decision, and only it** — from either of its rows.
No notification is sent (as legacy).

**200** → `{ data: { record: <the decision's first row>, restored_records: [...] }, message: "تم التراجع عن رفض التسجيل." }`

**422:** «هذا السجل غير مرفوض.» · «لا يمكن التراجع عن الرفض: يوجد تسجيل حضور قائم
لهذا اليوم بالفعل.» · «… يوجد تسجيل انصراف قائم لهذا اليوم بالفعل.» — the day
was recorded again after the refusal, and restoring it would leave two.

---

## 14. Attendance — reports

⚙️ **New 2026-10-16** (work order §4.5, slice 2b). Legacy's `/attendance/report`,
`/report/monthly`, `/report/employee` and `/absent-today`. All four need
**`attendance.records.view`** and see only what the caller's grant reaches
(§13), through the employee's **current** unit.

**Who a report is about.** The daily board reads every employee in reach
**still on the roll** — ⚙️ 2026-10-20 (parity audit C-8): a departed employee,
soft-deleted or terminated, is not counted, as legacy left deleted users out.
The employee grid reads one employee in reach, and a departed one is **404**.
The monthly report and absent-today read those **expected to attend**: active
employees with an active account (decision Q7 — legacy's `attendance_check`
flag is gone). A suspended employee, or one with no account, has no monthly
row and is never absent.

**The days so far** — ⚙️ 2026-10-20 (parity audit S-1). The monthly report
and the grid count only up to **today**: a day after today is neither
expected nor absent (legacy counted it absent), and today counts for a person
only once something is recorded or covers it — a check-in, a refusal, leave —
as `/api/me/summary` already read it. Both say where they stopped in
`counted_to` (`null` when the window starts after today); `working_days` still
names the whole window.

⚠️ ⚙️ **Contract change, 2026-11-11 — per-shift rules (§19.1), additive.**
Late and early departure are judged by the shift's own two graces
(`late_grace_minutes`, `early_leave_grace_minutes`). A day row (§14.1 board,
§14.3 grid, §17.4 my days) gains **`overtime_minutes`** — when the shift counts
overtime, all the minutes after its end once they reach its minimum (a duty:
after its last shift; none on a missing check-out; arriving early is never
overtime) — and **`short_minutes`** — on a completed day only, the shift's
`required_minutes` less the minutes worked within it. A monthly row and
`totals` gain `overtime_count`, `overtime_minutes`, `short_count`,
`short_minutes`; none is a sort key. Both are 0 when nothing applies; nothing
is paid or deducted.

⚠️ ⚙️ **Contract change, 2026-11-09 — work shifts (§19).** Each person's day
comes from **their own schedule**:

- **`working_day`** on a day row (§14.3, §17.4) now means **this person has a
  shift on this date**, and the grid's **`working_days`** counts those dates.
  The daily board's page-level `working_day` and the monthly report's
  `working_days` are the **default** schedule's.
- A day row gains **`shift`** (`{code, name, starts_at, ends_at}`, full
  date-times; `null` on a day off), **`late_minutes`**,
  **`early_departure_minutes`**, **`minutes_within_shift`**,
  **`minutes_outside_shift`** and **`outside_schedule`**. A daily-board row
  gains `shift`, `late_minutes`, `early_departure_minutes`, `outside_schedule`.
- **The days so far** are per shift: a shift with nothing for it is `9` لم
  يُسجَّل بعد until it **ends**, then absent. Absent-today lists people whose
  shift that date has ended.
- **A duty is spread over its shifts.** A guard's one check-in shows on each
  of the duty's three days, each with its share of the hours (they add up to
  the real 72); a shift with none of the presence is absent; a missing
  check-out marks all three. Late is counted on the first shift with presence
  when it starts more than **15 minutes** after the shift's start (09:16 is 16
  minutes late); early departure the same against the end of the last.
  Neither is deducted anywhere (decision S4).
- A check-in outside the schedule is flagged `outside_schedule: true`. Where
  its presence overlaps the date's shift (in at 07:59, out at 16:00) it **is**
  that shift's presence, the time before 09:00 outside. Where it does not (in
  at 16:30, after the shift), the row shows it, all of its time outside, but
  the shift is judged as unrecorded — absent once it has ended. On a date with
  no shift it is a present day of its own.

**The person filters**, on every report: `employee_id` / `employee_ids`,
`department_id` / `department_ids` (each unit with everything under it),
`search` (a name part or the staff number) — as §13.1.

**Day states** (`status`, with `status_label`):

| | | |
|---|---|---|
| `1` حاضر (لم ينصرف بعد) — checked in, not out | `2` حاضر — in and out | `3` انصراف مفقود |
| `4` في إجازة | `5` غياب بعذر — an HR excuse | `6` غائب |
| `7` عطلة — no shift that day (⚙️ 2026-11-09) | `8` تسجيل مرفوض — refused by HR | `9` لم يُسجَّل بعد — a shift not yet ended with nothing for it (⚙️ 2026-11-09; was: after today, or today with nothing yet) |

Legacy used two names for a completed day (`checked_out` on the board,
`present` in the grid); both are `2` here. ⚙️ 2026-11-09: `7` is a date
without a shift in the person's schedule — a Friday under the default, a
guard's rest days — ⚙️ and since 2026-12-14 an official holiday on a schedule
that observes holidays (§19.9); the grid then names it in `holiday` — ⚙️ and
since 2026-12-31 a day between two periods of work (§8.10).

**Not paginated, on purpose.** The three reports are computed objects whose
totals must cover every row — a page of a monthly report with totals for the
page would be a different report. They keep legacy's shape. absent-today is a
list and pages as everywhere (15 by default).

### 14.1 The daily board

```
GET /api/attendance/report?date=2026-06-21
```

`date` defaults to today. `sort` (every section): `employee_name`, `department`,
`status`, `check_in_time`, `check_out_time`, `work_hours`, `-` for descending.

```json
{
  "date": "2026-06-21",
  "working_day": true,
  "checked_in": [ <row> ], "checked_out": [ <row> ], "present": [ <row> ],
  "missing_checkout": [ <row> ], "rejected": [ <row> ],
  "on_leave": [ <leave row> ], "excused": [ <leave row> ],
  "summary": { "checked_in": 1, "checked_out": 1, "present": 2, "on_leave": 0, "excused": 0, "missing_checkout": 1, "rejected": 0 }
}
```

`present` is `checked_in` + `checked_out`. The sections are otherwise disjoint:
`rejected` lists a refused day only when the employee did not record it again
and no leave covers it.

**A row** (keyed on the day's check-in):

```json
{
  "record_id": 41, "check_out_record_id": 42,
  "employee": { "id": 7, "full_name": "…", "employee_number": "582974607" },
  "department": { "id": 3, "name": "قسم أ-1" },
  "status": 2, "status_label": "حاضر",
  "check_in_time": "2026-06-21T08:00:00+03:00", "check_out_time": "2026-06-21T16:30:00+03:00",
  "work_hours": 8.5, "work_hours_formatted": "8h 30m",
  "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-06-21T09:00:00+03:00", "ends_at": "2026-06-21T16:00:00+03:00" },
  "late_minutes": 0, "early_departure_minutes": 0, "outside_schedule": false,
  "check_in_location": { "latitude": 33.5, "longitude": 36.3 }, "check_out_location": { … },
  "check_in_has_selfie": true, "check_out_has_selfie": true,
  "correction": null,
  "rejection": null
}
```

`record_id` is what §13.3 (correct) and §13.4 (refuse) take; the selfies are
§13.2's, by record id. `correction`: `{by, at, note}` on a corrected check-out.
`rejection`: `{record_id, recorded_at, reason, reason_label, note, rejected_at,
rejected_by, refused_check_ins}` on a refused day. A day refused several times
is still **one row**, keyed on its first refused check-in; `refused_check_ins`
is how many check-ins that day were refused, that one included (≥ 1). The
others are in §13.1's records list, one row each.

**A leave row:** `leave_request_id`, `employee`, `department`, `status` (`4` or
`5`), `leave_type`, `leave_type_name`, `is_excuse`, `deducts_balance`, `excuse`
(the details, on an excuse only), `approved_by` (on a request only),
`start_date`, `end_date`.

### 14.2 The monthly report

```
GET /api/attendance/report/monthly?from=2026-06-01&to=2026-06-30
GET /api/attendance/report/monthly?month=6&year=2026
```

`from` and `to` are required (or `month`, with `year` defaulting to this year);
at most **92 days**. `has_absences`, `has_missing_checkouts` narrow the rows —
and the totals are recomputed over what is left. `sort`: `employee_name`,
`department`, `expected_days`, `present_days`, `on_leave_days`, `absent_days`,
`excused_days`, `excused_deducted_days`, `excused_not_deducted_days`,
`rejected_days`, `missing_checkouts`, `total_work_hours`, `attendance_rate`.
⚙️ Corrected 2026-11-10: the late and early-departure counts and minutes
(added 2026-11-09) are **not** sort keys.

```json
{
  "from": "2026-06-01", "to": "2026-06-30", "working_days": 26, "counted_to": "2026-06-30",
  "rows": [ {
    "employee": { … }, "department": { … },
    "expected_days": 26, "present_days": 2, "on_leave_days": 2,
    "excused_days": 0, "excused_deducted_days": 0, "excused_not_deducted_days": 0,
    "absent_days": 22, "rejected_days": 0, "missing_checkouts": 0,
    "late_count": 1, "late_minutes": 16, "early_departure_count": 0, "early_departure_minutes": 0,
    "outside_schedule_count": 0,
    "total_work_hours": 15.5, "total_work_hours_formatted": "15h 30m",
    "attendance_rate": 7.7
  } ],
  "totals": { "employees": 1, "expected_days": 30, "present_days": 2, … }
}
```

`expected = present + on_leave + excused + absent`, always. ⚙️ 2026-11-09:
`expected_days` and `present_days` count **shifts**; `missing_checkouts` too (a
guard's one missing check-out is three); `late_count` / `early_departure_count`
are the shifts with any, `late_minutes` / `early_departure_minutes` their sum,
`outside_schedule_count` the days with a check-in outside the schedule — all
in `totals` too. Leave counts the person's scheduled days inside the window, and a day the employee worked is never also a leave
day. `rejected_days` are refusals that became absences — already inside
`absent_days`.

⚙️ **2026-10-20:** `expected_days` is **per row** — the working days from
`from` to `counted_to`, less today for someone with nothing for it yet — and
`totals.expected_days` is their sum. `missing_checkouts` no longer counts a
flagged check-in whose day has an accepted check-out (parity audit S-2), so it
agrees with the grid.

⚙️ 2027-01-02: `/report/monthly/export` is the same report in Excel (§8.12).

### 14.3 One employee's days

```
GET /api/attendance/report/employee?employee_id=7&from=2026-06-01&to=2026-06-30
```

`employee_id` required; `from`/`to` or `month` + `year`, at most 92 days. An
employee outside the caller's reach is **403** `out_of_scope`; a departed one
(soft-deleted or terminated) is **404** — ⚙️ 2026-10-20, parity audit C-8. `status` (a day
state) and `working_days_only` narrow `days` — not `summary`, which always
covers the whole range. `sort`: `date`, `status`, `work_hours`.

Each day: `date`, `weekday` (0 Sunday … 6 Saturday), `working_day`, `shift`,
`status`, `status_label`, `check_in_id` (for §13.3; the duty's check-in, so a
guard's three days share one), ⚙️ `check_in_shift_date` (2026-11-14: that
check-in's `shift_date`, the date its records are filed under — a guard's
three days share their first; `null` with no check-in), `check_in_time`, `check_out_time`, `work_hours`
(this shift's share), `work_hours_formatted`, `late_minutes`,
`early_departure_minutes`, `minutes_within_shift`, `minutes_outside_shift`,
`outside_schedule`, ⚙️ `holiday` (2026-12-14: the official holiday's name
when one made the day `7`, else `null` — a guard working through a holiday, or
someone who checked in on it, gets `null`; §19.9), `leave_type` (whenever leave covers the
day), `rejection` (whenever the day had a refused check-in — even when leave or
a later check-in outranks it; §14.1's shape, with `refused_check_ins`),
`correction`, `excuse` (on an excused day).

A day's state, by precedence: an accepted check-in (`2` / `1` / `3`), else a
day off (`7`), else an excuse (`5`), else leave (`4`), else a refusal (`8`),
else absent (`6`) — ⚙️ 2026-11-09: else, while the shift has not ended, `9`
لم يُسجَّل بعد. A day after today keeps its leave or day-off state
for the calendar but is not counted. `summary` carries the monthly report's
counts plus `off_days`, over `from`…`counted_to` — ⚙️ since 2026-11-14 (work
shifts piece 4) including `late_count`, `late_minutes`,
`early_departure_count`, `early_departure_minutes`, `overtime_count`,
`overtime_minutes`, `short_count`, `short_minutes` and
`outside_schedule_count`, with the monthly report's arithmetic; the response also carries
`working_days` (the whole window) and `counted_to`.

### 14.4 Absent today

```
GET /api/attendance/absent-today?date=2026-06-21
```

Paginated. Expected employees ⚙️ **whose shift that date has ended** (2026-11-09)
with no accepted check-in — a refused check-in is not one — and no approved
leave over it (unless the config allows attendance during leave). Someone with
no shift that date is never listed. `sort`: `employee_name`,
`employee_number`; by name by default.

⚙️ **2027-01-02: `state=not_yet`** lists instead those whose shift that date has begun and
not ended, with no accepted check-in: so also someone whose check-in was refused (the
board's `8`), and not someone whose shift has not begun (among the board's `9`). `state=absent`, the default, is
the list as it was; anything else is a **422**.

```json
{ "success": true, "data": [ { "employee": { … }, "department": { "id": 2, "name": "إدارة أ" } } ], "meta": { … } }
```

---

## 15. Approvals — الاعتمادات

⚙️ **New 2026-10-18** (work order §4.6, `APPROVALS_ENGINE_DESIGN.md` §7). One
engine approves every kind of request — leave from §4.7, documents in
November. A request carries its approval (the leave request will embed it);
these routes are the approver's inbox and the request screen, shared by the
app and the dashboard.

**Approving is not a permission.** You approve or reject a step because **you
are its approver** — the step names your employee. Being an administrator does
not make it your turn (legacy's rule). The two permissions are for people
**not** on the chain, both scoped through the requester's **current** unit
(as §13):

| Permission | Allows |
|---|---|
| `approvals.view` | reading a chain you are not on (HR seeing where a request is stuck) |
| `approvals.reassign` | handing a pending step to someone else (§15.5) |

**Who reads an approval:** the requester, anyone holding a step on it
(decided and skipped steps included), and `approvals.view` within reach.
Everyone else is **403** on every route below, before any body is read; a
holder of `approvals.view` whose grant does not reach the requester is **403
`out_of_scope`** «طلب الاعتماد هذا لموظف خارج نطاق صلاحياتك.». An unknown
approval, or a step that belongs to another approval, is **404**.

### 15.1 The approval object — the live state

Every route except the inbox answers with it, read fresh **after** the action:
redraw the screen from it, never from a cached copy.

```json
{
  "id": 17,
  "status": 1, "status_label": "قيد الاعتماد",
  "rejection_policy": 1,
  "subject": { "type": "leave_request", "id": 9, "title": "إجازة سنوية", "summary": "3 أيام · 2026-10-20 → 2026-10-22" },
  "requested_by": 5,
  "requester": { "id": 5, "full_name": "نور أحمد الشامي", "employee_number": "582974605" },
  "submitted_at": "2026-10-18T09:12:00+03:00",
  "decided_at": null,
  "current_order": 1,
  "current_step_id": 41,
  "can_act": true,
  "can_withdraw": false,
  "can_reassign": false,
  "steps": [
    {
      "id": 41, "step_order": 1,
      "resolver": 1, "resolver_label": "المدير المباشر", "resolver_ref": null,
      "approver_id": 12, "approver": { "id": 12, "full_name": "…", "employee_number": "…" },
      "decisive": false,
      "status": 1, "status_label": "بانتظار القرار", "is_current": true,
      "skip_reason": null, "skip_reason_label": null,
      "acted_by": null, "acted_at": null, "note": null
    }
  ],
  "reassignments": [
    { "id": 3, "step_id": 41, "step_order": 1,
      "from": { "id": 9, "full_name": "…", "employee_number": "…" },
      "to": { "id": 12, "full_name": "…", "employee_number": "…" },
      "performed_by": { "id": 4, "name": "…" }, "reason": "المدير في إجازة",
      "created_at": "2026-10-18T11:40:00+03:00" }
  ]
}
```

| Field | |
|---|---|
| `status` | `1` قيد الاعتماد · `2` موافق عليه · `3` مرفوض · `4` مسحوب |
| `rejection_policy` | `1` any rejection ends it (leave) · `2` a rejection is recorded and the approval goes on; only the `decisive` step's decision ends it (documents) |
| `subject` | what is being approved: `type` + `id` open it (the same pair a notification's `reference` carries); `title` / `summary` are its own words, `null` if it no longer exists |
| `current_order` | the stage whose steps may act now; `null` once decided. Steps sharing a `step_order` are parallel |
| `can_act`, `current_step_id` | **the caller's** step that is theirs to decide now — show approve / reject only when `can_act` |
| `can_withdraw` | the caller is the requester and nobody has decided yet |
| `can_reassign` | the caller's `approvals.reassign` reaches this request, and it is pending |
| `steps[].resolver` | how the approver was found: `1` المدير المباشر · `2` مدير وحدة محددة (`resolver_ref` is its code) · `3` موظف محدد · ⚙️ 2026-12-31 `4` مدير وحدة محددة too, with the unit's **id** in `resolver_ref` (§24) |
| `steps[].status` | `1` بانتظار القرار · `2` موافقة · `3` رفض · `4` لم تُطلب. On a **document** (§20.8, 2026-12-07) a status-`4` step's `label` is its `skip_reason`'s words instead, e.g. «المعتمد هو مقدِّم الطلب»; this object (§15) still says «لم تُطلب» |
| `steps[].skip_reason` | with status `4`: `1` the same approver as the step before · `2` the approver is the requester · `3` closed by a rejection · `4` closed by a withdrawal · `5` no manager above the requester (§15.7) · `6` «أُغلقت بقرار مدير النظام» — the administrator's closing of a document (§15.8) · ⚙️ 2026-12-31 `7` «أُغلقت بانتهاء خدمة مقدِّم الطلب» — whoever asked has left (§8.10) |
| `steps[].acted_by` | the **account** that decided — `name` is its employee's name, or its email |

### 15.2 My inbox

```
GET /api/me/approvals                    — what waits on me now
GET /api/me/approvals?status=decided     — what I decided, most recent first
```

Self-scoped: your steps, found from your account's employee. Paginated (15 by
default). Only steps you can decide **now** are listed — a later step of a
chain arrives when its turn comes (with an `approval.step_pending`
notification). An account with no employee gets an empty list. Any other
`status` is **422**.

```json
{
  "step_id": 41, "approval_id": 17, "step_order": 1,
  "status": 1, "status_label": "بانتظار القرار",
  "acted_at": null, "note": null,
  "approval_status": 1, "approval_status_label": "قيد الاعتماد",
  "subject": { "type": "leave_request", "id": 9, "title": "إجازة سنوية", "summary": "3 أيام · 2026-10-20 → 2026-10-22" },
  "details": {
    "start_date": "2026-10-20", "end_date": "2026-10-22", "requested_days": 3,
    "balance": { "year": 2026, "remaining_days": 12, "after_request": 9 }
  },
  "requester": { "id": 5, "full_name": "…", "employee_number": "…" },
  "submitted_at": "2026-10-18T09:12:00+03:00"
}
```

A row opens the request screen: `GET /api/approvals/{approval_id}`.

⚙️ **`details` — 2026-11-04 (app slice 5)**: what the subject adds for its
approver, so a row reads without opening it. **Subject-specific**: leave's
figures (below); a document's `{ "stamp_missing": bool, "document_status", "document_status_label" }` (§20.13); `null` for
a subject with nothing to add. A document's row has `subject.type` `document`. `subject.summary` is a display string that always
reads «N أيام»; a client wording the days itself reads `requested_days`.

| `details` | |
|---|---|
| `start_date`, `end_date`, `requested_days` | the leave's own |
| `balance` | the requester's balance around this leave. **`null`** when the leave does not deduct (its own `deducts_balance`, not its type's), and always on `?status=decided`, even while the leave waits on a later step: the caller's decision is taken |
| `balance.year` | the leave's start year, the year the server checks against (§16.2) |
| `balance.after_request` | `remaining_days − requested_days`, **not clamped**: pending requests reserve nothing, so two can each fit and pass the balance together, and a negative figure says so |

Being on the chain is what admits the approver to this figure: no permission
is asked.

⚙️ **Filters — 2026-10-20 (parity audit C-4)**, legacy's queue filters, on both
halves of the inbox:

| Query | |
|---|---|
| `search` | a part of the requester's name, or their staff number |
| `department_id`, `department_ids` | the requester's current unit — each with everything under it (`department_ids=3,7` or an array) |
| `subject_type` | the request's kind: `leave_request`, or ⚙️ `shift_swap` (2026-11-10, §19.7) |
| `submitted_from`, `submitted_to` | the day it was filed, `YYYY-MM-DD` |
| `leave_type_id`, `leave_type_ids` | a leave's type — narrows to leave requests |
| `date_from`, `date_to` | days the leave overlaps, `YYYY-MM-DD` — narrows to leave requests |
| `sort` | `submitted_at`, `employee_name`; `-` for descending. Default: newest first |

An unknown value is a **422** naming the field.

### 15.3 The request screen

```
GET /api/approvals/{approval}
```

**200** → the approval object (§15.1).

### 15.4 Approve, reject

```
POST /api/approvals/{approval}/steps/{step}/approve
POST /api/approvals/{approval}/steps/{step}/reject
```

| Field | Rules |
|---|---|
| `note` | optional on both, ≤ 500 |

`{step}` is `current_step_id`. Approving the last pending step approves the
request; under policy `1` a rejection ends it at once and closes the steps
behind it. The next approver(s) are notified (`approval.step_pending`); the
requester's outcome notification is the request's own (`leave.approved`, …).

**200** → `{ data: <approval>, message: "تمت الموافقة." }` / `"تم الرفض."`

**422:** «ليس دورك في اعتماد هذا الطلب.» (not your step, or not its turn yet —
also for an HR reader) · «يمكن اتخاذ القرار في الطلبات قيد الاعتماد فقط.» · the
request's own refusal of its final approval, in its words (leave: the balance
re-check).

⚙️ **2026-12-31 — the end of a service** (`subject.type` `employee_separation`,
§8.10) is decided here like any other, with two differences. **A refusal needs a
`note`**: without one, **422** on `note` «اكتب سبب الرفض.» And its step is
المدير العام's alone: `can_reassign` is always `false`, and reassigning it is refused
(«قرار إنهاء الخدمة للمدير العام وحده.»). If المدير العام has changed since it was sent, approving is **422**
«تغيّر المدير العام. يُسحب هذا الطلب ويُسجَّل من جديد.» The person it is about finds
none of it: **404** here, and absent from §15.7.

⚙️ **2026-12-31 — administrative requests** (`subject.type` `administrative_request`,
§24). **A refusal needs a `note`** here too, with the same **422**. In the two built-in types, HR's
step (`resolver` `2`, `resolver_ref` `HR`) is reassigned only to whoever manages HR
today or to المدير العام: **422** «خطوة الموارد البشرية لا تُسند إلا إلى مدير الموارد البشرية أو المدير
العام.» When HR's step was skipped or never asked (the HR manager's own request, or
one from somebody they manage directly), the step left decides in its place and has the
same limit: **422** «هذه الخطوة تحلّ محل خطوة الموارد البشرية، فلا تُسند إلا إلى مدير الموارد البشرية أو
المدير العام.» Approving a change of data can be refused by the record itself (§24.4).

⚙️ **2027-01-02 — a deduction** (`subject.type` `custody_deduction`, §25.7). Decided like the end of a
service: **a refusal needs a `note`**, `can_reassign` is always `false` («قرار الحسم للمدير العام وحده.»), and approving
after المدير العام has changed is **422** «تغيّر المدير العام. يُلغى هذا الاقتراح ويُسجَّل من جديد.» The employee it is about finds
none of it: **404** here. §15.7 lists it for nobody: whoever reads custody reads the decision there.

### 15.5 Reassign a step

```
PATCH /api/approvals/{approval}/steps/{step}/assignee      (approvals.reassign)
```

| Field | Rules |
|---|---|
| `employee_id` | required — an employee who has not left |
| `reason` | required, 3–500 |

For an approver who can no longer act. It moves the step and never decides.
The new approver must be an **active employee with an active account**, not the
requester and not already on the chain. Every hop is logged in
`reassignments`; the new approver is notified — `approval.step_pending` if the
step is current, `approval.step_assigned` («أصبحت ضمن مسار اعتماد») if it is a
later one.

**200** → `{ data: <approval>, message: "تمت إعادة إسناد الخطوة." }`

**403:** without the permission, the plain refusal; with it but out of reach,
`out_of_scope`. **422:** «يمكن إعادة إسناد خطوة بانتظار القرار فقط.» · «هذه
الخطوة مسندة إلى هذا الموظف أصلاً.» · «لا يمكن إسناد الاعتماد إلى مُقدِّم الطلب
نفسه.» · «هذا الموظف يحمل خطوة أخرى في مسار اعتماد هذا الطلب.» · «لا يمكن الإسناد
إلا إلى موظف نشط لديه حساب فعّال.» · «يمكن إعادة إسناد الطلبات قيد الاعتماد فقط.»

The employee picker reads `GET /api/hr/employees`, which needs
`hr.employees.view` — grant it beside `approvals.reassign`.

⚙️ **2026-11-23 — documents.** A document's approval is the one exception
(§20.13): its decision is taken on the document's screen (§20.9), so the
general approve/reject endpoints refuse its step with 422 «يُتَّخذ القرار في
المستندات من شاشة المستند.»; reassigning it is the system administrator's alone
(403 «إعادة إسناد خطوات المستندات لمدير النظام فقط.» for anyone else; a
reassigner who cannot read the document gets the plain 403). Its 422s — which
step may go to whom, المدير العام only ever the deciding one — are listed in
§20.13.

### 15.6 Withdraw a request

```
POST /api/approvals/{approval}/withdraw
```

The **requester**, while no step has been decided. The request becomes
`4` مسحوب and its pending steps close. Show it only when `can_withdraw`. (The
leave request will offer the same as its own cancel.)

**200** → `{ data: <approval>, message: "تم سحب الطلب." }`

**403** «لا يمكن سحب طلب لم تقدّمه.» (on the chain, but not the requester) ·
**422** «لا يمكن سحب الطلب بعد أن اتُّخذ فيه قرار.» · «لا يمكن سحب طلب ليس قيد
الاعتماد.»

---

### 15.7 Every approval — HR's list

⚙️ **New 2026-10-20 (parity audit C-4)** — legacy's admin saw the whole queue
and reassigned from it.

```
GET /api/approvals        (approvals.view)
```

Every approval whose requester's **current** unit the caller's
`approvals.view` reaches, **every status by default**, paginated. `status` /
`statuses` narrow it (`1` pending · `2` approved · `3` rejected · `4`
cancelled); the filters of §15.2; `sort`: `submitted_at`, `decided_at`,
`employee_name`, `-` for descending — newest first by default.

```json
{
  "id": 12, "status": 1, "status_label": "قيد الاعتماد",
  "subject": { "type": "leave_request", "id": 31, "title": "إجازة سنوية", "summary": "2 أيام · 2026-06-21 → 2026-06-22" },
  "requester": { "id": 7, "full_name": "…", "employee_number": "582974607" },
  "department": { "id": 3, "name": "قسم أ-1" },
  "submitted_at": "2026-06-18T09:12:00+03:00", "decided_at": null,
  "current_steps": [ { "id": 40, "step_order": 1, "approver": { "id": 4, "full_name": "…", "employee_number": "582974604" } } ],
  "can_reassign": true
}
```

⚙️ **2027-01-02: `with_hr=1`** keeps what waits for HR's manager now: undecided, and the turn
of whoever manages the unit coded as HR today. A step reassigned to someone else is not
theirs; while the post is vacant the list is empty. The inbox (§15.2) does not take it.

`current_steps` is whose turn it is — empty once decided — so a request stuck
on an absent approver shows at a glance. A row opens §15.3, where it is
reassigned (§15.5).

**Skip reasons** (§15.1 `steps[].skip_reason`): ⚙️ 2026-10-20 adds `5`
«لا يوجد مدير أعلى من مقدِّم الطلب» — المدير العام's own request: nobody stands
above them, so the direct-manager step is skipped and the rest of the route
decides (parity audit C-1). For leave, مدير الموارد decides alone — the mirror
of the HR manager's own leave.

⚙️ **2026-11-23 — documents are left out.** Document approvals never appear in
this list, and `GET /api/approvals/{approval}` (§15.3) refuses one (403) to
anyone who is neither its creator nor a step holder and lacks `documents.view`:
`approvals.view` alone does not open a document's chain (the approvals module's
`RestrictsApprovalVisibility` contract).

⚙️ **2026-12-31 — administrative requests** (§24) appear here, and open and reassign,
for whoever holds `hr.requests.view` **company-wide** beside `approvals.view` and
`approvals.reassign`. Without it, or with it over some units alone, they are left out,
and §15.3 is **403** to anyone who is not a party. A party who holds
`approvals.reassign` may reassign without `hr.requests.view`, within §15.4's limit.

### 15.8 The administrator's cancellation — documents only

⚙️ **New 2026-11-23** (the owner, documents design §7.8). The engine has one
further operation, `ApprovalService::cancel()`. It is **not a route**: no
`/api/approvals` endpoint calls it. Only the documents' administrator close
(`POST /api/documents/{document}/close`, §20.14) does, and **leave requests and
shift swaps never use it** — their own cancellation stays the requester's
withdrawal (§15.6) and HR's.

Unlike a withdrawal, it is allowed **after decisions**: every decided step stays
exactly as recorded, the pending ones close, and the approval ends `4`
(withdrawn/cancelled, `status` as §15.1) with those steps' `skip_reason` `6`
«أُغلقت بقرار مدير النظام». It refuses an approval that is not pending with
**422** «لا يمكن إغلاق طلب ليس قيد الاعتماد.» (the documents close checks the
document first and answers in its own words, §20.14). Who may call is the
caller's to check; the engine does not.

## 16. Leave — الإجازات

⚙️ **New 2026-10-18** (work order §4.7, `LEAVE_BUILD.md`). Legacy's leave
module on ERP employees: **types and balances (16.1–16.2), requests on the
approvals engine (16.3–16.4), HR's excuses, return to work and the register
(16.5–16.8)**.

Every HR route is row-scoped through the employee's **current** unit, as
attendance (§13): out of reach is **403 `out_of_scope`** «هذا الموظف خارج نطاق
صلاحياتك.».

| Permission | Allows | Reach |
|---|---|---|
| `leave.types.create`, `.update`, `.delete` | the type catalogue | company-wide only |
| `leave.balances.view` | HR's balances list | row-scoped |
| `leave.balances.update` | setting an employee's allocation and adjustment | row-scoped |
| `leave.requests.view` | reading other people's leave (§16.4) and the register (§16.8) | row-scoped |
| `leave.excuses.create`, `.delete` | filing and undoing an HR excuse (§16.5–16.6) | row-scoped |
| `leave.requests.returnToWork` | cutting an approved leave short (§16.7) | row-scoped |

⚙️ **2026-10-20 (parity audit C-3):** an employee who is **not on duty** —
suspended or terminated — takes no action and has none taken on them. Filing
or withdrawing their own leave, and HR's excuse, its undo, a return to work
and a balance change, are **422** «لا يمكن تنفيذ هذا الإجراء: الموظف ليس على رأس
عمله.». Their leave stays readable.

### 16.1 Leave types

```
GET    /api/leave/types                 any authenticated caller
POST   /api/leave/types                 leave.types.create
PATCH  /api/leave/types/{type}          leave.types.update
DELETE /api/leave/types/{type}          leave.types.delete
```

The nine the system ships with, in this order (the order is the id — new
types land last):

| `code` | `name_ar` | Deducts | Requests | Excuses | Reason | Attachment |
|---|---|---|---|---|---|---|
| `annual` | إجازة سنوية | ✓ | ✓ | ✓ | | |
| `emergency` | إجازة طارئة | ✓ | ✓ | ✓ | | |
| `sick` | إجازة مرضية | | ✓ | ✓ | ✓ | ✓ |
| `unpaid` | إجازة بدون راتب | | ✓ | ✓ | ✓ | |
| `official_mission` | مأمورية رسمية | | | ✓ | ✓ | |
| `bereavement` | إجازة وفاة | | | ✓ | ✓ | |
| `attendance_excused` | حضور مبرر | | | ✓ | ✓ | |
| `external_task` | مهمة خارجية | | | ✓ | ✓ | |
| `study_leave` | إجازة دراسة | | | ✓ | | |

**List** — active types, not paginated. `?for=requests` (the employee's form)
or `?for=excuses` (HR's), `?deducts_balance=1|0`. `?active=0` lists the
**retired** ones and needs `leave.types.update`.

```json
{ "id": 1, "code": "annual", "name_ar": "إجازة سنوية", "name_en": "Annual leave",
  "deducts_balance": true, "for_requests": true, "for_excuses": true,
  "requires_reason": false, "requires_attachment": false, "is_active": true,
  "created_at": "…", "updated_at": "…" }
```

**Create** — `code` (required, `a-z`, `0-9`, `_`, ≤ 50, unique), `name_ar`
(required, ≤ 100, unique), `name_en` (≤ 100, unique), `deducts_balance`
(required), `for_requests`, `for_excuses`, `requires_reason`,
`requires_attachment`, `is_active` (booleans). **201** «تم إنشاء نوع الإجازة.»

**Update** — any of those; a type keeps its own code and names. Changing
`deducts_balance` never changes leave already filed: each leave keeps the
policy it was filed under. **200** «تم تعديل نوع الإجازة.»

**Delete** — **200** «تم حذف نوع الإجازة.»; a type any leave was filed under
is **deactivated** instead: **200** «نوع الإجازة مستخدم، فتم إيقافه بدلاً من
حذفه.» with the type (`is_active: false`).

### 16.2 Balances

A balance is **computed, never stored**: the allocation for the year (HR's,
or **15** by default) plus HR's adjustment, minus the **approved,
balance-deducting** days of leave that **start** in that year — a leave from 30
December to 2 January counts wholly in the first year. Pending requests reserve
nothing: the balance is checked when a request is filed and again at its final
approval.

```json
{ "year": 2026, "allocated_days": 22, "adjustment_days": 2, "used_days": 4,
  "remaining_days": 18, "over_balance_days": 0, "non_deducting_days": 2,
  "is_custom": true, "note": "رصيد افتتاحي" }
```

| Field | |
|---|---|
| `allocated_days` | allocation + adjustment (never below 0) |
| `remaining_days` | never below 0; `over_balance_days` is non-zero only after HR forced an excuse past the balance |
| `non_deducting_days` | approved days under a type that costs nothing (sick, a mission) — shown, never subtracted |
| `is_custom` | `false`: no allocation set, the default applies |

```
GET /api/me/leave-balance?year=2026                         self
GET /api/leave/balances?year=2026                           leave.balances.view
PUT /api/leave/balances/{employee}/{year}                   leave.balances.update
```

**Mine** — the caller's own (this year by default). An account with no
employee: **403** «لا يوجد موظف مرتبط بهذا الحساب.»

**HR's list** — paginated, every employee in reach, each row
`{ employee, department: {id, name}, …the figures above }`, and beside `meta`:
`year` and `default_days`. Filters as attendance's lists: `employee_id(s)`,
`department_id(s)` (each with every unit under it), `search` (a name part or
the staff number). `sort`: `employee_name` (default), `employee_number`, with
`-` for descending.

**Set** — `allocated_days` (required, 0–365), `adjustment_days` (−365…365, 0
when omitted), `note` (≤ 255). One row per person and year, updated in place.
This is where HR enters each person's **opening balance** at their switch
date. **200** «تم تحديث رصيد الإجازات.» with the row. **422** «لا يمكن أن يقل
الرصيد عن الأيام المعتمدة لهذه السنة (N يوم).»

### 16.3 Leave requests — filing, my list, withdrawing

⚙️ **Slice 2, 2026-10-18.** An employee's request goes through the approvals
engine (§15) on a **resolved** chain: their direct manager, then مدير الموارد
(the manager of the unit coded `HR`). **Approvers are never sent** —
`approver_ids` / `manager_id` are ignored. A step that resolves to the
requester, or repeats the step before it, is skipped (§15.1 `skip_reason`).

```
POST /api/me/leave-requests                       self (multipart/form-data)
GET  /api/me/leave-requests                       self
POST /api/me/leave-requests/{id}/cancel           self
```

**File** — `leave_type_id` (required: an active type `for_requests`),
`start_date`, `end_date` (≥ start), `reason` (≤ 2000; required where the
type says), `attachments[]` (up to **5** files, PDF / JPG / PNG, ≤ 10 MB each;
**at least one where the type requires it — sick leave**). Then, in order:

| Refusal (422) | When |
|---|---|
| «نوع الإجازة (…) غير متاح لطلبات الموظفين.» (on `leave_type_id`) | an HR-only type (a mission) or a retired one |
| «نوع الإجازة (…) يتطلب ذكر السبب.» (on `reason`) | |
| «نوع الإجازة (…) يتطلب إرفاق مستند.» (on `attachments`) | sick leave with no file |
| «الفترة المحددة لا تتضمن أيام عمل.» | |
| «طلب الإجازة يتجاوز رصيد الإجازات المتبقي (المتبقي N يوم).» | a deducting type over the balance — sick and unpaid are never blocked |
| «توجد إجازة قيد الاعتماد أو معتمدة تتداخل مع هذه الفترة.» | a pending or approved leave over any of the days |
| «لا يمكن تقديم الطلب: منصب مدير «…» شاغر.» and the engine's other chain refusals (§15) | the chain cannot resolve — **nothing is saved, no file kept** |

`requested_days` is the **working** days in the span — ⚙️ corrected 2026-11-14: the person's **scheduled** days (work shifts S9: a Friday off and a guard's rest days are never charged; a guard's 72-hour duty is 3), not every day. The
first approver is notified («طلب إجازة جديد»); **the requester gets no
receipt** — the request is in their list at once.

**201** «تم تقديم طلب الإجازة.» → `{ leave_request, balance }` (§16.2's
figures for the start year; a pending request reserves nothing).

**The leave request object:**

```json
{
  "id": 9, "employee_id": 5, "employee": { "id": 5, "full_name": "…", "employee_number": "…" },
  "leave_type_id": 3, "leave_type": { "id": 3, "code": "sick", "name_ar": "إجازة مرضية", "deducts_balance": false },
  "origin": 1, "origin_label": "طلب موظف", "is_excuse": false,
  "deducts_balance": false, "reason": "زكام",
  "start_date": "2026-06-21", "end_date": "2026-06-22", "requested_days": 2,
  "status": 1, "status_label": "قيد الاعتماد", "decided_at": null,
  "created_by": null,
  "cancelled_at": null, "cancelled_by": null, "cancellation_reason": null,
  "returned_to_work_on": null, "original_end_date": null,
  "shortened_at": null, "shortened_by": null, "shortening_reason": null,
  "attachments": [ { "id": 4, "name": "تقرير.pdf", "mime_type": "application/pdf", "size": 102400, "created_at": "2026-06-18T09:12:00+03:00" } ],
  "approval": {
    "id": 17,
    "status": 1, "status_label": "قيد الاعتماد",
    "rejection_policy": 1,
    "subject": { "type": "leave_request", "id": 9, "title": "إجازة مرضية", "summary": "2 أيام · 2026-06-21 → 2026-06-22" },
    "requested_by": 5,
    "requester": { "id": 5, "full_name": "…", "employee_number": "…" },
    "submitted_at": "2026-06-18T09:12:00+03:00",
    "decided_at": null,
    "current_order": 1,
    "current_step_id": null,
    "can_act": false,
    "can_withdraw": true,
    "can_reassign": false,
    "steps": [
      {
        "id": 41, "step_order": 1,
        "resolver": 1, "resolver_label": "المدير المباشر", "resolver_ref": null,
        "approver_id": 12, "approver": { "id": 12, "full_name": "…", "employee_number": "…" },
        "decisive": false,
        "status": 1, "status_label": "بانتظار القرار", "is_current": true,
        "skip_reason": null, "skip_reason_label": null,
        "acted_by": null, "acted_at": null, "note": null
      },
      {
        "id": 42, "step_order": 2,
        "resolver": 2, "resolver_label": "مدير وحدة محددة", "resolver_ref": "HR",
        "approver_id": 4, "approver": { "id": 4, "full_name": "…", "employee_number": "…" },
        "decisive": false,
        "status": 1, "status_label": "بانتظار القرار", "is_current": false,
        "skip_reason": null, "skip_reason_label": null,
        "acted_by": null, "acted_at": null, "note": null
      }
    ],
    "reassignments": []
  },
  "created_at": "2026-06-18T09:12:00+03:00"
}
```

As the requester reads it from `/me/leave-requests`: nobody has decided, so
`can_withdraw` is `true`, and no step is theirs (`can_act` `false`).

`status`: `1` قيد الاعتماد · `2` معتمدة · `3` مرفوضة · `4` ملغاة. `origin`: `1`
the employee's request · `2` an HR excuse (`approval: null`). `deducts_balance`
is the type's policy **when the leave was filed** — editing the type later
does not change it.

**My list** — paginated, newest first; HR's excuses for the caller included.
Filters (legacy's): `status` or `statuses` (CSV or array), `leave_type_id(s)`,
`year` (the start year), `month` (with `year`, or this year), `date_from` /
`date_to` (leave **overlapping** the window), `is_excuse`. `sort`:
`created_at`, `start_date`, `end_date`, `requested_days`, `status`,
`decided_at`, `id`, with `-` for descending.

**Cancel** — the engine's withdrawal (§15.6), while **no step has been
decided**: the request and its approval become cancelled, and the days are free
to file again. **200** «تم سحب طلب الإجازة.» with the request. **422**
«لا يمكن سحب الطلب بعد أن اتُّخذ فيه قرار.» · «لا يمكن سحب عذر سجّلته الموارد
البشرية.» A colleague's id is **404**.

⚙️ **2026-10-20 (parity audit C-5):** a withdrawn request carries
`cancelled_at` and `cancelled_by` (the requester's account), as HR's
cancellations do. ⚙️ 2026-12-31: `cancelled_by` is `null` on one the system closed
because the requester left (§8.10). Nobody is notified; the approver who opens it from an
earlier `approval.step_pending` reads status `4` and, on the approval, «مسحوب»
with their step «أُغلقت بسحب الطلب».

The outcome reaches the employee as `leave.approved` («تمت الموافقة على طلب
إجازتك من … إلى …») or `leave.rejected`, referencing the request.

### 16.4 One leave, and its files

```
GET /api/leave/requests/{leaveRequest}
GET /api/leave/requests/{leaveRequest}/attachments/{attachment}
```

Readable by the **employee**, **anyone holding a step on its chain**, and
`leave.requests.view` within reach of the employee's current unit — what an
approver opens from the inbox (§15.2: `subject.type` `leave_request`,
`subject.id`). Anyone else: **403**; a holder of `leave.requests.view` for
other units: **403 `out_of_scope`** «طلب الإجازة هذا لموظف خارج نطاق صلاحياتك.».

⚙️ **`approver_view` — 2026-11-04 (app slice 5)**: for someone holding a step on
this leave's chain who is not its employee, the read adds what they need to
decide:

```json
{ "approver_view": {
  "job_title": { "id": 4, "name": "مهندسة مساحة" },
  "department": { "id": 9, "name": "قسم الإنشاءات" },
  "balance": { "year": 2026, "remaining_days": 12, "after_request": 9 }
} }
```

**Absent for everyone else**, the requester and an HR reader off the chain
included. `job_title` and `department` are the employee's current ones, `null`
when there is none, and stay after a decision. `balance` has §15.2's figures:
`null` for a leave that does not deduct, and once the leave itself is decided.
Only this read carries it; the lists do not.

A file is **streamed** (`Cache-Control: private, no-store`, under its original
name) to exactly those readers — never a URL. A file of another request under
this one's path is **404**.

**Attendance now sees leave**: an approved leave refuses a check-in that day
(§12.1), and the daily board, the monthly report and the day grid (§14) count
it, with who approved it (the last approver) or, for an excuse, who recorded
it.

### 16.5 HR excuses — file one

⚙️ **Slice 3, 2026-10-18.** An excuse records an **absence that already
happened**: it is **approved at once**, with no chain, and reclassifies those
days across every attendance report (§14).

```
POST /api/leave/excuses              leave.excuses.create  (multipart/form-data)
```

`employee_id` (required, in reach), `leave_type_id` (an active type
`for_excuses`), `start_date`, `end_date`, `reason` (required where the type
says), `force` (boolean), `attachments[]` (**optional** for HR — even on sick
leave — up to 5, PDF / JPG / PNG, ≤ 10 MB).

| Refusal (422) | When |
|---|---|
| «نوع الإجازة (…) غير متاح للأعذار.» (on `leave_type_id`) | |
| «نوع الإجازة (…) يتطلب ذكر السبب.» (on `reason`) | |
| «الفترة المحددة لا تتضمن أيام عمل.» | |
| «توجد إجازة قيد الاعتماد أو معتمدة تتداخل مع هذه الفترة.» | |
| «للموظف حضور مسجّل في بعض هذه الأيام، فلا يوجد غياب لتبريره: 2026-06-22.» | an **accepted** check-in on any of the days — a refused one does not count; `force` never overrides this |
| «العذر يتجاوز رصيد الإجازات المتبقي للموظف (المتبقي N يوم). أرسل force لتسجيله رغم ذلك.» | a deducting type past the balance; `force: true` records it and the balance shows `over_balance_days` |
| «لا يمكن تسجيل عذر لأيام لم تأتِ بعد.» | ⚙️ 2026-10-20 (parity audit S-5): `end_date` after today — an excuse justifies an absence that happened; today is allowed. Legacy took future days, which then blocked checking in on them |

**201** «تم تسجيل العذر.» → `{ leave_request, balance }`; the request has
`origin: 2`, `status: 2`, `approval: null`, `created_by` the filer. The
employee is told (`leave.excuse_filed`): «سجّلت إدارة الموارد البشرية (…) من … إلى
…، وقد تم خصمها من رصيد إجازاتك.» — or «… ولا تُخصم من رصيد إجازاتك.».

### 16.6 HR excuses — undo one

```
DELETE /api/leave/excuses/{leaveRequest}     leave.excuses.delete
```

For an excuse filed in error. `reason` (optional, ≤ 2000). Everything unwinds
from the one status change: the days are absences again, a deducted day comes
back, the period can be excused again at once. The row is **kept**,
`status: 4`, with `cancelled_by`, `cancelled_at`, `cancellation_reason`.

**200** «تم التراجع عن العذر.» → `{ leave_request, balance }`. The employee is
told (`leave.excuse_cancelled`): «تم التراجع عن (…) المسجّلة من … إلى …، وعاد
الغياب كما كان.» (+ «وقد أُعيد يوم الرصيد المخصوم.» when it deducted, + «السبب: …»).

**422** «يمكن التراجع هنا عن الأعذار التي سجّلتها الموارد البشرية فقط؛ طلب الموظف
يُقرَّر عبر مسار اعتماده.» · «تم التراجع عن هذا العذر مسبقاً.» · «يمكن التراجع عن عذر
قائم فقط.»

### 16.7 Return to work

```
POST /api/leave/requests/{leaveRequest}/return-to-work     leave.requests.returnToWork
```

The employee came back **before their approved leave was over**.
`returned_on` (a date inside the leave; **today** by default), `reason`
(optional). The leave is cut back to end the day before; the days after it are
free for a check-in and their balance days return. **Back on the first day**,
the leave is cancelled instead. **The approval is untouched** — the decision
stands for the days it covered. `original_end_date` keeps the span that was
granted, however many times it is shortened.

**200** → `{ leave_request, cancelled, days_returned, balance }`, message
«تم تقصير الإجازة إلى الأيام المأخوذة فعلاً.» or «أُلغيت الإجازة لعودة الموظف في
يومها الأول.». `days_returned` is 0 for a non-deducting type, and — ⚙️
2026-10-20 (parity audit S-4) — counts only the days THIS act handed back: a
second return to work on the same leave reports what the first did not
(legacy counted again from the original end). The employee is
told (`leave.returned_to_work`): «تم إنهاء (…) المعتمدة بتاريخ … بدلاً من … لعودتك
إلى العمل بتاريخ ….» / «تم إلغاء (…) …» (+ «وأُعيد إلى رصيدك N يوم.», + «السبب: …»).

**422** «يمكن إنهاء الإجازة المعتمدة فقط بالعودة إلى العمل.» · «هذا عذر غياب
سجّلته الموارد البشرية، وليس إجازة جارية. تراجع عنه بدلاً من ذلك.» · «يجب أن يقع
تاريخ العودة ضمن فترة الإجازة.»

### 16.8 The register

```
GET /api/leave/requests          leave.requests.view
```

Every leave in reach that **overlaps a window**: `from` / `to` (written in
full, `YYYY-MM-DD`), or `month` + `year` for that month, or `year` alone for
that whole year, or **the current month** by default; at most **366
days**, never inverted (422 on `to`). **Approved rows by default** — excuses
are approved, so they are in; `status` / `statuses` widen it. Also: §16.3's
`leave_type_id(s)` and `is_excuse`, and the employee filters
(`employee_id(s)`, `department_id(s)` with their subtree, `search`). `sort`:
`start_date` (default), `end_date`, `requested_days`, `created_at`,
`employee_name`, `id`, with `-` for descending.

Each row is the leave request object plus **`days_in_range`** (working days
inside the window) and **`calendar_days_in_range`** — a leave from 28 May to 3
June counts 3 days in June's register. Beside `meta`: `from`, `to`, and a
**`summary` over the whole filtered set**, not the page:

```json
"summary": {
  "employees": 2, "requests": 3, "days": 5, "calendar_days": 5,
  "deducted_days": 3, "excuses": 1,
  "by_type": [ { "leave_type_id": 1, "name": "إجازة سنوية", "deducts_balance": true,
                 "requests": 2, "employees": 2, "days": 3 } ],
  "by_status": { "2": 3 }
}
```

`by_type` is ordered by days, most first.

⚙️ 2027-01-02: `/api/leave/requests/export` is the same register in Excel (§8.12), without the
reason the employee wrote.

---

### 16.9 Who is on approved leave on a day

⚙️ **New 2026-10-20 (parity audit X2)** — legacy's `/approved-leave-users`.

```
GET /api/leave/on-leave?date=2026-06-21        (attendance.records.view)
```

Every **approved** request and HR excuse whose span covers `date` (today in
the attendance timezone by default), for the employees the caller's
`attendance.records.view` reaches through their current unit — an attendance
roster, as legacy gated it on the attendance reports. Departed employees
(soft-deleted or terminated) are left out (parity audit C-8). Paginated.

| Query | |
|---|---|
| `date` | `YYYY-MM-DD` |
| `leave_type_id`, `leave_type_ids` | the type(s) — CSV or an array |
| `is_excuse` | `1` HR excuses only · `0` requests only |
| `employee_id(s)`, `department_id(s)`, `search` | the person filters of §13.1 |
| `sort` | `start_date` (default), `end_date`, `employee_name`; `-` for descending |

Rows are the leave request of §16.3, each with ⚙️ (2026-11-09) its own
**`working_day`** — whether that person has a shift on `date` (a guard's rest day
inside a leave is not one). Beside `meta`: `date` and `working_day`, the
**default** schedule's.

---

## 17. Me — profile, photo and the home screen

⚙️ **New 2026-10-19** (work order §4.8; requirements §6). The rest of the
employee app's self-service surface: who I am, my photo, and the home screen.
⚙️ 2026-10-26: and my days, the month calendar (§17.4).

**Who may call them:** any authenticated account **linked to an employee**. No
permission — the routes are self-scoped and always act on the caller's own
employee; no id is read from the request. An account with no employee gets
**403** «لا يوجد موظف مرتبط بهذا الحساب.»

### 17.1 My profile

```
GET /api/me/profile
```

The employee object of §8.1 — `department`, `job_title` and the resolved
`manager` embedded — **with the caller's own pay block and national id**
(decision 17; D10 = B, 2026-10-19): every key `hr.employees.viewSalary` and
`hr.employees.viewIdentity` unlock in §2, present for the owner without either
permission. ⚙️ Since 2026-12-31 `termination_date` is **absent** here (§8.1). Plus:

| Key | |
|---|---|
| `photo` | `{ "uploaded_at": "…" }`, or `null` when there is none — never omitted. The image is §17.2's `GET`, never a URL |

The papers are not here: §17.5.

### 17.2 My photo

```
POST /api/me/photo     multipart/form-data
GET  /api/me/photo
```

**Upload** — `photo`: **JPG or PNG, at most 5 MB**. Kept on the private disk.
**A new upload replaces the old one** (the old one is kept in the trail, its
file removed); nobody approves it. **201**:

```json
{ "success": true, "message": "تم حفظ الصورة الشخصية.", "data": { "uploaded_at": "2026-10-19T09:00:00+03:00" } }
```

**422** «الصورة مطلوبة.» · «الصورة يجب أن تكون JPG أو PNG.» · «حجم الصورة يجب ألا
يتجاوز 5 ميغابايت.»

**Read** — streams the image (`Cache-Control: private, no-store`). **404**
«لا توجد صورة شخصية.» when there is none: show initials.

### 17.3 The home screen

```
GET /api/me/summary
```

One object of **cards, each `null` until its module can answer** (requirements
§6.2). Today only `salary` is null — there is no payroll before Stage 4.

```json
{
  "employee": {
    "id": 12, "full_name": "…", "employee_number": "582974612",
    "job_title": { "id": 3, "name": "محاسب" },
    "department": { "id": 4, "name": "قسم أ-1" },
    "workplace": "…",
    "manager": { "id": 7, "full_name": "…", "employee_number": "582974607" },
    "has_photo": true
  },
  "attendance_today": {
    "date": "2026-10-19", "status": 1, "status_label": "حاضر (لم ينصرف بعد)",
    "check_in_time": "2026-10-19T08:02:00+03:00", "check_out_time": null,
    "work_hours": null, "work_hours_formatted": null, "leave_type": null,
    "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-19T09:00:00+03:00", "ends_at": "2026-10-19T16:00:00+03:00" },
    "next_shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-20T09:00:00+03:00", "ends_at": "2026-10-20T16:00:00+03:00" }
  },
  "attendance_month": {
    "from": "2026-10-01", "to": "2026-10-19",
    "expected_days": 19, "present_days": 15, "on_leave_days": 2, "excused_days": 0,
    "absent_days": 2, "total_work_hours": 118.5, "total_work_hours_formatted": "118:30"
  },
  "duty": {
    "open_check_in": { "id": 51, "recorded_at": "2026-10-19T08:02:00+03:00", "shift_date": "2026-10-19", "outside_schedule": false, "closes_at": "2026-10-19T20:00:00+03:00" },
    "missed_check_out": null,
    "duties": [
      {
        "shift_date": "2026-10-19",
        "opens_at": "2026-10-19T08:00:00+03:00", "starts_at": "2026-10-19T09:00:00+03:00",
        "ends_at": "2026-10-19T16:00:00+03:00", "closes_at": "2026-10-19T20:00:00+03:00",
        "shifts": [ { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-19T09:00:00+03:00", "ends_at": "2026-10-19T16:00:00+03:00" } ],
        "check_in_time": "2026-10-19T08:02:00+03:00", "check_out_time": null
      }
    ]
  },
  "leave_balance": { "year": 2026, "allocated_days": 15, "remaining_days": 11, "…": "§16.2" },
  "notifications": { "unread_count": 3 },
  "approvals": { "pending_count": 1 },
  "leave_requests": { "pending_count": 1 },
  "tasks": { "due_today": 1, "overdue": 0, "awaiting_my_review": 2 },
  "performance": { "to_enter": 3, "manager_to_enter": 3, "awaiting_me": 1, "batches": 0, "empty_plans": 0, "unacknowledged": 1 },
  "contract_renewals": { "waiting_count": 1 },
  "salary": null
}
```

- `employee` — `job_title`, `department` and `manager` are `null` when there
  is none. No pay key here: the pay block is §17.1's.
- `attendance_today` — today's day from the day grid (§14.3's states).
  ⚠️ **Before anything is recorded today, `status` is `null`** with
  «لم يُسجَّل بعد», not غائب: ⚙️ 2026-11-09, until today's shift has ended.
  `shift` is today's shift (`null`: a day off) and `next_shift` the next one to
  start, within two weeks (`null`: none).
- `attendance_month` — the 1st of this month to today, the grid's figures. A
  today with nothing recorded yet is left out of `expected_days` and
  `absent_days` alike, so the two cards agree.
- ⚙️ `duty` — **new 2026-11-14** (work shifts piece 4, the app's spec
  `alraqi-erp-app/docs/superpowers/specs/2026-11-14-work-shifts-app-design.md`
  §4.1). Where the person stands against **their duties**, which the calendar
  date of `attendance_today` cannot say (a night shift at 02:00, a guard on the
  morning his 72 hours end). Never `null`.
  - `open_check_in` — the check-in a check-out tapped **now** would close
    (§12's rule): the latest accepted check-in with no check-out whose close is
    after now — its duty's close, or for an outside-schedule check-in the end
    of its date. `{id, recorded_at, shift_date, outside_schedule, closes_at}`,
    or `null`.
  - `missed_check_out` — the latest accepted check-in with no check-out whose
    close is **before** now: one the person can no longer check out of, only
    HR can (`PATCH /records/{record}/checkout`). `{id, recorded_at,
    shift_date, outside_schedule, closed_at}`, or `null`. Looked for as far
    back as an open check-in is (5 days), so it stops being reported after
    that; it clears as soon as HR records the check-out.
  - `duties` — every duty whose `closes_at` is after now and whose `opens_at`
    is within the next **7 days**, oldest first: the duty in progress (or still
    inside its close) and the coming ones. A duty is the one §12 attributes
    check-ins to — back-to-back shifts joined (at most three), one-off changes
    and approved exchanges applied, each shift's rule version in force on its
    date. `opens_at` = `starts_at` − the first shift's `check_in_opens_minutes`;
    `closes_at` = `ends_at` + the last shift's `check_out_closes_minutes`.
    `check_in_time` / `check_out_time` are the accepted check-in and
    check-out of the duty's `shift_date`, `null` when there is none — an
    outside-schedule one included (in at 07:55 before an 08:00 window), as the
    check-in rule counts it: a second check-in that date is refused.
  - A client compares the present moment with these instants; it never
    computes a window itself.
- `leave_balance` — this year's, exactly `GET /api/me/leave-balance` (§16.2).
- `approvals.pending_count` — the steps waiting on me now (`GET
  /api/me/approvals`, §15.2).
- `leave_requests.pending_count` — my own leave still in the chain.
- ⚙️ `tasks` — **new 2026-12-15** (§22): my new or in-progress tasks whose
  effective due date (§22.1) is today (`due_today`) or already past
  (`overdue`), and the tasks waiting on my review (`awaiting_my_review`, as
  `view=to_review`). Never `null`; zeros when there is none.
- ⚙️ `performance` — **new 2026-12-17** (§23): the parts I have to enter
  (`to_enter`: `view=to_enter` and `view=hr_entry` together; `manager_to_enter`,
  **new 2026-12-28**: `view=to_enter` alone, which the app shows), what waits on my
  decision (`awaiting_me`, as `view=awaiting_me`), the batches ready for
  المدير العام (`batches`, 0 for everyone else), the improvement plans with no
  task yet among those I may read (`empty_plans`, as `plans?state=empty`), and
  my own results I have not acknowledged (`unacknowledged`). Never `null`.
- ⚙️ `contract_renewals` — **new 2026-12-30** (§17.7): the contracts of people I
  manage that I have not given an opinion on; one only the manager before me
  answered is counted. `0` for whoever manages nobody.


### 17.4 My days — the month calendar

```
GET /api/me/attendance/days?month=10&year=2026
GET /api/me/attendance/days?from=2026-10-18&to=2026-10-25
```

⚙️ **New 2026-10-26** (employee app spec, decision A10; slice 3 «دوامي»).
§14.3's day grid for the **caller's own employee**: the same `days`,
`summary`, `working_days` and `counted_to`, computed by the same code as HR's
grid and §17.3's cards. A day's state is decided once, on the server; the app
never derives it.

| Query | |
|---|---|
| `month` (+ `year`) | a whole month; `year` defaults to this year |
| `from`, `to` | a range, `to` ≥ `from`; used instead of `month` when given |

One of the two is required, and the window is at most **92 days**, with
§14.3's rules and messages: **422** on `from` / `to` «تاريخ البداية مطلوب.»,
«تاريخ النهاية يجب أن يكون بعد تاريخ البداية أو مساوياً له.», «النطاق الزمني
المحدد طويل جداً (الحد الأقصى ٩٢ يوماً).»; on `month` «الشهر يجب أن يكون
رقماً بين 1 و 12.».

**Self-scoped**, like all of §17: no permission, and no person is read from
the request. An `employee_id` (or `employee_ids`) sent is **ignored**: never
honoured, never an error. An account with no employee gets **403**
«لا يوجد موظف مرتبط بهذا الحساب.» §14.3's day filters (`status`,
`working_days_only`, `sort`) are HR's and are not read here: `days` is every
day of the window, oldest first.

**200**, for 18–25 October 2026 under the default schedule (⚙️ 2026-11-09),
read on Thursday the 22nd at noon with nothing recorded yet that day:

```json
{
  "success": true,
  "message": "تمت العملية بنجاح.",
  "data": {
    "employee": { "id": 12, "full_name": "ليلى أحمد السيد", "employee_number": "EMP-00012" },
    "department": { "id": 4, "name": "قسم أ-1" },
    "from": "2026-10-18",
    "to": "2026-10-25",
    "working_days": 7,
    "counted_to": "2026-10-22",
    "days": [
      {
        "date": "2026-10-18", "weekday": 0, "working_day": true,
        "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-18T09:00:00+03:00", "ends_at": "2026-10-18T16:00:00+03:00" },
        "status": 8, "status_label": "تسجيل مرفوض",
        "check_in_id": null, "check_in_shift_date": null, "check_in_time": null, "check_out_time": null,
        "work_hours": null, "work_hours_formatted": null,
        "late_minutes": 0, "early_departure_minutes": 0, "overtime_minutes": 0, "short_minutes": 0, "minutes_within_shift": 0, "minutes_outside_shift": 0, "outside_schedule": false,
        "leave_type": null,
        "rejection": {
          "record_id": 44,
          "recorded_at": "2026-10-18T09:05:00+03:00",
          "reason": 1,
          "reason_label": "الموقع المسجَّل لا يطابق موقع العمل",
          "note": "خارج الموقع",
          "rejected_at": "2026-10-18T11:00:00+03:00",
          "rejected_by": { "id": 4, "name": "سامر خالد الحلبي" },
          "refused_check_ins": 1
        },
        "correction": null, "excuse": null
      },
      {
        "date": "2026-10-19", "weekday": 1, "working_day": true,
        "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-19T09:00:00+03:00", "ends_at": "2026-10-19T16:00:00+03:00" },
        "status": 2, "status_label": "حاضر",
        "check_in_id": 41, "check_in_shift_date": "2026-10-19", "check_in_time": "2026-10-19T08:52:00+03:00", "check_out_time": "2026-10-19T16:10:00+03:00",
        "work_hours": 7.3, "work_hours_formatted": "7h 18m",
        "late_minutes": 0, "early_departure_minutes": 0, "overtime_minutes": 0, "short_minutes": 0, "minutes_within_shift": 420, "minutes_outside_shift": 18, "outside_schedule": false,
        "leave_type": null, "rejection": null, "correction": null, "excuse": null
      },
      {
        "date": "2026-10-20", "weekday": 2, "working_day": true,
        "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-20T09:00:00+03:00", "ends_at": "2026-10-20T16:00:00+03:00" },
        "status": 3, "status_label": "انصراف مفقود",
        "check_in_id": 43, "check_in_shift_date": "2026-10-20", "check_in_time": "2026-10-20T09:20:00+03:00", "check_out_time": null,
        "work_hours": null, "work_hours_formatted": null,
        "late_minutes": 0, "early_departure_minutes": 0, "overtime_minutes": 0, "short_minutes": 0, "minutes_within_shift": 0, "minutes_outside_shift": 0, "outside_schedule": false,
        "leave_type": null, "rejection": null, "correction": null, "excuse": null
      },
      {
        "date": "2026-10-21", "weekday": 3, "working_day": true,
        "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-21T09:00:00+03:00", "ends_at": "2026-10-21T16:00:00+03:00" },
        "status": 5, "status_label": "غياب بعذر",
        "check_in_id": null, "check_in_shift_date": null, "check_in_time": null, "check_out_time": null,
        "work_hours": null, "work_hours_formatted": null,
        "late_minutes": 0, "early_departure_minutes": 0, "overtime_minutes": 0, "short_minutes": 0, "minutes_within_shift": 0, "minutes_outside_shift": 0, "outside_schedule": false,
        "leave_type": "حضور مبرر", "rejection": null, "correction": null,
        "excuse": {
          "leave_request_id": 17,
          "leave_type": "attendance_excused",
          "leave_type_name": "حضور مبرر",
          "is_excuse": true,
          "deducts_balance": false,
          "reason": "عذر مقبول",
          "recorded_by": "سامر خالد الحلبي"
        }
      },
      {
        "date": "2026-10-22", "weekday": 4, "working_day": true,
        "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-22T09:00:00+03:00", "ends_at": "2026-10-22T16:00:00+03:00" },
        "status": 9, "status_label": "لم يُسجَّل بعد",
        "check_in_id": null, "check_in_shift_date": null, "check_in_time": null, "check_out_time": null,
        "work_hours": null, "work_hours_formatted": null,
        "late_minutes": 0, "early_departure_minutes": 0, "overtime_minutes": 0, "short_minutes": 0, "minutes_within_shift": 0, "minutes_outside_shift": 0, "outside_schedule": false,
        "leave_type": null, "rejection": null, "correction": null, "excuse": null
      },
      {
        "date": "2026-10-23", "weekday": 5, "working_day": false,
        "shift": null,
        "status": 7, "status_label": "عطلة",
        "check_in_id": null, "check_in_shift_date": null, "check_in_time": null, "check_out_time": null,
        "work_hours": null, "work_hours_formatted": null,
        "late_minutes": 0, "early_departure_minutes": 0, "overtime_minutes": 0, "short_minutes": 0, "minutes_within_shift": 0, "minutes_outside_shift": 0, "outside_schedule": false,
        "leave_type": null, "rejection": null, "correction": null, "excuse": null
      },
      {
        "date": "2026-10-24", "weekday": 6, "working_day": true,
        "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-24T09:00:00+03:00", "ends_at": "2026-10-24T16:00:00+03:00" },
        "status": 4, "status_label": "في إجازة",
        "check_in_id": null, "check_in_shift_date": null, "check_in_time": null, "check_out_time": null,
        "work_hours": null, "work_hours_formatted": null,
        "late_minutes": 0, "early_departure_minutes": 0, "overtime_minutes": 0, "short_minutes": 0, "minutes_within_shift": 0, "minutes_outside_shift": 0, "outside_schedule": false,
        "leave_type": "إجازة سنوية", "rejection": null, "correction": null, "excuse": null
      },
      {
        "date": "2026-10-25", "weekday": 0, "working_day": true,
        "shift": { "code": "DAY", "name": "الدوام الإداري", "starts_at": "2026-10-25T09:00:00+03:00", "ends_at": "2026-10-25T16:00:00+03:00" },
        "status": 9, "status_label": "لم يُسجَّل بعد",
        "check_in_id": null, "check_in_shift_date": null, "check_in_time": null, "check_out_time": null,
        "work_hours": null, "work_hours_formatted": null,
        "late_minutes": 0, "early_departure_minutes": 0, "overtime_minutes": 0, "short_minutes": 0, "minutes_within_shift": 0, "minutes_outside_shift": 0, "outside_schedule": false,
        "leave_type": null, "rejection": null, "correction": null, "excuse": null
      }
    ],
    "summary": {
      "expected_days": 4,
      "present_days": 2,
      "on_leave_days": 0,
      "excused_days": 1,
      "excused_deducted_days": 0,
      "excused_not_deducted_days": 1,
      "absent_days": 1,
      "rejected_days": 1,
      "off_days": 0,
      "missing_checkouts": 1,
      "late_count": 0,
      "late_minutes": 0,
      "early_departure_count": 0,
      "early_departure_minutes": 0,
      "overtime_count": 0,
      "overtime_minutes": 0,
      "short_count": 0,
      "short_minutes": 0,
      "outside_schedule_count": 0,
      "total_work_hours": 7.3,
      "total_work_hours_formatted": "7h 18m",
      "attendance_rate": 50
    }
  }
}
```

The 19th's check-in at 08:52 and check-out at 16:10 are 18 minutes outside the
shift (8 before, 10 after), and 7.3 hours in all. A missing check-out (the 20th)
has no hours and no minutes. The 23rd is a Friday, off under the default.

**Reading it.** Every key and state is §14.3's:

- `status` is the day state (`1`–`9`, §14 "Day states"), by §14.3's
  precedence: an accepted check-in (`2` in and out, `1` in only, `3` the day
  closed without a check-out), else a day off `7`, else an excuse `5`, else
  leave `4`, else a refusal `8`, else absent `6`. **`9` لم يُسجَّل بعد** is a
  shift that has **not ended yet** with nothing for it — ⚙️ 2026-11-09; today
  before 16:00 under the default, or any day still to come. It is not absent.
  It turns `1` with the check-in. Show
  `status_label`; colour by `status`.
- A day **after today** still shows leave (`4`) or a day off (`7`), so the
  calendar can shade booked leave. Nothing after today is counted.
- `counted_to` is where counting stopped: today, or `to` if that is earlier.
  It is **`null`** when the whole window is after today; every `summary`
  count is then `0` and `attendance_rate` is `null`. `summary` covers
  `from`…`counted_to`; `working_days` names the whole window.
- `summary.expected_days` = present + on leave + excused + absent, and leaves
  out a today with nothing yet. `rejected_days` are already inside
  `absent_days`. For the 1st of the month to today these are the figures of
  §17.3's `attendance_month` card. That card reports a today with nothing yet
  as `status: null`; the calendar says `9`.
- `weekday`: `0` Sunday … `6` Saturday. ⚙️ 2026-11-09: `working_day` is
  whether the person has a shift that date, and `shift` is that shift — a
  Friday is off under the default; a guard's rest days are off. Future dates
  show their shift, so the calendar shows the schedule.
- `check_in_id` is the day's check-in. Its selfie is §12.4's
  `GET /api/me/attendance/{check_in_id}/selfie`.
- `leave_type` names the leave over the day, whatever outranks it.
  `rejection` is set whenever the day had a refused check-in, even when a
  later check-in or leave outranks it. It is the day's first refusal, as
  §14.1 describes it, with `refused_check_ins` counting them all. `correction` (`{by, at, note}`) is set
  on a day whose check-out HR recorded (§13.3). `excuse` is set on an excused
  day only.
- `work_hours` is a number of hours (`8.5`); the `_formatted` keys are
  display strings. A whole number arrives without a fraction (`8`, and
  `attendance_rate` `40` above), so read `work_hours`, `total_work_hours` and
  `attendance_rate` as numbers, not strictly as doubles.

### 17.5 My papers — أوراقي

⚙️ **New 2026-12-29** (the employee file). The caller's own papers: everything
current on their record, HR's additions, contracts and warnings included, and
what they sent. No permission is asked. What they send waits for HR (§8.7) and
is on the record only once accepted.

```
GET  /api/me/papers
GET  /api/me/papers/{document}/file
POST /api/me/papers/uploads                       multipart/form-data
GET  /api/me/papers/uploads/{upload}/file
POST /api/me/papers/uploads/{upload}/withdraw
```

```json
{
  "papers":   [{ "id": 88, "type": { "value": 7, "label": "عقد العمل" }, "title": "عقد العمل", "issuer": null,
                 "issued_at": "2026-01-01", "expires_at": null, "expiry": null,
                 "original_name": "عقد.pdf", "mime_type": "application/pdf", "size_bytes": 48211,
                 "document": null, "refused_label": null }],
  "uploads":  [{ "id": 31, "type": { "value": 13, "label": "جواز السفر" }, "title": "جواز السفر", "issuer": null,
                 "issued_at": null, "expires_at": "2031-04-02",
                 "status": { "value": 3, "label": "مرفوضة" }, "rejection_reason": "الصورة غير واضحة",
                 "original_name": "passport.pdf", "mime_type": "application/pdf", "size_bytes": 48211,
                 "has_file": true, "sent_at": "2026-12-29T09:00:00+03:00" }],
  "required": [{ "type": { "value": 13, "label": "جواز السفر" }, "state": { "value": "missing", "label": "ناقصة" } }],
  "types":    [{ "value": 1, "label": "صورة الهوية - الوجه", "needs_title": false, "one_copy": true, "has_expiry": true }]
}
```

- `papers` are §8.6's rows without `previous` and `manageable`, newest first.
  The personal photo is not among them (§17.2). None is paginated.
- `uploads` are those **waiting**, and those **rejected in the last 30 days**
  with the reason, newest first. An accepted one is in `papers`.
- `required` is §8.8's list for the caller.
- `types` is what an employee may send: build the form from it. A new type then
  reaches the app without a release.

**Send** — `file` (PDF, JPG or PNG, at most 10 MB), `type`, `title` (required
where `needs_title`), and optionally `issuer`, `issued_at`, `expires_at`, by
§8.6's rules. **201** «أُرسلت الورقة إلى الموارد البشرية.» with the upload. A
`one_copy` type sent again **withdraws the one still waiting**.
**422** «هذه الورقة تضيفها الموارد البشرية.» (on `type`) · «لديك 20 ورقة
بانتظار المراجعة.» · «اكتب عنواناً يبيّن ما هي الورقة.» · the file's and the
dates' messages.

**Withdraw** — while it waits. **200** «سُحبت الورقة.», and its file is deleted.
**409** «سبق البت في هذه الورقة.» once HR has decided: read the list again.

**Files** stream inline and are never cached. Another person's paper or upload,
a previous copy, and a file that is gone are all **404**.


### 17.6 My contracts — العقد

⚙️ **New 2026-12-30.** `GET /api/me/contracts`: the caller's own, newest first.
No permission is asked. HR's note, and that their manager was asked for an
opinion, are not here.

```json
{
  "state": { "value": "ending", "label": "ينتهي قريباً" },
  "contracts": [
    { "id": 2, "kind": { "value": 1, "label": "قصير" }, "starts_on": "2026-10-20", "ends_on": "2027-01-20",
      "counts_until": "2027-01-20", "standing": "current",
      "copy": { "id": 1, "original_name": "عقد.pdf", "mime_type": "application/pdf" } },
    { "id": 1, "kind": { "value": 1, "label": "قصير" }, "starts_on": "2026-07-20", "ends_on": "2026-10-20",
      "counts_until": "2026-10-19", "standing": "past", "copy": null }
  ]
}
```

`standing` is `current`, `upcoming` or `past`. `state` is §8.9's, or `null`;
`contracts` is empty when none is recorded. The copy is a paper of theirs: read
it at `GET /api/me/papers/{copy.id}/file` (§17.5).

### 17.7 Contract renewals — تجديد العقود

⚙️ **New 2026-12-30.** For whoever manages people: the contracts of those they
are the direct manager of today, from **30 days before the last day** until a
renewal is recorded or the employee leaves. Anyone else gets an empty list.

```
GET /api/me/contract-renewals
PUT /api/me/contract-renewals/{contract}
```

```json
[{
  "id": 2,
  "employee": { "id": 5, "full_name": "…", "employee_number": "1042", "department": { "id": 3, "name": "إدارة المشاريع" }, "job_title": null },
  "kind": { "value": 1, "label": "قصير" }, "starts_on": "2026-10-20", "ends_on": "2027-01-20", "days_left": 21,
  "opinion": null
}]
```

The soonest to end first; `opinion` is §8.9's object once someone has answered.
It may be the manager before's: such a row still waits for the caller, and
§17.3's `contract_renewals` counts it, so show it among those that wait
(`opinion.by.id` against `/auth/me`'s `employee_id`).
Never the signed copy, the pay or HR's note.

**`PUT`** takes `advice` (`1` أنصح بالتجديد · `2` لا أنصح بالتجديد) and `note`
(at most 1000, **required with `2`**). It is advice: HR decides. It may be changed
until the renewal, and the last answer stands with its author. **200** «تم حفظ
رأيك.» with the row. **422** «اختر رأيك.» · «اكتب لماذا لا تنصح بالتجديد.» ·
**409** «جُدّد هذا العقد.» · **404** not the caller's to answer, or no longer:
read the list again.


## 18. HR — employee import by upload

⚙️ **New 2026-10-22** ([`EMPLOYEE_IMPORT_UPLOAD_DESIGN.md`](EMPLOYEE_IMPORT_UPLOAD_DESIGN.md)).
HR's one file, uploaded from the dashboard: a dry run first, then — once,
within an hour — the real import of exactly the file the dry run read. ⚙️ **One
file since 2026-10-24:** HR merges the صرح columns into it under their صرح
headers (`WORKBOOK_COLUMN_MAP.md`); the صرح export is no longer uploaded. The importer is the one `hr:import-employees` runs. **The workbook is the
source:** each upload brings the people it imported in line with it, and an ERP
edit to an imported field is overwritten (the dry run's `changes` shows each one
first).

**Who may call them:** `hr.employees.import` **and** `hr.employees.viewSalary`
**and** `hr.employees.viewIdentity`, all three from a **company-wide** grant.
Without the import permission: **403** «ليس لديك الصلاحيات الكافية لتنفيذ هذا
الإجراء.» Without either field permission company-wide: **403**
«يتطلب الاستيراد صلاحيتَي عرض الرواتب وأرقام الهوية على مستوى الشركة.»
**A run belongs to whoever uploaded it** — anyone else's is **404**.

**One import at a time:** while a check or a real run is in progress, another
gets **409** «يجري استيراد آخر الآن، حاول بعد قليل.»

### 18.1 Upload and dry run

```
POST /api/hr/employee-imports     multipart/form-data
```

| Field | |
|---|---|
| `workbook` | required — HR's workbook, `.xlsx`, at most 20 MB. Read from sheet `قاعدة البيانات`, headers on row 3 |
| `sarh` | ⚙️ **refused since 2026-10-24** — **422** `errors.sarh`: «ملف صرح لم يعد مستخدماً — ادمج بياناته في ملف الموارد البشرية.» |

The workbook's sheet must hold the seven merged person columns — `الاسم الأول`,
`اسم الاب`, `الكنية`, `اسم الام`, `الرقم الوطني في الهوية`, `عدد الأبناء الذكور`,
`عدد الأبناء الاناث` — beside its own; a file missing one is refused like any
missing column. A blank one never erases an existing person's stored value.

A file the reader cannot use is **422** with the file named first, e.g.
«ملف الموارد: لا توجد ورقة باسم «قاعدة البيانات». الأوراق الموجودة: Sheet1»;
nothing is kept. **201** — the run:

```json
{
  "success": true,
  "message": "تم فحص الملف. راجع التقرير قبل الاستيراد.",
  "data": {
    "id": 7,
    "status": 1,
    "status_label": "تم الفحص",
    "workbook_name": "Program_HR_10_2026.xlsx",
    "checked_at": "2026-10-22T16:30:00+03:00",
    "executed_at": null,
    "expires_at": "2026-10-22T17:30:00+03:00",
    "seconds_left": 3600,
    "summary": { "created": 184, "updated": 0, "restored": 0, "skipped": 1, "failed": 0, "errors": 2, "warnings": 60, "info": 51 },
    "report": {
      "rows": [
        { "row": 4, "name": "…", "key": "kobo:582974643", "outcome": "created", "employee_number": null,
          "issues": [ { "severity": "warning", "field": "national_id", "message": "…" } ] }
      ],
      "changes": [
        { "row": 9, "name": "…", "employee_number": "1042",
          "fields": [ { "field": "phone", "label": "الهاتف", "old": "0944999888", "new": "0933111222" } ] }
      ],
      "not_in_file": [
        { "employee_id": 31, "employee_number": "1007", "name": "…", "unit": "الإدارة الهندسية › قسم التخطيط والدراسات", "imported": true }
      ]
    }
  }
}
```

- `status`: `1` تم الفحص · `2` تم الاستيراد · `3` منتهي الصلاحية.
- `outcome`: `created` · `updated` · `restored` · `skipped` · `failed`;
  `severity`: `error` · `warning` · `info`. On a dry run a new person's
  `employee_number` is `null`: the real run hands out the number.
- `changes` lists, for someone already in the ERP, every field the run changes,
  as display text (enum labels, the unit's path, the title's name).
- `not_in_file` lists everyone on the roll (not terminated) the file did not
  match — `imported: true` if an earlier import brought them, `false` if they
  were added by hand. **Reported only:** a leaver is terminated in the employee
  screen.
- A terminated or suspended employee still in the workbook is left untouched:
  `skipped`, with a warning. ⚙️ 2026-12-31: for one who left it points to
  «إعادة إلى العمل» (§8.10), and one deleted since is not restored either.
- ⚙️ Someone who returned to work keeps the return date: the workbook has the
  first one only. When the two differ an `info` issue on `hire_date` says so:
  «عاد هذا الموظف إلى العمل في 2026-05-10، فلم يُؤخذ تاريخ التعيين من الملف.»
- `report` becomes `null` an hour after the upload (§18.3); `summary` stays.

### 18.2 A run, and its report as a file

```
GET /api/hr/employee-imports/{id}
GET /api/hr/employee-imports/{id}/report
```

The first returns the run exactly as §18.1 does — for a screen reloaded in the
middle of a review. **It never carries passwords**, even for an executed run:
they are in the real run's own response and nowhere else (§18.4).

The second streams the report as the Arabic, right-to-left xlsx the command
writes — sheets الملخص · السطور · التغييرات · غير موجودين في الملف — named
`تقرير-استيراد-الموظفين-{id}.xlsx`. Once the report is purged (an hour after
the upload): **422** «انتهت صلاحية هذا الفحص، ارفع الملف مرة أخرى.»

### 18.3 Expiry

A run lives **one hour** from its upload. Then the stored files are deleted and
`report` becomes `null`; a run never imported reads `status: 3`. What stays of
every run: who uploaded it, when, the file names and the counts (`summary`).
A command every five minutes (`hr:expire-import-runs`) does it, never beside
a running import: while one holds the lock, that sweep is skipped.
`seconds_left` — by the server's clock, `0` once past or once the run is not
checked — is what a client should count down from; `expires_at` read against
a device's clock can be off.

### 18.4 The real import

```
POST /api/hr/employee-imports/{id}/execute
```

Imports the files the dry run read, for real, and deletes them. **Slow by
design:** one bcrypt hash per new account — about 34 s for the 184 people of
the October files. Wait for it; do not retry. Executing a run also retires
every other checked run (they were computed against the database before this
import). The rows saved by §18.5 are left out — the saved list, exactly as the
last re-check showed it. The body may carry that list, `{"excluded_rows": [9]}`
— the dashboard always sends the one on screen — and another list than the
saved one is refused, **422** «تغيّرت قائمة المستبعدين منذ عُرضت هذه الصفحة؛
راجع الفحص ثم استورد.». **200**:

```json
{
  "success": true,
  "message": "تم الاستيراد. سلّم ملف كلمات المرور للموارد البشرية ثم احذفه.",
  "data": {
    "run": { "id": 7, "status": 2, "status_label": "تم الاستيراد", "executed_at": "…", "summary": { … }, "report": { … } },
    "credentials": { "file_name": "كلمات-المرور-المؤقتة-2026-10-22-1645.xlsx", "content_base64": "UEsDBBQ…" }
  }
}
```

- `credentials` is an xlsx (الرقم الوظيفي · الاسم · كلمة المرور المؤقتة) for
  every account the run created, base64-encoded — or `null` when it created
  none. **This response is the only place the temporary passwords ever
  appear:** not the run, not §18.2, not the trail, not the log. Save the file
  at once; a lost one means resetting those people's passwords one by one.
- A row that fails reads `failed` in the report; the other rows are imported.
- Refusals: **422** «تم تنفيذ هذا الاستيراد من قبل.» (a run imports once) ·
  **422** «انتهت صلاحية هذا الفحص، ارفع الملف مرة أخرى.» (past the hour) ·
  **422** «تغيّر الملف المخزّن منذ الفحص؛ ارفع الملف مرة أخرى.» (a stored file
  no longer matches the hash taken at the check) ·
  **404** (not your run) · **409** (another import running).

### 18.5 Leaving rows out of this import

⚙️ **New 2026-10-23** (design §12).

```
PUT /api/hr/employee-imports/{id}/exclusions
```

```json
{ "rows": [9, 17] }
```

Sheet row numbers — the `row` of §18.1's `report.rows`. The list **replaces**
the saved one; `[]` clears it; a number given twice counts once. The dry run
is **run again** on the stored files with those rows left out, so `summary`
and `report` always show what the real run will do. **200** — the run as
§18.1, with:

| Key | |
|---|---|
| `importable_rows` | the rows a dry run with nothing excluded would import — the only ones that may be excluded. Set at the upload and **refreshed at each re-check** (the ERP may have changed since) |
| `excluded_rows` | the rows left out now; `[]` when none |

An excluded row reads outcome **`excluded`** («مستبعد»), with an `info` issue
«استُبعد هذا السطر من الاستيراد في هذه المرة.». Nothing is written for it — a
new person is not created and gets no account, an existing one keeps the ERP's
values — and it still counts as present in the file, so the person is never
listed in `not_in_file`. Exclusions are for **this upload only**: the next
upload starts with none. The hour (§18.3) does not restart.

Refusals, each before anything is saved: **422** «السطر 99 غير موجود في
الملف.» · **422** «السطر 5 لا يمكن استبعاده: لن يُستورد أصلاً.» (not in
`importable_rows`) · **422** validation (`rows` missing, not a list, not whole
numbers) · **422** executed / expired, as §18.4 · **409** another import
running · **404** not your run.


---

## 19. Work shifts — الورديات والجداول

⚙️ **New 2026-11-09** (work shifts, piece 1:
`docs/superpowers/specs/2026-11-09-work-shifts-backend-core-design.md`; the
decision round `DECISION_ROUND_WORK_SHIFTS.md`, 2026-11-09). Sixteen routes
(⚙️ and since 2026-11-10 eleven more, §19.6–§19.8: one-off changes and duty
exchanges, under the same two permissions, five of them the guard's own),
**HR only**: `scheduling.view` reads, `scheduling.manage` writes. Both are
**company-only** — a grant narrower than the company never confers them —
and no seeded role carries them: an admin adds them to HR's role.

**The model.**

- A **shift** is a start time and a length: `DAY` 09:00 for 420 minutes, `GUARD`
  08:00 for 1440. One past midnight ends the next day (`ends_next_day`).
- A **schedule** says which shift falls on which day. `kind` `1` أسبوعي
  (weekly): `position` is the weekday, `0` Sunday … `6` Saturday. `kind` `2`
  دوري (cycle): `position` is the day of an N-day cycle, counted from each
  person's `cycle_start_date`. A position whose `shift` is `null` is a day off.
- A person's **schedule spans** say which schedule is theirs from which date.
  With none in force they have the default, `OFFICE` (09:00–16:00, Saturday
  to Thursday).
- Back-to-back shifts — each ending as the next begins — make one **duty**, at
  most three: the guards' 72 hours are one duty of three shifts, with one
  check-in and one check-out (§12).

**Seeded:** shifts `DAY` «الدوام الإداري» and `GUARD` «مناوبة حراسة»; schedules
`OFFICE` (weekly, Friday off) and `GUARD` (a 6-day cycle: three `GUARD` shifts,
then three days off).

**Fixed once used.** A shift's `starts_at` and `duration_minutes` cannot change
once a schedule uses it, and it cannot be deleted; a schedule's days cannot
change once anyone has been assigned it, and it cannot be deleted. **The
default schedule** (`OFFICE`) is everyone's who has no span, so it can never be
deleted, deactivated or re-drawn. A new time is a new shift, a new pattern a
new schedule. Each refusal is a **422** with its message (below).

**Deploy:** `php artisan migrate` seeds `DAY`, `OFFICE` and `GUARD` (a data
migration — attendance cannot run without the default); run
`php artisan db:seed --class=PermissionSeeder` for `scheduling.view` and
`scheduling.manage`, then add them to HR's role.

### 19.1 Shifts

```
GET    /api/scheduling/shifts                scheduling.view
GET    /api/scheduling/shifts/{shift}        scheduling.view
POST   /api/scheduling/shifts                scheduling.manage
PATCH  /api/scheduling/shifts/{shift}        scheduling.manage
DELETE /api/scheduling/shifts/{shift}        scheduling.manage
```

The list is every shift, by `code`. **The shift object:**

```json
{
  "id": 3,
  "code": "NIGHT",
  "name": "وردية ليلية",
  "starts_at": "22:00",
  "duration_minutes": 480,
  "ends_next_day": true,
  "is_active": true,
  "rules": {
    "late_grace_minutes": 15, "early_leave_grace_minutes": 15,
    "check_in_opens_minutes": 60, "check_out_closes_minutes": 240,
    "overtime_enabled": false, "overtime_min_minutes": 0, "required_minutes": 480
  }
}
```

| Field (POST) | Rules |
|---|---|
| `code` | required, capitals, digits and `_`, at most 30, unique across deleted shifts too; cannot be changed (PATCH refuses it) |
| `name` | required, at most 100 |
| `starts_at` | required, `HH:MM` |
| `duration_minutes` | required, 1–1440 |
| `is_active` | optional, boolean (default `true`); an inactive shift cannot be put into a schedule |
| ⚙️ the seven rule fields below | optional, the shift's **first rules**; each omitted takes the default (2026-11-11) |

PATCH takes any of `name`, `starts_at`, `duration_minutes`, `is_active` — and
**no rule field** (422 on any): rules change only as a dated version.
**201** «تم إنشاء الوردية.» · **200** «تم تعديل الوردية.» · DELETE **200**
«تم حذف الوردية.» (soft delete). **422** «لا يمكن تعديل وقت وردية مستخدمة في
جدول؛ أنشئ وردية جديدة.» · «لا يمكن حذف وردية مستخدمة في جدول.»

#### ⚙️ The shift's rules — new 2026-11-11

(`docs/superpowers/specs/2026-11-11-work-shifts-per-shift-rules-design.md`;
reopens S4, S5, S10, S11 of `DECISION_ROUND_WORK_SHIFTS.md`, §F.) Each shift
carries **dated versions** of its attendance rules; a day is judged by the
version **in force on it** — the latest `effective_from` on or before it — so
editing never changes a past day. Every shift has a first version from
`2000-01-01` (existing shifts: the old company values, so nothing changed).

| Field | Limits | Meaning (default) |
|---|---|---|
| `late_grace_minutes` | 0–120 | a check-in later than start + this is late, by the whole minutes since the start (15) |
| `early_leave_grace_minutes` | 0–120 | a check-out earlier than end − this is early, by the whole minutes before the end (15) |
| `check_in_opens_minutes` | 0–240 | check-in opens this long before the start (60) |
| `check_out_closes_minutes` | 0–480 | a check-out is accepted until this long after the end; then an open check-in becomes a missing check-out (240) |
| `overtime_enabled` | boolean | count overtime (false) |
| `overtime_min_minutes` | 0–240 | the minutes after the end that make them overtime — then all of them count (0) |
| `required_minutes` | 1 … the shift's length | below it, a completed day is short by the difference (the length) |

The shift object carries `rules` (in force today). `GET
/api/scheduling/shifts/{shift}` adds **`rule_versions`**, newest first: `{id,
effective_from, …the seven fields, created_by: {id, name} | null}`.

```
POST   /api/scheduling/shifts/{shift}/rules           scheduling.manage
DELETE /api/scheduling/shifts/{shift}/rules/{rule}    scheduling.manage
```

- **POST** — `effective_from` (`YYYY-MM-DD`, today or later) and **all seven
  fields**. **201** «تم حفظ قواعد الوردية.» with the version.
- **DELETE** — a version that has **not started** (after today). **200** «تم
  حذف قواعد الوردية.». Another shift's version is a 404.
- **422** (the message itself): «لا يمكن أن تبدأ القواعد قبل اليوم.» · «توجد
  قواعد لهذه الوردية من التاريخ نفسه.» · «الساعات المطلوبة لا تتجاوز طول
  الوردية.» (also on POST /shifts) · «لا يمكن حذف قواعد بدأ العمل بها.» (one
  in force, or the first). A field out of its limits is a 422 on that field.
- **A duty of several shifts** opens by its first shift's window and late
  grace, and closes by its last shift's close, early grace and overtime;
  required minutes are per shift.

### 19.2 Schedules

```
GET    /api/scheduling/schedules             scheduling.view
GET    /api/scheduling/schedules/{schedule}  scheduling.view
POST   /api/scheduling/schedules             scheduling.manage
PATCH  /api/scheduling/schedules/{schedule}  scheduling.manage
DELETE /api/scheduling/schedules/{schedule}  scheduling.manage
```

**POST**, with its days in one body:

```json
{
  "code": "NIGHTS",
  "name": "ليلي",
  "kind": 1,
  "cycle_days": 7,
  "days": [
    { "position": 0, "shift_id": 3 }, { "position": 1, "shift_id": 3 },
    { "position": 2, "shift_id": 3 }, { "position": 3, "shift_id": 3 },
    { "position": 4, "shift_id": 3 }, { "position": 5, "shift_id": null },
    { "position": 6, "shift_id": 3 }
  ]
}
```

**The schedule object** (`days` always lists every position, oldest first):

```json
{
  "id": 2,
  "code": "GUARD",
  "name": "الحراسة: 72 ساعة مناوبة، ثلاثة أيام راحة",
  "kind": 2,
  "kind_label": "دوري",
  "cycle_days": 6,
  "is_active": true,
  "observes_holidays": false,
  "days": [
    { "position": 0, "shift": { "id": 2, "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "08:00", "duration_minutes": 1440, "ends_next_day": true, "is_active": true } },
    { "position": 1, "shift": { "id": 2, "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "08:00", "duration_minutes": 1440, "ends_next_day": true, "is_active": true } },
    { "position": 2, "shift": { "id": 2, "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "08:00", "duration_minutes": 1440, "ends_next_day": true, "is_active": true } },
    { "position": 3, "shift": null },
    { "position": 4, "shift": null },
    { "position": 5, "shift": null }
  ]
}
```

| Field | Rules |
|---|---|
| `code` | as a shift's; cannot be changed |
| `name` | required on POST |
| `kind` | required on POST, `1` or `2`; cannot be changed |
| `cycle_days` | required on POST: `7` for weekly, 1–28 for a cycle; cannot be changed |
| `is_active` | optional; an inactive schedule cannot be newly assigned |
| `observes_holidays` | ⚙️ new 2026-12-14 — optional boolean, editable, the default schedule's too. On an official holiday (§19.9) a schedule that observes holidays gives **no shift**. Left out on POST it follows `kind`: weekly → `true`, cycle → `false` (the guards keep working). Seeded: `OFFICE` true, `GUARD` false |
| `days` | required on POST, optional on PATCH: every position `0`…`cycle_days − 1` once, each `shift_id` an existing shift or `null` |

**422** on `days`: «يجب تحديد كل أيام الجدول.» · «الجدول الأسبوعي سبعة أيام.» ·
«طول الدورة من يوم واحد إلى 28 يوماً.» · «الوردية المحددة غير متاحة.» ·
«لا يمكن أن تتصل أكثر من ثلاث ورديات متتالية بلا فاصل.» (a fourth back-to-back
shift, counting the wrap-around). **422** «لا يمكن تعديل أيام جدول مُسند
لموظفين؛ أنشئ جدولاً جديداً.» · «لا يمكن حذف جدول مُسند لموظفين.» · «لا يمكن
حذف الجدول الافتراضي أو إيقافه أو تعديل أيامه.»

### 19.3 A person's schedule spans

```
GET    /api/hr/employees/{employee}/work-schedules                 scheduling.view
POST   /api/hr/employees/{employee}/work-schedules                 scheduling.manage
PATCH  /api/hr/employees/{employee}/work-schedules/{assignment}    scheduling.manage
DELETE /api/hr/employees/{employee}/work-schedules/{assignment}    scheduling.manage
```

**POST** `{ "work_schedule_id": 2, "from_date": "2026-11-14", "cycle_start_date": "2026-11-14" }`
— `cycle_start_date` for a cycle only (the date that is position 0). The open
span closes the day before. **201** «تم إسناد الجدول.»:

```json
{
  "id": 9,
  "work_schedule": { "id": 2, "code": "GUARD", "name": "الحراسة: 72 ساعة مناوبة، ثلاثة أيام راحة", "kind": 2, "kind_label": "دوري" },
  "from_date": "2026-11-14",
  "to_date": null,
  "cycle_start_date": "2026-11-14",
  "created_by": { "id": 4, "name": "سامر خالد الحلبي" }
}
```

**A change starts today or later** (decided 2026-11-09): past days keep the
schedule they had. PATCH takes only `to_date` (today or later) and ends the
span; a span that already ended before yesterday cannot be changed (it would
re-read past days). DELETE removes a span **that has not started yet**, and
reopens the span it had closed. The list is newest first. Another person's
span is a **404**.

**A change cannot start inside a recorded duty.** When the person already has
a check-in on a duty that reaches the new `from_date` — a guard mid-duty, or
anyone checked in today — the assignment is refused, naming the first date it
can start: the day after that duty's last shift. Otherwise the change would cut
the duty short and lose its hours.

**422** «لا يمكن أن يبدأ الجدول قبل اليوم.» · «لا يمكن أن ينتهي الجدول قبل
اليوم.» · «تتداخل هذه الفترة مع جدول آخر مُسند للموظف.» · «يجب تحديد تاريخ
بداية الدورة لهذا الجدول.» · «الجدول الأسبوعي لا يأخذ تاريخ بداية دورة.» ·
«الجدول المحدد غير مفعّل.» · «لا يمكن حذف جدول بدأ العمل به؛ يمكن إنهاؤه فقط.» ·
«لا يمكن تعديل جدول انتهى؛ أسند جدولاً جديداً.» · «لدى الموظف تسجيل حضور في
مناوبة تمتد إلى 2026-11-16؛ لا يمكن أن يبدأ الجدول الجديد قبل 2026-11-17.»

### 19.4 Bulk assignment

```
POST /api/scheduling/assignments/bulk        scheduling.manage
```

One schedule from one date for `employee_ids` (1–500) **or** a unit:
`department_id` with `include_subtree`. Each person is assigned or refused on
their own — never all-or-nothing. ⚙️ (2026-11-10) A unit's population is its
employed people (نشط or موقوف); a person who left is not assigned. An explicit
`employee_ids` list is taken as given:

```json
{
  "success": true,
  "message": "تم إسناد الجدول إلى 2 من 3.",
  "data": [
    { "employee_id": 31, "assigned": true, "reason": null },
    { "employee_id": 32, "assigned": true, "reason": null },
    { "employee_id": 33, "assigned": false, "reason": "تتداخل هذه الفترة مع جدول آخر مُسند للموظف." }
  ]
}
```

### 19.5 The calendar

```
GET /api/scheduling/calendar?from=2026-11-14&to=2026-11-20&department_id=9    scheduling.view
```

Everyone's expected shift per date, paginated by employee; `from`/`to`
required, at most 92 days. ⚙️ Since 2026-11-10 it lists **employed people only**
(a person who left is not on it) and takes **the person filters** of §14
(«The person filters»): `employee_id` / `employee_ids`, `department_id` /
`department_ids` (each unit with everything under it), `search` (a name part or
the staff number); the lists take CSV or an array. An unknown id narrows to
nobody — an empty page, no longer a 422. `source`
is where the day came from: `assignment` or `default`, and ⚙️ since 2026-11-10
`change` (HR's one-off change, §19.6) or `swap` (an approved exchange, §19.7) —
a change comes before any schedule. ⚙️ Since 2026-12-14 `holiday`: an official
holiday (§19.9) on a schedule that observes holidays, `shift` `null`, and each
day carries `holiday` (its name, else `null`). A change still comes first. Every date of the
window is listed; the example shows two of the seven.

```json
{
  "success": true,
  "message": "تمت العملية بنجاح.",
  "data": [
    {
      "employee": { "id": 31, "full_name": "…", "employee_number": "700000031" },
      "days": [
        { "date": "2026-11-14", "shift": { "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "2026-11-14T08:00:00+03:00", "ends_at": "2026-11-15T08:00:00+03:00" }, "source": "assignment", "holiday": null },
        { "date": "2026-11-17", "shift": null, "source": "assignment", "holiday": null }
      ]
    }
  ],
  "meta": { "current_page": 1, "last_page": 1, "per_page": 15, "total": 1, "from": 1, "to": 1 },
  "from": "2026-11-14",
  "to": "2026-11-20"
}
```

### 19.6 One-off changes — تعديل الوردية

⚙️ **New 2026-11-10** (work shifts, piece 2:
`docs/superpowers/specs/2026-11-10-work-shifts-changes-and-swaps-design.md`).
A person's shift **on a date**, overriding their schedule: a shift, or `null`
for a day off. HR records it; an approved exchange (§19.7) writes one too.
**A change comes first**: every reader — the check-in rules, the shift clock,
the reports, `/api/me`, leave counting and the calendar — sees it in place of
the schedule.

```
GET    /api/hr/employees/{employee}/shift-changes?from=2026-11-14&to=2026-11-20   scheduling.view
POST   /api/hr/employees/{employee}/shift-changes                                scheduling.manage
DELETE /api/hr/employees/{employee}/shift-changes/{change}                       scheduling.manage
```

- **GET** — the person's changes of both origins in the range (at most 92 days).
- **POST** — `from`, `to` (inclusive, at most 31 days), `shift_id` (`null` for a
  day off; an active shift) and `reason` (required). One row per date; a date
  that already has an HR change has it replaced. **All or nothing**: one refused
  date refuses the request, and nothing is written.
- **DELETE** — removes an HR change; the person is back on their schedule that
  day. Another person's change is a 404.
- **Past dates are allowed** — that is how a wrong past day is corrected. The
  check-ins the change touches are **matched again** as if they had happened
  under the new shift: a check-in flagged outside the schedule becomes the new
  shift's, and its check-out follows. Leave already charged is not recharged.
- **The employee is told** when the change reaches today or later
  (`shift.change_recorded` / `shift.change_removed`); a correction of a past
  day is silent.

```json
{
  "success": true,
  "message": "تم تعديل الوردية.",
  "data": {
    "shift_changes": [
      {
        "id": 7,
        "date": "2026-11-15",
        "shift": { "id": 3, "code": "NIGHT", "name": "الوردية الليلية", "starts_at": "22:00", "duration_minutes": 480, "ends_next_day": true, "is_active": true },
        "origin": 1,
        "origin_label": "تعديل من الموارد البشرية",
        "shift_swap_id": null,
        "reason": "تكليف بمناوبة ليلية",
        "created_by": { "id": 4, "name": "…" },
        "created_at": "2026-11-13T10:00:00+03:00"
      }
    ]
  }
}
```

`origin`: `1` HR, `2` an exchange (then `shift_swap_id` is set). **Refusals**
(422):

- «{date}: هذا اليوم ضمن تبديل مناوبة معتمد؛ يجب إلغاء التبديل أولاً.» — the date
  holds an exchange; HR cancels it first (§19.8).
- «يتجاوز هذا التعديل ست ورديات متتالية للموظف.» — nobody works more than six
  back-to-back shifts (two 72-hour duties).
- «يتعارض هذا التعديل مع تسجيل حضور في {date}.» — two recorded check-ins would
  land on one duty or one date.
- «يقع تسجيل انصراف {date} بعد إغلاق الوردية الجديدة.» — a recorded check-out
  would fall after the new shift's close.
- «هذا التعديل ناتج عن تبديل مناوبة؛ يُلغى بإلغاء التبديل.» — DELETE of an
  exchange's row.

### 19.7 Duty exchanges — تبديل المناوبات (the guard)

⚙️ **New 2026-11-10.** A guard exchanges **one of his duties for one of a
colleague's** (decision round S13): once approved, each works the other's and
has his own as days off. The colleague is **told, not asked**; the requester's
**direct manager** decides, in one step, in the same approvals inbox as leave
(§15, `subject_type` `shift_swap`). Only guards — both on a cycle schedule —
with **the same direct manager** can exchange. Self-scoped: no permission.

```
GET  /api/me/shift-swaps/options
GET  /api/me/shift-swaps
POST /api/me/shift-swaps
GET  /api/me/shift-swaps/{swap}
POST /api/me/shift-swaps/{swap}/cancel
```

- **options** — `my_duties`: my duties starting in the next 31 days that have
  not opened; `partners`: each colleague I can exchange with, and theirs. A
  duty is `{date, starts_at, ends_at, shifts}`; `date` is what POST takes.
  ⚙️ 2026-11-14 (work shifts piece 4): **both lists are empty** for a caller
  not on a cycle schedule today — an office worker whose manager also manages
  guards is offered nothing, rather than partners filing would refuse. A
  client shows "exchange a duty" only when `partners` is not empty.

```json
{
  "success": true,
  "message": "تمت العملية بنجاح.",
  "data": {
    "my_duties": [
      {
        "date": "2026-11-20",
        "starts_at": "2026-11-20T08:00:00+03:00",
        "ends_at": "2026-11-23T08:00:00+03:00",
        "shifts": [
          { "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "2026-11-20T08:00:00+03:00", "ends_at": "2026-11-21T08:00:00+03:00" },
          { "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "2026-11-21T08:00:00+03:00", "ends_at": "2026-11-22T08:00:00+03:00" },
          { "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "2026-11-22T08:00:00+03:00", "ends_at": "2026-11-23T08:00:00+03:00" }
        ]
      }
    ],
    "partners": [
      {
        "employee": { "id": 32, "full_name": "سامي محمود العلي", "employee_number": "700000032" },
        "duties": [
          {
            "date": "2026-11-17",
            "starts_at": "2026-11-17T08:00:00+03:00",
            "ends_at": "2026-11-20T08:00:00+03:00",
            "shifts": [
              { "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "2026-11-17T08:00:00+03:00", "ends_at": "2026-11-18T08:00:00+03:00" },
              { "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "2026-11-18T08:00:00+03:00", "ends_at": "2026-11-19T08:00:00+03:00" },
              { "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "2026-11-19T08:00:00+03:00", "ends_at": "2026-11-20T08:00:00+03:00" }
            ]
          }
        ]
      }
    ]
  }
}
```
- **POST** — `my_duty_date`, `partner_id`, `partner_duty_date`, `reason`
  (optional). 201 with `data.shift_swap`.
- **GET {swap}** — the requester or the partner; anyone else 404. `my_role` is
  `requester` or `partner`.
- **cancel** — the requester withdraws it while pending.

```json
{
  "success": true,
  "message": "تم تقديم طلب تبديل المناوبة.",
  "data": {
    "shift_swap": {
      "id": 5,
      "status": 1,
      "status_label": "قيد الاعتماد",
      "reason": "ظرف عائلي",
      "requester": { "id": 31, "name": "…" },
      "partner": { "id": 32, "name": "…" },
      "requester_duty": {
        "date": "2026-11-20",
        "starts_at": "2026-11-20T08:00:00+03:00",
        "ends_at": "2026-11-23T08:00:00+03:00",
        "shifts": [
          { "code": "GUARD", "name": "مناوبة حراسة", "starts_at": "2026-11-20T08:00:00+03:00", "ends_at": "2026-11-21T08:00:00+03:00" }
        ]
      },
      "partner_duty": { "date": "2026-11-17", "starts_at": "2026-11-17T08:00:00+03:00", "ends_at": "2026-11-20T08:00:00+03:00", "shifts": [] },
      "approval_id": 12,
      "decided_at": null,
      "cancelled_at": null,
      "cancel_reason": null,
      "created_at": "2026-11-13T10:00:00+03:00",
      "my_role": "requester"
    }
  }
}
```

The example shortens the shift lists; each duty lists all its shifts. Each
duty is shown **as it is worked now** — by its owner until approved, by the
other guard after. `status`: `1` pending, `2` approved, `3` rejected,
`4` withdrawn, `5` cancelled by HR.

**The check** — run at filing and again before approval (then without the
manager rule: the approver was fixed at filing). Each refusal is a 422:

| Message | |
|---|---|
| «لا يمكنك تبديل مناوبة مع نفسك.» | the partner is the requester |
| «الزميل المحدد ليس على رأس عمله.» | the partner has left by his duty |
| «تنتهي خدمة مقدِّم الطلب قبل المناوبة التي يأخذها.» | ⚙️ 2026-12-31, to the manager approving, never at filing: the requester's last day is before the end of the duty he takes (§8.10) |
| «تبديل المناوبات متاح لموظفي الحراسة فقط.» | either is not on a cycle schedule on a date of the exchange |
| «يجب أن يكون للزميل المدير المباشر نفسه.» | different direct managers (filing only) |
| «التاريخ المحدد ليس بداية مناوبة.» | a date is not the start of that person's duty |
| «لا يمكن تبديل المناوبة بنفسها.» | the two duties are the same hours |
| «لا يمكن تبديل مناوبة بدأت.» | a duty's check-in window has opened |
| «إحدى المناوبتين ضمن طلب تبديل آخر.» | a duty is in another pending or approved exchange |
| «يوجد تعديل على أحد أيام التبديل.» | a one-off change on a date the exchange would write |
| «توجد إجازة تتداخل مع إحدى المناوبتين.» | pending or approved leave on either duty |
| «يتجاوز هذا التعديل ست ورديات متتالية للموظف.» | either would work more than six back-to-back shifts |

**On approval** the exchange writes `shift_changes` rows of origin `2` for both
guards. An exchange between opposite teams gives each **six days in a row, as
two 72-hour duties** — each with its own check-in and check-out (§12).

**Who is told:**

| Moment | Requester | Partner |
|---|---|---|
| Filed | `shift_swap.submitted` | `shift_swap.requested` |
| Approved / rejected | `shift_swap.approved` / `shift_swap.rejected` | the same |
| Withdrawn | — | `shift_swap.withdrawn` |
| Cancelled by HR | `shift_swap.cancelled` | the same |

The manager gets the engine's own notices (`approval.step_pending`): «طلب
تبديل مناوبة جديد».

### 19.8 Duty exchanges — HR

```
GET  /api/scheduling/swaps?status=2&employee_id=32&from=2026-11-01&to=2026-11-30   scheduling.view
GET  /api/scheduling/swaps/{swap}                                                  scheduling.view
POST /api/scheduling/swaps/{swap}/cancel                                           scheduling.manage
```

- **The list** — every exchange, newest first, paginated; filters `status`,
  `employee_id` (requester or partner), and `from`/`to` (at most 92 days) on
  either duty's date. `my_role` is `null` here.
- **cancel** — `reason` required. An **approved** exchange only («لا يمكن إلغاء
  إلا تبديل معتمد.»), before the earlier of its duties opens («لا يمكن إلغاء
  تبديل بدأت إحدى مناوبتيه.»). Its rows go, both guards are back on their
  schedules, and both are told. After that, HR uses one-off changes (§19.6).

### 19.9 Official holidays — العطل الرسمية ⚙️ new 2026-12-14

```
GET    /api/scheduling/holidays?from=2027-01-01&to=2027-12-31   bearer (anyone signed in)
POST   /api/scheduling/holidays                                 holidays.manage
PATCH  /api/scheduling/holidays/{holiday}                       holidays.manage
DELETE /api/scheduling/holidays/{holiday}                       holidays.manage
```

The company's official holidays, kept by HR (tasks design §10, performance
round P4). `holidays.manage` is company-wide and seeded into no role: give it
to HR's role after the deploy.

**What a holiday does.** On a holiday date, a person whose schedule in force
**observes holidays** (§19.2) has **no expected shift**: attendance shows the
day as off (`status` 7) with the holiday's name (§19.5, the grid's `holiday`),
not absent; nobody is reminded and no open check-in is closed for it; leave
does not charge it. A guard on a cycle schedule keeps working. **HR's one-off
change (§19.6) wins over a holiday**: a person called in on a holiday is
expected. Nothing stored is re-derived when a holiday is added, moved or
deleted: reports relabel the days when read; a check-in already recorded keeps
its `shift_date` and `outside_schedule` — until a later one-off change or
exchange near it rematches the check-ins around it (§19.6), which then judges
it against the holiday (outside the schedule, still present); a leave request
already filed keeps its `requested_days`.

- **The list** — holidays touching `from`…`to` (both or neither; default: this
  calendar year in the company's timezone), by `starts_on`, paginated
  (`per_page` default 100, at most 100). `from`/`to` are echoed.
- **POST / PATCH** — `name` (≤ 100), `starts_on`, `ends_on` (`Y-m-d`); all
  three required on POST, any on PATCH (the checks read the stored end for a
  field not sent). A past date is allowed. **201** «تمت إضافة العطلة.» ·
  **200** «تم تعديل العطلة.»
- **DELETE** — soft. **200** «تم حذف العطلة.»

**422**: `ends_on` «لا يمكن أن تنتهي العطلة قبل أن تبدأ.» · `ends_on` «لا تتجاوز
العطلة الواحدة 31 يوماً.» · `starts_on` «تتداخل هذه العطلة مع عطلة «{name}».»
(another live holiday shares a date).

```json
{ "id": 4, "name": "عيد الفطر", "starts_on": "2027-03-30", "ends_on": "2027-04-02", "days": 4, "created_at": "2027-01-10T10:00:00+03:00" }
```

---

## 20. Documents — foundations (المستندات)

⚙️ **New 2026-11-22** (documents, piece 1:
`docs/superpowers/specs/2026-11-22-documents-design.md`; the decision round
`DECISION_ROUND_DOCUMENTS.md`, closed 2026-11-22). What every later documents
piece stands on: employees' signatures, units' stamps and the letterhead. No
document, template or approval exists yet (pieces 2–4).

**Who.** Two rights are **the system administrator's alone** (the built-in
`super_admin` role): uploading a unit's stamp (D23.1) and deleting an
employee's signature (D15, never HR). They are **not permissions**: no role,
whatever it holds, passes them, so a role editor can never give them to HR.
Anyone else gets a **403**. The letterhead needs `documents.templates.manage`.
`documents.view` (every document, the statistics) is used from piece 2.

**Files.** All on the private disk, streamed, never a URL, with
`Cache-Control: private, no-store`. Signatures and stamps are **encrypted** at
rest. Nobody can download another person's signature; there is no route for
it. A replaced stamp or a deleted signature is kept: a document signed earlier
points at the exact version it printed.

**Deploy.**

- `composer install` (adds `mpdf/mpdf`) and `php artisan migrate`.
- `php artisan db:seed --class=PermissionSeeder` for `documents.view` and
  `documents.templates.manage`; add them to the roles that need them.
- **Install `qpdf` on the server.** Piece 2's upload check rewrites with it a
  PDF the printing cannot open (one saved by Word or a scanner); without it,
  such a PDF is refused at upload. Where only Ghostscript is installed, set
  `DOCUMENTS_PDF_REPAIR=ghostscript`; `none` refuses every such file. Also
  `DOCUMENTS_PDF_REPAIR_BINARY` (the tool's path, default `qpdf` or `gs`) and
  `DOCUMENTS_PDF_REPAIR_TIMEOUT` (seconds, default `60`).
- Run `php artisan departments:managers-of-several` before and after: it lists
  anyone who manages more than one unit (the one-unit rule, §7), and exits `1`
  when it lists anyone.

### 20.1 My signature

```
POST /api/me/signature        multipart: signature (file), drawn_on, confirmed_by, password
GET  /api/me/signature
```

⚙️ *2026-12-01 (owner's ruling):* storing a signature **confirms the caller**,
as signing does: `confirmed_by` (`1` biometric, `2` password) is required, and
`password` too when it is `2`. A wrong password is **422**
«كلمة المرور غير صحيحة.» and **nothing is stored**. A signature is permanent, so
nobody at an unattended signed-in session may store one for its owner. **The
app's call must send `confirmed_by`** (a call without it is now a 422
«تأكيد الهوية مطلوب.»).

The pad's drawing, **drawn once**: the first time the employee signs (D14), or
a manager approves (D24). Its owner **cannot delete, replace or redraw it**
(D15); there is no `DELETE` here (405).

- `signature` — a **PNG** up to **512 KB**, read by content (a renamed file is
  refused). `drawn_on` — `1` the app, `2` the dashboard.
- `201` `تم حفظ توقيعك.` with `{ "drawn_at": "…+03:00" }`.
- `409` `لديك توقيع محفوظ، ولا يمكن تغييره. لحذفه راجع مدير النظام.`
- `422` `التوقيع يجب أن يكون صورة PNG لا يتجاوز حجمها 512 كيلوبايت.` ·
  `التوقيع مطلوب.` · `مكان رسم التوقيع غير صالح.` · `تأكيد الهوية مطلوب.` ·
  `كلمة المرور مطلوبة للتأكيد.` · `كلمة المرور غير صحيحة.`
- `403` `لا يوجد موظف مرتبط بهذا الحساب.` — an account with no employee.
- `GET` streams the owner's own PNG, or `404` `لا يوجد توقيع محفوظ.`

### 20.2 An employee's signature — the system administrator

```
GET    /api/hr/employees/{employee}/signature
DELETE /api/hr/employees/{employee}/signature     { "reason": "…" }
```

`GET` gives the versions and their dates, **never the image**:

```json
{
  "current": { "drawn_at": "2026-11-23T09:12:00+03:00", "drawn_on": 1 },
  "deleted": [
    { "drawn_at": "…", "drawn_on": 1, "deleted_at": "…", "delete_reason": "توقيع غير واضح" }
  ]
}
```

`DELETE` deletes the live version, which is **kept** with the reason and who
deleted it; its owner draws a new one at their next signing.

- `200` `تم حذف التوقيع.` · `404` `لا يوجد توقيع محفوظ.`
- `422` `سبب الحذف مطلوب، من 3 إلى 500 حرف.`

### 20.3 Units' stamps — the system administrator

```
GET  /api/documents/stamps                    ?missing=1
POST /api/documents/stamps/{department}       multipart: stamp (file)
GET  /api/documents/stamps/{department}/image
```

**Every unit has its own official stamp**, at every tier; it belongs to the
unit, not to its manager. الإدارة العامة's stamp is the company's seal (D23.2).

- `GET` lists every non-deleted unit, the root first:
  `[{ "id", "name", "level", "parent_id", "has_stamp", "stamp_uploaded_at" }]`.
  `?missing=1` keeps those **without** one: every stamp should be in before
  the release (D21.2).
- `POST` — `stamp` a **PNG or JPG** up to **2 MB**, read by content. A new
  upload replaces the current version; the old one is kept.
  `201` `تم حفظ ختم الوحدة.` with `{ "uploaded_at" }` ·
  `422` `الختم يجب أن يكون صورة PNG أو JPG لا يتجاوز حجمها 2 ميغابايت.` ·
  `404` for a deleted unit.
- `GET …/image` streams the current version (for checking the upload), or
  `404` `لم يُرفع ختم لهذه الوحدة بعد.`

### 20.4 The letterhead — `documents.templates.manage`

```
GET    /api/documents/letterhead
POST   /api/documents/letterhead/{part}         multipart: image (file)
GET    /api/documents/letterhead/{part}/image
DELETE /api/documents/letterhead/{part}
```

`{part}` is `header` or `footer` (anything else `404`). The company's header
and footer images, framing every template page that shows them (piece 3). Not
encrypted: a letterhead signs nothing.

- `GET` → `{ "header": { "uploaded_at" } | null, "footer": … }`.
- `POST` — `image` a **PNG or JPG** up to **2 MB**, replacing the part's old
  file. `201` `تم حفظ الترويسة.` ·
  `422` `الصورة يجب أن تكون PNG أو JPG لا يتجاوز حجمها 2 ميغابايت.`
- `DELETE` → `200` `تم حذف الترويسة.`
- `GET …/image`, and `DELETE` of a part never uploaded: `404`
  `لم تُرفع هذه الصورة بعد.`

### 20.5 Documents between managers — overview

⚙️ **New 2026-11-23** (documents piece 2, workflow 4 of the design's §1.4: a
manager sends a PDF to managers, who sign **in order**, and المدير العام decides
last). The upload is a PDF or a photo (§20.6); each signature prints a card on
the last page (the unit's stamp, the manager's signature, name, date, note).
⚙️ **2026-11-26** (piece 3): the document may instead be **made from a
template** (§20.15), with an صادر number and a reference (§20.16). Sending to
employees and their signatures are piece 4 (§20.17).

**The route.** The creator names **1–10 approvers**, in the order they sign.
المدير العام (the manager of the root unit, read at sending) is added **after
them, always, as the deciding step**: he is never named by the creator. There
is no parallel route. A rejection by one manager does **not** end the document
(advisory): only المدير العام's decision does — approved or rejected.

**Who.**

| Action | Who |
|---|---|
| Create | a unit's manager (the service refuses anyone else, 403) |
| Incoming / outgoing box | any caller, for their own documents |
| All box | `documents.view` |
| Show, file, comments, attachments | the creator, anyone holding a step on it (decided or skipped included), or `documents.view`; anyone else 403 |
| Decide | the caller's own pending step, at its turn |
| Delete | the creator or the system administrator, before any signature |
| Close «لم يُستكمل», the attention list | the system administrator alone (§20.14) |

**Inactive units** (⚙️ 2026-11-23, the owner): a unit's manager means the
manager of a non-deleted, **active** unit. A manager whose only unit is
inactive cannot create a document, cannot be named an approver, and cannot sign
(the §20.9 refusal «لا تدير وحدة تنظيمية حالياً…» applies); a step waiting on
one is the administrator's to reassign or close (§20.14). المدير العام is the
exception: the root unit's manager counts whatever the root's `is_active`. The
**one-unit-per-manager rule** (§7, `departments:managers-of-several`) still
counts every non-deleted unit, active or not.

`documents.view` is the only permission the module reads here. An account with
no employee has no boxes of its own (they are empty) and cannot create.

**Statuses** (`status.value`): `1` قيد الاعتماد · `2` معتمد · `3` مرفوض ·
`7` لم يُستكمل (⚙️ 2026-11-23: closed by the system administrator, §20.14). The
others (`4` بانتظار التوقيع, `5` موقّع, `6` مرفوض من الموظف) belong to documents
sent to employees (§20.17).

**The general approvals screens leave documents out** — see §20.13 and §15.
The approver's own inbox (§15.2) still lists the steps they hold, decided on
the document screen (§20.9), never through the general approve endpoint.

**Deploy.** `php artisan migrate` (three tables: `documents`,
`document_marks`, `document_comments`); nothing else is new. The stamps (§20.3)
must be uploaded before the managers sign; the server needs `qpdf` (§20).
Piece 3's deploy notes are at the end of §20.16.

### 20.6 Create a document

```
POST /api/documents        multipart/form-data
```

| Field | Rules |
|---|---|
| `title` | required, ≤ 255 |
| `description` | optional, ≤ 2000 |
| `import_number` | optional integer 1–999999999 (وارد), unique in the creator's register (the إدارة; sections and offices share it) |
| `file` | required **unless `template_id` is sent** — the document: PDF, JPG or PNG, up to **20 MB** (20480 KB), read by content. A PDF the printing cannot open is converted on the server, or refused |
| `template_id` | ⚙️ 2026-11-26 — instead of `file`: an active template to make the document from (§20.15). Never together with `file` |
| `field_values` | with `template_id`: an object keyed by the template's field keys (below) |
| `export_number` | with `template_id` only: integer 1–999999999. Send it **only if the creator typed one** (§20.16); omitted, the register gives the next |
| `approvers[]` | required, 1–10 employee ids, in signing order — the **other** approvers. With `sign_first`: 0–10 |
| `attachments[]` | optional, up to 10, each PDF, JPG, PNG, Word or Excel (`pdf,jpg,jpeg,png,doc,docx,xls,xlsx`) up to 20 MB |
| `sign_first` | ⚙️ 2026-12-03 — optional boolean (`1`/`0`): the creator signs as the **first** approver, now, while sending (below) |
| `confirmed_by` | with `sign_first`: required, `1` (fingerprint/face, as the app reports) or `2` (the account's password), as a decision's (§20.9) |
| `password` | with `confirmed_by` 2: required, the caller's account password |

**Signing first while sending** (⚙️ 2026-12-03, the owner). With `sign_first`
the creator is the document's first approver and signs as they send: their
approval card — their signature and their unit's stamp — is the first on the
PDF, and the route goes on to the named approvers, then المدير العام. The
checks are a decision's, in its order (§20.9), before anything is stored:
the creator's unit stamp, then the password, then their signature (428: the
client opens the pad, stores the drawing with `POST /api/me/signature`, and
sends the **whole form** again with the same confirmation, once).

- The other approvers may be none: the route is then the creator, then
  المدير العام. **المدير العام** may sign first too, but must still name at
  least one manager (his own steps are skipped as his, §20.5).
- Naming oneself in `approvers[]` is still refused: `sign_first` is the only
  way to be on one's own route, and only first.
- The document reads the creator's step `approved` (`status.value` 2,
  `acted_at` the card's time, `skip_reason` null) and `has_printed_copy` true.
  The approvals engine itself records that step **skipped as the
  requester's** (`skip_reason` 2), so the approvals screens (§15) show it so.
- The creator may still delete the document (§20.12) until another approver
  approves or rejects: their own card is not a signature by someone else.
- The `abilities` endpoint says whether to offer it: `signs_when_sending`
  (§20.18).

**From a template** (⚙️ 2026-11-26, piece 3). Send `template_id` (and
`field_values`) as multipart fields, or the same as JSON when there is no
attachment. The template is read **at the moment of sending**, not when the
creator opened the form: the values are checked against its fields as they are
now, the page printed is its current page, and the document records that
version (`template.version`, §20.8). In one transaction the service re-reads
the template, claims the صادر number and then the reference (§20.16), prints
the page as the document's original (§20.15, «Printing»), then goes on exactly
as an upload does — the route, the approval, the notification. A failure at
any point rolls the counter and the sequence back with it.

- `field_values` is **one object**: `{ "subject": "…", "items": [ { "name": "…" } ] }`.
  A JSON `string`, number or list is refused (below). Absent, `null` and `{}`
  are «no values»; the fields then answer for themselves (a required one is
  «مطلوب»). An unknown key is dropped. Each value is checked by its field's
  type (§20.15, «Field values»); an optional empty value is stored `null`; the
  response serves the values normalised (trimmed, a table's rows keyed by
  column, a missing cell `''`), and `{}` when the template has no fields.
- Values and the page print **literally**: `<b>`, `&`, `{{ … }}` typed in a
  value appear on the paper as typed, never as markup.
- A **`for_employees` template cannot be used between managers**: it is for
  HR's sending to employees (piece 4), and its recipient placeholders would
  print empty.
- Only a template document has an صادر number and a reference; an upload keeps
  both `null`, and `export_number` with a file is refused.

The creator is the caller's own employee, never an id in the body. Every
named approver must be a unit's manager, employed, not the creator, not
المدير العام, and named once. Everything is checked before a byte is stored; a failure
leaves no file behind.

**201** → `{ data: <document §20.8>, message: "تم إرسال المستند للاعتماد." }`.
The first approver is notified (§20.13); signing first, the first **other**
approver.

**428** (signing first only) «لم ترسم توقيعك بعد. ارسمه ثم أعد المحاولة.» —
nothing is stored.

**403** «لا يُنشئ المستندات إلا مدير وحدة تنظيمية.»

**422:**

- the route: «لا يمكن اختيار «{name}» معتمداً لأنه لا يدير وحدة تنظيمية.» ·
  «لا يمكن اختيار «{name}» معتمداً لأنه ليس على رأس عمله.» ·
  «لا يمكنك اختيار نفسك معتمداً.» ·
  «المدير العام يُضاف تلقائياً في آخر المسار، فلا تختره بين المعتمدين.» ·
  «لا يمكن تكرار المعتمد نفسه.» · «المعتمد المحدد غير موجود.» ·
  «لا يوجد مدير عام في الهيكل التنظيمي، فلا يمكن إرسال المستند.» ·
  «رقم الوارد {n} مستخدم في سجل هذه الإدارة.» (a document deleted before its
  first signature, or closed «لم يُستكمل» (§20.14), frees its number)
- the fields: «عنوان المستند مطلوب.» · «الملف مطلوب.» ·
  «يُرجى رفع الملف بصيغة PDF أو صورة لا يتجاوز حجمه 20 ميغابايت.» ·
  «اختر معتمداً واحداً على الأقل.» · «لا يزيد عدد المعتمدين على 10.» ·
  «لا تزيد المرفقات على 10.» ·
  «المرفق يجب أن يكون PDF أو صورة أو ملف Word أو Excel لا يتجاوز 20 ميغابايت.» ·
  «رقم الوارد يجب أن يكون رقماً صحيحاً.» · «رقم الوارد يجب أن يكون بين 1 و
  999999999.» · «عنوان المستند لا يزيد على 255 حرفاً.» · «وصف المستند لا يزيد
  على 2000 حرف.»
- **signing first** (⚙️ 2026-12-03): `errors.confirmed_by` «تأكيد الهوية
  مطلوب.» · `errors.password` «كلمة المرور مطلوبة للتأكيد.» · `errors.password`
  «كلمة المرور غير صحيحة.» (a field here, unlike a decision's `message`, so a
  client tells the confirmation's refusals from the form's) · «لم يُرفع الختم الرسمي لوحدتك «{unit}» بعد، ولا يمكن
  التوقيع قبل رفعه. تم إبلاغ مدير النظام.» (`message`; the system
  administrators are told once per unit) · المدير العام with nobody named:
  `errors.approvers` «اختر معتمداً واحداً على الأقل.» · `errors.sign_first`
  «قيمة التوقيع عند الإرسال غير صالحة.». Each writes nothing.
- the file's content: «يُرجى رفع الملف بصيغة PDF أو صورة.» · «تعذّر تجهيز هذا
  الملف للتوقيع. يُرجى حفظه من جديد بصيغة PDF (مثل Microsoft Print to PDF) ثم
  رفعه.»
- **from a template** (⚙️ 2026-11-26). Each refusal writes nothing: no row, no
  file, no number (the counter and the sequence are not touched):
  - the template: «القالب المختار غير موجود أو غير مفعّل.» (unknown, deleted,
    deactivated — also when it is deactivated between the form and the
    sending) · «هذا القالب للمستندات المرسلة إلى الموظفين.» (`for_employees`).
    These two answer `422` with `message`, not `errors`.
  - the choice: `errors.template_id` «أرفق ملفاً أو اختر قالباً، لا كليهما.»
    (a file and a template) · `errors.file` «الملف مطلوب.» (neither) ·
    `errors.export_number` «رقم الصادر للمستندات المنشأة من قالب فقط.» (with a
    file) · «رقم الصادر يجب أن يكون بين 1 و 999999999.» ·
    `errors.field_values` «بيانات المستند غير صالحة.» (not an object — also on
    an upload, which ignores the values)
  - the values, under `errors.field_values.{key}` (one message per field): «حقل
    «{label}» مطلوب.» · «حقل «{label}» يجب أن يكون رقماً.» · «حقل «{label}»
    يجب أن يكون تاريخاً بصيغة سنة-شهر-يوم.» · «القيمة المختارة في «{label}»
    غير صالحة.» · «حقل «{label}» يجب أن يكون جدولاً.» · «حقل «{label}» لا يزيد
    على {max} حرف.» · «جدول «{label}» لا يزيد على 100 صف.»
  - the number, `422` with `message`: «هذا أول مستند صادر في الإدارة، يرجى إدخال
    رقم الصادر لتحديد نقطة البداية.» (a cold register, none typed) · «رقم
    الصادر {n} مستخدم في سجل هذه الإدارة.» (§20.16; also when another document
    takes it between the check and the insert — the database's unique index
    answers the same words)

### 20.7 The boxes

```
GET /api/documents?box=incoming|outgoing|mine|all&status=&search=&page=&per_page=
```

| Query | Rules |
|---|---|
| `box` | required: `incoming` (documents the caller holds a step on, **the caller's turn first**), `outgoing` (the caller created), ⚙️ 2026-11-26 `mine` (what was sent **to the caller as an employee**, §20.17), `all` (`documents.view`) |
| `status` | optional, `1`–`7` (§20.5; `4`–`6` are a document to an employee's, §20.17); `7` lists the documents closed «لم يُستكمل» |
| `search` | optional, ≤ 200 — in the title or the reference (§20.16); all digits also match the وارد number (`import_number`) or the صادر number (`export_number`) exactly |

⚙️ **2026-11-30** (piece 6) — the «جميع المستندات» filters of the design's
§7.7, accepted on **every** box and meant for `all`. An unknown id narrows the
list to nobody; it is not a 422.

| Query | Rules | 422 |
|---|---|---|
| `kind` | `1` between managers · `2` to an employee | «نوع المستند غير صالح.» |
| `unit_id` | integer ≥ 1 — the **creator's unit** is that unit or any unit under it, at any depth | «الوحدة المختارة غير صالحة.» |
| `creator_id` | integer ≥ 1, an employee | «المنشئ المختار غير صالح.» |
| `template_id` | integer ≥ 1, the template it was made from | «القالب المختار غير صالح.» |
| `created_from`, `created_to` | `YYYY-MM-DD`, **Damascus days, both included**; either alone is fine | «تاريخ البداية غير صالح.» · «تاريخ النهاية غير صالح.» · «تاريخ النهاية يجب أن يكون بعد تاريخ البداية أو مساوياً له.» |

Paginated like every list (newest first within each group), each row a
`<document §20.8>`. A deleted document is never listed.

**403** «لا تملك صلاحية عرض جميع المستندات.» (`box=all` without
`documents.view`). **422** «صندوق المستندات مطلوب.» · «صندوق المستندات غير
صالح.» · «حالة المستند غير صالحة.» · «نص البحث لا يزيد على 200 حرف.»

### 20.8 Show a document, and its file

```
GET /api/documents/{document}
GET /api/documents/{document}/file
```

Who: the creator, a step holder, ⚙️ 2026-11-26 the **recipient** of a document
sent to them (§20.17), or `documents.view`; anyone else gets the plain
**403**. A deleted document answers **410** «حُذف هذا المستند.» to those who
could see it.

```json
{
  "id": 14, "kind": 1, "origin": 1,
  "title": "طلب اعتماد", "description": null,
  "status": { "value": 1, "label": "قيد الاعتماد" },
  "import_number": 15,
  "export_number": null, "reference": null,
  "template": null, "field_values": null,
  "creator": { "id": 7, "full_name": "…" },
  "creator_unit": { "id": 3, "name": "…" },
  "created_at": "…+03:00", "decided_at": null,
  "closed_reason": null,
  "has_printed_copy": false,
  "steps": [
    { "id": 51, "order": 1, "approver": { "id": 4, "full_name": "…" },
      "status": { "value": 1, "label": "…" }, "decisive": false,
      "note": null, "acted_at": null, "skip_reason": null }
  ],
  "attachments": [ { "id": 9, "original_name": "…", "mime_type": "…", "size": 12345 } ],
  "my_step_id": 51,
  "can": { "decide": true, "delete": false }
}
```

⚙️ **2026-11-26** — a template document (`origin` `2`) carries, where an upload
has `null`:

```json
"export_number": 186, "reference": "RE-2026-0001",
"template": { "id": 4, "name": "طلب صرف", "version": 3 },
"field_values": { "subject": "…", "amount": null, "items": [ { "name": "…", "qty": "" } ] }
```

`template` names the template **even if it was deleted since**, and `version` is
the version **the document was printed from**, not the template's current one.
`field_values` is always an object (`{}` when empty), never `[]`. `origin`:
`1` uploaded, `2` template (`3` is legacy's, piece 8).

⚙️ **2026-11-26** (piece 4) — every document also carries the fields of a
**document to an employee** (§20.17), all `null` between managers except `kind`
and `can.answer`:

```json
"kind": 2,
"recipient": { "id": 31, "full_name": "…" },
"filing_type": { "value": 9, "label": "قرار تعيين" },
"sent_at": "…+03:00", "signed_at": null, "refused_at": null, "refusal_reason": null,
"steps": [], "my_step_id": null,
"can": { "decide": false, "delete": true, "comment": true, "answer": false }
```

`kind` is `1` between managers, `2` to an employee. `status` is `4`
بانتظار التوقيع, `5` موقّع or `6` مرفوض من الموظف. **`can.answer`** is true for
the recipient alone, while the signature is awaited — **never** for the
system administrator. **`can.comment`** is false for the recipient. **`can.delete`**
is true for the sender or the administrator while the document awaits the
signature.

`steps` are the route in order; the last is المدير العام, `decisive: true`.
⚙️ **2026-12-07** — a skipped step (`status.value` `4`) carries **its reason's
words as `status.label`** in place of «لم تُطلب»: `skip_reason` `2` «المعتمد هو
مقدِّم الطلب» (المدير العام's own decisive step), `6` «أُغلقت بقرار مدير النظام»,
and so on (§15.1's list). `status.value` and `skip_reason` are unchanged; the
creator's step signed first is still `2` «موافقة» (§20.6).
`my_step_id` and `can.decide` are the caller's own **pending step at the
approval's current order** — the buttons a client draws. `can.delete` is true
for the creator (or the system administrator) while the document is pending
and nobody has decided; a closed document (status `7`) is never deletable.
`closed_reason` is the administrator's reason once the document is closed
(§20.14), else `null`.

⚙️ **2026-11-30** (piece 6) — **`approval_id`**: the id of the document's
approval, which §15.5's reassign takes
(`PATCH /api/approvals/{approval_id}/steps/{step}/assignee`, the system
administrator's alone for a document, §20.13). `null` for a document to an
employee, which has no approval (§20.17).

`GET …/file` streams the **printed copy** (the original plus the cards) once a
decision has made one, else the original; `Content-Type: application/pdf`,
`Cache-Control: private, no-store`. `404` when the file is gone.

### 20.9 Decide

```
POST /api/documents/{document}/decision
```

```json
{ "decision": "approve", "note": "…", "confirmed_by": 2, "password": "…" }
```

| Field | Rules |
|---|---|
| `decision` | required: `approve` or `reject` |
| `note` | optional on both, ≤ 500 |
| `confirmed_by` | required: `1` biometric (as the app reports it, nothing sent) or `2` password |
| `password` | required when `confirmed_by` is `2`; checked against the caller's account |

Only the caller's **own pending step at its turn** is decided. **The checks run
in this order**, so each refusal makes sense:

1. it is the caller's turn;
2. the caller manages a unit now;
3. that unit has a current stamp (§20.3);
4. the confirmation — ⚙️ *2026-12-01:* the password is now read **before** the
   signature, so a 428 (and the pad) is reached only with the right password;
5. the caller has a current signature (§20.1).

Then, in one transaction: the engine records the decision, a card is added
(stamp, signature, name, unit, note cut to 120 characters, date) and the
printed copy is rebuilt. Anything failing rolls the decision back. A printed
copy the disk cannot write is such a failure (500): the step stays pending and
the previous copy is kept.

**200** → `{ data: <document §20.8>, message: "تمت الموافقة." }` /
`"تم الرفض."`. A manager's rejection that leaves the document in its route
tells the creator now (§20.13).

**428 — «لم ترسم توقيعك بعد. ارسمه ثم أعد المحاولة.»** The caller has **no
signature drawn yet**. The client opens the pad, `POST /api/me/signature`
(§20.1), then **sends the same decision again**. Nothing was recorded.

**422:**

- «ليس دورك في اعتماد هذا الطلب.» — not the caller's turn (the engine's words);
  also a second tap once the decision is recorded, the final one included
  (nothing more is recorded)
- «لا تدير وحدة تنظيمية حالياً، فلا يمكنك التوقيع على المستندات. يُرجى مراجعة
  مدير النظام لإعادة إسناد الخطوة.»
- the **missing stamp** — «لم يُرفع الختم الرسمي لوحدتك «{unit}» بعد، ولا يمكن
  التوقيع قبل رفعه. تم إبلاغ مدير النظام.» The step stays pending, and the
  system administrators are notified **once per unit** until a stamp is
  uploaded (§20.13)
- «كلمة المرور غير صحيحة.»
- the fields: «القرار يجب أن يكون موافقة أو رفضاً.» · «تأكيد الهوية مطلوب.» ·
  «كلمة المرور مطلوبة للتأكيد.» · «الملاحظة لا تزيد على 500 حرف.»

**403** to anyone off the document (before the body is read); **410** when
deleted. Approving the last step approves the document; the creator is told.

### 20.10 Comments

```
GET  /api/documents/{document}/comments
POST /api/documents/{document}/comments     { "body": "…" }
```

Every party (§20.8's who) reads and writes the thread — ⚙️ 2026-11-26 **except
the recipient of a document sent to them**, who gets **403** on both (§20.17).
`GET` is oldest first, not paged: `[{ "id", "body", "author": { "id", "full_name" } | null, "created_at" }]`.
`POST` — `body` required, trimmed, ≤ 2000. **201** `{ data: <comment>,
message: "تمت إضافة التعليق." }`. **422** «نص التعليق مطلوب.» · «التعليق لا يزيد
على 2000 حرف.» **410** when deleted.

### 20.11 A supporting file

```
GET /api/documents/{document}/attachments/{attachment}
```

Streams one attachment (§20.8's who; `Cache-Control: private, no-store`). An
attachment of **another** document is **404**; **410** when the document is
deleted.

### 20.12 Delete

```
DELETE /api/documents/{document}
```

The creator or the system administrator, **before any approval or rejection**
(a document sent to an employee: before the employee answers, §20.17).
It closes the document's approval through the engine's withdrawal; the document
is hidden from every list, and its link answers **410** to its parties.

- **200** `{ message: "تم حذف المستند." }`
- **403** anyone else · **410** «حُذف هذا المستند.» when already deleted
- **422** «لا يمكن حذف مستند بعد أول توقيع عليه.»

A document closed «لم يُستكمل» (§20.14) is not offered for deletion
(`can.delete` is `false`); it stays on record.

### 20.13 Notifications, and the approvals screens

**The document is not on the general approvals screens** (documents design
§7.4). `GET /api/approvals` leaves document approvals out, and
`GET /api/approvals/{approval}` refuses one (403) for anyone who is neither the
creator nor a step holder and lacks `documents.view`: `approvals.view` alone
does not open it. The general `approve` / `reject` endpoints refuse a document
step with **422** «يُتَّخذ القرار في المستندات من شاشة المستند.» (§15.4);
reassigning one is the system administrator's alone (§15.5). Leave and shift
swaps are unchanged. The approver's **own inbox** `GET /api/me/approvals`
(§15.2) still lists document steps, with `subject.type` `document` and
`details: { "stamp_missing": bool, "document_status": int,
"document_status_label": string }` (`stamp_missing` is true on a pending row
while the viewer's own unit has no current stamp; the other two are the
document's own status, §20.8). For a `document` subject show
`document_status_label` rather than `approval_status_label`, since a closed
document's approval reads «مسحوب» (§20.14). The decision is taken on the document screen
(§20.9), and the general approve endpoint refuses it (§15.4).

**Notifications** (title / body), through the push and in-app inbox:

| Type | To | Title / body |
|---|---|---|
| `approval.step_pending` | the first approvers, on sending | «مستند جديد بانتظار موافقتك» / «يرجى مراجعة: {title}» |
| `approval.step_pending` | each next approver | «دورك للمراجعة» / «يرجى مراجعة: {title}» |
| `approval.step_pending` | المدير العام, his turn | «جميع المدراء وافقوا — قرارك مطلوب» / «يرجى مراجعة: {title}» |
| `approval.step_assigned` | a reassigned approver, current step | «تم إسنادك لاعتماد مستند» / «المستند «{title}» بانتظار مراجعتك الآن.» |
| `approval.step_assigned` | a reassigned approver, later step | «تم إسنادك لاعتماد مستند» / «أصبحت ضمن مسار اعتماد المستند «{title}».» |
| `document.approved` «تمت الموافقة على المستند» | the creator | «تمت الموافقة على مستندك» / «{title}» |
| `document.rejected` «تم رفض المستند» | the creator | «تم رفض مستندك» / «{title}» |
| `document.rejected_by_manager` «رفض مدير المستند» | the creator, when a manager rejects and the document stays in its route | «تم رفض المستند من مدير» / «رفض {name} المستند «{title}»، وما زال المستند في مساره.» |
| `document.stamp_missing` «ختم وحدة غير مرفوع» | the system administrators, once per unit | «ختم وحدة غير مرفوع» / «حاول {name} التوقيع باسم «{unit}» ولا ختم لها بعد.» |
| `document.not_completed` «لم يُستكمل المستند» | the creator, when the administrator closes it (§20.14) | «لم يُستكمل مستندك» / «أغلق مدير النظام المستند «{title}»: {reason}. يمكنك إرساله من جديد.» |
| `document.awaiting_signature` «مستند بانتظار توقيع موظف» | ⚙️ 2026-11-26 the recipient, on sending (§20.17) | «مستند جديد بانتظار توقيعك» / «أرسل إليك {sender} المستند «{title}».» |
| `document.signed` «وقّع موظف على مستند» | the sender, when the employee signs (§20.17) | «وقّع {name} على المستند» / «وقّع {name} على المستند «{title}».» |
| `document.refused` «رفض موظف مستنداً» | the sender, when the employee refuses (§20.17) | «رفض {name} المستند» / «رفض {name} المستند «{title}»: {reason}» |

**Reassigning a document step** (§15.5, with `approvals.reassign`): the system
administrator only — anyone else **403** «إعادة إسناد خطوات المستندات لمدير
النظام فقط.»; **422** «لا يمكن الإسناد إلا إلى مدير وحدة تنظيمية.» · «خطوة
القرار الأخير لا تُسند إلا إلى المدير العام الحالي.» · «المدير العام لا يُسند
إليه إلا خطوة القرار الأخير.» (an approver's step to the current المدير العام:
holding it, he could never be given the deciding one). A reassigner who cannot
read the document gets the plain 403.

### 20.14 A stuck document — the attention list, reassigning, closing

⚙️ **New 2026-11-23** (the owner's ruling after piece 2's final review; design
§7.8). The engine freezes a route when the document is sent, so a change of
المدير العام (or a deactivated unit) while documents are pending needs **the
system administrator**. Both routes below are his alone: the Gate ability
`documents.close`, defined false and passed only by the super-admin bypass. It
is **not a permission row**, so no role can hold it and a role editor can never
give it to HR; anyone else gets **403**.

```
GET  /api/documents/attention        ?page=&per_page=
POST /api/documents/{document}/close { "reason": "…" }
```

**The attention list.** The pending documents no one can move as they stand,
newest first, paged like every list. Each row is the `<document §20.8>` plus:

```json
"attention": {
  "reason": "former_general_manager",
  "step_id": 52,
  "approver": { "id": 4, "full_name": "…" }
}
```

| `reason` | Means | `step_id` / `approver` |
|---|---|---|
| `former_general_manager` | the decisive step is held by someone who is no longer المدير العام (while the post is vacant, by anyone; a deleted المدير العام reads as a vacant post) | that decisive step and its holder |
| `approver_manages_no_unit` | the step now asked is held by someone who manages no active unit, or whose employee record was deleted, so he cannot sign | that step and its holder |

A document matching both is listed once, as `former_general_manager`. A healthy
pending document, and any decided or closed one, is absent. `approver` is
`null` only if the step names no employee. The step id is what §15.5's
reassign takes.

**The procedure** (the administrator's, by the situation):

1. **The new المدير العام is not on the document:** reassign the decisive step
   to him (§15.5, `PATCH /api/approvals/{approval}/steps/{step}/assignee`).
2. **He holds a named step not yet signed:** first reassign that step to his
   former unit's new manager, then give him the decisive step.
3. **He already signed a named step, or created the document:** the engine
   cannot give him the decisive step (§15.5's 422: «هذا الموظف يحمل خطوة أخرى
   في مسار اعتماد هذا الطلب.» if he holds a named step, «لا يمكن إسناد الاعتماد
   إلى مُقدِّم الطلب نفسه.» if he created the document). **Close the document**
   (below).
4. **A waiting step whose approver's unit was deactivated:** reassign it to the
   manager of an active unit, or close the document.

**Close.** The administrator may close **any pending document**, with a reason.
`reason` is required, trimmed, 3 to 500 characters. In one transaction the
document becomes status `7` «لم يُستكمل» (`decided_at` set, `closed_reason` kept,
who closed it recorded), the engine's `cancel()` (§15.8) ends the approval
`4` and closes the pending steps (`skip_reason` `6`), and the creator is told
(`document.not_completed`, §20.13).

- **200** → `{ data: <document §20.8>, message: "أُغلق المستند: لم يُستكمل." }`
  with `data.status` `{ "value": 7, "label": "لم يُستكمل" }`, `data.closed_reason`
  and `data.can.delete` `false`.
- **403** anyone but the system administrator · **404** unknown document ·
  **410** «حُذف هذا المستند.»
- **422** «لا يُغلق إلا مستند قيد الاعتماد.» (approved, rejected or already
  closed) · «سبب الإغلاق مطلوب، من 3 إلى 500 حرف.» (`errors.reason`, also for a
  non-string)

**What stays.** The closed document keeps its signatures, cards and **printed
copy** (nothing new is signed, so it is not rebuilt), and stays in every list
for its parties, filterable as `status=7` (§20.7). Its **وارد number is free
again**: the creator sends a new document with the same وارد (§20.6). Its
**صادر number is not reused**. Deleting a closed document is not offered. The
creator is told and **sends it again**; the old one is never reopened.

### 20.15 Templates and categories

⚙️ **New 2026-11-26** (documents piece 3: templates and numbers;
`docs/superpowers/specs/2026-11-22-documents-design.md` §6, §8, §11.2). A
template is a form: a page with placeholders and a list of fields the creator
fills in. A document made from one (§20.6) is printed from it as a PDF.
Paths sit under `/api/documents/…`, beside the stamps and the letterhead.

```
GET    /api/documents/template-categories?for_employees=
POST   /api/documents/template-categories           { name, sort? }
PUT    /api/documents/template-categories/{category}
DELETE /api/documents/template-categories/{category}

GET    /api/documents/templates?category_id=&search=&for_employees=&status=&page=&per_page=
GET    /api/documents/templates/{template}
POST   /api/documents/templates
PUT    /api/documents/templates/{template}
DELETE /api/documents/templates/{template}
POST   /api/documents/templates/preview
```

**Who.** **Reading** (the two lists and one template) is for **any signed-in
account**: these are forms, not records. **Writing and the preview** need
`documents.templates.manage` (**403** without it). The others see only **active**
templates, without the page and its settings (below); an inactive template's
`show` is a **404** to them. A deleted template or category is a 404 to all.

**A category** `{ "id", "name", "sort", "templates_count" }`, listed by `sort`,
then name. `templates_count` counts the **active** templates in it; with
`for_employees` (`0`/`1`, the template list's own filter) only those of that
kind (**422** «نوع القالب غير صالح.»). `name` is required, ≤ 100, **unique**
among live categories; `sort` optional, 0–65535.

**The pickers.** Both lists return `for_employees` templates to everyone (HR's
send screen needs them), so a picker filters them itself: **the managers'
picker** (a document between managers, §20.6) sends **`for_employees=0`** to
both lists, and **HR's send screen** (piece 4) sends **`for_employees=1`**.
Each category's count then matches the list it opens.

- **201** `تم إنشاء التصنيف.` · **200** `تم تحديث التصنيف.` · **200**
  `تم حذف التصنيف.`
- **422** `errors.name`: «اسم التصنيف مطلوب.» · «اسم التصنيف لا يزيد على 100
  حرف.» · «يوجد تصنيف بهذا الاسم.» · `errors.sort` «ترتيب التصنيف غير صالح.»
- `DELETE` of a category with any template filed under it, active or not:
  **422** «لا يُحذف تصنيف فيه قوالب.» (the message, not `errors`)

#### The template

```json
{
  "id": 4, "name": "طلب صرف", "description": null,
  "category": { "id": 2, "name": "مالية" },
  "is_active": true, "for_employees": false, "version": 3,
  "fields": [ { "key": "subject", "label": "الموضوع", "type": "text", "required": true } ],

  "body": "<p>…</p>", "layout_key": null, "show_letterhead": true,
  "reference_prefix": "RE", "in_use": true
}
```

The first block is what everyone reads (a picker draws the form from `fields`).
**The second block** — `body`, `layout_key`, `show_letterhead`,
`reference_prefix`, `in_use` — only for `documents.templates.manage`. `in_use`
is true when any document, deleted ones included, was made from it. The list is
paginated like every list (`per_page` default 15), ordered by name.

**The list's query.** `category_id`; `search` (≤ 200, in the name, `%` and `_`
match themselves); `for_employees` (`0`/`1`); `status` — `active`, `inactive`
or `all`, **read only for a template manager** (default `all`; everyone else
always gets active). **422** «حالة القالب غير صالحة.» · «نوع القالب غير
صالح.» · «التصنيف المختار غير صالح.» · «نص البحث لا يزيد على 200 حرف.»

#### Saving: `POST` and `PUT`

| Field | Rules |
|---|---|
| `name` | required, ≤ 150, **unique** among live templates (a `PUT` ignores its own) |
| `category_id` | required, an existing live category |
| `description` | optional, ≤ 1000 |
| `is_active` | optional boolean, default `true` |
| `for_employees` | optional boolean, default `false`. **Puts the template on HR's send screen** (piece 4) and allows the `recipient.*` placeholders. **Creating a document between managers from it is refused** (§20.6); the server still lists it to everyone, and **the managers' picker filters it out** by sending `for_employees=0` (the pickers, above) |
| `show_letterhead` | optional boolean, default `true` |
| `reference_prefix` | required, 2–10 capital English letters (`^[A-Z]{2,10}$`), the start of the reference (§20.16) |
| `fields` | optional, 0–50 fields (below) |
| `body` | the page: HTML, ≤ **200 KB** (204800 bytes, counted before cleaning) |
| `layout_key` | a ready-made layout instead of a page. Exactly one of `body` and `layout_key`. The one layout so far: `purchase_request` «طلب شراء» (legacy's purchase request, filled from the template's fields; its keys below) |

**The `purchase_request` layout reads fixed field keys.** Saving accepts any
fields, so define these in `fields` to fill it. The meta block (صادر, وارد when
typed, the reference, the date), the template's name and the creator's unit always print;
each block below prints only when its value is given, captioned with the
field's own `label`. A field with any other key is not printed.

| Key | Type | Prints |
|---|---|---|
| `vendor_name` | `text` | the supplier's box |
| `total_amount` | `number` | the amount's box, with `currency` after it |
| `currency` | `select` (or `text`) | after the amount; nothing without `total_amount` |
| `delivery_date` | `date` | the delivery date's box, `Y/m/d` (beside the amount) |
| `items` | `table` | the items table: a `#` column, then the columns' labels as headers. **Only a `table` field prints here** |
| `justification` | `textarea` | the justification's box, line breaks kept |

**Every save bumps `version`**: a `POST` creates version 1, every `PUT` adds 1,
**activating and deactivating included**. A `PUT` replaces the whole template
(send everything). A document records the version it was printed from.

**201** `تم إنشاء القالب.` · **200** `تم تحديث القالب.` — `data` is the
template as above, with the cleaned page.

**422**, each under `errors.{field}`:

- name: «اسم القالب مطلوب.» · «اسم القالب لا يزيد على 150 حرفاً.» · «يوجد قالب
  بهذا الاسم.»
- category: «التصنيف مطلوب.» · «التصنيف المختار غير موجود.»
- prefix: «بادئة المرجع من 2 إلى 10 أحرف إنجليزية كبيرة.»
- the page (`errors.body`): «اكتب صفحة القالب أو اختر تخطيطاً جاهزاً.»
  (neither) · «اكتب صفحة القالب أو اختر تخطيطاً جاهزاً، لا كليهما.» ·
  «صفحة القالب لا تزيد على 200 كيلوبايت.» · «صفحة القالب تحتوي على أحرف غير
  صالحة.» (a byte that is not UTF-8, which a form or multipart save can carry;
  the stored page is kept) · «العنصر «{key}» في صفحة القالب غير معرّف.» (one
  message per unknown chip). `errors.layout_key`: «التخطيط المختار غير
  موجود.»
- the fields (`errors.fields`, one entry per problem): «لا تزيد حقول القالب على
  50.» · «مفتاح الحقل يبدأ بحرف إنجليزي صغير ويتكوّن من أحرف إنجليزية صغيرة
  وأرقام و _ فقط.» · «مفتاح الحقل «{key}» مكرر.» · «تسمية الحقل مطلوبة.» ·
  «نوع الحقل غير مدعوم.» · «حقل القائمة «{label}» يحتاج إلى خيار واحد على
  الأقل.» · «حقل الجدول «{label}» يحتاج إلى عمود واحد على الأقل.»
- also «وصف القالب لا يزيد على 1000 حرف.» · «حالة القالب غير صالحة.» ·
  «نوع القالب غير صالح.» · «خيار الترويسة غير صالح.»

`DELETE` → **200** `تم حذف القالب.` A template **ever used** by a document is
not deleted: **422** «استُخدم هذا القالب في مستندات، فلا يُحذف. يمكنك إيقافه
بدلاً من ذلك.» (the message) — deactivate it with a `PUT` (`is_active: false`).
Deactivating removes it from the pickers and refuses new documents from it;
the documents already made are untouched.

#### The field schema

A field is `{ key, label, type, required, options?, columns? }`.

| `type` | Value accepted | Notes |
|---|---|---|
| `text` | string, ≤ 500 | |
| `textarea` | string, ≤ 5000 | line breaks are kept |
| `number` | numeric | kept as the trimmed string typed (`"1250.50"`) |
| `date` | `Y-m-d` | printed `Y/m/d` |
| `select` | one of `options` | `options`: 1–50 strings, each ≤ 100 |
| `table` | 0–100 rows | `columns`: 1–10 `{ key, label }`; a row is an object keyed by column key, each cell a string ≤ 500 |

- `key` matches `^[a-z][a-z0-9_]{0,49}$` and is unique in the template (a
  table's column keys are unique inside it); `label` is 1–100 characters.
- The type keys are legacy's, so its templates map one to one. **A table's rows
  are objects keyed by column, not arrays by position** as legacy had them.
- A **required** table needs at least one row. An optional empty value prints
  nothing.

**Field values** (what `field_values` of §20.6 is checked by, field by field):
a value is trimmed; an empty one is «مطلوب» when the field is required, else
stored `null`. Beyond the type column above: a table's unknown column keys are
dropped, a missing one is `''`, a row not an object is «يجب أن يكون جدولاً».

#### The page and its chips

`body` is HTML written in the editor. It is **cleaned on save** and the cleaned
page is what is stored and returned: anything outside the whitelist is
**removed, its text kept** (not escaped), so what is saved may differ from what
was sent.

- **Elements:** `p`, `h1`–`h4`, `strong`, `b`, `em`, `i`, `u`, `br`, `hr`; `ul`,
  `ol`, `li`; `table`, `thead`, `tbody`, `tr`, `th`, `td`; `span` (for chips);
  `div` (for page breaks).
- **Attributes:** `style` and `dir` (`rtl` or `ltr`) on `p`, `h1`–`h4`, `li`,
  `table`, `th`, `td`, `span`, `div`; `colspan` and `rowspan` (1–20) on
  `th`/`td`; `data-placeholder` on `span`; `class` on `div`, kept only when it
  is exactly `page-break`, and printed as a page break.
- **`style` keeps two properties only:** `text-align` (`right`, `left`,
  `center`, `justify`) and `font-size` from `8pt` to `36pt`.
- **Never kept:** `img`, links, `script`, `style` and `link` elements, any
  `url(`, mPDF's own tags. A page cannot make the printer read a file or a
  URL.
- **Typed markup in a value prints literally** (a value never becomes markup);
  only the page is cleaned.

**A chip** is stored as `<span data-placeholder="KEY">label</span>`; the text
inside is the editor's label and is ignored when printing. A key must be known,
or the save is refused («العنصر «{key}» في صفحة القالب غير معرّف.»):

| Key | Prints |
|---|---|
| `field.<key>` | the value of one of the template's fields |
| `system.export_number` | the صادر number (§20.16) |
| `system.import_number` | the وارد number the creator typed, else nothing |
| `system.reference` | the reference (§20.16) |
| `system.date` | the creation day, `Y/m/d`, Asia/Damascus |
| `system.creator_name` · `system.creator_unit` | the creator and his unit |
| `recipient.name` · `.job_title` · `.unit` · `.employee_number` | **only when `for_employees`** (piece 4 fills them) |

Every value is escaped. A **table** field prints as a table (a header row of
the column labels, then the rows); it **replaces its `<p>`** when the chip is
that paragraph's only content, otherwise it goes right after the paragraph.

**Printing** (what the PDF is): A4, right to left, DejaVu Sans 11 pt, line
height 1.6, margins 18 mm at the sides. Tables are full width with a 0.3 mm
`#555555` border, 1.5 × 2 mm cell padding and `#F0F0F0` header cells. With
`show_letterhead` on and the image uploaded (§20.4) the letterhead frames every
page: the **header** image (≤ 174 × 30 mm, 8 mm from the top) takes the top
margin from 20 to 45 mm; the **footer** image (≤ 174 × 18 mm, 6 mm from the
foot) takes the bottom margin from 20 to 30 mm. **Cards on a template document
printed with a footer sit 32 mm from the page's foot** (not piece 2's 6 mm), so
they never cover the company's footer; the value is stored with the document, so
a rebuilt copy draws the same. **The cards never cover the page's own text
either**: a template document also stores where its last page's text ends, and
when the card block would come within 5 mm of it the cards go on a new page of
the same size, placed as usual (stored too, so a rebuild is the same). Other
documents (uploads, whose text end is unknown) keep piece 2's placement.

#### Preview

```
POST /api/documents/templates/preview      the body of a save; nothing is saved
```

`documents.templates.manage`. Takes the same body and **the same checks** as a
save (page cleaned, chips known), except that the name need not be unique (an
edit previews under its own name) and the category is optional (an unsaved
template has none). Answers **200** `application/pdf`, `inline;
filename="preview.pdf"`, `Cache-Control: private, no-store`: the page printed
with **sample values** — a short text, `1250`, today's date, the first option,
two rows — and sample numbers (صادر 123, وارد 45, a reference ending `-0001`);
the creator is the caller when he is an employee. A `for_employees` template is
shown with sample recipient values. **422** as a save's. An unreadable
letterhead image answers a **500** (see the deploy notes, §20.16).

### 20.16 Numbers — صادر, the reference, سجل الصادر

⚙️ **New 2026-11-26** (documents piece 3, `…documents-design.md` §8.4). Only a
**template document** gets an صادر number and a reference; an upload keeps
both `null`.

**صادر.** One counter per **إدارة** (the register), shared by its sections and
offices: a section's manager draws from the division above, and the general
administration is its own register. The rules are legacy's:

- a register with **no counter**, or a counter at `0`, is **cold**: the first
  number **must be typed** (it sets the starting point), else **422** «هذا أول
  مستند صادر في الإدارة، يرجى إدخال رقم الصادر لتحديد نقطة البداية.»;
- a typed number **already on any document of that register, deleted ones
  included, is refused**: «رقم الصادر {n} مستخدم في سجل هذه الإدارة.»;
- a typed number **above** the counter moves the counter to it; **below** it is
  taken as it is, and the counter stays;
- with nothing typed, the number is the counter + 1;
- range **1–999999999** («رقم الصادر يجب أن يكون بين 1 و 999999999.»).

The number is claimed inside the creation transaction under a lock, so two
managers of one إدارة never get the same one; if another document takes a typed
number between the check and the insert, the database's unique index
(`register_unit_id`, `export_number`) answers the same «used» words. **A closed
or deleted document's صادر number is not reused** (§20.14).

**The reference** is `{prefix}-{year}-{sequence}`, e.g. `RE-2026-0001`: the
template's `reference_prefix`, the year in Asia/Damascus time, and a sequence of
four digits (more past 9999) counted **per prefix and year** — a new year starts
again at `0001`. It is claimed after the صادر number, in the same transaction.

#### The next number

```
GET /api/documents/numbers/next
```

A unit's manager, for **his own إدارة's** register (a section's manager sees the
division's). **200**:

```json
{ "data": { "register": { "id": 3, "name": "إدارة المالية" }, "next": 187, "first_required": false } }
```

A cold register: `"next": null, "first_required": true`. **`next` is a
suggestion only.** It is not reserved, and another manager may take it before
the creator sends. So the form shows it, and **sends `export_number` only when
the creator typed or changed one**; left alone, the field is omitted and the
register gives whatever is next at sending. A number taken meanwhile answers the
«used» copy (§20.6) and the creator picks another. (At the top of the range,
`next` can read 1000000000, which sending refuses.)

**403** «لا يُنشئ المستندات إلا مدير وحدة تنظيمية.» · an account **with no
employee** (the system administrator's, say): **403** «لا يوجد موظف مرتبط بهذا
الحساب.», as `POST /api/documents` answers.

#### سجل الصادر

```
GET /api/documents/registers/{department}?search=&page=&per_page=
```

Every صادر number of one register, **newest number first**, **deleted documents
included and marked**. **Who:** that إدارة's own manager (the unit he manages is
the one in the path), or anyone with `documents.view`. `{department}` is the
register's unit — a **division** or the **general administration**; a deleted
unit is a **404**. `search` (≤ 200): in the title or the reference; all digits also
match the صادر or the وارد number exactly. Paginated like every list. Each row:

```json
{ "export_number": 3, "reference": "FIN-2026-0003", "title": "…",
  "created_at": "…+03:00", "creator": { "id": 7, "full_name": "…" },
  "status": { "value": 2, "label": "معتمد" },
  "deleted": false, "deleted_label": null }
```

A deleted document has `"deleted": true, "deleted_label": "محذوف"`; a closed
one reads status `7` «لم يُستكمل». **The order of refusals:** the caller is
checked **first** — **403** «لا يطّلع على سجل الصادر إلا مدير الإدارة أو من
يملك صلاحية عرض المستندات.» (a section's manager, someone else's unit, an
account with no employee) — and only then the unit: **422** «هذه الوحدة لا تملك
سجل صادر.» (a section or an office). So a caller who may not read registers is
never told what a unit's level is.

**Deploy notes (piece 3).**

- `composer install` — adds `symfony/html-sanitizer`, which cleans the pages —
  and `php artisan migrate` (the templates, categories, counters and reference
  sequences; the documents table gains the template columns). Nothing else is
  new on the server.
- The sanitiser's parser depends on the PHP version (Masterminds below 8.4,
  PHP's native one from 8.4). Tested on 8.2: **if production PHP is 8.4 or
  later, re-run `php artisan test tests/Unit/Documents/TemplateBodyTest.php`**
  there before relying on it.
- On **MySQL 8.0.20 or later** Laravel's `upsert` writes `values()`, which MySQL
  now deprecates (a warning, not a failure) — the counters use it. Laravel's
  `use_upsert_alias` connection option removes it (MariaDB lacks the alias);
  set it only if wanted.
- **An unreadable letterhead image** (a corrupt file already stored) currently
  answers a **500** with an English message, for the preview and for creating a
  document from a template. The Arabic wording is the owner's to give.
- The audit log knows the four new records (`document_template`,
  `document_template_category`, `document_counter`,
  `document_reference_sequence`); their details are readable with
  `documents.view`.

### 20.17 Documents to employees

⚙️ **New 2026-11-26** (documents piece 4, workflow 1 of the design's §1.4: one
of HR's managers sends a PDF, a photo or a `for_employees` template to **one
employee**, who answers «قرأت ووافقت» with their drawn signature, or refuses
with a reason). There is **no approval and no route**: the approvals engine is
never involved, so `steps` is `[]`, `my_step_id` is `null` and the document is
never on the approvals screens (§20.13). Between-managers documents (§20.5–§20.12)
are unchanged.

**Who.**

| Action | Who |
|---|---|
| Send | the manager of **HR** or of **any unit under it**; with no HR unit, nobody (**403**) |
| See it, its file | the sender, **the recipient** (from sending on) or `documents.view` |
| Comments | everyone who sees it **except the recipient** |
| Delete | the sender or the system administrator, **while it awaits the signature** |
| Sign, refuse | **the recipient alone**, while it awaits the signature |

- **HR** is the unit whose `code` is `config('leave.hr_unit_code')` (default
  `HR`) and **every unit under it**, at any depth. An **inactive** unit in the
  middle of the chain still counts; the **sender's own unit** must be active (a
  manager of an inactive unit is not a manager, §20.5). The check follows the
  unit tree as stored.
- **The recipient** is one employee: **Active** (على رأس عمله), with an
  **active account**, and **not the sender**. Nothing takes a sent document
  back: a recipient who stops being Active afterwards can still answer while
  they can sign in.
- **The system administrator never answers for the employee.** The route's gate
  lets the administrator through, and the service then refuses anyone who is not
  the recipient with **403** «ليس لديك صلاحية لتنفيذ هذا الإجراء.». The
  administrator may **delete** a document before it is answered, never sign or
  refuse it.

**Statuses** (`status.value`): `4` بانتظار التوقيع (on sending, `sent_at`) →
`5` موقّع (`signed_at`) or `6` مرفوض من الموظف (`refused_at`,
`refusal_reason`). **Both answers are final**; a deleted document is hidden from
every list.

#### Send

```
POST /api/documents/to-employee        multipart/form-data (or JSON for a template)
```

| Field | Rules |
|---|---|
| `title` | required, ≤ 255 |
| `description` | optional, ≤ 2000 |
| `recipient_id` | required, an employee id |
| `filing_type` | required, **one of the types the document is filed as on the employee's record**: `7` عقد العمل · `8` أخرى · `9` قرار تعيين · `10` قرار ترقية · `11` شهادة عمل · `12` إنذار |
| `file` | required **unless `template_id` is sent** — a PDF, JPG or PNG up to 20 MB, exactly as §20.6 |
| `template_id` | instead of `file`: an active template **for employees** (`for_employees`, §20.15) |
| `field_values`, `export_number` | with `template_id`, exactly as §20.6 and §20.16 |

The ID images, certificate, Sham Cash photo, personal photo and CV (types
`1`–`6`) are intake files of the record, not documents an employee signs: they
are never offered here. A **template** document prints the recipient's chips
(`recipient.name`, `.job_title`, `.unit`, `.employee_number`); a missing job
title or unit prints empty and the document still goes. It claims its صادر
number and reference from **the sender's إدارة** (§20.16), as §20.6 does. A
document to an employee carries **no وارد number, no approvers and no
supporting attachments**; each is refused if sent. The sender is the caller's
own employee, never an id in the body. Everything is checked before a byte is
stored; a failure leaves no file and no number behind.

**201** → `{ data: <document §20.8>, message: "تم إرسال المستند إلى الموظف." }`.
The recipient is notified (§20.17, «Notifications»).

**403** «لا يرسل المستندات إلى الموظفين إلا مديرو الموارد البشرية.» (also an
account with no employee: «لا يوجد موظف مرتبط بهذا الحساب.»)

**422**, in the order they are checked: the request's **fields first** (before
the sender is looked at, so a caller who is not an HR manager and sends a bad
body hears 422, not 403), then the **recipient**, then the **template**:

- the fields: «الموظف المستلم مطلوب.» · «نوع الحفظ في ملف الموظف مطلوب.» ·
  «نوع الحفظ غير صالح.» · «لا يُحدَّد معتمدون لمستند يُرسل إلى موظف.» · «لا
  يُحدَّد رقم وارد لمستند يُرسل إلى موظف.» · «لا تُرفق ملفات داعمة بمستند يُرسل
  إلى موظف.» · and §20.6's title, file, template, صادر and `field_values` copy,
  unchanged. Then **403** when the caller is not an HR manager.
- the recipient: «الموظف المحدد غير موجود.» · «لا يمكن إرسال مستند إلى
  «{name}» لأنه ليس على رأس عمله.» · «لا يمكن إرسال مستند إلى «{name}» لأنه لا
  يملك حساباً فعّالاً.» · «لا يمكنك إرسال مستند إلى نفسك.»
- the template: «القالب المختار غير موجود أو غير مفعّل.» · «هذا القالب ليس
  للمستندات المرسلة إلى الموظفين.» (a template **not** marked for employees)

#### The `mine` box

```
GET /api/documents?box=mine&status=&search=&page=&per_page=
```

What was sent **to the caller as an employee**, newest first, any status
(`status` and `search` as §20.7). An account with no employee gets an empty
page. The sender finds the same document in `box=outgoing`, where `status`,
`recipient`, `signed_at`, `refused_at` and `refusal_reason` show who answered. A
`box=incoming` is still the approvers' alone. The recipient also opens
`GET /api/documents/{document}` and `…/file` (§20.8): the file is the **original
as sent** while it awaits, the **printed copy** once signed, and the original
again once refused.

#### Sign — «قرأت ووافقت»

```
POST /api/documents/{document}/sign
```

```json
{ "confirmed_by": 2, "password": "…" }
```

`confirmed_by` is `1` (biometric, as the app reports it, nothing more sent) or
`2` (the account's password, required then), as §20.9. **The checks run in this
order**: the route admits the recipient alone (**403** to anyone else, before
the body is read; the system administrator passes it) → the body is validated
(**422**: `confirmed_by` is required, and `password` too when it is `2`, **on
the first try as well as the resend**) → the service refuses a caller who is
not the recipient (**403**, the administrator's case) → the document still
awaits the signature (**422**) → the password's match (**422**) → the caller
has drawn a signature (**428**). ⚙️ *2026-12-01 (owner's ruling):* the password
is read **before** the signature, so only the account's owner reaches the pad.

**The flow when there is no signature yet — 428.** A recipient with **no drawn
signature** gets **428** «لم ترسم توقيعك بعد. ارسمه ثم أعد المحاولة.» and
**nothing is recorded** (it is answered after the password is checked). The
client opens the pad, `POST /api/me/signature` (§20.1, with the same
confirmation), then **sends the same sign request again**.

Then, in one transaction (the document's row locked first, and its status read
again): one **signature block** is added — a frame of the cards' size at the
foot of the last page (on a new page when it would cover the text, and above the
letterhead's footer) with «قرأت ووافقت», the signature image, the name and the
date and time, and «رقم المستند: {id}» under it — a new **printed copy** is
built, the status becomes `5`, and **one row is filed on the employee's record**
(§8.6): the printed copy. A failure rolls everything back and deletes the new
copy. The sender is told once it has committed.

**200** → `{ data: <document §20.8>, message: "تم التوقيع على المستند." }`

#### Refuse

```
POST /api/documents/{document}/refuse
```

```json
{ "reason": "بيانات غير صحيحة", "confirmed_by": 1 }
```

`reason` is required, trimmed, **3–500 characters**; the confirmation is as
above. Nothing is printed: the status becomes `6`, `refusal_reason` is stored,
and **the copy as sent is filed** on the employee's record, marked «مرفوض»
(§8.6). The sender is told, with the reason. **200** →
`{ data: <document §20.8>, message: "تم رفض المستند." }`

**Both answers — 422:** «هذا المستند ليس بانتظار توقيعك.» (already signed or
refused, or a second tap: the first answer wins and
**one mark, one printed copy, one filed row and one notification** result — also
from two phones at once) · «كلمة المرور غير صحيحة.» · «تأكيد الهوية مطلوب.» ·
«كلمة المرور مطلوبة للتأكيد.» · refuse only: «سبب الرفض مطلوب، من 3 إلى 500
حرف.» **403** anyone but the recipient (the sender, `documents.view`, another
employee, the administrator). **410** «حُذف هذا المستند.» to its recipient when
the document was deleted.

#### Comments

`GET` and `POST /api/documents/{document}/comments` (§20.10) are for **everyone
who sees the document except its recipient**: the sender and `documents.view`
keep the thread. The recipient gets **403** «ليس لديك صلاحية لتنفيذ هذا
الإجراء.» on both — **also when the recipient holds `documents.view` or is the
system administrator** — and `can.comment` is `false` for them.

#### Delete

`DELETE /api/documents/{document}` (§20.12): the sender or the system
administrator, **while it awaits the signature**. **200** «تم حذف المستند.»;
the recipient then gets **410** on the document and its file, and it leaves
every list. **422** «لا يمكن حذف مستند بعد أن أجاب عنه الموظف.» once signed or
refused (`can.delete` is `false`). The recipient and other readers get **403**.
Deleting and signing lock the same row, so **exactly one wins**: a signed
document is never deleted, and a deleted one is never signed or filed (the
loser of the race hears «هذا المستند ليس بانتظار توقيعك.»).

#### The document's new fields

See §20.8: `recipient`, `filing_type`, `sent_at`, `signed_at`, `refused_at`,
`refusal_reason` and `can.answer`. `kind` is `2` for a document to an employee.

#### Notifications

The inbox row is written in its action's transaction and commits with it, so
an action that fails tells no one; the push follows once it has committed. Each
is in the inbox (§6) with its `type_label`.

| Type | To | Title / body |
|---|---|---|
| `document.awaiting_signature` «مستند بانتظار توقيع موظف» | the recipient, on sending | «مستند جديد بانتظار توقيعك» / «أرسل إليك {sender} المستند «{title}».» |
| `document.signed` «وقّع موظف على مستند» | the sender | «وقّع {name} على المستند» / «وقّع {name} على المستند «{title}».» |
| `document.refused` «رفض موظف مستنداً» | the sender | «رفض {name} المستند» / «رفض {name} المستند «{title}»: {reason}» |

The sender is the account that sent it (`created_by`).

**Deploy notes (piece 4).** `php artisan migrate` (one column,
`employee_documents.document_id`, unique, restricting the document's deletion
while a filed row points at it). The HR unit is the one whose code is
`config('leave.hr_unit_code')`; no unit with that code means nobody can send.
The filing types `9`–`12` are new values of the record's type (§8.6).

### 20.18 The dashboard's support

⚙️ **New 2026-11-30** (documents piece 6, the dashboard's screens; approved by
the owner the same day). Three reads that let a client draw only the screens and
buttons that work. **They decide nothing**: every endpoint above still checks
for itself, with the same rules.

#### The caller's abilities

```
GET /api/me/documents-abilities
```

Self-scoped, any signed-in account, always **200**:

```json
{ "data": {
    "creates_documents": true,
    "signs_when_sending": true,
    "unit": { "id": 3, "name": "قسم الحسابات" },
    "register": { "id": 2, "name": "إدارة المالية" },
    "reads_register": false,
    "sends_to_employees": false,
    "sends_announcements": false,
    "is_system_admin": false,
    "is_general_manager": false } }
```

| Field | Means |
|---|---|
| `creates_documents` | the caller manages an active unit (§20.5): creating (§20.6), `numbers/next` and the approvers list answer |
| `signs_when_sending` | ⚙️ 2026-12-03 — offer «أوقّع أولاً عند الإرسال» on the create form (`sign_first`, §20.6). Today the same as `creates_documents`, المدير العام included |
| `unit` | that unit, else `null` |
| `register` | the unit's صادر register (§20.16: the unit itself at إدارة level or above, else its إدارة), else `null` |
| `reads_register` | the caller is the register's own manager, so `GET /api/documents/registers/{register.id}` answers (§20.16). `documents.view` reads every register whatever this says |
| `sends_to_employees` | the manager of HR or a unit under it (§20.17) |
| `sends_announcements` | the system administrator or the HR unit's own manager (§21) |
| `is_system_admin` | the system administrator: stamps (§20.3), deleting a signature (§20.2), the attention list, closing and reassigning a document's step (§20.14) |
| `is_general_manager` | ⚙️ 2026-12-27 — المدير العام: the evaluation's batches wait for them (§23.13) |

An account with no employee has `unit` and `register` `null` and the three
employee abilities `false`, `is_general_manager` too.

#### The approvers list

```
GET /api/documents/approvers?search=&page=&per_page=
```

Whom the caller may name in `approvers[]` (§20.6), exactly the people sending
accepts: the manager of a live, **active** unit (§20.5), **على رأس عمله**, with
an **active account** (and not a deleted one), neither the caller nor المدير العام (he is added last by
the server). Ordered by first name, paginated like every list (`per_page` up to
100). `search` (≤ 200) matches a part of the name or the employee number.

```json
{ "id": 9, "full_name": "…", "employee_number": "582974609", "unit": { "id": 4, "name": "إدارة المالية" } }
```

**403** «لا يُنشئ المستندات إلا مدير وحدة تنظيمية.» (the caller manages no
active unit) · «لا يوجد موظف مرتبط بهذا الحساب.» (an account with no
employee). **422** «نص البحث لا يزيد على 200 حرف.»

#### The statistics

```
GET /api/documents/statistics
```

`documents.view`, as the list of every document: anyone else **403** «لا تملك
صلاحية عرض جميع المستندات.». Over every live document (a deleted one counts
nowhere), both kinds:

```json
{ "data": {
    "total": 80,
    "by_status": [ { "value": 1, "label": "قيد الاعتماد", "count": 12 } ],
    "by_month": [ { "month": "2026-11", "created": 9 } ],
    "latest": [ <document §20.8> ] } }
```

- `by_status` — all seven statuses (§20.5, §20.17), in value order, zeros
  included; their counts add up to `total`.
- `by_month` — the documents **created** in each of the last **12** months of
  Damascus time, oldest first, the current month last, empty months `0`.
- `latest` — the **10** newest documents.

---

## 21. Announcements — الإعلانات

⚙️ **New 2026-11-28** (documents piece 5, D26 of the documents round): the
system administrator or the HR manager sends a **title, a text and files** to
**every account, the managers, or one unit and every unit under it**. Each
recipient is told by a notification (§6) and opens it in the app. There are no
company-wide circular *documents*; announcements take their place.

**Who.**

| Action | Who |
|---|---|
| Send, the sent list, an announcement's page and files | the system administrator, and **the HR manager**: the manager of the HR unit itself (code `config('leave.hr_unit_code')`), while that unit is active. A manager of a unit **under** HR does not send (unlike §20.17). Anyone else: **403** «لا يرسل الإعلانات إلا مدير النظام ومدير الموارد البشرية.» |
| The sent list's contents | each sender sees **what they sent**; the system administrator sees **every** announcement |
| Receive, open, its files | **the recipients alone**, under `/api/me` — anyone else **404**, even the administrator and even for an id that exists |
| Delete | its sender or the system administrator; another sender **403**. `can.delete` is `true` only for a current sender (a former HR manager sees `false`) |

`announcements.send` is a gate ability (true for the HR manager, the super-admin
bypass for the administrator), **never a permission row**: no role editor can
grant it.

**The audience** (`audience`), resolved **once, when it is sent**:

| Value | Label | Who receives it |
|---|---|---|
| `1` | الجميع | every **active** account linked to an employee |
| `2` | المدراء | the active account of the manager of every **active** unit (the root's manager whatever its flag); a vacant post reaches no one |
| `3` | وحدة | the active accounts of the employees of `unit_id` **and of every unit under it**, at any depth, whatever the flag of the units in between |

- **The sender is left out** of their own recipients; they see it in their sent
  list.
- An account with no employee (the administrator's), an inactive account and a
  deleted employee are never reached. Employment status is not consulted.
- **The recipients never change afterwards**: someone who joins the unit later
  does not get it, and someone who leaves keeps it.
- An audience that reaches nobody is refused: **422** «لا يصل هذا الإعلان إلى أحد.».

### 21.1 Send

```
POST /api/announcements        multipart/form-data
```

| Field | Rule | 422 |
|---|---|---|
| `title` | required, ≤ 150 characters | «عنوان الإعلان مطلوب.» · «عنوان الإعلان لا يزيد على 150 حرفاً.» |
| `body` | required, ≤ 5000 characters, **plain text** (line breaks kept; show it as text, never as HTML) | «نص الإعلان مطلوب.» · «نص الإعلان لا يزيد على 5000 حرف.» |
| `audience` | required, `1`, `2` or `3` | «الفئة المستهدفة مطلوبة.» · «الفئة المستهدفة غير صالحة.» |
| `unit_id` | required when `audience` is `3`, a unit that is not deleted; **refused** for `1` and `2` | «حدد الوحدة المستهدفة.» · «الوحدة المحددة غير موجودة.» · «لا تُحدد وحدة إلا لإعلان موجّه إلى وحدة.» |
| `attachments[]` | optional, up to **10**, each ≤ **20 MB**, of `pdf, jpg, jpeg, png, webp, gif, doc, docx, xls, xlsx, ppt, pptx, txt` | «لا تزيد المرفقات على 10.» · «المرفق يجب أن يكون ملفاً أو صورة شائعة لا يتجاوز 20 ميغابايت.» (under `attachments.{i}`) |

The sender check runs **before** the fields: a non-sender gets the 403, never
field errors. **201** «تم إرسال الإعلان.» with the announcement:

```json
{
  "id": 7,
  "title": "اجتماع عام",
  "body": "يعقد اجتماع عام يوم الخميس.",
  "audience": { "value": 3, "label": "وحدة" },
  "unit": { "id": 12, "name": "إدارة المالية" },
  "sender": { "id": 4, "name": "…" },
  "recipients_count": 41,
  "created_at": "2026-11-28T09:00:00+03:00",
  "attachments": [
    { "id": 90, "original_name": "جدول.pdf", "mime_type": "application/pdf", "size": 52311, "is_image": false }
  ],
  "can": { "delete": true }
}
```

`unit` is `null` for audiences `1` and `2`. `is_image` is `true` when the
stored type starts with `image/`: show it as a picture, everything else as a
file to open. One transaction writes the announcement, its recipients, its
files and one inbox row each, 500 people to an insert; a failure anywhere
leaves nothing (no row, no file, no notification). The pushes follow once it
has committed.

**No editing.** A sent announcement is never changed; delete it and send again.

### 21.2 The sender's side

```
GET /api/announcements?page=&per_page=
GET /api/announcements/{announcement}
GET /api/announcements/{announcement}/attachments/{attachment}
```

The list is newest first, paginated (§1), each item as in §21.1 with its
`recipients_count`. An announcement of another sender is **403** (the
administrator reads all). A deleted one answers **410** «حُذف هذا الإعلان.». A
file streams with `Cache-Control: private, no-store`; a file of another
announcement, or a deleted file, is **404**.

### 21.3 The recipient's side

```
GET /api/me/announcements?page=&per_page=
GET /api/me/announcements/{announcement}
GET /api/me/announcements/{announcement}/attachments/{attachment}
```

What the caller **received**, newest first, paginated; each item as in §21.1
plus **`read_at`** — the caller's first open, or `null` while unread. Deleted
ones are left out. **Opening one sets `read_at` the first time** and never
changes it after. Show an unread marker while it is `null`.

- Not a recipient (or no such id): **404**, the same answer either way.
- A recipient of a deleted one: **410** «حُذف هذا الإعلان.» — a notification may
  still point at it. `read_at` is not set.
- A file of another announcement, or a deleted file: **404**.

### 21.4 Delete

```
DELETE /api/announcements/{announcement}
```

Its sender or the system administrator: **200** «تم حذف الإعلان.». It is
soft-deleted with `deleted_by`, leaves every list (the sender's, the
administrator's and the recipients') and answers **410** to its recipients,
its sender and the administrator when they open it (anyone else still gets
**403** or **404**, §21.2–§21.3). Its recipient rows and files are kept for the audit trail. Another sender:
**403**; a second delete: **410**.

### 21.5 The notification

| Type | To | Title / body | `reference` |
|---|---|---|---|
| `announcement.sent` «إعلان» | every recipient | the announcement's title / its text, cut to 200 characters | the announcement (`announcement`) |

A tap opens `GET /api/me/announcements/{reference.id}` (§6). The audit trail
labels the announcement «إعلان»; reading its entries needs `auth.audit.view`.
The recipient rows are not audited one by one.

**Deploy notes (piece 5).** `php artisan migrate` (two tables,
`announcements` and `announcement_recipients`). No permission to seed.


## 22. Tasks — المهام

⚙️ **New 2026-12-15** (tasks piece 2, the core; design
`docs/superpowers/specs/2026-12-13-tasks-design.md`). A manager gives a member
of their unit a **dated task**; the assignee starts it, asks for more time if
needed, and **submits** it, with files when the task requires them; the
reviewer **accepts** it or **returns** it with a reason; everyone on it
comments. Every party is notified (§22.9), and the home screen counts what is
due (§17.3). **No permission**: who may do what follows the org tree — except
HR's counts and ratios, `tasks.statistics.view` (§22.12).

**Who.**

| Role | Who | May |
|---|---|---|
| Assigner (المُسند) | the manager of a unit, for any **active** employee **with an active account** in that unit or any unit under it, never themselves | create, edit until done, delete before it is seen, cancel, manage collaborators |
| Assignee (المنفّذ) | the person it was given to | start, submit, request an extension, comment |
| Collaborator (متعاون) | active employees with an active account, from any unit, added by the assigner | read, comment |
| Reviewer (المراجِع) | **the assigner**, while they are still a manager above the assignee; otherwise (they moved, left, or the assignee moved) **the assignee's current manager** by the management chain | **open the task**, its comments and files (even outside the task's unit), accept or return a submission, decide an extension, comment |
| A manager above | the manager of any unit the task's unit sits under | **read** the task and its comments; nothing else (403) |
| المدير العام | the manager of the root | read every task, **cancel** any task |

- A task keeps the unit (`department`) it was given in, even when the assignee
  moves later.
- An account with no employee sees no task and gets **403** «لا تملك صلاحية هذا
  الإجراء على هذه المهمة.» on every act.
- Wrong person: **403** «لا تملك صلاحية هذا الإجراء على هذه المهمة.»; a task
  the caller cannot see: **403** «لا يمكنك الاطلاع على هذه المهمة.».
- Wrong state: **422** with the message of each route below.
- **Locked** (`locked_at` set when its evaluation period is approved — the
  evaluation calls it; §22.12): the task keeps the result it had at the lock,
  and **the work goes on** — start, submit, accept, return, comment, edit and
  collaborators work as before. **Cancel, delete, and requesting or deciding an
  extension** are **422** «اعتُمد تقييم فترة هذه المهمة: لا تُلغى ولا تُحذف ولا
  يُمدَّد موعدها.» (owner's answer Q13, 2026-12-17); the `abilities` flags
  follow.

**Status and priority.**

| `status` | Label | | `priority` | Label |
|---|---|---|---|---|
| `1` | جديدة | | `1` | منخفضة |
| `2` | قيد التنفيذ | | `2` | عادية (the default) |
| `3` | بانتظار المراجعة | | `3` | عالية |
| `4` | منجزة | | `4` | عاجلة |
| `5` | ملغاة | | | |

`1 → 2` by start (or by the first submit), `2 → 3` by submit, `3 → 4` by
accept, `3 → 2` by return, `1/2/3 → 5` by cancel. **Done is final**: no route
reopens it.

### 22.1 The effective due date and `timeliness`

`due_date` is a **date**, never a time. The **effective due date** is the due
date, or — when the assignee does not work that day — **the first day after it
that they work**, up to 60 days on: a day off of their schedule, an official
holiday their schedule observes (§19.9), or approved leave (§16). It is worked
out **on every read**, never stored: leave approved or a holiday added after
the task was created still moves it.

```json
"effective_due": { "date": "2027-03-20", "moved": true, "reason": "holiday", "holiday": "عيد الفطر" }
```

`reason` is `holiday` (with `holiday` its name), `leave` or `day_off` when the
date moved, else `null`.

`timeliness`:

| Value | When |
|---|---|
| `on_time` | done, and its accepted submission's date (`done_on`) ≤ the effective due date |
| `late` | done, submitted after it |
| `overdue` | new or in progress, and today is after it |
| `null` | anything else — **a submitted task is never overdue**: it waits on its reviewer |

A slow review never makes a task late: `done_on` is the date the work was
**submitted**, not the date it was accepted.

### 22.2 Lists

```
GET /api/tasks?view=&state=&status=&search=&due_from=&due_to=&department_id=&assignee_id=&series_id=&page=&per_page=
```

What the caller may see (the table above), ordered by `due_date` then `id` —
the latest first with `state=closed` — paginated (§1). Filters:

| Param | Rule | Meaning |
|---|---|---|
| `view` | `mine` · `assigned_by_me` · `collaborating` · `unit` · `to_review` | given to me · given by me · I collaborate on · in my unit's subtree · **waiting on my review** (submitted, or new/in progress with a pending extension; listed even when review has passed to me from outside my units). Omitted: everything visible. «طريقة العرض غير صالحة.» |
| `state` | `open` · `closed` | ⚙️ 2026-12-15 — new, in progress or awaiting review · done or cancelled, **newest due date first**. Combines with `status`. «الحالة غير صالحة.» |
| `status` | `1`–`5` | «الحالة غير صالحة.» |
| `search` | ≤ 200 | ⚙️ 2026-12-15 — in the title. «نص البحث لا يزيد على 200 حرف.» |
| `due_from`, `due_to` | `YYYY-MM-DD`, `due_to` ≥ `due_from` | on the stored `due_date`. «التاريخ يجب أن يكون بصيغة YYYY-MM-DD.» · «نهاية الفترة قبل بدايتها.» |
| `department_id` | a unit | that unit and every unit under it |
| `assignee_id` | an employee | |
| `series_id` | a recurring task (§22.11) | its occurrences, among what the caller sees |
| `per_page` | 1–100 | |

Each row:

```json
{
  "id": 31,
  "title": "تقرير المبيعات الشهري",
  "priority": { "value": 3, "label": "عالية" },
  "status": { "value": 2, "label": "قيد التنفيذ" },
  "assignee": { "id": 12, "full_name": "…", "employee_number": "582974612" },
  "assigner": { "id": 7, "full_name": "…", "employee_number": "582974607" },
  "department": { "id": 4, "name": "قسم أ-1" },
  "due_date": "2027-03-18",
  "original_due_date": "2027-03-16",
  "effective_due": { "date": "2027-03-18", "moved": false, "reason": null, "holiday": null },
  "timeliness": null,
  "requires_attachment": true,
  "series_id": null,
  "returns_count": 1,
  "has_pending_extension": false,
  "created_at": "2027-03-10T09:12:00+03:00"
}
```

`original_due_date` is the date it was given with; `due_date` moves only by an
approved extension. `returns_count` counts the submissions returned.

```
GET /api/tasks/assignable?search=&page=&per_page=
```

Whom the caller may give a task to, by first name, 50 a page by default:
each an employee stub (`id`, `full_name`, `employee_number`) with its
`department {id, name}`. `search` matches a name or the employee number. Empty
for someone who manages no unit.

```
GET /api/tasks/collaborators/search?search=&page=&per_page=
```

⚙️ **New 2026-12-15** (tasks piece 5, Q18). Whom a unit's manager may add as a
collaborator: every active employee with an active account, in **any** unit,
but the caller. The same row as `/assignable`, by first name, 20 a page.
`search` is **required**, 2–100 characters: «اكتب حرفين على الأقل للبحث.» ·
«نص البحث لا يزيد على 100 حرف.»; each word must match a part of the name or
the number («محمد العلي»). Someone who manages no unit, or an account with no
employee: **403** «لا تملك صلاحية هذا الإجراء على هذه المهمة.». The assignee
may appear; a client leaves them out (the server refuses them, §22.5).

### 22.3 Create

```
POST /api/tasks        multipart/form-data
```

| Field | Rule | 422 |
|---|---|---|
| `title` | required, ≤ 200 | «عنوان المهمة مطلوب.» · «عنوان المهمة لا يزيد على 200 حرف.» |
| `description` | optional, ≤ 5000, plain text | «الوصف لا يزيد على 5000 حرف.» |
| `priority` | `1`–`4`, default `2` | «الأولوية غير صالحة.» |
| `assignee_id` | required, an employee | «حدد المنفّذ.» · «المنفّذ غير موجود.» |
| `due_date` | required, `YYYY-MM-DD`, **today or later** (company date) | «الموعد مطلوب.» · «الموعد يجب أن يكون تاريخاً بصيغة YYYY-MM-DD.» · «لا يمكن أن يكون الموعد قبل اليوم.» |
| `requires_attachment` | boolean, default `false`: the submission must carry a file | |
| `collaborator_ids[]` | optional, ≤ 50, distinct employees | «المتعاون مكرر.» · «المتعاون غير موجود.» · «المنفّذ والمُسند لا يُضافان متعاوناً.» · «المتعاون يجب أن يكون موظفاً نشطاً له حساب.» |
| `attachments[]` | optional, up to **10**, each ≤ **20 MB**, of `pdf, jpg, jpeg, png, webp, gif, doc, docx, xls, xlsx, ppt, pptx, txt` | «لا تزيد المرفقات على 10.» · «المرفق يجب أن يكون ملفاً أو صورة شائعة لا يتجاوز 20 ميغابايت.» |

An assignee outside the caller's units, the caller themselves, or someone not
active with an active account: **403** «لا يمكنك إسناد مهمة إلى هذا الموظف.».
**201** «تم إسناد المهمة.» with the task (§22.4). The assignee is told
(`task.assigned`), the collaborators too (`task.collaborator_added`).

### 22.4 Open

```
GET /api/tasks/{task}
```

Anyone who may see it, and its current reviewer. **The assignee's first open
— or their first act on it: start, submit, an extension request, a comment —
marks it seen** (`seen_at`, and a `seen` event, once): from then on it is
cancelled, not deleted. The row
of §22.2 plus:

```json
{
  "description": "…",
  "attachments": [
    { "id": 90, "original_name": "نموذج.xlsx", "mime_type": "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "size": 52311, "is_image": false, "download_url": "/api/tasks/31/attachments/90" }
  ],
  "series": null,
  "collaborators": [ { "id": 15, "full_name": "…", "employee_number": "…" } ],
  "submissions": [
    {
      "id": 5, "submitted_by": { "id": 12, "…": "…" }, "note": "أنجزت",
      "submitted_at": "2027-03-16T13:40:00+03:00", "submitted_on": "2027-03-16",
      "outcome": { "value": 2, "label": "مُعاد" },
      "decided_by": { "id": 7, "…": "…" }, "decided_at": "2027-03-17T09:00:00+03:00",
      "return_reason": "ينقصه الملخص",
      "attachments": [ { "id": 91, "…": "…", "download_url": "/api/tasks/31/attachments/91" } ]
    }
  ],
  "extensions": [
    {
      "id": 2, "requested_by": { "id": 12, "…": "…" },
      "from_due_date": "2027-03-16", "requested_due_date": "2027-03-18", "reason": "ضغط عمل",
      "status": { "value": 2, "label": "موافق عليه" },
      "decided_by": { "id": 7, "…": "…" }, "decided_at": "…", "decision_note": null
    }
  ],
  "events": [ { "type": "created", "label": "أُنشئت المهمة", "actor": "…", "data": null, "created_at": "…" } ],
  "reviewer": { "id": 7, "full_name": "…", "employee_number": "…" },
  "seen_at": "…", "started_at": "…", "done_on": null, "done_at": null,
  "cancelled_at": null, "cancellation_reason": null, "locked_at": null,
  "abilities": {
    "can_edit": false, "can_delete": false, "can_cancel": false, "can_manage_collaborators": false,
    "can_start": false, "can_submit": true, "can_request_extension": true,
    "can_review": false, "can_decide_extension": false, "can_comment": true
  }
}
```

- `submissions`, `extensions` and `events` are oldest first. `outcome` is
  `null` while a submission waits. Extension `status`: `1` بانتظار القرار, `2`
  موافق عليه, `3` مرفوض, `4` مسحوب (withdrawn by a cancel).
- `events[].type`: `created`, `seen`, `started`, `submitted`, `accepted`,
  `returned`, `extension_requested`, `extension_approved`,
  `extension_rejected`, `edited` (`data.changes` = field → `[old, new]`),
  `collaborator_added`, `collaborator_removed` (`data.employee_id`),
  `cancelled` (`data.reason`), `review_passed` (`data.from_id`,
  `data.reviewer_id`; `actor` `null`: the system). Show `label`.
- `reviewer` is who reviews it **now** (the table above); `null` when no one
  can.
- ⚙️ `improvement_plan` (2026-12-17, on every row and here): `{"id": 4,
  "label": "ضمن خطة التحسين"}` for a task of an open or ended plan (§23.14).
  `null` for any other task, once the plan is cancelled, and **to its
  collaborators always**: they are not told a colleague has a plan.
- **`abilities` is the client's only guide** to which buttons to show; every
  route still checks for itself.
- Every act below answers **200** with this same object, as the caller now
  sees it.

### 22.5 The assigner's acts

```
PATCH  /api/tasks/{task}                                 title, description, priority, requires_attachment
DELETE /api/tasks/{task}
POST   /api/tasks/{task}/cancel                          reason
POST   /api/tasks/{task}/collaborators                   employee_ids[]
DELETE /api/tasks/{task}/collaborators/{employee}
```

| Route | 200 | Refusals |
|---|---|---|
| Edit (any of the four fields; each change goes to the log) | «تم تعديل المهمة.» | not the assigner **403**; done or cancelled **422** «لا تُعدَّل مهمة منجزة أو ملغاة.»; `due_date` sent **422** «يتغير الموعد بطلب تمديد فقط.»; the field rules of §22.3 |
| Delete (soft; no one is notified) | «تم حذف المهمة.» | not the assigner **403**; already seen **422** «اطّلع المنفّذ على المهمة؛ لا تُحذف بل تُلغى بسبب.» |
| Cancel (**the assigner or المدير العام**; a pending extension is withdrawn) | «تم إلغاء المهمة.» | anyone else **403**; done or cancelled **422** «لا يمكن إلغاء المهمة في حالتها الحالية.»; no reason **422** «اكتب السبب.» (≤ 1000, «السبب لا يزيد على 1000 حرف.») |
| Add collaborators (those already on it are skipped) | «تم تحديث المتعاونين.» | not the assigner **403**; done or cancelled **422** «لا تُعدَّل مهمة منجزة أو ملغاة.»; «اختر المتعاونين.» · «المتعاون مكرر.» · «المتعاون غير موجود.» · «المنفّذ والمُسند لا يُضافان متعاوناً.» · «المتعاون يجب أن يكون موظفاً نشطاً له حساب.» (under `employee_ids`) |
| Remove a collaborator | «تم تحديث المتعاونين.» | as adding |

Cancelling tells the assignee and the collaborators, with the reason
(`task.cancelled`); new collaborators are told (`task.collaborator_added`).

### 22.6 The work

```
POST /api/tasks/{task}/start
POST /api/tasks/{task}/submissions                               multipart: note, attachments[]
POST /api/tasks/{task}/submissions/{submission}/accept
POST /api/tasks/{task}/submissions/{submission}/return           reason
```

| Route | Who | 200 | Refusals (422 unless said) |
|---|---|---|---|
| Start | the assignee | «بدأ العمل على المهمة.» | not new «لا يمكن بدء المهمة في حالتها الحالية.» |
| Submit (from new it starts it too) | the assignee | «تم رفع المهمة للمراجعة.» | not new or in progress «لا يمكن رفع المهمة في حالتها الحالية.»; a required file missing «هذه المهمة تتطلب إرفاق ملف عند الرفع.» (under `attachments`); `note` ≤ 5000 «الملاحظة لا تزيد على 5000 حرف.»; the files of §22.3 |
| Accept → done, `done_on` = the submission's date | the reviewer | «تم اعتماد المهمة.» | decided already, or not the latest submission «تم البت في هذا الرفع من قبل.»; an extension pending «قرّر طلب التمديد المعلّق أولاً.» |
| Return → in progress | the reviewer | «تمت إعادة المهمة.» | as accept; no reason «اكتب السبب.» |

Anyone else: **403**. A submission of another task: **404**. Submitting tells
the reviewer (`task.submitted`); accepting and returning tell the assignee
(`task.accepted`, `task.returned` with the reason). Each act locks the task
row: a double tap does it once and refuses the second.

### 22.7 Extensions

```
POST /api/tasks/{task}/extensions                                requested_due_date, reason
POST /api/tasks/{task}/extensions/{extension}/approve            note?
POST /api/tasks/{task}/extensions/{extension}/reject             note?
```

| Route | Who | 200 | Refusals (422 unless said) |
|---|---|---|---|
| Request | the assignee | «تم إرسال طلب التمديد.» | not new or in progress «لا يُطلب التمديد إلا لمهمة جديدة أو قيد التنفيذ.»; one pending already «يوجد طلب تمديد بانتظار القرار.»; not after the current due date «الموعد المطلوب يجب أن يكون بعد الموعد الحالي.» (under `requested_due_date`); «حدد الموعد المطلوب.» · «الموعد يجب أن يكون تاريخاً بصيغة YYYY-MM-DD.» · «اكتب السبب.» · «السبب لا يزيد على 1000 حرف.» |
| Approve → `due_date` becomes the requested date | the reviewer | «تمت الموافقة على التمديد.» | decided already «تم البت في طلب التمديد من قبل.»; `note` ≤ 1000 «الملاحظة لا تزيد على 1000 حرف.» |
| Reject | the reviewer | «تم رفض التمديد.» | as approve |

Anyone else: **403**. Requesting tells the reviewer
(`task.extension_requested`); deciding tells the assignee
(`task.extension_decided`, with the outcome). The assigner can never move the
date unasked.

### 22.8 Comments and files

```
GET  /api/tasks/{task}/comments?page=&per_page=
POST /api/tasks/{task}/comments                                  multipart: body, attachments[]
GET  /api/tasks/{task}/attachments/{attachment}
```

- **Read**: anyone who sees the task; oldest first, 50 a page by default.
  Each `{id, author (stub), body, attachments[] (with download_url), created_at}`.
- **Write**: the assigner, the assignee, the collaborators and the current
  reviewer — **not** a manager above (403). Open on done and cancelled tasks,
  and on locked ones (Q13). **201** «تمت إضافة التعليق.»; «اكتب التعليق.» ·
  «التعليق لا يزيد على 5000 حرف.» and the files of §22.3. Comments are never
  edited or deleted. Every other party is told (`task.commented`, the comment's
  first 100 characters).
- **A file** — the task's, a submission's, a comment's, or **its series'**
  when the task is an occurrence of one (§22.11) — streams to anyone who sees
  the task. A file that is not this task's: **404**.

### 22.9 Notifications and the daily run

| Type | Label | To | Body | `reference` |
|---|---|---|---|---|
| `task.assigned` | أُسندت إليك مهمة | the assignee | the title — الموعد {due} | the task (`task`) |
| `task.collaborator_added` | أُضفت متعاوناً في مهمة | the new collaborators | the title | the task |
| `task.cancelled` | تم إلغاء المهمة | the assignee, the collaborators | the title — السبب: … | the task |
| `task.submitted` | مهمة بانتظار مراجعتك | the reviewer | the title | the task |
| `task.accepted` | تم اعتماد المهمة | the assignee | the title | the task |
| `task.returned` | أُعيدت إليك المهمة | the assignee | the title — السبب: … | the task |
| `task.extension_requested` | طلب تمديد موعد مهمة | the reviewer | the title | the task |
| `task.extension_decided` | تم البت في طلب التمديد | the assignee | the title — the outcome | the task |
| `task.commented` | تعليق جديد على مهمة | every other party | the title: the comment's start | the task |
| `task.due_tomorrow` | موعد مهمة غداً | the assignee | the title | the task |
| `task.overdue_digest` | مهام متأخرة | the assignee | «لديك {N} مهام متأخرة.» | **none** — open `GET /api/tasks?view=mine` |
| `task.review_passed` | انتقلت إليك مراجعة مهمة | the new reviewer | the title | the task |
| `task.series_stopped` | توقفت مهمة متكررة | the series' assigner | the title — the reason («انتهت خدمة المنفّذ» or «لم يعد المُسند مديراً للمنفّذ») | the series (`task_series`) — open `GET /api/tasks/series/{reference.id}` |

A tap on a task notification opens `GET /api/tasks/{reference.id}`.

**`tasks:daily-reminders`**, every day at **08:00 company time**:

- To every assignee who **works today** (no day off, holiday or leave):
  one `task.due_tomorrow` per new or in-progress task whose effective due date
  is **their next working day** (on Thursday the office hears of Saturday's),
  and one `task.overdue_digest` when they have overdue tasks. Nothing on a day
  off.
- Whatever the day: every open task whose reviewer has changed since it was
  last known (the assigner, or the last `review_passed`) gets a
  `review_passed` event and tells the new reviewer, **once**.

It prints `due_tomorrow: N, overdue: N, review_passed: N`.

### 22.10 Decisions of this piece

| # | Decision |
|---|---|
| D1 | A new task's due date is today or later. |
| D2 | Assignees and collaborators are active employees with an active account. |
| D3 | Accepting while an extension is pending is refused, so the extension is never lost to a fast accept. |
| D4 | A reviewer to whom review has passed may comment and is told of comments. |
| D5 | The reviewer change is noticed by the 08:00 run: a `review_passed` event and `task.review_passed`, once per change. |
| D6 | Overdue is new or in progress past the effective due date; a submitted task never is. |
| D7 | `task.due_tomorrow` is for the person's **next working day**. |
| D8 | The reviewer's queue is `GET /api/tasks?view=to_review`. |
| D9 | Comments stay open on done and cancelled tasks — and, since piece 4 (Q13), on locked ones. |
| D10 | Tasks are not under the model audit; `task_events` is their record, and the request audit logs every call. The audit trail labels `task` «مهمة», `task_submission` «رفع مهمة», `task_comment` «تعليق على مهمة»; reading them needs `auth.audit.view`. |

**Deploy notes (piece 2).** `php artisan migrate` (six tables: `tasks`,
`task_submissions`, `task_extensions`, `task_collaborators`, `task_comments`,
`task_events`). No permission or seeder. The scheduler already runs
(`schedule:run` every minute); the 08:00 command joins it.

### 22.11 Recurring tasks — المهام المتكررة

A manager sets up a weekly or monthly task once (a **series**). Each
**occurrence** is then made by itself, ahead of its due date, as an ordinary
task: everything above applies to it unchanged (seen, submitted, reviewed,
extended, cancelled one by one). Daily recurrence does not exist.

**Who** (no permission; the org tree decides):

| Act | Who |
|---|---|
| Set one up | a unit's manager, for someone they may give a task to (§22.3) |
| See it | its assigner, a manager whose unit's subtree holds the series' unit, المدير العام. **The assignee sees the occurrences, not the series.** Anyone else: **403** «لا يمكنك الاطلاع على هذا التكرار.» |
| Edit it, its files | its assigner, while it is not stopped. Anyone else who sees it: **403** «لا تملك صلاحية هذا الإجراء على هذه المهمة.» |
| Stop it | its assigner or المدير العام |

A stopped series refuses every change: **422** «هذا التكرار متوقف.».

**The schedule.**

| Field | Rule | Message |
|---|---|---|
| `frequency` | `1` أسبوعية · `2` شهرية | «التكرار أسبوعي أو شهري فقط.» |
| `weekday` | weekly only: `0` الأحد … `6` السبت | «حدد يوم الأسبوع.» · «يوم الأسبوع غير صالح.» · monthly: «لا يُحدد يوم الأسبوع لتكرار شهري.» |
| `day_of_month` | monthly only: `1`–`31`; in a shorter month, its last day (31 → 28 or 29 February, 30 April) | «حدد يوم الشهر.» · «يوم الشهر بين 1 و31.» · weekly: «لا يُحدد يوم الشهر لتكرار أسبوعي.» |
| `starts_on` | `YYYY-MM-DD`, today or later; never edited | «تاريخ البدء مطلوب.» · «لا يمكن أن يبدأ التكرار قبل اليوم.» · on edit: «لا يتغير تاريخ البدء.» |
| `ends_on` | optional; ≥ `starts_on` (on edit also ≥ today); null = no end | «تاريخ الانتهاء قبل تاريخ البدء.» · on edit: «لا يكون تاريخ الانتهاء قبل اليوم.» |

A due date on a day the assignee does not work is left as is: the effective
due date (§22.1) moves it.

**Generation.** An occurrence is made **6 days** before its due date (weekly)
or **7 days** before (monthly), by `tasks:generate-occurrences` every day at
**08:00 company time**, before the reminders, and **at once** when a series is
created or edited. It is the series' title, description, priority,
`requires_attachment` and collaborators at that moment, in the assignee's
current unit, given by the series' assigner; its `created` event has no actor
and `data.series_id`. The assignee gets `task.assigned` as for any task. Only
due dates from today on are made: days the command missed are passed over,
never made up. One occurrence per due date, however many runs.

**Every run, before making anything, each series that is not stopped or ended is checked:**

- The assignee deleted or منتهي الخدمة → the series **stops**, reason `assignee_left` «انتهت خدمة المنفّذ».
- The assigner deleted, or no longer managing a unit whose subtree holds the assignee's **current** unit → it **stops**, reason `assigner_cannot_assign` «لم يعد المُسند مديراً للمنفّذ». (An assigner منتهي الخدمة who still holds the post keeps it.)
- The assignee موقوف, or their account inactive → that occurrence is **skipped**, and the series goes on when they are back. Skipped dates are never made up.
- A collaborator no longer active with an account is left off that occurrence; the series keeps them.

A series that stops itself tells its assigner **once** (`task.series_stopped`,
§22.9). The command prints `generated: N, skipped: N, stopped: N`.

**Routes.**

```
GET    /api/tasks/series?view=&state=&assignee_id=&page=&per_page=
POST   /api/tasks/series                                      multipart
GET    /api/tasks/series/{series}
PATCH  /api/tasks/series/{series}                             JSON
POST   /api/tasks/series/{series}/stop
POST   /api/tasks/series/{series}/attachments                 multipart: attachments[]
DELETE /api/tasks/series/{series}/attachments/{attachment}
GET    /api/tasks/series/{series}/attachments/{attachment}
```

- **List**: newest first. `view` = `assigned_by_me` · `unit` (the caller's
  unit's subtree); omitted, everything the caller sees. `state` = `active` ·
  `stopped` · `ended` (not stopped, no date left before its end).
  «طريقة العرض غير صالحة.» · «الحالة غير صالحة.»
- **Create**: the fields of §22.3 without `due_date`, plus the schedule.
  `assignee_id` outside the caller's reach: **403** «لا يمكنك إسناد مهمة إلى
  هذا الموظف.». Collaborators and files as in §22.3; the files are stored
  **once on the series** and shown on every occurrence. **201** «تم إنشاء
  المهمة المتكررة.»
- **Edit**: any of `title`, `description`, `priority`, `requires_attachment`,
  `collaborator_ids` (replaces the list), `frequency` with its `weekday` or
  `day_of_month` (sent together: «حدد التكرار مع يوم الأسبوع أو يوم الشهر.»),
  `ends_on` (null clears). It changes the occurrences **not
  made yet**; those already made keep what they were given. A new weekday,
  day or frequency starts from the **next** week (Saturday–Friday) or month:
  never two occurrences in one period (Thursday made, moved to Friday → the
  next Friday, not tomorrow). `assignee_id`:
  «لا يتغير المنفّذ؛ أوقف التكرار وأنشئ غيره.». «تم تعديل المهمة المتكررة.»
- **Stop**: no reason. Its occurrences stay as they are (cancel any one of
  them as a task). «تم إيقاف المهمة المتكررة.»
- **Files**: add (at most 10 in all: «لا تزيد المرفقات على 10.») or remove one;
  either way «تم تحديث مرفقات المهمة المتكررة.» and the series. A removed file
  leaves every occurrence. A file that is not this series': **404**.

A series:

```json
{
  "id": 4,
  "title": "تقرير أسبوعي",
  "description": null,
  "priority": { "value": 2, "label": "عادية" },
  "requires_attachment": false,
  "assigner": { "id": 8, "full_name": "…", "employee_number": "…" },
  "assignee": { "id": 12, "full_name": "…", "employee_number": "…" },
  "department": { "id": 3, "name": "قسم أ-1" },
  "collaborators": [],
  "frequency": { "value": 1, "label": "أسبوعية" },
  "weekday": 4,
  "day_of_month": null,
  "starts_on": "2027-03-15",
  "ends_on": null,
  "last_generated_due": "2027-03-18",
  "next_due": "2027-03-25",
  "state": "active",
  "stopped_at": null,
  "stopped_by": null,
  "stop_reason": null,
  "occurrences_count": 1,
  "attachments": [
    { "id": 91, "original_name": "نموذج.pdf", "mime_type": "application/pdf", "size": 5120, "is_image": false, "download_url": "/api/tasks/series/4/attachments/91" }
  ],
  "abilities": { "can_edit": true, "can_stop": true },
  "created_at": "2027-03-15T09:00:00+03:00"
}
```

`stop_reason` is `{value, label}` when the series stopped itself, null when
someone stopped it (`stopped_by` then names them). `next_due` is null once
stopped or ended.

**An occurrence** carries `series_id` in its row, and on open
`"series": { "id": 4, "title": "تقرير أسبوعي", "frequency": { "value": 1, "label": "أسبوعية" }, "state": "active" }`
(null for a task given by hand). Its `attachments` list its own files, then
the series' — each downloads from `/api/tasks/{task}/attachments/{id}`.
`GET /api/tasks?series_id=` lists a series' occurrences.

**The owner's answers (2026-12-16).** Q8: a suspended assignee is skipped and
the series resumes. Q9: the series' files are stored once and shown on every
occurrence. Q10: the assignee never changes; stop the series and set up
another. Q11: generation at 08:00, before the reminders. Q12: a schedule edit
takes effect from the next week or month.

**Deploy notes (piece 3).** `php artisan migrate` (`task_series`, and
`tasks.series_id`). No permission or seeder. The audit trail labels
`task_series` «مهمة متكررة» (`auth.audit.view`). `tasks:generate-occurrences`
joins the scheduler at 08:00.

### 22.12 Task statistics — إحصائيات المهام

⚙️ **New 2026-12-17** (tasks piece 4). HR's view of the tasks (design §9.4,
T16.3): **counts and ratios** per employee and unit for a period — **never** a
title, description, comment or file. The monthly dashboard (P16) reads the
same. The evaluation reads the same numbers through its own service.

```
GET /api/tasks/statistics?from=2027-03-01&to=2027-03-31[&department_id=…][&employee_id=…]
GET /api/tasks/statistics?month=3&year=2027
```

**Who.** `tasks.statistics.view`, «عرض إحصائيات المهام» — **row-scoped**: a
company grant sees everyone; a unit grant its subtree; a managed grant the
units the caller manages. An employee is reached and placed by their
**current** unit, as in every HR report — someone who moved mid-period takes
the whole period with them (Q14). Seeded into no role. Without it: **403**.

**The query** — the attendance reports' rules:

| Parameter | |
|---|---|
| `from`, `to` | required (`Y-m-d`), `to` on or after `from`, **at most 92 days** (a quarter) |
| `month` (+ `year`, this year by default) | the whole month, when no range is given |
| `employee_id` / `employee_ids`, `department_id` / `department_ids` (with their subtrees), `search` | narrow the people; ids as an array or CSV |

Messages: «تاريخ البداية مطلوب.» · «تاريخ النهاية مطلوب.» · «تاريخ النهاية يجب
أن يكون بعد تاريخ البداية أو مساوياً له.» · «النطاق الزمني المحدد طويل جداً
(الحد الأقصى ٩٢ يوماً).» and the shared people messages of §14 (the attendance
reports).

**What counts** (design §9.1; the evaluation counts the same way):

- A task belongs to the period of its **effective due date** (§22.1) — or,
  once locked, the date it had at the lock. An approved period is closed: a
  task whose date later falls back into one (a holiday or an excuse removed)
  counts the day after the last approved date, in the next open period.
  ⚙️ 2026-12-31: one whose date falls between two periods of work of its assignee
  (§8.10) counts nowhere.
- `on_time`: done on or before it (dated at the accepted submission);
  `late`: done after it, even after the period; `not_done`: past its date and
  not done. `counted` = the three. `pending_review`: the not-done ones now
  awaiting review.
- `upcoming`: open and **not due yet** — not counted until its date passes
  (Q15; the due date itself is still a day to do it).
- `cancelled_excluded`: cancelled, out of every count. Deleted tasks are
  nowhere.
- A locked task keeps the result stored at the lock: done after it is
  `not_done`.
- `returns`, `extensions_approved`: over counted tasks.
- `on_time_rate` = (on_time + 0.5 × late) ÷ counted × 100, one decimal; null
  when nothing is counted. `applicable`: 3 counted or more — below that the
  evaluation marks the criterion «غير متاح للتقييم» (T4).

**Who is listed:** employees with a counted or upcoming task in the period
(Q16), departed ones included, by name. A **unit row** sums the employees whose
current unit is that unit itself; filter by `department_id` (with its subtree)
for a division's total, which `totals` then gives. Employees without a unit
come last, `department: null`.

```json
{
  "from": "2027-03-01", "to": "2027-03-14",
  "employees": [
    { "employee": { "id": 12, "full_name": "…", "employee_number": "1012" },
      "department": { "id": 7, "name": "قسم أ-1" },
      "counted": 4, "on_time": 2, "late": 1, "not_done": 1, "pending_review": 0,
      "upcoming": 0, "cancelled_excluded": 0, "returns": 1, "extensions_approved": 0,
      "on_time_rate": 62.5, "applicable": true }
  ],
  "units": [
    { "department": { "id": 7, "name": "قسم أ-1" }, "employees": 2,
      "counted": 5, "on_time": 3, "late": 1, "not_done": 1, "pending_review": 0,
      "upcoming": 0, "cancelled_excluded": 0, "returns": 1, "extensions_approved": 0,
      "on_time_rate": 70 }
  ],
  "totals": { "employees": 2, "counted": 5, "on_time": 3, "late": 1, "not_done": 1,
              "pending_review": 0, "upcoming": 0, "cancelled_excluded": 0,
              "returns": 1, "extensions_approved": 0, "on_time_rate": 70 }
}
```

**For the evaluation** (no route yet; it exposes them when built):
`TaskPerformance::summarise(ids, from, to)` gives the rows above per employee
(`ratio` 0–1, unrounded); `TaskPerformance::evidence(id, from, to)` lists the
counted tasks with due, effective and counted dates, returns and extensions;
`TaskLocks::lockThrough(id, to)` locks the counted tasks up to `to`, stores
the date each was counted by (`locked_due`) and its result (`locked_outcome`),
withdraws a pending extension (noted in the task's `locked` event), logs a
`locked` event, and records `to` as the employee's last approved date
(`task_lock_marks`).

**The owner's answers (2026-12-17).** Q13: a locked open task is still worked;
its result stays as at the lock; no cancel, delete or extension. Q14: the
current unit. Q15: not counted until due. Q16: only those with tasks.

**Deploy notes (piece 4).** `php artisan migrate` (`tasks.locked_due`,
`tasks.locked_outcome`, `task_lock_marks`), then
`php artisan db:seed --class=PermissionSeeder`, then give HR's role
`tasks.statistics.view` company-wide.

## 23. Performance — تقييم الأداء

⚙️ **New 2026-12-16** (evaluation piece 1, the foundation; design
`docs/superpowers/specs/2026-12-16-performance-evaluation-design.md`). HR sets
the weights and the rules by quarter, opens a quarter's **cycle**, sees what to
settle first, and **starts entry**, which creates one evaluation for each
person. ⚙️ **Since 2026-12-17** managers and HR **enter the scores** (piece 2,
§23.6–§23.10), and an evaluation goes through **review, verification and
approval** to the employee (piece 3, §23.11–§23.17). ⚙️ **Since 2026-12-18**
managers read the **reports** and the **monthly board** for their units (piece 4,
§23.18, §23.19).
Warning types, which the evaluation reads, are in [§8.4](#84-warnings--الإنذارات).

| Permission | Opens |
|---|---|
| `performance.cycles.manage` «إدارة دورات التقييم» | §23.1–§23.3 |
| `performance.templates.manage` «إدارة قوالب التقييم وقواعده» | §23.4, §23.5 |
| `performance.evaluations.score` «إدخال تقييم الموارد البشرية» | HR's part, §23.6–§23.8 |
| `performance.evaluations.view` «الاطلاع على تقييمات الأداء» | reading evaluations and plans, §23.12, §23.14 |
| `performance.reports.view` «الاطلاع على تقارير الأداء» | the reports and the monthly board beyond one's own units, §23.18, §23.19 |

The first two are **company-only**; the others take a scope. None is seeded into a
role. The manager's part follows position, not a permission, as reviewing,
verifying and approving do.

A quarter is always sent as `{ "year": 2027, "quarter": 1 }`: `year` 2026–2100,
`quarter` 1–4. Dates are company dates.

**Enums.**

| Cycle `status` | Label | | Evaluation status | Label |
|---|---|---|---|---|
| `1` | مفتوحة | | `1` | إدخال الدرجات |
| `2` | إدخال التقييمات | | `2` | مراجعة المدير الأعلى |
| `3` | مكتملة | | `3` | تحقق الموارد البشرية |
| | | | `4` | اعتماد المدير العام |
| | | | `5` | منشور |
| | | | `6` | لم يصدر تقييم |

Criteria, by number: `1` الالتزام بالدوام · `2` السلوك المهني · `3` المهام
والإنتاج · `4` جودة العمل · `5` الكفاءات الشخصية · `6` تقييم الموارد البشرية ·
`7` التعاون · `8` السلامة.

### 23.1 Cycles

| Method & path | Notes |
|---|---|
| `GET /api/performance/cycles` | Paginated, newest quarter first; no `progress` or `extensions` |
| `POST /api/performance/cycles` | 201 «تم فتح الدورة.» |
| `GET /api/performance/cycles/{cycle}` | With `progress` and `extensions` |
| `PATCH /api/performance/cycles/{cycle}` | «تم تعديل الدورة.» — its units only |
| `DELETE /api/performance/cycles/{cycle}` | «تم حذف الدورة.» — the quarter may then be opened again |
| `GET /api/performance/cycles/{cycle}/readiness` | §23.2 |
| `POST /api/performance/cycles/{cycle}/start` | §23.3 |
| `POST /api/performance/cycles/{cycle}/extensions` | §23.3 |

**Create:** `year`, `quarter` (required), `department_ids` (optional array of
live units). No units = **the whole company**; a chosen unit brings every unit
under it. **Update:** `department_ids` (required, `[]` = the whole company).

One cycle a quarter: **422** on `quarter` «توجد دورة لهذا الربع.». Once entry has
started, update and delete are **422** «بدأ إدخال هذه الدورة، فلا تُعدَّل ولا
تُحذف.». Before that, opening a future quarter is fine.

```json
{
  "id": 2, "year": 2026, "quarter": 3, "label": "الربع الثالث 2026",
  "starts_on": "2026-07-01", "ends_on": "2026-09-30",
  "status": 2, "status_label": "إدخال التقييمات",
  "units": [{ "id": 17, "name": "إدارة الموارد البشرية" }],
  "entry_started_at": "2026-12-16T11:18:42+03:00",
  "entry_due_on": "2026-12-26",
  "progress": {
    "total": 6,
    "by_status": { "1": 5, "2": 0, "3": 0, "4": 0, "5": 0, "6": 1 },
    "parts": { "manager": { "submitted": 2, "total": 5 }, "hr": { "submitted": 0, "total": 4 } },
    "divisions": [
      { "id": 17, "name": "إدارة الموارد البشرية", "due_on": "2027-01-10", "total": 6,
        "by_status": { "1": 5, "2": 0, "3": 0, "4": 0, "5": 0, "6": 1 },
        "parts": { "manager": { "submitted": 2, "total": 5 }, "hr": { "submitted": 0, "total": 4 } } }
    ]
  },
  "extensions": [
    { "id": 1, "division": { "id": 17, "name": "إدارة الموارد البشرية" }, "due_on": "2027-01-10",
      "reason": "إجازة مدير القسم", "created_at": "2026-12-16T11:18:42+03:00" }
  ]
}
```

`progress` is `null` until entry starts. It is **counts only**, never a name.
`parts` (⚙️ 2026-12-17) counts, of those in entry, how many are asked for each part
(§23.6) and how many have it in.
`divisions[].due_on` is that إدارة's own deadline, extensions included; those
with no unit come last, with `id` and `name` null. An extension's `division` is
null when it was for all.

### 23.2 Readiness — ما يجب تسويته

A **warning, never a gate**: `start` ignores it.

```json
{
  "over": true,
  "people": 6,
  "settle": {
    "missing_checkouts": [],
    "unclassified_warnings": [{ "employee": { "id": 14, "full_name": "ليلى أحمد", "employee_number": "700000004" }, "count": 1 }],
    "without_manager": [],
    "under_the_board": [],
    "without_scorer": [],
    "undated_departures": [],
    "departed_but_active": []
  },
  "vacant": { "general_manager": false, "hr_manager": false }
}
```

| Key | Meaning |
|---|---|
| `over` | the quarter has ended, so entry may start |
| `people` | how many the cycle covers |
| `missing_checkouts` | duties with no check-out, per employee (a guard's 72 hours count once) |
| `unclassified_warnings` | warnings of the quarter with no type (§8.4) |
| `without_manager` | no unit, or nobody above them: they will not be evaluated |
| `under_the_board` | filed under مجلس الإدارة while managing no unit: evaluated by المدير العام until HR files them properly |
| `without_scorer` | ⚙️ 2026-12-17: nobody may enter HR's part of theirs (§23.6): the one scorer themself, those a scorer manages, or those outside every scorer's scope. Give `performance.evaluations.score` to at least two people who manage nobody |
| `undated_departures` | منتهي الخدمة with no last day of work: in **no** cycle until HR dates it. The same list for every cycle |
| `departed_but_active` | still نشط or موقوف though their last day of work has passed (back at work, most likely): read as gone until HR clears the date. The same list for every cycle |
| `vacant` | nobody holds the post |

### 23.3 Starting entry, and extending it

`POST …/start` takes no body. It creates one evaluation for every person
employed on any day of the quarter — leavers included, المدير العام excepted —
with the unit they held on their last day in it, their evaluator, their
template's version and their days. **Later moves change none of it.**

- **The unit** is the one they **manage**, wherever they are filed (the managers
  of the إدارات are filed under مجلس الإدارة), unless their unit has changed since; else
  the unit of that day's posting.
- **The evaluator** is the nearest manager above them; مجلس الإدارة is never a step.
- **Not issued** at once (status `6`), the first that applies: suspended · no
  manager · worked less than the rules' `min_day_share` of their own scheduled
  days (leave and excuses subtract, unexcused absence does not; days before
  hiring count against it).
- ⚙️ **Someone who left and came back (2026-12-31, §8.10) has one evaluation**,
  over the days of both periods in the quarter. `employed_from` and `employed_to`
  are the first and last of them; the days between count as days before hiring do.

«بدأ إدخال التقييمات.» The entry deadline is today plus the rules' `entry_days`.
If nobody is to be evaluated the cycle is complete at once: «لا أحد يُقيَّم في هذه
الدورة، فاكتملت.».

**422:** «لا يبدأ التقييم قبل انتهاء الربع.» · «بدأ إدخال هذه الدورة من قبل.» ·
«لا موظفين في هذه الدورة.». It reads a quarter of attendance for everyone, so
allow it several seconds and disable the button meanwhile.

`POST …/extensions`: `department_id` (optional — an إدارة of the cycle, as
`progress.divisions[].id`; absent or null = all), `due_on` (`Y-m-d`, from today to 60
days ahead), `reason` (required, max 500). «تم تمديد المهلة.», and the whole cycle.
**422:** on `due_on` «التاريخ الجديد يجب أن يكون بعد المهلة الحالية.» or «لا تُمدَّد
المهلة إلى يوم مضى.» or «لا تُمدَّد المهلة أكثر من 60 يوماً من اليوم.»; on `department_id` «لا تقييمات لهذه الإدارة في الدورة.»;
«هذه الدورة ليست في مرحلة الإدخال.».

### 23.4 Templates — أوزان المعايير

A template is a name, the job titles it is for, and its weights **by quarter**.
A job title with no template takes the default, «القالب العام», which is seeded
with 15 / 10 / 30 / 15 / 10 / 5 / 5 / 10.

| Method & path | Body |
|---|---|
| `GET /api/performance/templates` | — (a bare list, the default first) |
| `POST /api/performance/templates` | `name`, `job_title_ids?`, `weights` |
| `PATCH /api/performance/templates/{template}` | `name?`, `job_title_ids?` |
| `DELETE /api/performance/templates/{template}` | — |
| `POST /api/performance/templates/{template}/versions` | `year`, `quarter`, `weights` |
| `PATCH /api/performance/templates/{template}/versions/{version}` | `weights` |
| `DELETE /api/performance/templates/{template}/versions/{version}` | — |

Every write but `DELETE` of a template answers with the whole template:

```json
{
  "id": 1, "name": "القالب العام", "is_default": true, "job_titles": [],
  "versions": [
    { "id": 1, "effective_from": "2000-01-01", "current": true, "editable": true,
      "weights": { "1": 15, "2": 10, "3": 30, "4": 15, "5": 10, "6": 5, "7": 5, "8": 10 } }
  ]
}
```

`weights` are keyed by criterion number: all eight, whole numbers, **summing to
100**; 0 leaves a criterion out. Versions come newest first. `current` is the one
in force today. `editable` is false once a cycle it may apply to has started
entry: writing it is then **422** «بدأ إدخال دورة تعتمد هذه القيم، فلا تُعدَّل. أضف
نسخة تسري من ربع لاحق.», and so is adding a version from such a quarter. A new
template's first version holds from 2000-01-01 and cannot be deleted.

**422:** «مجموع الأوزان يجب أن يساوي 100.» · «أدخل وزن كل معيار من المعايير
الثمانية.» · «يوجد قالب بهذا الاسم.» · «هذا المسمى في قالب آخر.» · «القالب العام
لكل مسمى ليس له قالب، فلا تُحدَّد له مسميات.» · «توجد نسخة تسري من هذا الربع.» ·
«لا تُحذف النسخة الأولى.» · «لا يُحذف القالب العام.» · «استُعمل هذا القالب في
تقييمات، فلا يُحذف.».

### 23.5 Rules — حدود الدرجات والمهل

One set for the company, by quarter, with the same `current`, `editable` and
closing rule as a template's versions. `GET|POST /api/performance/rules`,
`PATCH|DELETE /api/performance/rules/{version}`; POST takes `year`, `quarter` and
`rules`, PATCH `rules`. **Always send the whole object.**

```json
{
  "id": 1, "effective_from": "2000-01-01", "current": true, "editable": true,
  "rules": {
    "absences": { "5": 0, "4": 1, "3": 2, "2": 4 },
    "lateness": { "5": 2, "4": 5, "3": 9, "2": 15 },
    "tasks": { "5": 95, "4": 85, "3": 70, "2": 50 },
    "min_day_share": 60, "min_weight_share": 60,
    "entry_days": 10, "review_days": 5, "review_request_days": 7
  }
}
```

| Key | Meaning |
|---|---|
| `absences`, `lateness` | by score, the **most** days it allows (0–92); beyond the last scores 1. Each lower score allows more: «كل درجة أدنى تحتاج حداً أعلى من التي فوقها.» |
| `tasks` | by score, the **least** percent of tasks on time it needs (1–100); below the last scores 1. Each lower score needs less: «كل درجة أدنى تحتاج نسبة أقل من التي فوقها.» |
| `min_day_share` | percent of the employee's own scheduled days (1–100) |
| `min_weight_share` | percent of the weights that must be scored (1–100) |
| `entry_days`, `review_days`, `review_request_days` | deadlines in days (1–60) |

### 23.6 Entry — who enters what

⚙️ **New 2026-12-17** (evaluation piece 2; plan
`docs/superpowers/plans/2026-12-16-performance-entry.md`). An evaluation in entry
has two parts, named in every path as `manager` and `hr`:

| Part | Criteria | Entered by |
|---|---|---|
| `manager` | `2` (half of it), `3`, `4`, `5`, `7`, `8` | **by position, no permission**: the evaluator fixed at the start; once the deadline has passed, any manager above them as well |
| `hr` | `1`, `2` (the other half), `6` | `performance.evaluations.score` «إدخال تقييم الموارد البشرية», within the grant's scope |

- **HR's part is closed to every manager over the person**, at any level and
  whatever the date, even with the permission: they may come to enter the other.
- **Nobody enters their own evaluation, nor both parts of one.** A system
  administrator enters nothing by being one: an ordinary account needs the
  permission, or the position.
- **The evaluation of HR's manager has one part**, `manager`, with all eight
  criteria.
- A criterion whose weight is 0 is in neither part. A part left with none is not
  asked for.
- Neither part ever shows the other's scores, 02's included.
- **When both are in, the result and its band are stored** and the evaluation
  moves to its first step (§23.11).

### 23.7 A part — read, draft, submit

| Method & path | Notes |
|---|---|
| `GET /api/performance/evaluations/{evaluation}/parts/{part}` | to whoever may enter it, and whoever submitted it |
| `PUT /api/performance/evaluations/{evaluation}/parts/{part}` | save the draft, complete or not: «تم حفظ المسودة.» |
| `POST /api/performance/evaluations/{evaluation}/parts/{part}/submit` | no body: submits the saved draft. «تم رفع التقييم.» |
| `POST /api/performance/evaluations/submit-hr` | several of HR's parts at once |

The first three answer with the part:

```json
{
  "part": "manager",
  "submitted": false, "submitted_at": null, "submitted_by": null,
  "can_enter": true,
  "id": 31,
  "cycle": { "id": 2, "label": "الربع الثالث 2026" },
  "due_on": "2026-12-27", "late": false,
  "employee": { "id": 14, "full_name": "ليلى أحمد", "employee_number": "700000004" },
  "unit": { "id": 22, "name": "قسم الأداء" },
  "job_title": null,
  "employed_from": "2026-07-01", "employed_to": "2026-09-30",
  "criteria": [
    { "criterion": 3, "code": "03", "label": "المهام والإنتاج", "weight": 30,
      "applicable": true, "proposed": 4,
      "figures": { "counted": 16, "on_time": 15, "late": 0, "not_done": 1,
        "pending_review": 0, "ratio": 93.75 },
      "score": null, "not_available": false, "reason": null,
      "evidence": [] }
  ],
  "training_need": null,
  "notes": []
}
```

| Key | Meaning |
|---|---|
| `can_enter` | show the form; otherwise read only |
| `proposed` | the system's score for `1` and `3`, null for the others and when there is none. **Never filled in silently**: show it, and send it as `score` to confirm it |
| `applicable` | false = fewer than three tasks counted: stored «غير متاح» by the system, so show no field |
| `figures` | what `proposed` came from. For `1`: `absences`, `late`, `early`, `missing_checkouts`, `can_record` and `days`, on working days only, a list of `{date, kind, minutes}` with `kind` one of `absent`, `late`, `early`, `missing_checkout`. Once submitted, `proposed` and `figures` are those of that moment |
| `evidence` | `2`, `8`: the quarter's warnings of that criterion, `{type, issued_on, number}`; `6`: the documents sent to them, `{title, sent_at, status, status_label}`; `3`: their tasks, those awaiting a review first; `4`: the tasks returned to them. Empty for the rest |
| `training_need`, `notes` | in the `manager` part only; notes as §23.9, of this quarter, whoever wrote them |

**Draft.** Any of the part's criteria, by number; one not sent stays as it was.
`training_need` (manager's part only, max 1000) likewise.

```json
{ "scores": {
    "3": { "score": 4 },
    "4": { "score": 5, "reason": "أنجز المخططات دون إعادة" },
    "8": { "not_available": true, "reason": "عمل مكتبي" } },
  "training_need": "دورة في الحصر" }
```

`score` is a whole number 1–5, `reason` at most 1000 characters. Send `null` to
empty a field. There is one draft per part, shared by whoever may enter it: the
last save stands.

**Submit** checks the saved draft against the figures **as they are now** and
names every fault at once, **422** with `errors` by `scores.{criterion}`:

| Message | When |
|---|---|
| «أدخل درجة هذا المعيار أو اختر «غير متاح».» | nothing entered |
| «الدرجة تخالف المقترح (4)، فالسبب مطلوب.» | the score is not the proposal, with no reason. Also when the figures moved since the draft: read the part again |
| «صار المقترح (5) بعد حفظ المسودة. راجع الدرجة ثم احفظها من جديد.» | the score has a reason, but the proposal has moved since the draft was saved: show the part again and save that criterion |
| «السبب مطلوب لهذه الدرجة.» | 1, 2 or 5 with no proposal and no reason |
| «السبب مطلوب.» | «غير متاح» with no reason |
| «لا يُختار «غير متاح» لمعيار المهام.» | only the system says so, under three tasks |

Other refusals: **403** «لا يمكنك فتح هذا التقييم.»; **422** «رُفع هذا الجزء، فلا
يُعدَّل.» · «هذا التقييم ليس في مرحلة الإدخال.».

**HR's page.** `POST …/submit-hr` with `evaluation_ids` (1–50, distinct). Each is
judged on its own, so it is **200** even when some are refused: «رُفع 2 من 3.»

```json
{ "submitted": [31, 33],
  "refused": [{ "id": 32, "errors": { "scores.6": ["أدخل درجة هذا المعيار أو اختر «غير متاح»."] } }] }
```

A refusal that is not about one criterion is under `errors.evaluation`.

### 23.8 The lists — ما عليّ إدخاله

`GET /api/performance/evaluations?view=`, open to any account and empty for
whoever has nothing in it. Paginated, 25 a page, 50 at most.

| `view` | Holds |
|---|---|
| `to_enter` | the manager's parts the caller may enter, those passed up to them included |
| `hr_entry` | HR's parts the caller may enter |
| `awaiting_me` | ⚙️ what waits on the caller's decision, the oldest first (§23.11) |
| `unit` | ⚙️ the evaluations the caller may open (§23.12), the newest quarter first; also by `status` |

`state` is `open` (default) or `submitted`: what the caller submitted, and for
`hr_entry` every submitted one they could have entered. Filters: `cycle_id`,
`division_id` (as `progress.divisions[].id`), `search` (name or number).

A row is `{id, cycle, due_on, late, employee, unit, job_title, has_draft,
submitted_at, submitted_by}` as in §23.7 (⚙️ `submitted_by` since 2026-12-18:
who submitted the part, `{id, full_name, employee_number}` or null), and:

- `to_enter`: `passed_up`, true when the caller is not its evaluator;
- `hr_entry`: `scores`, HR's criteria as in the part's `criteria` but without
  `evidence` and without `figures.days`. The page can be filled as a grid: `PUT`
  each row's draft, then `submit-hr` the page.

**The lists' filters** (⚙️ 2026-12-18; `awaiting_me` and `unit` since 2026-12-27).
`GET /api/performance/evaluations/filters?view=`, any `view` above, open to any account, gives what that list can offer
this caller and nothing else: the cycles in which they have something in it (for
an entry list, as `state=open` and `state=submitted` read them), newest first, and those cycles' إدارات — of `cycle_id` when given. Someone with nothing
gets both empty, never a 403.

```json
{ "cycles": [{ "id": 2, "label": "الربع الثالث 2026", "status": 2, "status_label": "إدخال التقييمات" }],
  "divisions": [{ "id": 17, "name": "إدارة الموارد البشرية" }] }
```

### 23.9 Notes — الملاحظات المؤرخة

What a manager wrote of an employee during the quarter. Never edited, never
deleted, and **never shown to the employee**.

| Method & path | Notes |
|---|---|
| `POST /api/performance/notes` | 201 «تم حفظ الملاحظة.» |
| `GET /api/performance/notes?employee_id=` | newest first, paginated; `year` and `quarter` together, optional |
| `GET /api/performance/notes/{note}/attachments/{attachment}` | the file itself |
| `GET /api/performance/notes/people` | ⚙️ 2026-12-18: whom the caller may write of today — the people under them, **with or without an account**; a bare list of `{id, full_name, employee_number, department}`, whole, by name; `search` by name or number |

**Create** (`multipart/form-data` with files): `employee_id`, `body` (max 2000),
`noted_on` (`Y-m-d`), `attachments[]` (as a task's comment: 10 files, 20 MB each).

```json
{ "id": 5,
  "employee": { "id": 14, "full_name": "ليلى أحمد", "employee_number": "700000004" },
  "author": { "id": 9, "full_name": "سامر حسن", "employee_number": "700000002" },
  "body": "أنجز تقرير الموقع قبل موعده.", "noted_on": "2026-09-20",
  "created_at": "2026-12-17T10:12:00+03:00",
  "attachments": [{ "id": 8, "name": "محضر.pdf", "mime_type": "application/pdf", "size": 12288 }] }
```

- **Who writes:** any manager over a unit the employee was in during the quarter
  of `noted_on`, so a manager they have left may still write of that time.
  Otherwise **403** «لا يمكنك كتابة ملاحظة عن هذا الموظف.».
- **Who reads:** the managers over them now, everything; any other author, their
  own (an empty list if none). Whoever may read the manager's part reads that
  quarter's there, and may download their files. The employee: **403** «لا يمكنك الاطلاع على ملاحظات
  هذا الموظف.».
- **422:** on `noted_on` «لا تُكتب ملاحظة بتاريخ لم يأتِ.» or «لا تُكتب ملاحظة إلا
  عن هذا الربع أو الذي قبله.»; «رُفع تقييم هذا الربع، فلا تُضاف إليه ملاحظات.» once
  the manager's part of that quarter is submitted.

### 23.10 Notifications

One message a person with a count, naming nobody. Each carries the cycle
(`performance_cycle`) as its reference; open the list it counts. `performance:daily`
sends the dated ones at 08:00 company time, on the person's first working day.

| `type` | `type_label` | To | When | Open |
|---|---|---|---|---|
| `performance.entry_started` | بدأ إدخال التقييم | evaluators and HR's scorers | entry starts | `view=to_enter`, or `hr_entry` for a scorer |
| `performance.entry_due_soon` | اقتربت مهلة التقييم | those with parts missing | two days before the deadline | the same |
| `performance.entry_passed_up` | انتقل إليك إدخال تقييمات | the next manager up | the day after it | `view=to_enter` |
| `performance.hr_entry_late` | تقييمات الموارد البشرية متأخرة | HR's manager | every working day while any is late | the cycle's progress, if they hold `performance.cycles.manage` |

### 23.11 The route — review, verification, approval

⚙️ **New 2026-12-17** (evaluation piece 3; plan
`docs/superpowers/plans/2026-12-17-performance-route.md`). Once both parts are in,
an evaluation moves on by itself, and **no step needs a permission**:

| Status | Held by | Skipped when |
|---|---|---|
| `2` مراجعة المدير الأعلى | the first manager above whoever submitted the manager's part, never whoever submitted either part | that would be المدير العام, HR's manager or nobody |
| `3` تحقق الموارد البشرية | HR's manager | the post is vacant, or the evaluation is their own |
| `4` اعتماد المدير العام | المدير العام, by batch (§23.13) | — |

Who holds a step is read from the tree every time: a post that changes hands
takes what waits with it, and what a vacancy leaves with nobody moves on at 08:00.
**HR's manager's own evaluation** goes from entry straight to `4`.

| Method & path | Body | |
|---|---|---|
| `POST /api/performance/evaluations/{evaluation}/pass` | `reason?` | «تم اعتماد الخطوة.» |
| `POST /api/performance/evaluations/{evaluation}/return` | `parts`, `reason` | «أُعيد التقييم.» |

Both answer `{id, status, status_label}`: the status it **moved to**, which may be
two steps on.

- **Passing** is for `2` and `3`. At `4`: **422** «يُعتمد هذا التقييم مع دفعة
  إدارته.». Verifying one with too few weights scored ends it as «لم يصدر تقييم»,
  unless it was published before: then المدير العام closes it with the batch.
- **An overdue review** (the rules' `review_days` have passed) may be moved on by
  HR's manager too, with a `reason` (5–1000); without one, **422** on `reason`.
  `can.pass_needs_reason` says when. Send `reason` **only** then: with the review
  already made, **422** «تغيّرت حالة هذا التقييم منذ فتحته. افتحه من جديد.», so that
  a second press verifies nothing.
- **Returning** is open to whoever holds any of the three steps. `parts` is
  `["manager"]`, `["hr"]` or both; `reason` 5–1000. The part opens again with its
  scores as the draft, due the rules' `entry_days` from today (or the cycle's own
  deadline, if later); **a part not named stays submitted**. Once corrected it
  takes **every step again**. Whoever had submitted it may correct it, and whoever
  may enter it now.
- Anyone else: **403** «هذا التقييم لا ينتظر قرارك.».

**`view=awaiting_me`** (§23.8) is everything waiting on the caller but the batches.
A row is §23.7's heading (`id`, `cycle`, `due_on`, `late`, `employee`, `unit`,
`job_title`, …) with `since`, `result`, `band` and `step`:

| `step` | What to do |
|---|---|
| `review`, `verification` | pass or return |
| `late_review` | HR's manager: another's overdue review, to pass on with a reason |
| `review_request` | decide it (§23.15) |
| `review_confirm` | confirm it, or send it back (§23.15) |

### 23.12 One evaluation — and who sees what

`GET /api/performance/evaluations/{evaluation}`, cut to the caller:

| Who | Sees |
|---|---|
| المدير العام, HR's manager, `performance.evaluations.view` within its scope, whoever holds its step | `work` and `published` |
| every manager over the person it is about | `published`, once there is one, or that none was issued. While it is worked on again, `parts` and `history` too are as they were before. Never whoever took the post of a unit's manager after them, nor anyone under them today |
| the employee, **whatever they hold** | nothing here: **403**. Theirs is §23.15 |
| while it is in entry, those of the above who may come to enter a part of it (any manager over the person, its scorers), **even with the permission** | `withheld: true`: which parts are in, and no score, evidence, note or history. What was published before is still shown |

```json
{
  "id": 31, "cycle": { "id": 2, "label": "الربع الأول 2027" },
  "employee": { "id": 14, "full_name": "ليلى أحمد", "employee_number": "700000004" },
  "status": 3, "status_label": "تحقق الموارد البشرية", "not_issued_reason": null,
  "parts": {
    "manager": { "asked": true, "submitted": true, "submitted_at": "…", "submitted_by": { "id": 9, "…": "…" } },
    "hr": { "asked": true, "submitted": true, "submitted_at": "…", "submitted_by": { "id": 21, "…": "…" } }
  },
  "withheld": false,
  "work": {
    "unit": { "id": 22, "name": "قسم الأداء" }, "division": { "id": 17, "name": "…" }, "job_title": null,
    "employed_from": "2027-01-01", "employed_to": "2027-03-31",
    "scheduled_days": 77, "leave_days": 3, "work_share": "96.10",
    "evaluator": { "id": 9, "…": "…" },
    "submitted": { "manager": { "by": { "id": 9, "…": "…" }, "at": "…" }, "hr": { "by": { "id": 21, "…": "…" }, "at": "…" } },
    "training_need": "دورة في الحصر",
    "weights_scored": 100, "result": "82.5", "band": 2, "band_label": "جيد جداً",
    "rules": { "…": "§23.5" },
    "criteria": [
      { "criterion": 2, "code": "02", "label": "السلوك المهني", "weight": 10,
        "manager": { "proposed": null, "figures": null, "score": 4, "not_available": false, "reason": null, "entered_by": { "id": 9, "…": "…" } },
        "hr": { "proposed": null, "figures": null, "score": 5, "not_available": false, "reason": "…", "entered_by": { "id": 21, "…": "…" } } }
    ]
  },
  "published": null,
  "moved": [{ "criterion": 1, "proposed": 5, "figures": { "…": "§23.7" } }],
  "evidence": { "3": [ { "…": "§23.7" } ] },
  "notes": [],
  "history": [{ "type": 6, "label": "إعادة التقييم", "by": { "id": 9, "…": "…" }, "at": "…", "reason": "راجع درجة الجودة" }],
  "review_request": null,
  "can": { "pass": true, "pass_needs_reason": false, "return": true, "reopen": false, "decide_review": false, "confirm_review": false }
}
```

| Key | Meaning |
|---|---|
| `can` | the only guide to the buttons |
| `work` | what is on the route now; null to whoever sees only what is published, and once it is published. Only submitted parts are in it: a draft is its writer's |
| `published` | the version that stands, `{number, origin, approved_at, detail}`; `detail` is `work`'s shape **as it was approved**. Null when there is none. Both are filled while a published one is reopened |
| `moved` | at verification, to HR's manager: the proposals of `01` and `03` that would be different today. The stored ones stay unless the part is returned |
| `band` | `1` ممتاز (90 and over) · `2` جيد جداً (75) · `3` جيد (60) · `4` مقبول (50) · `5` خطة تحسين |
| `history` | what happened, who and why; never a score |

**`view=unit`** (§23.8) lists what the caller may open so: §23.7's heading with
`status`, `status_label`, `result` and `band`, those of the version that stands to
whoever sees only that. Filter by `status` as well.

### 23.13 المدير العام's batches — دفعات الإدارات

A batch is the evaluations of one إدارة waiting for approval. It is **ready** when
none of that إدارة's is before that step, leaving aside those المدير العام
returned and those reopened: these are `supplementary` and are approved as they
arrive. Everyone else: **403** «هذه الصفحة للمدير العام.».

| Method & path | |
|---|---|
| `GET /api/performance/batches` | a bare list, the ready first; `cycle_id` optional |
| `GET /api/performance/cycles/{cycle}/batches/{division}` | one, with its results |
| `POST /api/performance/cycles/{cycle}/batches/{division}/approve` | `{ "stamp": "…" }` → `{published, not_issued}`, «تم اعتماد 12 تقييماً.» |

```json
{
  "cycle": { "id": 2, "label": "الربع الأول 2027" }, "division": { "id": 17, "name": "…" },
  "ready": true, "waiting": 12, "pending": 0, "supplementary": 0,
  "stamp": "9f2c…",
  "bands": { "1": 2, "2": 6, "3": 3, "4": 0, "5": 1 },
  "previous_bands": { "1": 1, "2": 7, "3": 2, "4": 1, "5": 0 },
  "evaluations": [
    { "id": 31, "employee": { "…": "…" }, "unit": { "id": 22, "name": "…" }, "job_title": null,
      "result": "82.5", "band": 2, "will_be_issued": true, "supplementary": false, "previous_result": "78.0" }
  ]
}
```

The list's rows stop at `supplementary`. To take one out, open it and return it
(§23.11), then approve the rest.

- **Send the `stamp` of the batch as it was shown.** If anything in it changed
  meanwhile: **422** «تغيّرت الدفعة منذ فتحتها. راجعها ثم اعتمدها.» — show it again.
- `will_be_issued: false` is one with too few weights scored: the approval closes
  it as not issued.
- All of it or none. Each published one keeps a version, its quarter's tasks are
  locked, and a result under 50 opens an improvement plan.
- **422** «لم تكتمل هذه الدفعة بعد. بقي N.» · «لا تقييمات بانتظار اعتمادك في هذه
  الإدارة.» · on `stamp` «افتح الدفعة ثم اعتمدها.».

When every evaluation of a cycle is published or not issued, the cycle is مكتملة.

### 23.14 Improvement plans — خطط التحسين

A published result under 50 opens one, until the end of the quarter after the one
evaluated (or the one after that, if fewer than 30 days remain). It belongs to
whoever manages the employee **today** (a manager stands in the unit they manage,
wherever they are filed; the board's unit is no step), and its tasks are ordinary tasks (§22).

| Method & path | |
|---|---|
| `GET /api/performance/plans` | paginated; `state` = `open`, `empty` (open with no task) or `ended`; `search` |
| `GET /api/performance/plans/{plan}` | with `tasks` and `can_add_task` |
| `POST /api/performance/plans/{plan}/tasks` | §22.3's body **without `assignee_id`**; 201 «تم إسناد المهمة.», the task as §22.4 |

```json
{ "id": 4, "employee": { "…": "…" }, "unit": { "id": 22, "name": "…" },
  "cycle": { "id": 2, "label": "الربع الأول 2027" },
  "opened_on": "2027-04-25", "ends_on": "2027-06-30",
  "status": { "value": 1, "label": "مفتوحة" }, "tasks_count": 1,
  "tasks": [{ "id": 90, "title": "أرشفة العقود", "due_date": "2027-05-20", "status": 2, "status_label": "قيد التنفيذ", "outcome": "upcoming", "can_open": true }],
  "can_add_task": true }
```

`status.value`: `1` مفتوحة · `2` منتهية · `3` ملغاة (the result rose to 50 or more,
or was withdrawn; its tasks stay ordinary tasks).

- **Who reads:** the managers over the employee now, HR's manager, المدير العام,
  and `performance.evaluations.view` within its scope. Never the employee: **403**
  «لا يمكنك فتح هذه الخطة.».
- `tasks[].can_open` (⚙️ 2026-12-27): whether the caller may open the task (§22.4).
  HR's manager reads the plan, but not the tasks of a unit they are not over.
- **Who adds:** any manager who may give them a task. **422** on `due_date`
  «الموعد يجب أن يكون ضمن مدة الخطة (حتى 2027-06-30).» · «هذه الخطة ليست مفتوحة.».

### 23.15 The employee's own, and the review request

| Method & path | |
|---|---|
| `GET /api/me/evaluations` | a bare list, newest quarter first |
| `GET /api/me/evaluations/{evaluation}` | one; another's, or one not out yet, is **404** |
| `POST /api/me/evaluations/{evaluation}/acknowledge` | «تم تسجيل اطلاعك.» — a date, and it waives nothing |
| `POST /api/me/evaluations/{evaluation}/review-request` | `reason` (10–2000): «وصل طلبك.» |

All answer with the row:

```json
{ "id": 31, "cycle": { "id": 2, "label": "الربع الأول 2027" },
  "issued": true, "message": null,
  "result": "82.5", "band": 2, "band_label": "جيد جداً",
  "published_at": "2027-04-25T10:00:00+03:00", "acknowledged_at": null,
  "review": { "can_request": true, "until": "2027-05-02", "state": null, "changed": null } }
```

**Nothing else is ever told to the employee**: no score, reason, name, or that it is
being worked on again: a row not issued stays, and a review asked for meanwhile is
taken as usual, and waits for the result that replaces this one. `issued: false` carries `message` «لم يصدر تقييم عن هذا
الربع.», and `result`, `band`, `published_at` and `review` null. A new version is
acknowledged anew.

**Once an evaluation**, within the rules' `review_request_days` of its publication.
`review.state` is null, `open` or `closed`; `changed` says, once closed, whether the
result changed. **422** «طلبت مراجعة هذا التقييم من قبل.» · «انتهت مهلة طلب
المراجعة.».

**Deciding.** The manager above whoever submitted the manager's part, whoever that
is, decides; then HR's manager confirms. One decision is enough when they are the
same person, when the request is HR's manager's own, when that manager submitted the
manager's part, or when the post is vacant.

| Method & path | Body | |
|---|---|---|
| `POST …/evaluations/{evaluation}/review-request/decide` | `change`, `reason` (5–2000), `scores?` | «تم تسجيل القرار.» |
| `POST …/evaluations/{evaluation}/review-request/confirm` | — | «تم إغلاق الطلب.» |
| `POST …/evaluations/{evaluation}/review-request/send-back` | `note` (5–1000) | «أُعيد الطلب.» |

```json
{ "change": true, "reason": "الدليل مقنع",
  "scores": { "manager": { "4": { "score": 5, "reason": "محضر التسليم" } }, "hr": { "2": { "score": 4, "reason": "…" } } } }
```

They answer `{state, changed, result, band}`: the result as decided. `state` is `1`
بانتظار قرار المدير الأعلى, `2` بانتظار تأكيد مدير الموارد البشرية, `3` مغلق.
`scores` may give a score to a criterion marked «غير متاح», and never the reverse.
**The result never falls.** Nothing is published, or told, before it closes; then a
change is a new version.

**422:** «لم تتغيّر أي درجة.» · «طلب المراجعة لا يخفض النتيجة.» · on
`scores.{part}.{criterion}` «هذا المعيار ليس في هذا الجزء.» or «لا درجة لهذا المعيار:
المهام أقل من الحد.».

In §23.12, `review_request` holds all of it: `state`, `state_label`, `changed`,
`result`, `band`, `reason`, `requested_at`, `version`, `decision_reason`,
`decided_scores` (`{part, criterion, was, score, reason}`), `decided_by`,
`decided_at`, `sent_back_note`, `confirmed_by`, `closed_at`. It is null once the result
it led to is withdrawn.

### 23.16 Reopening — إعادة الفتح

`POST /api/performance/evaluations/{evaluation}/reopen` with `reason` (5–1000):
«أُعيد فتح التقييم.», `{id, status, status_label}`. The only other way to change what
was approved. **HR's manager**; المدير العام for that manager's own, and for all
while the post is vacant.

It goes through the whole route again from entry, with its scores as the draft, and
comes to المدير العام as `supplementary`. **Until it is approved everyone reads the
version before**, the employee included. The cycle stays مكتملة. If it then ends with
too few weights, المدير العام's approval **withdraws** the published result: nobody
reads it any more, and the employee is told their evaluation changed; a review they
had asked for meanwhile lapses, and their right to ask is whole again. If the person
becomes المدير العام meanwhile, the reopening ends and the approved result stands.

One **not issued** is read again as on the day entry starts: unit, evaluator, days.
One published keeps its unit and evaluator, and takes the days as they are now.

**422:** «هذا التقييم ما زال في مساره.» · «أغلق طلب المراجعة أولاً.» · «ما زال السبب
قائماً: أيام العمل أقل من الحد الأدنى.» (or the other reasons of §23.3) · «لم يعد هذا
الموظف ضمن هذه الدورة.».

### 23.17 The route's notifications, and the daily run

None carries a result. The reference is the evaluation (`performance_evaluation`)
but where said.

| `type` | `type_label` | To | When | Open |
|---|---|---|---|---|
| `performance.returned` | أُعيد إليك تقييم | whoever had submitted the part, once if both were theirs | returned, with the reason | the part (§23.7) |
| `performance.awaiting_decision` | تقييمات تنتظر قرارك | whoever holds a step or a request, and المدير العام for ready batches | **one digest** on each of their working days while any waits: «العدد: N.». No reference | `view=awaiting_me`; المدير العام's batches |
| `performance.published` | صدر تقييمك | the employee, unless they have left | first published, published again, or withdrawn | `GET /api/me/evaluations/{id}` |
| `performance.review_requested` | طلب مراجعة تقييم | who decides it | asked, or sent back | §23.12 |
| `performance.review_decided` | انتهت مراجعة التقييم | the employee, and whoever submitted the manager's part | closed | the employee: their own row; the other: §23.12 |
| `performance.plan_opened` | خطة تحسين | the employee's manager | opened, then weekly while it has no task. Reference: the plan (`performance_improvement_plan`) | §23.14 |

A result a review changes sends `review_decided` only. `performance:daily` (08:00
company time), in order: moves on what a vacancy left with nobody, closes the review
requests nobody is left to confirm, ends the plans past their day, then sends entry's
reminders (§23.10), the digest and the empty plans'.

### 23.18 Reports — التقارير

⚙️ **New 2026-12-18.** `GET /api/performance/reports/{report}`, on screen only:
nothing is exported. **Results come only from approved versions**: what is
worked on again (§23.16) is read as it was approved until approved anew, and the
attendance and task figures are those **kept with the result**, not attendance
or tasks today. A quarter's report places each person by **their unit at the
quarter's closing** (the unit stored on the evaluation), dissolved units by their
name.

**Who reads whom.** المدير العام and HR's manager: everyone. A manager: those
they are over, by the rule that opens an evaluation (§23.12) — never whoever held
their post before them, nor anyone over them today. `performance.reports.view`
adds everyone evaluated in its scope. The administrator's bypass reads everything.
**Nobody reads their own** evaluation in a report, in a row or in a total, whatever
they hold: two readers may see different totals for one unit. Whoever reaches
nobody: **403** «لا يمكنك الاطلاع على تقارير الأداء.».

**A row is one of three.** `issued` (a result stands), `not_issued` (closed as not
issued, or reopened with nothing standing; with its reason) and `pending` (on the
route, nothing approved yet): pending ones are **counted, never shown**.

| `report` | Query | Answers |
|---|---|---|
| `individual` | `year`, `employee_id` (required), `quarter` | the employee's quarters, criterion by criterion, with attendance and tasks; the annual result for a whole year |
| `periods` | `from_year`, `to_year` (at most five years), and **one** of `employee_id`, `department_id` | each quarter's average, and each year's average of the annual results |
| `units` | `year`, `quarter`, `department_id`, `employee_id` | each unit, its own people and its subtree side by side |
| `company` | the same | everyone reached, totalled; the not-issued reasons; each إدارة at closing |
| `top` | the same | band ممتاز: for a quarter by its result, for a year by the annual result; best first |
| `attendance` | the same | the attendance each result was read from: per person (a year summed), per unit, in total |
| `tasks` | the same | the tasks each result was read from, with `on_time_rate` (%) |
| `training` | the same | the training needs entered, by unit |

`year` is 2026–2100 and `quarter` 1–4; with no `quarter` the whole year is read.
`department_id` takes the unit and its subtree (today's tree); a filter only
narrows what the caller reaches. `individual` and `periods` for an employee the
caller reaches in no quarter, or for themselves: **403** «لا يمكنك الاطلاع على
تقارير هذا الموظف.». An unknown report: **404**.

Every answer starts `{ "report": "units", "period": { "year": 2027, "quarter": 1, "label": "الربع الأول 2027" } }`
(`periods`: `{ "from_year": 2027, "to_year": 2028 }`).

**The annual result** is the average of the year's published quarters, one
decimal, half up, with the same bands, always beside how many quarters it is of
(`quarters`). It is over the quarters **the reader reaches**: someone who moved
mid-year has, for a reader of their old unit only, the annual result of the
quarters spent there, which `quarters` shows. The employee never reads it.

```json
// individual
{ "employee": { "id": 12, "full_name": "…", "employee_number": "…" },
  "quarters": [{ "year": 2027, "quarter": 1, "label": "الربع الأول 2027", "state": "issued",
    "result": "80.0", "band": 2, "band_label": "جيد جداً", "not_issued_reason": null,
    "unit": { "id": 4, "name": "…" },
    "criteria": [{ "criterion": 1, "label": "الالتزام بالدوام", "score": 4 }, { "criterion": 2, "label": "السلوك المهني", "score": 3.5 }],
    "attendance": { "scheduled_days": 77, "leave_days": 0, "absences": 2, "late": 0, "early": 0, "missing_checkouts": 0 },
    "tasks": { "counted": 4, "on_time": 4, "late": 0, "not_done": 0, "on_time_rate": 100 },
    "training_need": null }],
  "annual": { "result": "70.0", "band": 3, "band_label": "جيد", "quarters": 2 } }
```

A criterion's `score` is its final score as the result reads it: two parties'
average, «غير متاح» left out, `null` if nobody scored it. Reasons for scores are
not in reports: they stay in the evaluation itself (§23.12). `not_issued_reason`
is `{ "value": 3, "label": "أيام العمل أقل من الحد الأدنى" }` or `null`.

**A summary** — each unit's `own` and `subtree`, the company's `totals` and each
division — is:

```json
{ "evaluated": 9, "issued": 2, "pending": 6,
  "not_issued": { "1": 0, "2": 0, "3": 1, "4": 0 },
  "average": "90.0",
  "bands": { "1": 1, "2": 1, "3": 0, "4": 0, "5": 0 },
  "criteria": { "1": "4.00", "2": "3.50", "3": null, "4": "4.00", "5": "4.00", "6": "4.00", "7": "4.00", "8": "4.00" } }
```

`not_issued` is by reason value, `bands` by band value, `criteria` by criterion
number (averages, two decimals). For a whole year `evaluated`, `issued` and
`pending` count person-quarters, while `average` and `bands` are of each person's
annual result.

| Report | Body |
|---|---|
| `periods` | `employee` or `unit`; `quarters: [{year, quarter, label, issued, not_issued, average}]`, only quarters with something closed; `years: [{year, people, average}]` |
| `units` | `units: [{unit: {id, name, parent_id, dissolved}, own, subtree}]`, by depth then name. The tree starts where the reached people's units meet, or at the unit the reader manages if that is above |
| `company` | `totals`; `reasons: [{value, label, count}]`; `divisions: [{division: {id, name}, …summary}]` |
| `top` | `people: [{employee, unit, result, band, band_label}]`, and for a year `quarters` too |
| `attendance` | results scored on attendance only. `people: [{employee, unit, quarters, attendance}]`; `units: [{unit, people, attendance}]`; `totals: {people, …attendance}` |
| `tasks` | the same with `tasks: {counted, on_time, late, not_done, on_time_rate}` |
| `training` | `count`; `units: [{unit, people: [{employee, quarter, label, training_need}]}]` |

**What the pickers offer** (⚙️ 2026-12-28). `GET /api/performance/reports/filters`
answers what this reader may narrow the reports to, by the same reach:

```json
{ "quarters": [{ "year": 2027, "quarter": 1, "label": "الربع الأول 2027", "closed": true }],
  "units": [{ "id": 4, "name": "…", "parent_id": 2, "dissolved": false }],
  "people": [{ "id": 12, "full_name": "…", "employee_number": "…" }] }
```

`quarters` are those with an evaluation the caller reaches, newest first; `closed`
when at least one of them is issued or not issued. `units` are those `units` would
list with no filter over every quarter, by depth then name. `people` are by name,
departed ones too, and never the caller. Refused as the reports are; a manager
who reaches nobody yet gets **empty lists, not a 403**.

### 23.19 The monthly board — لوحة الشهر

⚙️ **New 2026-12-18.** `GET /api/performance/monthly?month=2027-03`, with
`department_id` and `employee_id` to narrow it. Per employee for one month:
**attendance as criterion 01 counts it, and tasks as criterion 03 counts them,
read live, with no score** and nothing proposed: it is not an evaluation.

Readers as §23.18, but by the unit each is in **today** (a manager by the unit they
manage), and never oneself. Everyone employed any day of the month is on it,
leavers included, each over **their own days**: from their hire, to their last
day, and ⚙️ nothing of the days between two periods of work (§8.10). Attendance runs to today (`counted_to`); tasks over the whole month, so
those still to come show as `upcoming`. A month not yet begun: **422**
`errors.month` «لا تُعرض لوحة شهر لم يبدأ.».

```json
{ "month": "2027-03", "counted_to": "2027-03-31",
  "people": [{ "employee": { "id": 12, "full_name": "…", "employee_number": "…" },
    "unit": { "id": 4, "name": "…" }, "from": "2027-03-01", "to": "2027-03-31",
    "attendance": { "scheduled_days": 27, "leave_days": 0, "absences": 1, "late": 1, "early": 0, "missing_checkouts": 0 },
    "tasks": { "counted": 1, "on_time": 1, "late": 0, "not_done": 0, "upcoming": 0 } }],
  "totals": { "people": 2, "scheduled_days": 54, "leave_days": 0, "absences": 28, "late": 1, "early": 0, "missing_checkouts": 0,
    "tasks_counted": 1, "tasks_on_time": 1, "tasks_late": 0, "tasks_not_done": 0, "tasks_upcoming": 0 } }
```

`scheduled_days` are the working days owed in their span, `leave_days` those on
leave or excused. Someone deleted, or ended with no last day, is not on it: a
deletion proves no departure. As criterion 01 counts them, an unexcused absence of a guard's
duty counts three, and `missing_checkouts` counts an uncorrected missing check-out
once a duty.

⚙️ 2026-12-28. `GET /api/performance/monthly/filters` answers `{ "units": […] }`, in
the shape of §23.18: the units the caller reaches someone in, by where each is
placed **today**, and those above up to where they meet. Someone on no month from
January 2026 to this one brings no unit. Refused as the board is.

---

## 24. Administrative requests — الطلبات الإدارية

⚙️ **New 2026-12-31** (design `docs/superpowers/specs/2026-12-31-administrative-requests-design.md`).
An employee asks HR for something, whoever decides it answers, and an approved
change of data reaches the record by itself. Two types are built in, تعديل بيانات and
طلب عام; HR adds others (§24.6). **شهادة عمل and الاستقالة are not built yet** and are
not offered.

**Deciding, refusing, withdrawing and reassigning are the approvals' own** (§15),
through `approval.id` and `approval.current_step_id`. The employee is told the
outcome (`request.approved`, `request.rejected`, §6), and nothing at a step that is
not the last.

**Who decides.** The type says who, in order. A step that would be the requester's own
is skipped; when that would leave nobody, المدير العام decides, and for المدير العام the HR
manager. So the HR manager's change of data goes to المدير العام.

**Who reads one:** whoever sent it, whoever holds a step on it (decided steps
included), and `hr.requests.view` over the unit the employee is in **today**.
`approvals.view` alone does not show them (§15.7).

| State | |
|---|---|
| `1` | قيد الاعتماد |
| `2` | معتمد |
| `3` | مرفوض |
| `4` | مسحوب — taken back by whoever sent it, or closed because their service ended (§8.10) |

### 24.1 What I may ask for

```
GET /api/me/requests/types
```

Any account with an employee; **403** without one. The built-in types first, then
HR's by name.

```json
[
  { "id": 1, "key": "data_change", "name": "تعديل بيانات", "description": null,
    "attachment": { "value": 2, "label": "اختياري" }, "form": "data_change", "waiting": false,
    "current": { "phone": "0933000111", "phone_secondary": null, "residence_governorate": null, "address": "دمشق",
                 "marital_status": 1, "wives_count": 0, "sons_count": 0, "daughters_count": 0 },
    "options": { "governorates": [{ "value": 1, "label": "دمشق" }], "marital_statuses": [{ "value": 1, "label": "عازب" }] } },
  { "id": 2, "key": "general", "name": "طلب عام", "description": null,
    "attachment": { "value": 2, "label": "اختياري" }, "form": "text", "waiting": false }
]
```

- `form`: `text` asks for a text; `data_change` for the eight fields of `current`,
  with `options` for the two that are chosen. Only that form has the last two keys.
- `description` is HR's explanation, for above the form.
- `attachment`: `1` none, `2` optional, `3` required.
- `waiting`: one of this type is still undecided, and a second would be refused. It is
  always `false` for a type that may be asked any number of times. More types come with
  later versions: **show a type whose `form` you do not know as not available**.

### 24.2 Send one

```
POST /api/me/requests        (multipart when there are files)
```

| Field | Rules |
|---|---|
| `type_id` | required; one that §24.1 offers |
| `text` | `text`: required, ≤ 2000. `data_change`: optional, the employee's note |
| `changes[…]` | `data_change` only, and required: any of the eight fields, by the employee form's rules (§8.1) |
| `attachments[]` | by the type; at most 5, each a PDF, JPG or PNG of at most 10 MB, as leave's |

**201** → `{ "data": { "id": 1 }, "message": "أُرسل طلبك." }`

**In a data change,** the whole form may be sent back: only what differs from the
record is kept. An empty text clears a phone or the address. When the marital status
becomes other than متزوج, `wives_count` goes to 0 with it, unasked. The email is not among
the fields; it is the account's.

**422** on the field: `type_id` «هذا النوع من الطلبات غير متاح الآن.» (off, deleted, or not for
this person) · `text` «اكتب طلبك.» · `changes` «لم تغيّر شيئاً.», «لا يمكن طلب تغيير هذه البيانات من
هنا.», «عدد الزوجات يُحدَّد للموظف المتزوج فقط.» · `changes.phone` and the others, by their rules ·
`attachments` «هذا الطلب لا يقبل مرفقات.», «يجب إرفاق ملف.»

**422** with no field: «لا يمكن تنفيذ هذا الإجراء: الموظف ليس على رأس عمله.» · «لا يمكن تقديم الطلب:
منصب مدير «الموارد البشرية» شاغر.», «… المعتمد «…» ليس لديه حساب فعّال.», «… الوحدة المحددة لم تعد
موجودة.» — somebody it goes to is missing: show the message.

**409** «لديك طلب من هذا النوع بانتظار القرار.» for a second change of data.

### 24.3 Mine

```
GET /api/me/requests        ?state=pending|approved|rejected|withdrawn
```

Mine, newest first, paginated, **every state by default**; each row is the full
request of §24.4.

### 24.4 One request, and its files

```
GET /api/requests/{request}
GET /api/requests/{request}/attachments/{attachment}
```

```json
{
  "id": 1,
  "type": { "id": 1, "key": "data_change", "name": "تعديل بيانات" },
  "state": { "value": 1, "label": "قيد الاعتماد" },
  "employee": { "id": 4, "full_name": "…", "employee_number": "700000004" },
  "text": null,
  "changes": [
    { "field": "phone", "label": "الهاتف",
      "from": { "value": "0933000111", "label": "0933000111" },
      "to": { "value": "0944000111", "label": "0944000111" },
      "now": { "value": "0933000111", "label": "0933000111" }, "moved": false }
  ],
  "attachments": [{ "id": 7, "name": "قيد.pdf", "mime_type": "application/pdf", "size": 10240, "created_at": "2026-12-31T11:34:09+03:00" }],
  "approval": { "…": "§15.1" },
  "sent_at": "2026-12-31T11:34:09+03:00", "decided_at": null,
  "can": { "decide": true, "withdraw": false }
}
```

- `type.name` is what it was called when this was sent. `type.key` is `null` for one HR
  added.
- `changes` is `null` for any other type. `from` is the record when it was sent, `now` as
  it is while the request waits; **`moved`** says HR changed it in between: show both to the
  approver. Once decided, `now` and `moved` are `null`. An empty value is
  `{ "value": null, "label": null }`.
- Draw the buttons from `can`. Reading a request gives no right to decide it.

**On approval of a data change** those fields alone are written, whatever the
approver's permissions. If the record has moved so that the result would break a rule,
approving is **422** with the rule's words («عدد الزوجات يُحدَّد للموظف المتزوج فقط.»), and nothing is
decided: refuse it, or correct the record first.

**A file** streams to whoever reads the request; one of another request is **404**.
**403** to anyone else; `out_of_scope` «هذا الطلب لموظف خارج نطاق صلاحياتك.» for a holder of
`hr.requests.view` over other units.

### 24.5 The page — HR's

```
GET /api/requests        (hr.requests.view, within its units)
```

`state` (`pending` when not sent), `type_id`, `department_id` (with the units under
it), `search` (name or number), ⚙️ `with_hr` (2027-01-02: those whose turn is HR's manager's,
as §15.7; `counts` obeys it), `page`, `per_page`. The waiting ones are oldest first, the
others newest first. The caller's own are there as any other.

```json
{
  "data": [{
    "id": 1, "type": { "id": 1, "key": "data_change", "name": "تعديل بيانات" },
    "state": { "value": 1, "label": "قيد الاعتماد" },
    "employee": { "id": 4, "full_name": "…", "employee_number": "700000004" },
    "summary": "الهاتف", "waiting_with": ["اويس ماهر الماجد"],
    "sent_at": "2026-12-31T11:34:09+03:00", "decided_at": null
  }],
  "meta": { "…": "§1" },
  "counts": { "pending": 2, "approved": 0, "rejected": 0, "withdrawn": 0 },
  "types": [{ "id": 1, "name": "تعديل بيانات" }, { "id": 2, "name": "طلب عام" }]
}
```

- `summary` is the names of the fields asked for, or the first 80 characters of the text.
- `waiting_with` is whose turn it is; empty once decided.
- `counts` obeys every filter but `state`. `types` is for the filter: those switched off
  too.

### 24.6 The types — `hr.requests.types.manage`

Company-wide only: a grant over one unit does not count.

```
GET    /api/requests/types
POST   /api/requests/types
PATCH  /api/requests/types/{type}
DELETE /api/requests/types/{type}
```

```json
{
  "id": 3, "key": null, "name": "طلب مفتاح", "description": null,
  "route": [
    { "kind": "unit", "unit": { "id": 3, "name": "المشاريع" }, "label": "مدير المشاريع" },
    { "kind": "hr", "unit": null, "label": "مدير الموارد البشرية" }
  ],
  "attachment": { "value": 1, "label": "بلا مرفقات" },
  "is_active": true, "built_in": false, "used": false, "problem": null
}
```

| Field | Rules |
|---|---|
| `name` | required, ≤ 100, not another live type's: «يوجد نوع طلب بهذا الاسم.» |
| `description` | ≤ 500, or `null` |
| `route` | required, one to three in order: `"manager"`, `"hr"` or `{ "unit": 3 }`. It is **sent** in this short form and read in the long one |
| `attachment` | required: `1`, `2` or `3` |
| `is_active` | `true` when not sent |

**422** on `route`: «ثلاثة معتمدين على الأكثر.» · «المعتمد غير معروف.» · «المعتمد نفسه مذكور
مرتين.» · «الوحدة المحددة غير موجودة.»

- **What was sent already keeps its name and its approvers,** whatever is changed.
- `problem`: a unit it asks, HR's included, is gone or has no manager, so nobody can send
  it: «الوحدة لم تعد موجودة.» or «لا مدير لوحدة «…».» A manager **without an active account** is
  not shown here; sending is refused all the same (§24.2).
- **A built-in one:** `description` and `is_active` only; any other field is **422** on it, «لا
  يتغيّر في الأنواع الأساسية إلا الشرح والتفعيل.», and nothing is saved. Deleting it: **422** «لا يُحذف
  نوع أساسي.»
- **Deleting one that was used** switches it off instead: **200** with the type, «نوع الطلب
  مستخدم، فأُوقف بدلاً من حذفه.» Otherwise **200** «حُذف نوع الطلب.», with no data.

## 25. Custody — العهد

⚙️ **New 2027-01-02** (design `docs/superpowers/specs/2027-01-02-custody-design.md`). What the
company hands to its people: one card per item, whoever has it, their signature for it, and what
was lost or damaged. Finance records it, the employee signs, and المدير العام alone approves taking
money for a loss. Nothing is taken from a salary yet: that is payroll's.

| Who | What |
|---|---|
| `custody.manage` — **company-wide only** | records and reads everything |
| `custody.view` — over the units granted | reads what is, or was, with the people of those units, by the unit each is in **today** |
| the employee | reads their own, signs and objects, with no permission (§25.8) |
| المدير العام | decides a deduction, with no permission (§25.7) |

**Nobody records anything about their own custody, the system administrator included:** **403**
«عهدتك يسجّلها شخص آخر.» So give `custody.manage` to two people at least.

**Money is dollars, as a string with two decimals** (`"120.00"`): show `$`. Send a number or a
string, above 0 and with at most two decimals. Every day is `YYYY-MM-DD` in company time, and none
may be after today.

⚠️ **For clients of §8.10:** `to_settle` counts custody since this version, and the handover list has
`custody`. A record closed before has no such key.

| `type` | | `state` of an item | | `status` of a handover | | `state` of a deduction | |
|---|---|---|---|---|---|---|---|
| `1` | حاسوب | `1` | مع موظف | `1` | بانتظار التوقيع | `1` | بانتظار المدير العام |
| `2` | هاتف | `2` | متاح | `2` | معترض عليها | `2` | معتمد |
| `3` | خط | `3` | مفقود | `3` | موقّعة | `3` | مرفوض |
| `4` | سيارة | `4` | خارج الاستعمال | `4` | أُعيدت | `4` | ملغى |
| `5` | مفاتيح | | | `5` | فُقدت | `5` | نُفّذ |
| `6` | عدّة | | | `6` | ملغاة | | |
| `7` | أخرى | | | | | | |

### 25.1 What the forms offer

```
GET /api/custody/options        (custody.manage or custody.view)
GET /api/custody/people         (custody.manage)
```

`options`: `types` (each with `number_label`, what its number is called: «رقم اللوحة» for a car),
`handing_conditions` (`1` جديد, `2` جيد, `3` فيه عيوب), `return_conditions` (`2`, `3`, `4` تالف),
`kinds` (`1` فُقدت, `2` تلفت), and `statement`, the sentence above the signature.

`people`: whom an item may be handed to, `search` by name or number, 20 a page. Only those على رأس
عملهم, never the caller, and no permission over employees is asked:

```json
{ "id": 2, "full_name": "…", "employee_number": "700000002", "department": { "id": 2, "name": "قسم المحاسبة" } }
```

### 25.2 The page

```
GET /api/custody?tab=unsigned&type=1&department_id=3&search=dell&page=1&per_page=15
GET /api/custody/export        the same query
```

| `tab` | What is in it |
|---|---|
| `with_employees` (when not sent) | everything in someone's hands |
| `unsigned` | of those, what is not signed for, objected to or not |
| `left` | of those, what is with someone منتهي الخدمة |
| `available`, `retired` | with nobody. Only for whoever reads the whole company: **403** «هذا التبويب لمن يرى عهد الشركة كلها.» |
| `lost` | with whoever lost it |
| `deductions` | what was lost or damaged and is not settled: nothing decided, a deduction waiting, or approved and not taken. The caller's own are never in it |

`department_id` includes the units under it, and leaves `available` and `retired` empty: what is with
nobody is in no unit. `search` reads the item's name and number, and the name and number of whoever
has it. The last handed over first; in `deductions`, the last day first.

```json
{
  "data": [{
    "id": 1, "type": { "value": 1, "label": "حاسوب" }, "name": "Dell 5420", "number": "7XK12",
    "value": "450.00", "state": { "value": 1, "label": "مع موظف" },
    "holder": { "id": 2, "full_name": "…", "employee_number": "700000002", "department": { "id": 2, "name": "قسم المحاسبة" } },
    "handover": { "id": 1, "status": { "value": 3, "label": "موقّعة" }, "handed_on": "2027-01-10",
                  "signed_at": "2027-01-10T09:00:00+03:00", "objection": null }
  }],
  "meta": { "…": "§1" },
  "counts": { "with_employees": 1, "unsigned": 0, "left": 0, "available": 0, "lost": 0, "deductions": 1, "retired": 0 }
}
```

- `holder` and `handover` are `null` with nobody. For `lost` they are whoever lost it.
- `counts` obeys every filter but `tab`, and has **only the tabs the caller may open**.

**A row of `deductions`** is what happened, not an item:

```json
{
  "incident_id": 1, "kind": { "value": 2, "label": "تلفت" }, "happened_on": "2027-01-10", "value": "120.00",
  "settlement": "waiting",
  "employee": { "id": 2, "full_name": "…", "employee_number": "700000002", "department": { "id": 2, "name": "قسم المحاسبة" } },
  "item": { "id": 1, "type": { "value": 1, "label": "حاسوب" }, "name": "Dell 5420", "number": "7XK12" },
  "deduction": { "id": 1, "amount": "60.00", "state": { "value": 1, "label": "بانتظار المدير العام" } }
}
```

`settlement`: `undecided`, `waiting`, `approved`, `taken` or `waived` («بلا حسم»). The last two are not
in this tab. `deduction` is `null` while undecided; a refused or cancelled one leaves it undecided.

**The file** is one tab, all pages of it, as §8.12's: `العهد-مع-الموظفين-2027-01-10.xlsx`. Its audit row
does not carry how many rows it had.

### 25.3 A card

```
POST   /api/custody/items
PATCH  /api/custody/items/{item}              only what is sent
DELETE /api/custody/items/{item}
POST   /api/custody/items/{item}/retire       { "reason": "…" }
POST   /api/custody/items/{item}/restore
```

All need `custody.manage`.

| Field | Rule |
|---|---|
| `type` | required, `1`–`7` |
| `name` | required, at most 150 |
| `number` | optional, at most 100. Kept without spaces and in capitals, and no two items **of one type** share one |
| `value` | optional: what it is worth. Never shown to the employee |
| `note` | optional, at most 1000. Never shown to the employee |

**201** «أُضيف الغرض.»:

```json
{ "id": 1, "type": { "value": 1, "label": "حاسوب" }, "name": "Dell 5420", "number": "7XK12", "value": "450.00",
  "note": null, "state": { "value": 2, "label": "متاح" }, "retire_reason": null }
```

⚠️ **Correcting the type, name or number of something not signed for asks for the signature again**, and an
objection to it is cleared. What was signed stays as it read: the new name is the card's alone.

`state` is never sent. It follows from handing over, returning and losing; only `retire` and
`restore` set it. `restore` is for one خارج الاستعمال, and for one lost and **found**: what was
recorded of the loss, and any deduction, stay until they are cancelled on their own (§25.7).

| Refusal | |
|---|---|
| **409** «هذا الرقم مسجّل لـ«…».» | another item of that type has the number |
| **409** «هذا الغرض مع …. سجّل إعادته أولاً.» · «هذا الغرض مسجّل مفقوداً.» · «هذا الغرض خارج الاستعمال أصلاً.» | retiring one that is not available |
| **409** «هذا الغرض ليس مفقوداً ولا خارج الاستعمال.» | restoring any other |
| **409** «سُلّم هذا الغرض من قبل، فلا يُحذف. أخرجه من الاستعمال.» | deleting one that was ever handed over |
| **403** «عهدتك يسجّلها شخص آخر.» | the caller has it, or lost it |

### 25.4 An item, and an employee's custody

```
GET /api/custody/items/{item}                  custody.manage, or custody.view over someone who has or had it
GET /api/hr/employees/{employee}/custody       the same over the employee, or the employee themself
```

**An item** is its card (§25.3) and:

```json
{
  "current": {
    "id": 1,
    "item": { "id": 1, "type": { "value": 1, "label": "حاسوب" }, "name": "Dell 5420", "number": "7XK12" },
    "employee": { "id": 2, "full_name": "…", "employee_number": "700000002", "department": { "id": 2, "name": "قسم المحاسبة" } },
    "status": { "value": 3, "label": "موقّعة" }, "handed_on": "2027-01-10",
    "condition": { "value": 2, "label": "جيد" }, "defects": null, "extras": "الشاحن",
    "signed_at": "2027-01-10T09:00:00+03:00", "objection": null,
    "returned_on": null, "return_condition": null, "return_defects": null, "return_note": null,
    "cancel_reason": null, "recorded_at": "2027-01-10T09:00:00+03:00",
    "signed_text": { "statement": "استلمت ما يلي، وهو في عهدتي حتى أعيده.", "type": "حاسوب", "name": "Dell 5420",
                     "number": "7XK12", "condition": "جيد", "defects": null, "extras": "الشاحن", "handed_on": "2027-01-10" },
    "recorded_by": { "id": 3, "full_name": "…", "employee_number": "700000003" },
    "incidents": [{
      "id": 1, "handover_id": 1, "kind": { "value": 2, "label": "تلفت" }, "happened_on": "2027-01-10",
      "details": "كُسرت الشاشة", "value": "120.00", "settlement": "waiting", "no_deduction_reason": null,
      "deductions": [{ "id": 1, "amount": "60.00", "state": { "value": 1, "label": "بانتظار المدير العام" },
                       "approved_at": null, "taken_on": null }],
      "recorded_at": "2027-01-10T09:00:00+03:00"
    }]
  },
  "handovers": [{ "…": "everyone who had it, in the same shape, the newest first; the current one is the first of them" }],
  "others": false,
  "can": { "edit": true, "hand_over": false, "take_back": true, "report": true, "retire": false, "restore": false, "delete": false }
}
```

- `handed_on: null` is **«قبل النظام»**: they had it before the system. Write that, not a dash.
- `current` is `null` when nobody has it, **or when whoever has it is outside the caller's units**: `state` still says
  «مع موظف» and `others` is `true`. Write that it is with someone outside their units, not that it is available.
- `others: true` says people outside the caller's units have or had it too. Who, is not said.
- Draw the buttons from `can`. Correcting and cancelling a handover are for one whose `status` is `1`
  or `2`; `can.report` is `true` for an item just returned as well, where only damage may
  be recorded.
- **403** «هذا الغرض خارج نطاق صلاحياتك.»

**An employee's** is `current` and `past`, lists in the same shape, and `can.manage`. **403** «عهد هذا الموظف
خارج نطاق صلاحياتك.» **One's own** leaves out Finance's words: no `return_note`, no `no_deduction_reason`, no
cancelled handover, no deduction that was never approved, and `settlement` is `null` until one is. The same
holds of an item's page, whose `note` is absent for whoever has it.

### 25.5 Handing over

```
POST  /api/custody/handovers
PATCH /api/custody/handovers/{handover}            until it is signed
POST  /api/custody/handovers/{handover}/cancel     { "reason": "…" }, until it is signed
```

```json
{
  "employee_id": 2, "handed_on": "2027-01-10",
  "items": [
    { "item_id": 1, "condition": 2, "extras": "الشاحن" },
    { "item": { "type": 2, "name": "iPhone 13", "number": "356938035643809", "value": 300 }, "condition": 3, "defects": "خدش في الغطاء" }
  ]
}
```

| Field | Rule |
|---|---|
| `employee_id` | required; someone على رأس عمله, and not the caller |
| `handed_on` **or** `before_system: true` | exactly one |
| `items` | 1 to 50, each an `item_id` that is available **or** the card of a new `item` (§25.3) |
| `items.*.condition` | required: `1`, `2` or `3` |
| `items.*.defects` | required with `3`, at most 500 |
| `items.*.extras` | optional, at most 500: what comes with it |

**201** «سُجّل التسليم، وأُرسل إلى الموظف ليوقّع.» with the handovers: all of them or none. Each is
§25.4's without `signed_text`, `recorded_by` and `incidents`. The employee gets one notification.

**PATCH** takes `handed_on` or `before_system`, `condition`, `defects` and `extras`, only what is sent, and
asks for the signature again, which also answers an objection. The wrong person or the wrong item is
cancelled, and handed over anew.

| Refusal | |
|---|---|
| **409** ««…» مع …. سجّل إعادته أولاً.» · ««…» غير متاح.» | it is taken, lost or خارج الاستعمال. Nothing is recorded |
| **422** «هذا الموظف ليس على رأس عمله.» | suspended or gone |
| **422** on `handed_on` | «حدّد يوم التسليم، أو اختر «قبل النظام».» · «يوم التسليم لا يكون بعد اليوم.» · «يوم التسليم قبل تاريخ التعيين (…).» · ««…» كان مع غيره حتى …، فلا يُسلَّم قبله.» · correcting it, «سُجّل تلفه في …، فلا يكون التسليم بعده.» |
| **422** on `items.N.…` | «اختر غرضاً متاحاً، أو أدخل بطاقة غرض جديد.» · «الغرض نفسه مضاف مرتين.» · «صف العيوب.» |
| **409** «وقّعها الموظف، فلا تُعدَّل.» · «وقّعها الموظف، فلا تُلغى. سجّل إعادتها.» · «لم تعد هذه العهدة مفتوحة.» | it has moved on: read it again |

### 25.6 Taking back, and what was lost or damaged

```
POST  /api/custody/handovers/{handover}/return       returned_on, condition (2, 3 or 4), defects, note, retire
PATCH /api/custody/handovers/{handover}/return       condition, defects, note
POST  /api/custody/handovers/{handover}/incidents    kind, happened_on, details, value
PATCH /api/custody/incidents/{incident}              happened_on, details, value
POST  /api/custody/incidents/{incident}/waive        { "reason": "…" } — «بلا حسم»
```

- **Returned**, signed for or not, and by someone suspended or gone too. `defects` is required with `3` and `4`.
  `note` (at most 1000) is Finance's. `retire: true` puts it خارج الاستعمال at once. **200** «سُجّلت الإعادة.» The
  correction is allowed until the item is handed over again, and not of the day; the employee is told when
  the condition or the defects change.
- **An incident** needs all four: `details` at most 1000, `value` what the loss is worth. A **loss** (`kind` `1`)
  ends the handover; **damage** does not, and may be recorded after the return too. **201** «سُجّل ما حدث، وأُبلغ
  الموظف.» with the incident as in §25.4. The employee is told what was recorded, and nothing of a deduction. `kind` is
  never changed.
- **`waive`** ends it with no deduction. المدير العام is told, and told again if the `value` is corrected after it.
  Proposing one later takes it back.

| Refusal | |
|---|---|
| **422** «اليوم قبل يوم التسليم (…).» · «يوم الإعادة لا يكون بعد اليوم.» · «صف العيوب أو التلف.» | on the field |
| **409** «لم تعد هذه العهدة مفتوحة.» | already returned, lost or cancelled |
| **409** «لم تُسجَّل إعادة هذه العهدة.» · «سُلّم الغرض من جديد، فلا تُعدَّل إعادته.» | correcting a return |
| **409** «لهذا الفقدان أو التلف حسم، فلا يُعدَّل.» · «لهذا الفقدان أو التلف حسم قائم.» · «سُجّل بلا حسم من قبل.» | a deduction waits, is approved or was taken |

### 25.7 A deduction

```
POST /api/custody/incidents/{incident}/deductions     { "amount": 60 }             custody.manage
GET  /api/custody/deductions/{deduction}              who reads it below
POST /api/custody/deductions/{deduction}/cancel       { "reason": "…" }            custody.manage
POST /api/custody/deductions/{deduction}/taken        { "taken_on": "2027-01-31" } custody.manage
```

**Every one goes to المدير العام**, who approves or refuses through `approval_id` (§15, `subject.type`
`custody_deduction`). **201** «أُرسل الاقتراح إلى المدير العام.»; proposed by المدير العام themself, «اعتُمد الحسم، وأُبلغ
الموظف.», with `approval_id` `null`. Whoever proposed it may withdraw it there, or anyone with `custody.manage` may
cancel it here while it waits, or once approved and **not yet taken**. `taken` is for when the money was taken; it is not undone.

```json
{
  "id": 1, "amount": "60.00", "state": { "value": 1, "label": "بانتظار المدير العام" }, "approved_at": null, "taken_on": null,
  "employee": { "id": 2, "full_name": "…", "employee_number": "700000002", "department": { "id": 2, "name": "قسم المحاسبة" } },
  "item": { "id": 1, "type": { "value": 1, "label": "حاسوب" }, "name": "Dell 5420", "number": "7XK12" },
  "incident": { "id": 1, "kind": { "value": 2, "label": "تلفت" }, "happened_on": "2027-01-10", "details": "كُسرت الشاشة", "value": "120.00" },
  "signed": { "text": { "…": "signed_text of §25.4" }, "signed_at": "2027-01-10T09:00:00+03:00" },
  "recorded_by": { "id": 3, "full_name": "…", "employee_number": "700000003" }, "recorded_at": "2027-01-10T09:00:00+03:00",
  "approval_id": 1, "decided_at": null, "refusal_note": null, "cancel_reason": null,
  "can": { "decide": true, "cancel": false, "take": false }
}
```

**Who reads it:** `custody.manage`, `custody.view` over the employee, and whoever its step is or was with. To anyone else
it is **404**, as one that does not exist.

⚠️ **The employee it is about is told only once it is approved.** Until then it does not exist for them: **404** on
all three addresses, and absent from every other answer, from the audit log and from the approvals, whatever permissions they hold. A
refused one they never hear of.

| Refusal | |
|---|---|
| **422** «لم يوقّع الموظف استلامها، فلا يُقترح حسم.» | nothing is taken for what was not signed for |
| **422** on `amount` «الحسم أكبر من القيمة المسجّلة.» | |
| **422** «لا يُقترح حسم على المدير العام من هنا.» · «لا يوجد مدير عام في الهيكل التنظيمي، فلا يمكن إرسال الاقتراح.» · «حسابك غير مرتبط بموظف، فلا يمكنك اقتراح حسم.» | |
| **409** «لهذا الفقدان أو التلف حسم قائم.» | one at a time |
| **409** «لا يمكن ذلك في حالة الحسم الحالية.» | cancelling one taken, refused or cancelled; `taken` on one not approved |
| **422** on `taken_on` | «يوم التنفيذ لا يكون بعد اليوم.» · «يوم التنفيذ قبل اعتماد الحسم (…).» |

### 25.8 Mine — «عُهدي»

```
GET  /api/me/custody
POST /api/me/custody/sign
POST /api/me/custody/{handover}/object        { "reason": "…" }
```

Any account with an employee. Not paginated.

```json
{
  "statement": "استلمت ما يلي، وهو في عهدتي حتى أعيده.",
  "waiting": [{
    "id": 1, "version": "18ff9a040181d15592b333892719fae218895031",
    "state": { "value": 1, "label": "بانتظار التوقيع" },
    "type": "حاسوب", "name": "Dell 5420", "number": "7XK12", "condition": "جيد", "defects": null, "extras": "الشاحن",
    "handed_on": "2027-01-10", "signed_at": null, "objection": null,
    "returned_on": null, "return_condition": null, "return_defects": null, "incidents": []
  }],
  "current": [],
  "past": []
}
```

- `waiting` is what is not signed for. One objected to (`state` `2`) stays there with its `objection` and a
  `version` of `null`: show it, and offer no signature until Finance has corrected it.
- `current` is what they signed for and have; `past`, what was returned or lost, the newest first. Once signed, the
  words are **those that were signed**, whatever the card says today.
- `type`, `condition` and `return_condition` are words here, not objects. `handed_on: null` is «قبل النظام».
- `incidents[]`: `kind` (a word), `happened_on`, `details`, `value`, and `deduction`: `null`, or `{ amount, state, taken_on }` once one was approved.

**Sign**, one or several, all or none:

```json
{ "items": [{ "id": 1, "version": "18ff9a…" }], "confirmed_by": 1 }
```

`confirmed_by` is `1` (fingerprint or face, as the app reports it) or `2` with the account's `password`, as §20.9. **200** «وقّعت
الاستلام.» with the lists again. `version` is what they were shown: send it back as it came.

| Refusal | |
|---|---|
| **428** | no signature drawn yet: draw one (§20.1), then sign. As in §20.9 |
| **409** «تغيّرت التفاصيل. راجعها ثم وقّع.» | corrected since it was read: read the list again |
| **409** «لم تعد هذه العهدة بانتظار توقيعك.» · «اعترضت على هذه العهدة. تُصحَّح ثم توقّعها.» | |
| **422** «كلمة المرور غير صحيحة.» | |
| **404** | not theirs |

**Object** — `reason` at most 500, and only to what is waiting. No fingerprint is asked. **200** with the lists again. The item
stays with them until Finance corrects it, cancels it, or takes it back.

### 25.9 Leaving, the reminders and the audit log

- **When a leaving is approved**, `custody.manage` holders hear that someone with custody is leaving and when, never
  why; again when it is cancelled, and when the service ends with something still out. It stops nothing, and what is out can be
  returned, or recorded as lost, after they have left. What was not signed for cannot be signed any more: their account is closed.
- **`DELETE /api/hr/employees/{employee}`** is **409** «لديه عهدة لم تُعَد. سجّل إعادتها أولاً، ثم احذف السجل.» while
  they have anything.
- **`custody:daily`**, 08:00 company time: whoever has not signed is reminded 3 and 7 days after they were asked, in one
  message. Not someone who objected, nor while they are suspended.
- **The audit log** (§9): `custody_item`, `custody_handover`, `custody_incident` and `custody_deduction` rows need `custody.view`
  company-wide, and so do the `approval` rows of a deduction. For the person concerned the log leaves out their
  `custody_incident` rows, those of a deduction they were not told of or that was cancelled, those of every deduction's
  approval, and the `api_request` rows of what was requested about them.
