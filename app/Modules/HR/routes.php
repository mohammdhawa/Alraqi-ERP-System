<?php

declare(strict_types=1);

use App\Modules\Custody\Controllers\EmployeeCustodyController;
use App\Modules\Documents\Controllers\EmployeeSignatureController;
use App\Modules\HR\Controllers\ContractController;
use App\Modules\HR\Controllers\EmployeeAssignmentController;
use App\Modules\HR\Controllers\EmployeeContractController;
use App\Modules\HR\Controllers\EmployeeController;
use App\Modules\HR\Controllers\EmployeeImportController;
use App\Modules\HR\Controllers\EmployeePeriodController;
use App\Modules\HR\Controllers\EmployeeSeparationController;
use App\Modules\HR\Controllers\EmployeeWarningController;
use App\Modules\HR\Controllers\FiledDocumentController;
use App\Modules\HR\Controllers\HrHomeController;
use App\Modules\HR\Controllers\JobTitleController;
use App\Modules\HR\Controllers\PaperRequirementController;
use App\Modules\HR\Controllers\PaperUploadController;
use App\Modules\HR\Controllers\SeparationController;
use App\Modules\HR\Controllers\WarningTypeController;
use App\Modules\HR\Models\EmployeeImportRun;
use App\Modules\Scheduling\Controllers\EmployeeShiftChangeController;
use App\Modules\Scheduling\Controllers\EmployeeWorkScheduleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| HR Module Routes
|--------------------------------------------------------------------------
|
| The mere existence of this file activates the HR module: ModuleServiceProvider
| auto-discovers it and loads it with:
|   - Prefix:     /api/hr   (the lowercased module folder name)
|   - Middleware: api
|
| The module prefix (hr) differs from every resource name, so the resources are
| registered at the module root with no doubling.
|
| MIDDLEWARE — every route carries all three:
|   - auth:sanctum  no endpoint here is public.
|   - audit         a request-level trail for each action.
|   - permission:…  the permission matching the action. Reads take `.view`;
|                   each write takes its OWN create/update/delete, so a
|                   read-only role cannot mutate anything (C8). apiResource is
|                   deliberately NOT used: it collapses all five routes onto one
|                   middleware list, which is exactly how a write ends up
|                   guarded by `.view`.
|
| ROW SCOPE (GAP-3) — every route addressing ONE employee, or a warning (which
|   belongs to one), also carries `can:{ability},{param}`: EmployeePolicy or
|   EmployeeWarningPolicy decides whether that row lies inside the caller's
|   scope for the same verb, and answers 403 with an Arabic message if not
|   (START_HERE §9 decision 19). `permission:` is listed first so a caller who
|   lacks the verb gets the verb refusal, not the scope one. The index is not
|   refused but FILTERED (EmployeeController::index), and the unit a person is
|   being placed into is checked after validation (EmployeeRequest,
|   EmployeeAssignmentRequest). Job titles are not row-scoped: a catalogue has
|   no owning unit.
|
| ROUTE ORDER: literal segments are declared before wildcards, or the wildcard
| swallows them. `job-titles` and `warnings` are declared ahead of
| `employees/{employee}`-shaped paths for that reason, even though the current
| segment counts happen not to collide — the habit is what survives the next
| route somebody adds.
|
| NESTING: assignments and warnings are read and created UNDER an employee,
| because neither has meaning apart from a person and there is no company-wide
| listing of either. Amending a warning is NOT nested — the row's employee is
| already fixed by its FK, and a nested edit URL invites two ids that disagree.
|
*/

Route::middleware(['auth:sanctum', 'audit'])->group(function () {

    // ── لوحة الموارد البشرية — the controller asks for one of five permissions ─
    Route::get('home', HrHomeController::class)->name('hr.home');

    // ── دليل المسميات الوظيفية — the governed catalogue ──────────────────
    Route::name('job-titles.')->group(function () {
        Route::get('job-titles', [JobTitleController::class, 'index'])
            ->middleware('permission:hr.job_titles.view')->name('index');
        Route::post('job-titles', [JobTitleController::class, 'store'])
            ->middleware('permission:hr.job_titles.create')->name('store');
        Route::get('job-titles/{jobTitle}', [JobTitleController::class, 'show'])
            ->middleware('permission:hr.job_titles.view')->name('show');
        Route::match(['put', 'patch'], 'job-titles/{jobTitle}', [JobTitleController::class, 'update'])
            ->middleware('permission:hr.job_titles.update')->name('update');
        Route::delete('job-titles/{jobTitle}', [JobTitleController::class, 'destroy'])
            ->middleware('permission:hr.job_titles.delete')->name('destroy');
    });

    // ── أنواع الإنذارات — HR's list; anyone signed in reads it ────────────
    Route::get('warning-types', [WarningTypeController::class, 'index'])->name('warning-types.index');
    Route::middleware('permission:hr.warning_types.manage')->name('warning-types.')->group(function () {
        Route::post('warning-types', [WarningTypeController::class, 'store'])->name('store');
        Route::patch('warning-types/{warningType}', [WarningTypeController::class, 'update'])->name('update');
        Route::delete('warning-types/{warningType}', [WarningTypeController::class, 'destroy'])->name('destroy');
    });

    // ── الإنذارات — amendments, addressed by the warning's own id ─────────
    Route::name('warnings.')->group(function () {
        Route::match(['put', 'patch'], 'warnings/{warning}', [EmployeeWarningController::class, 'update'])
            ->middleware(['permission:hr.warnings.update', 'can:update,warning'])->name('update');
        Route::delete('warnings/{warning}', [EmployeeWarningController::class, 'destroy'])
            ->middleware(['permission:hr.warnings.delete', 'can:delete,warning'])->name('destroy');
    });

    // ── استيراد الموظفين من ملف — the upload import ─────────────────────
    // EMPLOYEE_IMPORT_UPLOAD_DESIGN.md §4.2–§4.3. Every route carries the
    // import permission AND the policy: the import writes pay fields and
    // national IDs across the company, so its user must read both,
    // company-wide (decision 13). A run is its uploader's: the service
    // answers 404 for anyone else's.
    // The employee file: the papers HR requires, and who is missing what (design §6).
    Route::middleware('permission:hr.papers.manage')->group(function () {
        Route::get('paper-requirements', [PaperRequirementController::class, 'index'])->name('paper-requirements.index');
        Route::put('paper-requirements', [PaperRequirementController::class, 'update'])->name('paper-requirements.update');
        Route::get('paper-status', [PaperRequirementController::class, 'status'])->name('paper-status.index');
        Route::get('employees/{employee}/required-papers', [PaperRequirementController::class, 'employee'])
            ->middleware('can:managePapers,employee')->name('employees.required-papers.index');
    });

    // العقود — who needs a decision on their contract (contracts design §10.1).
    Route::get('contracts', [ContractController::class, 'index'])
        ->middleware('permission:hr.contracts.manage')->name('contracts.index');
    Route::get('contracts/export', [ContractController::class, 'export'])
        ->middleware('permission:hr.contracts.manage')->name('contracts.export');

    // إنهاء الخدمة — over everyone (end-of-service design §12). The service
    // decides whose, since one's own is a 404 for the administrator too.
    Route::prefix('separations')->name('separations.')->whereNumber('separation')->group(function () {
        // No permission: المدير العام reads what he decides, and may hold none.
        Route::get('/{separation}', [SeparationController::class, 'show'])->name('show');
        Route::middleware('permission:hr.separations.manage')->group(function () {
            Route::get('/', [SeparationController::class, 'index'])->name('index');
            Route::get('/export', [SeparationController::class, 'export'])->name('export');
            Route::patch('/{separation}', [SeparationController::class, 'update'])->name('update');
            Route::post('/{separation}/cancel', [SeparationController::class, 'cancel'])->name('cancel');
        });
    });

    // The employee file: what employees sent, until HR decides (design §5).
    Route::prefix('paper-uploads')->name('paper-uploads.')->middleware('permission:hr.papers.manage')->group(function () {
        Route::get('/', [PaperUploadController::class, 'index'])->name('index');
        Route::middleware('can:review,upload')->whereNumber('upload')->group(function () {
            Route::get('/{upload}/file', [PaperUploadController::class, 'file'])->name('file');
            Route::post('/{upload}/accept', [PaperUploadController::class, 'accept'])->name('accept');
            Route::post('/{upload}/reject', [PaperUploadController::class, 'reject'])->name('reject');
        });
    });

    Route::name('employee-imports.')->middleware([
        'permission:hr.employees.import',
        'can:import,'.EmployeeImportRun::class,
    ])->group(function () {
        Route::post('employee-imports', [EmployeeImportController::class, 'store'])->name('store');
        Route::get('employee-imports/{run}', [EmployeeImportController::class, 'show'])
            ->whereNumber('run')->name('show');
        Route::get('employee-imports/{run}/report', [EmployeeImportController::class, 'report'])
            ->whereNumber('run')->name('report');
        Route::put('employee-imports/{run}/exclusions', [EmployeeImportController::class, 'exclusions'])
            ->whereNumber('run')->name('exclusions');
        Route::post('employee-imports/{run}/execute', [EmployeeImportController::class, 'execute'])
            ->whereNumber('run')->name('execute');
    });

    // ── الموظفون ─────────────────────────────────────────────────────────
    Route::name('employees.')->group(function () {
        Route::get('employees', [EmployeeController::class, 'index'])
            ->middleware('permission:hr.employees.view')->name('index');
        Route::get('employees/export', [EmployeeController::class, 'export'])
            ->middleware('permission:hr.employees.view')->name('export');
        Route::post('employees', [EmployeeController::class, 'store'])
            ->middleware('permission:hr.employees.create')->name('store');

        // سجل التعيين — read and append only. There is no update or delete
        // route, and no permission that could authorize one: a posting
        // recorded wrongly is corrected by recording the correction.
        Route::get('employees/{employee}/assignments', [EmployeeAssignmentController::class, 'index'])
            ->middleware(['permission:hr.assignments.view', 'can:viewAssignments,employee'])->name('assignments.index');
        Route::post('employees/{employee}/assignments', [EmployeeAssignmentController::class, 'store'])
            ->middleware(['permission:hr.assignments.create', 'can:recordAssignment,employee'])->name('assignments.store');

        // العهد — what the company's property they have, and had (custody
        // design §12). No permission of HR's here: it is for whoever records or
        // reads custody, and the employee themself (`CustodyRecords`).
        Route::get('employees/{employee}/custody', [EmployeeCustodyController::class, 'index'])->name('custody.index');

        // التوقيع — the system administrator's view and deletion of an
        // employee's signature (documents design §10.1, D15): its versions
        // and dates, never the image. `documents.signatures.delete` is a Gate
        // ability only the super-admin bypass passes, never a permission, so
        // it can never be given to HR.
        Route::get('employees/{employee}/signature', [EmployeeSignatureController::class, 'show'])
            ->middleware('can:documents.signatures.delete')->name('signature.show');
        Route::delete('employees/{employee}/signature', [EmployeeSignatureController::class, 'destroy'])
            ->middleware('can:documents.signatures.delete')->name('signature.destroy');

        // وثائق الموظف — the files on the record, read-only. Both carry the
        // employee's row scope; the contract, appointment and promotion
        // decisions and the Sham Cash photo also need the salary reach, which
        // the controller decides per row. Another employee's row is a 404.
        Route::get('employees/{employee}/filed-documents', [FiledDocumentController::class, 'index'])
            ->middleware(['permission:hr.employees.view', 'can:view,employee'])->name('filed-documents.index');
        Route::get('employees/{employee}/filed-documents/{document}/file', [FiledDocumentController::class, 'file'])
            ->middleware(['permission:hr.employees.view', 'can:view,employee'])
            ->whereNumber('document')->scopeBindings()->name('filed-documents.file');
        Route::middleware(['permission:hr.papers.manage', 'can:managePapers,employee'])->scopeBindings()->group(function () {
            Route::post('employees/{employee}/filed-documents', [FiledDocumentController::class, 'store'])
                ->name('filed-documents.store');
            Route::patch('employees/{employee}/filed-documents/{document}', [FiledDocumentController::class, 'update'])
                ->whereNumber('document')->name('filed-documents.update');
            Route::delete('employees/{employee}/filed-documents/{document}', [FiledDocumentController::class, 'destroy'])
                ->whereNumber('document')->name('filed-documents.destroy');
        });

        // العقود — one person's contracts (contracts design §8). Kinds and dates
        // read with the record; writing is its own permission, never on one's own.
        Route::get('employees/{employee}/contracts', [EmployeeContractController::class, 'index'])
            ->middleware(['permission:hr.employees.view', 'can:view,employee'])->name('contracts.index');
        Route::middleware(['permission:hr.contracts.manage', 'can:manageContracts,employee'])->scopeBindings()->whereNumber('contract')->group(function () {
            Route::post('employees/{employee}/contracts', [EmployeeContractController::class, 'store'])->name('contracts.store');
            Route::patch('employees/{employee}/contracts/{contract}', [EmployeeContractController::class, 'update'])->name('contracts.update');
            Route::delete('employees/{employee}/contracts/{contract}', [EmployeeContractController::class, 'destroy'])->name('contracts.destroy');
            Route::post('employees/{employee}/contracts/{contract}/copy', [EmployeeContractController::class, 'copy'])->name('contracts.copy');
        });

        // فترات العمل — when they worked here (end-of-service design §10).
        Route::get('employees/{employee}/periods', [EmployeePeriodController::class, 'index'])
            ->middleware(['permission:hr.employees.view', 'can:view,employee'])->name('periods.index');

        // إنهاء الخدمة — one person's leaving (its design §12). Never one's own.
        Route::middleware(['permission:hr.separations.manage', 'can:manageSeparations,employee'])->group(function () {
            Route::get('employees/{employee}/separations', [EmployeeSeparationController::class, 'index'])->name('separations.index');
            Route::post('employees/{employee}/separations', [EmployeeSeparationController::class, 'store'])->name('separations.store');
            Route::post('employees/{employee}/return', [EmployeePeriodController::class, 'store'])->name('return');
        });

        // جدول الدوام — a person's schedule spans (work shifts spec §9.2): HR
        // only, company-wide, so no row policy; another person's span is a 404.
        Route::get('employees/{employee}/work-schedules', [EmployeeWorkScheduleController::class, 'index'])
            ->middleware('permission:scheduling.view')->name('work-schedules.index');
        Route::post('employees/{employee}/work-schedules', [EmployeeWorkScheduleController::class, 'store'])
            ->middleware('permission:scheduling.manage')->name('work-schedules.store');
        Route::patch('employees/{employee}/work-schedules/{assignment}', [EmployeeWorkScheduleController::class, 'update'])
            ->middleware('permission:scheduling.manage')->whereNumber('assignment')->name('work-schedules.update');
        Route::delete('employees/{employee}/work-schedules/{assignment}', [EmployeeWorkScheduleController::class, 'destroy'])
            ->middleware('permission:scheduling.manage')->whereNumber('assignment')->name('work-schedules.destroy');

        // تعديل الوردية — a person's shift on given dates (work shifts piece 2,
        // spec §5.1): HR only, company-wide; another person's change is a 404.
        Route::get('employees/{employee}/shift-changes', [EmployeeShiftChangeController::class, 'index'])
            ->middleware('permission:scheduling.view')->name('shift-changes.index');
        Route::post('employees/{employee}/shift-changes', [EmployeeShiftChangeController::class, 'store'])
            ->middleware('permission:scheduling.manage')->name('shift-changes.store');
        Route::delete('employees/{employee}/shift-changes/{change}', [EmployeeShiftChangeController::class, 'destroy'])
            ->middleware('permission:scheduling.manage')->whereNumber('change')->name('shift-changes.destroy');

        Route::get('employees/{employee}/warnings', [EmployeeWarningController::class, 'index'])
            ->middleware(['permission:hr.warnings.view', 'can:viewWarnings,employee'])->name('warnings.index');
        Route::post('employees/{employee}/warnings', [EmployeeWarningController::class, 'store'])
            ->middleware(['permission:hr.warnings.create', 'can:createWarning,employee'])->name('warnings.store');

        Route::get('employees/{employee}', [EmployeeController::class, 'show'])
            ->middleware(['permission:hr.employees.view', 'can:view,employee'])->name('show');
        Route::match(['put', 'patch'], 'employees/{employee}', [EmployeeController::class, 'update'])
            ->middleware(['permission:hr.employees.update', 'can:update,employee'])->name('update');
        Route::delete('employees/{employee}', [EmployeeController::class, 'destroy'])
            ->middleware(['permission:hr.employees.delete', 'can:delete,employee'])->name('destroy');
    });
});
